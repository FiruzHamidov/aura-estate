<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            foreach (DB::table('roles')->where('slug', 'accountant')
                ->whereNotNull('permissions')->lockForUpdate()->get() as $role) {
                $before = json_decode($role->permissions, true, flags: JSON_THROW_ON_ERROR);
                $permissions = array_diff($before, ['agent_rating.scope.own', 'agent_rating.scope.group', 'agent_rating.scope.branch']);
                $grants = ['agent_rating.view', 'agent_rating.scope.all', 'agent_rating.details'];
                $updated = array_values(array_unique([...$permissions, ...$grants]));
                if ($updated === $before) continue;
                $after = json_encode($updated, JSON_THROW_ON_ERROR);
                $version = $role->permissions_version + 1;
                DB::table('roles')->where('id', $role->id)->update(['permissions' => $after, 'permissions_version' => $version, 'updated_at' => now()]);
                DB::table('role_permission_audits')->insert(['role_id' => $role->id, 'actor_id' => null, 'role_name' => $role->name,
                    'before' => $role->permissions, 'after' => $after, 'version' => $version, 'created_at' => now()]);
            }
        });
    }

    public function down(): void
    {
        // Keep audited permission changes.
    }
};
