<?php

namespace App\Services\Crm;

use App\Models\BranchGroup;
use App\Models\Client;
use App\Models\User;
use App\Support\RopGroupAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class ClientCatalogService
{
    public const PROTECTION_DAYS = 10;

    public function lists(User $user): array
    {
        abort_unless($user->status === User::STATUS_ACTIVE && $user->hasPermission('clients.catalog.view'), 403);

        $lists = array_values(array_filter(['agents', 'interns', 'unattended'], fn (string $list) => $user->hasPermission('clients.catalog.list.'.$list)));
        abort_unless($lists !== [], 403, 'Нет доступных подборок каталога.');

        return $lists;
    }

    public function needs(Builder $query, array $lists): void
    {
        $query->where('has_cash_on_hand', true)->where('currency', 'TJS')->whereNull('closed_at')
            ->where(fn (Builder $status) => $status->whereNull('status_id')
                ->orWhereHas('status', fn (Builder $statuses) => $statuses->where('is_closed', false)))
            ->where(function (Builder $amounts) use ($lists) {
                if (in_array('agents', $lists, true)) {
                    $amounts->orWhere('cash_on_hand_amount', '>=', 1000000);
                }
                if (in_array('interns', $lists, true)) {
                    $amounts->orWhereBetween('cash_on_hand_amount', [300000, 800000]);
                }
            });
    }

    public function groups(User $user): Builder
    {
        $query = BranchGroup::query();
        if ($user->usesAssignedGroupScope()) {
            return $query->whereIn('id', app(RopGroupAccess::class)->groupsQuery($user));
        }
        if ($user->hasPermission('clients.scope.all')) {
            return $query;
        }
        $query->where('branch_id', $user->branch_id ?? 0);
        if (! $user->hasPermission('clients.scope.branch')) {
            $query->whereKey($user->branch_group_id ?? 0);
        }

        return $query;
    }

    public function scope(Builder $query, User $user, ?int $groupId = null): Builder
    {
        if ($groupId !== null) {
            abort_unless($this->groups($user)->whereKey($groupId)->exists(), 403, 'Эта группа недоступна.');
            $query->where('clients.branch_group_id', $groupId);
        }
        if ($user->usesAssignedGroupScope() || ! $user->hasPermission('clients.scope.all')) {
            $query->where('clients.branch_id', $user->branch_id ?? 0)
                ->whereIn('clients.branch_group_id', $this->groups($user)->select('id'));
        }

        return $query;
    }

    public function clients(array $lists, User $user, ?int $groupId = null): Builder
    {
        return $this->scope($this->eligible($lists), $user, $groupId);
    }

    /** Shared by listing, counts, writes and explicit redistribution. */
    public function eligible(array $lists): Builder
    {
        // Clients and audit events use app time. Booking times are stored in UTC.
        // Keep this gate shared by lists, counts, claims, writes and rebalancing.
        $cutoff = now()->subDays(self::PROTECTION_DAYS);
        $bookingCutoff = $cutoff->copy()->utc();
        $buyerStatuses = ['deposit', 'sold', 'sold_by_owner'];
        return Client::query()
            ->where('clients.created_at', '<=', $cutoff)
            ->whereNotExists(fn ($events) => $events->selectRaw('1')->from('crm_audit_logs')
                ->whereColumn('auditable_id', 'clients.id')
                ->where('auditable_type', (new Client)->getMorphClass())
                ->where('event', 'restored')->where('created_at', '>', $cutoff))
            // Quick creation can precede saving the deal. Existing CRM contacts are
            // protected by the property link without changing their original source.
            ->whereNotExists(fn ($events) => $events->selectRaw('1')->from('crm_audit_logs')
                ->whereColumn('auditable_id', 'clients.id')
                ->where('auditable_type', (new Client)->getMorphClass())
                ->where('event', 'created')->whereIn('context->buyer_purpose', ['deposit', 'sold']))
            ->whereNotExists(fn ($deals) => $deals->selectRaw('1')->from('properties')
                ->whereColumn('properties.buyer_client_id', 'clients.id')
                ->where(fn ($state) => $state->whereIn('properties.deal_status', $buyerStatuses)
                    ->orWhereIn('properties.moderation_status', $buyerStatuses)))
            ->whereDoesntHave('bookings', fn (Builder $shows) => $shows
                ->whereIn('status', ['pending', 'confirmed', 'completed'])
                ->whereRaw('COALESCE(end_time, start_time, created_at) > ?', [$bookingCutoff]))
            ->whereNotExists(fn ($owners) => $owners->selectRaw('1')->from('properties')
            ->whereColumn('properties.owner_client_id', 'clients.id'))->whereNotIn('id', DB::table('client_catalog_claims')->select('client_id'))->where('status', 'active')
            ->where(function (Builder $clients) use ($lists) {
                $budgetLists = array_values(array_diff($lists, ['unattended']));
                if ($budgetLists !== []) {
                    $clients->where(fn (Builder $budget) => $budget->whereIn('contact_kind', ['buyer', 'both'])
                        ->whereHas('needs', fn (Builder $needs) => $this->needs($needs, $budgetLists)));
                }
                if (in_array('unattended', $lists, true)) {
                    // Match the CRM buyer list; seller-only contacts are not available for intake.
                    $clients->orWhere(fn (Builder $buyers) => $buyers->whereIn('contact_kind', ['buyer', 'both'])
                        ->whereDoesntHave('needs'));
                }
            });
    }

    /** Called within a transaction; recheck membership, permissions and availability after locking. */
    public function lockForAction(User $actor, int $clientId, string $permission): array
    {
        [$user, $client] = app(\App\Services\GroupAccess\GroupRecordWriteLock::class)->acquire(
            $actor, Client::query()->findOrFail($clientId), null, null
        );
        $lists = $this->lists($user);
        abort_unless($user->hasPermission($permission), 403);
        abort_unless($this->scope(Client::query(), $user)->whereKey($clientId)->exists(), 404);
        abort_unless($this->clients($lists, $user)->whereKey($clientId)->exists(), 409, 'Этот клиент уже недоступен в каталоге. Обновите список.');

        return [$user, $client];
    }

    public function claim(User $actor, int $clientId, bool $withNeed = false): Client
    {
        return DB::transaction(function () use ($actor, $clientId, $withNeed) {
            // Serialize both requests by the same employee and requests for the same client.
            [$user, $client] = app(\App\Services\GroupAccess\GroupRecordWriteLock::class)->acquire(
                $actor, Client::query()->findOrFail($clientId), $actor->id, null
            );
            abort_unless($user->status === 'active' && $user->hasPermission('clients.catalog.claim'), 403);
            $lists = $this->lists($user);
            if ($withNeed) {
                abort_unless($user->hasPermission('clients.catalog.list.unattended') && $user->hasPermission('client_needs.create'), 403);
            }
            abort_unless($user->branch_id, 422, 'Сначала руководитель должен назначить вам филиал.');
            abort_unless($this->scope(Client::query(), $user)->whereKey($clientId)->exists(), 404);
            if ($withNeed) {
                abort_if($client->needs()->exists(), 409, 'У клиента уже есть потребность. Обновите список.');
            }
            $existing = DB::table('client_catalog_claims')->where('client_id', $clientId)->lockForUpdate()->first();
            if ($existing) {
                abort_if($withNeed, 409, 'Этот клиент уже недоступен. Обновите список.');
                abort_unless((int) $existing->user_id === (int) $user->id && (int) $client->responsible_agent_id === (int) $user->id, 409, 'Этот клиент уже недоступен. Обновите список.');

                return $client; // Safe retry: no second ledger entry and no second transfer.
            }
            $today = now('Asia/Dushanbe')->toDateString();
            abort_unless($this->clients($withNeed ? array_intersect($lists, ['unattended']) : $lists, $user)->whereKey($clientId)->exists(), 409, 'Этот клиент уже недоступен. Обновите список.');

            DB::table('client_catalog_claims')->insert(['client_id' => $clientId, 'user_id' => $user->id, 'claimed_on' => $today, 'created_at' => now()]);
            $before = $client->only(['responsible_agent_id', 'branch_id', 'branch_group_id']);
            $client->forceFill(['responsible_agent_id' => $user->id, 'branch_id' => $user->branch_id, 'branch_group_id' => $user->branch_group_id])->save();
            // Keep open needs with their newly responsible employee; closed history is preserved.
            $openNeeds = $client->needs()->whereNull('closed_at')->where(fn (Builder $q) => $q->whereNull('status_id')->orWhereHas('status', fn (Builder $statuses) => $statuses->where('is_closed', false)))
                ->orderBy('id')->lockForUpdate()->get();
            $deals = app(ClientNeedDealService::class);
            foreach ($openNeeds as $need) {
                $need->forceFill(['responsible_agent_id' => $user->id])->save();
                $deals->syncClaimedNeed($need, $user);
            }
            $deals->syncStandaloneSales($client, $user);
            app(AuditLogger::class)->log($client, $user, 'responsible_agent_changed', $before,
                $client->only(['responsible_agent_id', 'branch_id', 'branch_group_id']),
                'Клиент взят из общего каталога.', ['source' => 'client_catalog', 'claimed_on' => $today]);

            return $client;
        }, 5);
    }
}
