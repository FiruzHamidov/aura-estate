<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/** Report leadership follows the recorded deal, not later staff transfers. */
class PropertyReportStaff
{
    public function attach(Collection $properties): void
    {
        $properties->loadMissing(['saleUser:id,name,branch_id,branch_group_id', 'agent:id,name,branch_id,branch_group_id', 'creator', 'saleAgents.role']);
        $attribution = app(SalesAttributionService::class);
        $commission = app(PropertyReportCommission::class);
        $currentRates = app(SaleCommissionPolicy::class)->current();
        $sellers = User::query()->select(['id', 'name', 'branch_id', 'branch_group_id'])
            ->whereIn('id', $properties->map(fn ($property) => $attribution->primarySellerId($property))->filter()->unique())
            ->get()->keyBy('id');
        $sources = $properties->mapWithKeys(function ($property) use ($attribution, $sellers) {
            // Match the seller used by report filters and totals, including legacy rows.
            $seller = in_array($property->moderation_status, PropertyReportQuery::CLOSED, true)
                ? $sellers->get($attribution->primarySellerId($property))
                : $property->saleUser;
            $property->setAttribute('report_seller', $seller ? ['id' => $seller->id, 'name' => $seller->name] : null);

            return [$property->id => $seller ?? $property->agent ?? $property->creator];
        });
        $branchIds = $sources->pluck('branch_id')->filter()->unique()->values();
        $groupIds = $sources->pluck('branch_group_id')->filter()->unique()->values();
        $staff = User::query()->select(['id', 'name', 'role_id', 'branch_id', 'branch_group_id'])
            ->with('role:id,slug')
            ->where(fn ($query) => $query->where('status', 'active')->orWhereNull('status'))
            ->where(function ($query) use ($branchIds, $groupIds) {
                $query->where(function ($rop) use ($branchIds) {
                    $rop->whereIn('branch_id', $branchIds)->whereHas('role', fn ($role) => $role->where('slug', 'rop'));
                })->orWhere(function ($mop) use ($groupIds) {
                    $mop->whereIn('branch_group_id', $groupIds)->whereHas('role', fn ($role) => $role->where('slug', 'mop'));
                });
            })->orderBy('name')->get();
        $saved = \Illuminate\Support\Facades\Schema::hasTable('property_deal_organizations')
            ? \Illuminate\Support\Facades\DB::table('property_deal_organizations')->whereIn('property_id', $properties->modelKeys())->get()->groupBy('property_id') : collect();
        $leaderIds = $saved->flatten(1)->flatMap(fn ($row) => json_decode($row->rop_ids, true) ?? [])->unique();
        $pastLeaders = User::query()->whereIn('id', $leaderIds)->get(['id', 'name']);
        foreach ($properties as $property) {
            $property->setAttribute('report_commission', $commission->calculate($property, $currentRates));
            $source = $sources->get($property->id);
            foreach (['rop' => 'branch_id', 'mop' => 'branch_group_id'] as $role => $scope) {
                $leaders = $staff->filter(fn ($person) => $source?->{$scope} && $person->role?->slug === $role && $person->{$scope} === $source->{$scope}
                )->merge($property->saleAgents->filter(fn ($person) => $person->role?->slug === $role))->unique('id');
                if ($role === 'rop' && in_array($property->moderation_status, ['sold', 'rented'], true)) {
                    $snapshot = $saved->get($property->id, collect())->firstWhere('user_id', $source?->id);
                    // No fabricated branch-wide ROP attribution for legacy deals.
                    $leaders = ($snapshot ? $pastLeaders->whereIn('id', json_decode($snapshot->rop_ids, true) ?? []) : collect())
                        ->merge($property->saleAgents->filter(fn ($person) => $person->role?->slug === 'rop'))->unique('id');
                }
                $property->setAttribute('report_'.$role, $leaders->map(function ($person) use ($property) {
                    $participant = $property->saleAgents->firstWhere('id', $person->id);

                    return ['id' => $person->id, 'name' => $person->name,
                        'amount' => $participant?->pivot?->agent_commission_amount,
                        'currency' => $participant?->pivot?->agent_commission_currency,
                        'paid_at' => $participant?->pivot?->agent_paid_at];
                })->values()->all());
            }
        }
    }
}
