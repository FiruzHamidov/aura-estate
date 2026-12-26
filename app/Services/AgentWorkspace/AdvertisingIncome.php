<?php

namespace App\Services\AgentWorkspace;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class AdvertisingIncome
{
    public function entries(string $from, string $to, string $kind, bool $company, ?int $agent, ?int $branch, ?int $group): array
    {
        if (! Schema::hasTable('advertising_payments') || ! Schema::hasTable('advertising_payouts')) {
            return [];
        }
        $query = DB::table('advertising_payments as p')->whereNull('p.voided_at')
            ->whereBetween('p.paid_on', [$from, $to])
            ->when($kind !== 'all', fn ($q) => $q->where('p.kind', $kind))
            ->orderByDesc('p.paid_on')->orderByDesc('p.id');
        \App\Support\BranchVisibility::apply($query, 'p.branch_id');
        if ($company) {
            $query->when($branch, fn ($q) => $q->where('p.branch_id', $branch))
                ->when($group, fn ($q) => $q->where('p.branch_group_id', $group))
                ->select('p.id', 'p.property_id', 'p.paid_on', 'p.gross_minor', 'p.target_minor', 'p.company_minor as amount_minor');
        } else {
            \App\Support\BranchVisibility::apply($query, 'u.branch_id');
            $query->join('advertising_payouts as a', 'a.payment_id', '=', 'p.id')
                ->join('users as u', 'u.id', '=', 'a.agent_id')
                ->when($agent, fn ($q) => $q->where('a.agent_id', $agent))
                ->when($branch, fn ($q) => $q->where('u.branch_id', $branch))
                ->when($group, fn ($q) => $q->where('u.branch_group_id', $group))
                ->select('p.id', 'p.property_id', 'p.paid_on', 'a.agent_id', 'a.amount_minor');
        }

        return $query->get()->all();
    }
}
