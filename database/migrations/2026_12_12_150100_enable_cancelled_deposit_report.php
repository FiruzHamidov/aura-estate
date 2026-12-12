<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            $roles = DB::table('roles')->whereIn('slug', ['accountant', 'admin', 'superadmin', 'branch_director', 'rop'])
                ->whereNotNull('permissions')->lockForUpdate()->get();
            foreach ($roles as $role) {
                $before = json_decode($role->permissions, true, 512, JSON_THROW_ON_ERROR);
                if ($role->slug !== 'accountant' && (!in_array('property_reports.view', $before, true)
                    || !array_intersect(['property_reports.scope.all', 'property_reports.scope.branch', 'property_reports.scope.group'], $before))) continue;
                $after = array_values(array_unique([...$before, 'property_reports.cancelled_deposits.view']));
                if ($role->slug === 'accountant' && !array_intersect(['property_reports.scope.all', 'property_reports.scope.branch', 'property_reports.scope.group'], $after)) $after[] = 'property_reports.scope.all';
                if ($after === $before) continue;
                $version = $role->permissions_version + 1;
                DB::table('roles')->where('id', $role->id)->update([
                    'permissions' => json_encode($after, JSON_THROW_ON_ERROR),
                    'permissions_version' => $version, 'updated_at' => now(),
                ]);
                DB::table('role_permission_audits')->insert([
                    'role_id' => $role->id, 'actor_id' => null, 'role_name' => $role->name,
                    'before' => json_encode($before, JSON_THROW_ON_ERROR), 'after' => json_encode($after, JSON_THROW_ON_ERROR),
                    'version' => $version, 'created_at' => now(),
                ]);
            }
        });
    }

    public function down(): void
    {
        // Preserve audited grants and subsequent administrator decisions.
    }
};
