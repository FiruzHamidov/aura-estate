<?php

namespace App\Services;

use App\Support\BranchVisibility;
use Illuminate\Support\Facades\DB;

final class AdvertisingReport
{
    public function build(array $filters): array
    {
        $payments = DB::table('advertising_payments as p')->whereNull('p.voided_at');
        BranchVisibility::apply($payments, 'p.branch_id');

        $branches = DB::table('branches')->orderBy('name');
        BranchVisibility::apply($branches, 'branches.id');
        $branches = $branches->get(['id', 'name']);
        $groups = DB::table('branch_groups')->whereIn('branch_id', $branches->pluck('id'))
            ->orderBy('name')->get(['id', 'name', 'branch_id']);
        $agents = DB::table('advertising_payouts as a')
            ->whereIn('a.payment_id', (clone $payments)->select('p.id'))
            ->leftJoin('users as u', 'u.id', '=', 'a.agent_id')
            ->distinct()->orderBy('u.name')->get(['a.agent_id as id', 'u.name']);

        $payments->whereBetween('p.paid_on', [$filters['date_from'], $filters['date_to']]);
        foreach (['branch_id', 'branch_group_id', 'property_id'] as $key) {
            if (isset($filters[$key])) {
                $payments->where("p.$key", $filters[$key]);
            }
        }
        // The unique payment/agent pair keeps the receipt totals independent of the number of payees.
        $agent = $filters['agent_id'] ?? null;
        if ($agent) {
            $payments->join('advertising_payouts as selected_agent', 'p.id', '=', 'selected_agent.payment_id')
                ->where('selected_agent.agent_id', $agent);
        }
        $sums = 'COUNT(*) as payment_count, SUM(p.gross_minor) as gross_minor, SUM(p.target_minor) as target_minor, SUM(p.company_minor) as company_minor';
        if ($agent) {
            $sums .= ', SUM(selected_agent.amount_minor) as selected_minor';
        }
        $summary = (clone $payments)->selectRaw('COUNT(DISTINCT p.property_id) as object_count, '.$sums)->first();
        $size = (int) ($filters['per_page'] ?? 20);
        $page = min((int) ($filters['page'] ?? 1), max(1, (int) ceil($summary->object_count / $size)));
        $objects = (clone $payments)->select('p.property_id')->selectRaw($sums.', MAX(p.paid_on) as last_paid_on')
            ->groupBy('p.property_id')->orderByDesc('last_paid_on')->orderByDesc('p.property_id')
            ->forPage($page, $size)->get();
        $receipts = $payments->whereIn('p.property_id', $objects->pluck('property_id'))
            ->orderByDesc('p.paid_on')->orderByDesc('p.id')
            ->get(['p.id', 'p.property_id', 'p.paid_on', 'p.branch_id', 'p.branch_group_id', 'p.gross_minor', 'p.target_minor', 'p.company_minor', 'p.note']);
        $shares = DB::table('advertising_payouts as a')->leftJoin('users as u', 'u.id', '=', 'a.agent_id')
            ->whereIn('a.payment_id', $receipts->pluck('id'))->orderBy('u.name')
            ->get(['a.payment_id', 'a.agent_id', 'u.name', 'a.amount_minor'])->groupBy('payment_id');
        foreach ($receipts as $row) {
            $row->agents = $shares->get($row->id, []);
        }
        $byProperty = $receipts->groupBy('property_id');
        foreach ($objects as $object) {
            $object->payments = $byProperty->get($object->property_id, []);
            $this->normalize($object);
        }
        $this->normalize($summary);

        return compact('summary', 'objects', 'page', 'branches', 'groups', 'agents');
    }

    private function normalize(object $row): void
    {
        foreach (['gross_minor', 'target_minor', 'company_minor', 'selected_minor', 'payment_count'] as $key) {
            $row->$key = (int) ($row->$key ?? 0);
        }
        $row->agents_minor = $row->gross_minor - $row->company_minor - $row->target_minor;
    }
}
