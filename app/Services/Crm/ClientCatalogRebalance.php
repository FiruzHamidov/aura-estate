<?php

namespace App\Services\Crm;

use App\Models\BranchGroup;
use App\Models\User;
use App\Services\GroupAccess\GroupRecordTransfer;
use App\Services\GroupAccess\GroupRecordWriteLock;
use Illuminate\Support\Facades\DB;

final class ClientCatalogRebalance
{
    public function run(User $actor, bool $apply = false, ?string $expectedHash = null): array
    {
        return DB::transaction(function () use ($actor, $apply, $expectedHash) {
            // Match the write protocol: employees, groups, then clients. Preview is read-only.
            $users = User::query()->with('role')->orderBy('id')->when($apply, fn ($q) => $q->lockForUpdate())->get();
            $actor = $users->firstWhere('id', $actor->id);
            abort_unless($actor && $actor->status === User::STATUS_ACTIVE
                && $actor->hasPermission('records.transfer') && $actor->hasPermission('records.transfer.all_branches')
                && $actor->hasPermission('clients.scope.all') && ! $actor->usesAssignedGroupScope(), 403);
            $groups = BranchGroup::query()->orderBy('id')->when($apply, fn ($q) => $q->lockForUpdate())->get();
            $recipients = [];
            foreach ($groups as $group) {
                $members = $users->filter(fn ($u) => (int) $u->branch_group_id === (int) $group->id
                    && (int) $u->branch_id === (int) $group->branch_id
                    && $u->status === User::STATUS_ACTIVE && ! $u->isDeletedAccount()
                    && $u->hasPermission('clients.catalog.view') && $u->hasPermission('clients.catalog.list.unattended')
                    && $u->hasPermission('users.subject.record_recipient'))->values();
                if ($members->isNotEmpty()) {
                    $recipients[$group->id] = $members->pluck('id')->all();
                }
            }
            $catalog = app(ClientCatalogService::class);
            $clients = $catalog->eligible(['unattended'])->orderBy('created_at')->orderBy('id')->get();
            if ($apply) {
                [$actor] = app(GroupRecordWriteLock::class)->acquireMany($actor, $clients->all(), [], $groups->pluck('id')->all());
                $clients = $catalog->eligible(['unattended'])->orderBy('created_at')->orderBy('id')->lockForUpdate()->get();
            }
            $plan = app(ClientCatalogBalancePlan::class)->make($clients->map(fn ($c) => ['id' => $c->id, 'branch_group_id' => $c->branch_group_id])->all(), array_keys($recipients));
            // Balance new assignments between eligible employees within each receiving group.
            $loads = array_fill_keys(array_merge(...array_values($recipients)), 0);
            foreach ($clients as $client) {
                if (isset($loads[$client->responsible_agent_id])) {
                    $loads[$client->responsible_agent_id]++;
                }
            }
            foreach ($plan['moves'] as &$move) {
                $members = $recipients[$move['group_id']];
                usort($members, fn ($a, $b) => ($loads[$a] <=> $loads[$b]) ?: ($a <=> $b));
                $move['user_id'] = $members[0];
                $loads[$members[0]]++;
            }
            unset($move);
            $plan['hash'] = hash('sha256', json_encode([$plan, $clients->map(fn ($c) => [$c->id, $c->updated_at?->toISOString(), $c->responsible_agent_id])->all()], JSON_THROW_ON_ERROR));
            if ($apply) {
                abort_unless($expectedHash && hash_equals($plan['hash'], $expectedHash), 409, 'План устарел. Выполните предварительный расчёт заново.');
                $transfer = app(GroupRecordTransfer::class);
                $indexed = $clients->keyBy('id');
                foreach ($plan['moves'] as $move) {
                    $client = $indexed[$move['client_id']];
                    $transfer->transfer($actor, 'clients', $client->id, [
                        'branch_group_id' => $move['group_id'], 'responsible_user_id' => $move['user_id'],
                        'revision' => $transfer->revision($client),
                        'reason' => 'Равномерное распределение общего каталога для обзвона; план '.$plan['hash'],
                    ]);
                }
            }

            return $plan;
        }, 3);
    }
}
