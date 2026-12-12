<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{DB, Schema};

/** Deal attribution is independent of today's employee/card access scope. */
final class DealOrganization
{
    public function userAt(User $user, CarbonImmutable $at): array
    {
        $scope = $user->only(['branch_id', 'branch_group_id', 'role_id']);
        if (Schema::hasTable('group_access_audit_logs')) {
            $changes = DB::table('group_access_audit_logs')->where('subject_id', $user->id)
                ->whereIn('subject_type', ['user', 'users'])
                ->whereIn('event', ['user_organization_changed', 'employee_group_transferred', 'user_group_merged', 'group_consolidation_transfer'])
                ->where('created_at', '>', $at->setTimezone(config('app.timezone')))
                ->orderByDesc('created_at')->orderByDesc('id')->get();
            foreach ($changes as $change) {
                $scope = array_replace($scope, array_intersect_key(json_decode($change->old_values, true) ?? [], $scope));
            }
        }
        return $scope;
    }

    public function leadersAt(?int $groupId, CarbonImmutable $at): array
    {
        if (!$groupId || !Schema::hasTable('rop_branch_groups')) return [];
        $assignments = DB::table('rop_branch_groups')->get()->groupBy('rop_id')
            ->map(fn ($rows) => $rows->pluck('branch_group_id')->map(fn ($id) => (int) $id)->all())->all();
        if (Schema::hasTable('group_access_audit_logs')) {
            foreach (DB::table('group_access_audit_logs')->where('subject_type', 'user')
                ->whereIn('event', ['rop_groups_replaced', 'rop_groups_revoked'])
                ->where('created_at', '>', $at->setTimezone(config('app.timezone')))
                ->orderByDesc('created_at')->orderByDesc('id')->get() as $change) {
                $assignments[$change->subject_id] = json_decode($change->old_values, true)['group_ids'] ?? [];
            }
        }
        return array_map('intval', array_keys(array_filter($assignments,
            fn ($ids) => in_array($groupId, array_map('intval', $ids), true))));
    }

    public function save(object $property, object $fact): void
    {
        if (!Schema::hasTable('property_deal_organizations')) return;
        if ($fact->state !== 'active') {
            DB::table('property_deal_organizations')->where('property_id', $property->id)->delete();
            return;
        }
        $at = $fact->closed_at ? CarbonImmutable::parse($fact->closed_at, 'UTC') : CarbonImmutable::now();
        $ids = [(int) $fact->user_id, app(SalesAttributionService::class)->listingAgentId($property)];
        if (Schema::hasTable('property_agent_sales')) {
            $ids = array_merge($ids, DB::table('property_agent_sales')->where('property_id', $property->id)->pluck('agent_id')->all());
        }
        $old = DB::table('property_deal_organizations')->where('property_id', $property->id)->get()->keyBy('user_id');
        foreach (User::whereIn('id', $ids)->get() as $user) {
            $prior = $old->get($user->id);
            if ($prior && $prior->closed_at === $fact->closed_at
                && ((int) $user->id !== (int) $fact->user_id
                    || ($prior->branch_id == $fact->branch_id && $prior->branch_group_id == $fact->branch_group_id))) continue;
            $scope = $this->userAt($user, $at);
            if ((int) $user->id === (int) $fact->user_id) {
                $scope['branch_id'] = $fact->branch_id;
                $scope['branch_group_id'] = $fact->branch_group_id;
            }
            DB::table('property_deal_organizations')->updateOrInsert(['property_id' => $property->id, 'user_id' => $user->id], [
                'branch_id' => $scope['branch_id'], 'branch_group_id' => $scope['branch_group_id'],
                'closed_at' => $fact->closed_at,
                'rop_ids' => json_encode($this->leadersAt($scope['branch_group_id'], $at)),
            ]);
        }
        DB::table('property_deal_organizations')->where('property_id', $property->id)->whereNotIn('user_id', $ids)->delete();
    }

    public function expression(string $field, string $owner): string
    {
        // Identifiers are internal constants, never request input.
        $current = "(SELECT u.{$field} FROM users u WHERE u.id = ({$owner}))";
        $current = "CASE WHEN ({$owner}) IS NULL THEN properties.{$field} ELSE {$current} END";
        $historical = $current; // Pre-migration compatibility only; migration snapshots legacy deals.
        if (Schema::hasTable('kpi_result_facts')) {
            $fact = "SELECT f.{$field} FROM kpi_result_facts f WHERE f.property_id = properties.id AND f.user_id = ({$owner}) ORDER BY f.id DESC LIMIT 1";
            $historical = "CASE WHEN EXISTS (SELECT 1 FROM kpi_result_facts f WHERE f.property_id = properties.id AND f.user_id = ({$owner})) THEN ({$fact}) ELSE {$historical} END";
        }
        if (Schema::hasTable('property_deal_organizations')) {
            $match = "d.property_id = properties.id AND d.user_id = ({$owner})";
            $historical = "CASE WHEN EXISTS (SELECT 1 FROM property_deal_organizations d WHERE {$match}) THEN (SELECT d.{$field} FROM property_deal_organizations d WHERE {$match}) ELSE {$historical} END";
        }
        return "CASE WHEN properties.moderation_status IN ('sold','rented') THEN {$historical} ELSE {$current} END";
    }
}
