<?php

namespace App\Services;

use App\Models\User;
use App\Support\InternationalPhone;
use App\Support\RopGroupAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class CancelledDepositReport
{
    public function accessibleQuery(User $actor): \Illuminate\Database\Query\Builder
    {
        abort_unless($actor->hasPermission('property_reports.cancelled_deposits.view')
            && collect(['all', 'branch', 'group'])->contains(fn ($s) => $actor->hasPermission('property_reports.scope.'.$s)), 403);
        $query = DB::table('cancelled_deposits');
        // Historical attribution controls this report; today's card ownership must not move its facts.
        $query->where(function ($q) {
            $q->whereNull('branch_id')->orWhereIn('branch_id', DB::table('branches')->where('is_hidden', false)->select('id'));
        });
        if ($actor->usesAssignedGroupScope()) {
            $query->where('branch_id', $actor->branch_id ?? 0)
                ->whereIn('branch_group_id', app(RopGroupAccess::class)->groupsQuery($actor));
        } elseif ($actor->hasPermission('property_reports.scope.branch')) {
            $query->where('branch_id', $actor->branch_id ?? 0);
        } elseif ($actor->hasPermission('property_reports.scope.group')) {
            $query->where('branch_id', $actor->branch_id ?? 0)->where('branch_group_id', $actor->branch_group_id ?? 0);
        }
        return $query;
    }

    private function excludeSalesToDepositors(Collection $events): Collection
    {
        $sold = DB::table('properties')
            ->whereIn('id', $events->pluck('property_id')->unique())
            ->where(fn ($q) => $q->where('deal_status', 'sold')->orWhere('moderation_status', 'sold'))
            ->get(['id', 'buyer_client_id', 'buyer_phone'])->keyBy('id');
        if ($sold->isEmpty()) {
            return $events;
        }

        // Cancellation snapshots omit the buyer. Replay only audited buyer fields up to each cancellation.
        $targets = $events->pluck('property_id', 'property_log_id');
        $logs = DB::table('property_logs')->whereIn('property_id', $sold->keys())
            ->where('id', '<=', $targets->keys()->max())
            ->select('id', 'property_id', 'changes')->orderBy('id')->cursor();
        $buyers = [];
        $depositors = [];
        foreach ($logs as $log) {
            $changes = json_decode($log->changes, true);
            $buyer = $buyers[$log->property_id] ?? [];
            foreach (['buyer_client_id', 'buyer_phone'] as $field) {
                if (isset($changes[$field])) {
                    $buyer[$field] = $changes[$field]['old'] ?? null;
                    $buyers[$log->property_id][$field] = $changes[$field]['new'] ?? null;
                }
            }
            if ($targets->get($log->id) === $log->property_id) {
                $depositors[$log->id] = $buyer;
            }
        }

        // Include deleted cards to verify replacements without exposing client data in the report.
        $ids = collect($depositors)->pluck('buyer_client_id')->merge($sold->pluck('buyer_client_id'))->filter()->unique();
        $clients = DB::table('clients')->whereIn('id', $ids)
            ->get(['id', 'full_name', 'phone', 'additional_phone', 'created_at', 'deleted_at'])->keyBy('id');

        return $events->reject(fn ($event) => isset($depositors[$event->property_log_id])
            && $this->sameBuyer($depositors[$event->property_log_id], $sold[$event->property_id], $clients));
    }

    private function sameBuyer(array $depositor, object $sale, Collection $clients): bool
    {
        if (!empty($depositor['buyer_client_id']) && $sale->buyer_client_id) {
            if ((int) $depositor['buyer_client_id'] === (int) $sale->buyer_client_id) {
                return true;
            }

            $old = $clients->get($depositor['buyer_client_id']);
            $new = $clients->get($sale->buyer_client_id);
            if (!$old?->deleted_at || !$new?->created_at || $new->created_at < $old->deleted_at
                || $new->deleted_at || !$old->full_name || $old->full_name !== $new->full_name) {
                return false;
            }

            // A new card may have only an additional number. A conflicting primary number takes precedence.
            $phone = InternationalPhone::e164($depositor['buyer_phone'] ?? null);
            return $phone !== null && $phone === InternationalPhone::e164($sale->buyer_phone ?: $new->phone ?: $new->additional_phone);
        }

        $phone = InternationalPhone::e164($depositor['buyer_phone'] ?? null);
        return $phone !== null && $phone === InternationalPhone::e164($sale->buyer_phone);
    }

    public function events(User $actor, array $filters): Collection
    {
        $query = $this->accessibleQuery($actor);
        $from = Carbon::parse($filters['date_from'], 'Asia/Dushanbe')->startOfDay()->setTimezone(config('app.timezone'));
        $to = Carbon::parse($filters['date_to'], 'Asia/Dushanbe')->endOfDay()->setTimezone(config('app.timezone'));
        $events = $query->whereBetween('cancelled_at', [$from, $to])->orderByDesc('cancelled_at')->orderByDesc('id')->get();
        return $this->excludeSalesToDepositors($events);
    }

    public function matches(array $row, array $filters): bool
    {
        foreach (['branch_id', 'branch_group_id'] as $field) {
            if (isset($filters[$field]) && (int)$row[$field] !== (int)$filters[$field]) return false;
        }
        if (isset($filters['rop_id']) && !in_array((int)$filters['rop_id'], $row['rop_ids'] ?? [], true)) return false;
        return empty($filters['offer_type']) || ($row['property']['offer_type'] ?? null) === $filters['offer_type'];
    }

    // Income belongs to the confirmation day even when cancellation was in a prior month.
    public function confirmations(User $actor, array $filters): Collection
    {
        if (!DB::getSchemaBuilder()->hasTable('cancelled_deposit_refunds')) return collect();
        $from = Carbon::parse($filters['date_from'], 'Asia/Dushanbe')->startOfDay()->setTimezone(config('app.timezone'));
        $until = Carbon::parse($filters['date_to'], 'Asia/Dushanbe')->addDay()->startOfDay()->setTimezone(config('app.timezone'));
        return DB::table('cancelled_deposit_refunds as r')
            ->joinSub($this->accessibleQuery($actor), 'c', 'c.id', '=', 'r.cancelled_deposit_id')
            ->where('r.action', 'retain')->where('r.currency', 'TJS')
            ->where('r.created_at', '>=', $from)->where('r.created_at', '<', $until)
            ->orderByDesc('r.id')->get(['r.id','c.property_id','c.branch_id','c.branch_group_id','c.snapshot','r.created_at','r.amount'])
            ->filter(fn ($row) => $this->matches((array)$row + json_decode($row->snapshot, true), $filters))
            ->map(fn ($row) => [
                'id'=>$row->id, 'property_id'=>$row->property_id,
                'date'=>Carbon::parse($row->created_at)->timezone('Asia/Dushanbe')->toDateString(),
                'amount_minor'=>\Brick\Math\BigDecimal::of($row->amount)->multipliedBy(100)->toInt(),
            ])->values();
    }

    public function facts(User $actor, array $filters): Collection
    {
        $facts = $this->events($actor, $filters)
            ->map(function ($row) {
                $snapshot = json_decode($row->snapshot, true);
                return array_merge($snapshot, ['id' => $row->id, 'property_id' => $row->property_id,
                    'branch_id' => $row->branch_id, 'branch_group_id' => $row->branch_group_id,
                    'cancelled_at' => Carbon::parse($row->cancelled_at)->timezone('Asia/Dushanbe')->toIso8601String(),
                ]);
            });
        return app(CancelledDepositRefunds::class)->attach($facts);
    }

    public function build(User $actor, array $filters): array
    {
        $facts = $this->facts($actor, $filters);
        $options = ['rops' => $facts->pluck('rops')->flatten(1)->unique('id')->values(),
            'branches' => $facts->map(fn ($r) => ['id' => $r['branch_id'], 'name' => $r['branch_name']])->filter(fn ($r) => $r['id'])->unique('id')->values()];
        $options['groups'] = $facts->filter(fn ($r) => $r['branch_group_id'])
            ->map(fn ($r) => ['id'=>$r['branch_group_id'], 'name'=>$r['group_name'] ?? '№'.$r['branch_group_id'], 'branch_id'=>$r['branch_id']])
            ->unique('id')->values();
        $facts = $facts->filter(fn ($row) => $this->matches($row, $filters));
        $summary = function ($rows) {
            return ['cancellations' => $rows->count(), 'objects' => $rows->pluck('property_id')->unique()->count(),
                'missing_amount' => $rows->filter(fn ($r) => $r['amount'] === null || !$r['currency'])->count(),
                'amounts' => $rows->filter(fn ($r) => $r['amount'] !== null && $r['currency'])->groupBy('currency')
                    ->map(fn ($items) => round($items->sum('amount'), 2))];
        };
        $byRop = [];
        foreach ($facts as $row) {
            foreach ($row['rops'] ?: [['id' => 0, 'name' => 'РОП не установлен']] as $rop) {
                $byRop[$rop['id']] ??= ['id' => $rop['id'], 'name' => $rop['name'], 'items' => collect()];
                $byRop[$rop['id']]['items']->push($row);
            }
        }
        $page = $filters['page'] ?? 1;
        $perPage = (int) ($filters['per_page'] ?? 50);
        $rows = (!empty($filters['export']) ? $facts : $facts->forPage($page, $perPage))->values();
        // Older events predate the creator snapshot. Never substitute the current assignee.
        $missing = $rows->filter(fn ($row) => empty($row['listing_creator_id']))->pluck('property_id')->unique();
        if ($missing->isNotEmpty()) {
            $creators = DB::table('properties as p')->join('users as u', 'u.id', '=', 'p.created_by')
                ->whereIn('p.id', $missing)->get(['p.id', 'u.id as creator_id', 'u.name'])->keyBy('id');
            $rows = $rows->map(function ($row) use ($creators) {
                if (empty($row['listing_creator_id'])) {
                    $creator = $creators->get($row['property_id']);
                    $row['listing_creator_id'] = $creator?->creator_id;
                    $row['listing_creator_name'] = $creator?->name;
                }
                return $row;
            });
        }
        return ['balances'=>app(CancelledDepositRefunds::class)->balances($facts),
            'confirmations'=>$this->confirmations($actor, $filters),
            'totals' => $summary($facts), 'by_rop' => array_values(array_map(fn ($r) => ['id' => $r['id'], 'name' => $r['name']] + $summary($r['items']), $byRop)),
            'data' => $rows, 'page' => $page, 'per_page' => $perPage,
            'options' => $options, 'filters' => $filters, 'timezone' => 'Asia/Dushanbe'];
    }
}
