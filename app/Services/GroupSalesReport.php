<?php

namespace App\Services;

use App\Models\User;
use App\Support\BranchVisibility;
use App\Support\RopGroupAccess;
use Illuminate\Support\Facades\DB;

final class GroupSalesReport
{
    public function build(User $actor, array $filters): array
    {
        abort_unless($actor->hasPermission('property_reports.view') && $actor->hasPermission('property_reports.inventory.view')
            && collect(['all', 'branch', 'group'])->contains(fn ($scope) => $actor->hasPermission('property_reports.scope.'.$scope)), 403);
        return DB::transaction(fn () => $this->snapshot($actor, $filters));
    }

    private function snapshot(User $actor, array $filters): array
    {
        $assigned = $actor->usesAssignedGroupScope();
        $branchScoped = $assigned || $actor->hasPermission('property_reports.scope.branch') || $actor->hasPermission('property_reports.scope.group');
        $branches = DB::table('branches')->where('is_hidden', false)
            ->when($branchScoped, fn ($q) => $q->where('id', $actor->branch_id ?? 0))->get(['id', 'name'])->keyBy('id');
        $allGroups = DB::table('branch_groups')->whereIn('branch_id', DB::table('branches')->where('is_hidden', false)->select('id'))
            ->get(['id', 'name', 'branch_id'])->keyBy('id');
        $groups = $allGroups->filter(fn ($g) => $branches->has($g->branch_id));
        if ($assigned) {
            $ids = app(RopGroupAccess::class)->groupIds($actor);
            $groups = $groups->only($ids);
        }
        if ($actor->hasPermission('property_reports.scope.group')) $groups = $groups->only([$actor->branch_group_id ?? 0]);
        foreach (['branch_id' => $branches, 'source_group_id' => $groups] as $key => $allowed) {
            abort_if(isset($filters[$key]) && !$allowed->has($filters[$key]), 403, 'RBAC_GROUP_SCOPE_VIOLATION');
        }
        abort_if(isset($filters['branch_id'], $filters['source_group_id']) && $groups[$filters['source_group_id']]->branch_id != $filters['branch_id'], 422, 'FILTER_SCOPE_MISMATCH');
        $attribution = app(SalesAttributionService::class);
        $history = app(DealOrganization::class);
        $sourceGroup = $history->expression('branch_group_id', $attribution->listingAgentExpression());
        $sourceBranch = $history->expression('branch_id', $attribution->listingAgentExpression());
        $sellerGroup = $history->expression('branch_group_id', $attribution->primarySellerExpression());
        $q = DB::table('properties')->leftJoin('users as listing_agent', 'listing_agent.id', '=', DB::raw($attribution->listingAgentExpression()))
            ->leftJoin('users as seller', 'seller.id', '=', DB::raw($attribution->primarySellerExpression()))
            ->where('properties.moderation_status', 'sold')
            ->whereBetween('properties.sold_at', [$filters['date_from'].' 00:00:00', $filters['date_to'].' 23:59:59']);
        BranchVisibility::records($q, 'properties');
        // Record access remains separate from historical deal attribution.
        if ($assigned) app(RopGroupAccess::class)->scope($q, $actor, 'properties.branch_group_id', 'properties.branch_id');
        if ($branchScoped) $q->where('properties.branch_id', $actor->branch_id ?? 0);
        if ($assigned || $actor->hasPermission('property_reports.scope.group')) $q->whereIn(DB::raw($sourceGroup), $groups->keys());
        $q->where(fn ($b) => $b->whereIn(DB::raw($sourceBranch), $branches->keys())->when(!$branchScoped, fn ($b) => $b->orWhereNull(DB::raw($sourceBranch))));
        if (isset($filters['branch_id'])) $q->where(DB::raw($sourceBranch), (int) $filters['branch_id']);
        if (isset($filters['source_group_id'])) $q->where(DB::raw($sourceGroup), (int) $filters['source_group_id']);
        $facts = (clone $q)->selectRaw($sourceGroup.' as source_id, '.$sellerGroup.' as seller_id, seller.id as employee_id, seller.name as employee_name, COUNT(*) as total')
            ->groupBy(DB::raw($sourceGroup), DB::raw($sellerGroup), 'seller.id', 'seller.name')->get();
        $sellerOptions = $allGroups->only($facts->pluck('seller_id')->filter()->all());
        abort_if(isset($filters['seller_group_id']) && !$sellerOptions->has($filters['seller_group_id']), 422, 'SELLER_GROUP_NOT_IN_REPORT');
        $rows = [];
        $totals = ['total' => 0, 'own' => 0, 'other' => 0, 'unknown' => 0];
        foreach ($facts as $fact) {
            if (isset($filters['seller_group_id']) && $fact->seller_id != $filters['seller_group_id']) continue;
            $source = $groups->get($fact->source_id);
            $seller = $allGroups->get($fact->seller_id);
            $kind = !$source || !$seller ? 'unknown' : ($source->id === $seller->id ? 'own' : 'other');
            if (($filters['relation'] ?? 'all') !== 'all' && $filters['relation'] !== $kind) continue;
            $count = (int) $fact->total;
            $key = ($source?->id ?? 0).':'.($seller?->id ?? 0).':'.($fact->employee_id ?? 0);
            $rows[$key] ??= ['key' => $key, 'source_id' => $source?->id, 'source_name' => $source?->name ?? 'Без группы',
                'employee_id' => $seller ? $fact->employee_id : null, 'employee_name' => $seller ? $fact->employee_name : 'Не определён',
                'seller_id' => $seller?->id, 'seller_name' => $seller?->name ?? 'Без группы', 'relation' => $kind, 'total' => 0];
            $rows[$key]['total'] += $count;
            $totals['total'] += $count; $totals[$kind] += $count;
        }
        $details = null;
        if (isset($filters['details_key'])) {
            $key = $filters['details_key'];
            abort_unless(isset($rows[$key]), 404, 'REPORT_ROW_NOT_FOUND');
            $matches = $facts->filter(function ($fact) use ($groups, $allGroups, $key) {
                return (($groups->has($fact->source_id) ? $fact->source_id : 0).':'.($allGroups->has($fact->seller_id) ? $fact->seller_id : 0).':'.($fact->employee_id ?? 0)) === $key;
            });
            $q->where(function ($query) use ($matches, $sourceGroup, $sellerGroup) {
                foreach ($matches as $fact) {
                    $query->orWhere(function ($item) use ($fact, $sourceGroup, $sellerGroup) {
                        $item->where(DB::raw($sourceGroup), $fact->source_id)
                            ->where(DB::raw($sellerGroup), $fact->seller_id)->where('seller.id', $fact->employee_id);
                    });
                }
            });
            $page = (int) ($filters['page'] ?? 1);
            $objects = $q->orderByDesc('properties.sold_at')->orderByDesc('properties.id')->forPage($page, 20)
                ->get(['properties.id', 'properties.title', 'properties.address', 'properties.sold_at']);
            $details = ['row' => $rows[$key], 'objects' => $objects, 'page' => $page, 'per_page' => 20, 'total' => $rows[$key]['total']];
        }
        return ['details' => $details, 'generated_at' => now('Asia/Dushanbe')->toIso8601String(), 'filters' => $filters, 'totals' => $totals,
            'rows' => collect($rows)->sortByDesc('total')->values()->all(),
            'options' => ['branches' => $branches->values(), 'groups' => $groups->values(), 'seller_groups' => $sellerOptions->values()]];
    }
}
