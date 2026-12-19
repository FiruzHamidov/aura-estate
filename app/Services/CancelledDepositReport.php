<?php

namespace App\Services;

use App\Models\User;
use App\Support\RopGroupAccess;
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

    public function build(User $actor, array $filters): array
    {
        $query = $this->accessibleQuery($actor);
        $from = Carbon::parse($filters['date_from'], 'Asia/Dushanbe')->startOfDay()->setTimezone(config('app.timezone'));
        $to = Carbon::parse($filters['date_to'], 'Asia/Dushanbe')->endOfDay()->setTimezone(config('app.timezone'));
        $facts = $query->whereBetween('cancelled_at', [$from, $to])->orderByDesc('cancelled_at')->orderByDesc('id')->get()
            ->map(function ($row) {
                $snapshot = json_decode($row->snapshot, true);
                return array_merge($snapshot, ['id' => $row->id, 'property_id' => $row->property_id,
                    'branch_id' => $row->branch_id, 'branch_group_id' => $row->branch_group_id,
                    'cancelled_at' => Carbon::parse($row->cancelled_at)->timezone('Asia/Dushanbe')->toIso8601String(),
                ]);
            });
        $facts = app(CancelledDepositRefunds::class)->attach($facts);
        $options = ['rops' => $facts->pluck('rops')->flatten(1)->unique('id')->values(),
            'branches' => $facts->map(fn ($r) => ['id' => $r['branch_id'], 'name' => $r['branch_name']])->filter(fn ($r) => $r['id'])->unique('id')->values()];
        foreach (['branch_id', 'rop_id'] as $field) {
            if (isset($filters[$field])) $facts = $facts->filter(fn ($r) => $field === 'rop_id'
                ? in_array((int) $filters[$field], $r['rop_ids'], true) : (int) $r[$field] === (int) $filters[$field]);
        }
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
        return ['totals' => $summary($facts), 'by_rop' => array_values(array_map(fn ($r) => ['id' => $r['id'], 'name' => $r['name']] + $summary($r['items']), $byRop)),
            'data' => $rows, 'page' => $page, 'per_page' => $perPage,
            'options' => $options, 'filters' => $filters, 'timezone' => 'Asia/Dushanbe'];
    }
}
