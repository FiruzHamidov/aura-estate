<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public function up(): void
    {
        Schema::create('property_legal_cases', function (Blueprint $t) {
            $t->unsignedBigInteger('property_id')->primary();
            $t->unsignedBigInteger('lawyer_id');
            $t->string('stage')->default('documents');
            $t->boolean('documents_checked')->default(false);
            $t->boolean('parties_checked')->default(false);
            $t->dateTime('notary_at')->nullable();
            $t->string('notary_place', 500)->nullable();
            $t->text('notes')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });
        Schema::create('property_legal_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('property_id')->index();
            $t->unsignedBigInteger('actor_id');
            $t->json('snapshot');
            $t->timestamp('created_at');
        });
        DB::transaction(function () {
            DB::table('roles')->insertOrIgnore(['slug'=>'lawyer', 'name'=>'Юрист', 'description'=>'Юридическое сопровождение залогов', 'created_at'=>now(), 'updated_at'=>now()]);
            foreach (DB::table('roles')->whereIn('slug', ['lawyer','security','admin','superadmin','rop','branch_director','accountant'])->lockForUpdate()->get() as $role) {
                $before = $role->permissions === null ? app(\App\Services\Rbac\PermissionCatalog::class)->defaults($role->slug) : json_decode($role->permissions, true);
                $grants = $role->slug === 'lawyer' ? app(\App\Services\Rbac\PermissionCatalog::class)->defaults('lawyer') : ['property_legal.view'];
                if (in_array($role->slug, ['lawyer','admin','superadmin'])) $grants[] = 'property_legal.manage';
                if ($role->slug === 'security') {
                    $grants[] = 'property_reports.cancelled_deposits.view';
                    if (!array_intersect($before, ['property_reports.scope.all','property_reports.scope.branch','property_reports.scope.group'])) $grants[] = 'property_reports.scope.all';
                }
                $after = array_values(array_unique([...$before, ...$grants]));
                $version = ($role->permissions_version ?? 0) + 1;
                DB::table('roles')->where('id', $role->id)->update(['permissions'=>json_encode($after), 'permissions_version'=>$version,'updated_at'=>now()]);
                DB::table('role_permission_audits')->insert(['role_id'=>$role->id,'actor_id'=>null,'role_name'=>$role->name,'before'=>json_encode($before),'after'=>json_encode($after),'version'=>$version,'created_at'=>now()]);
            }
        });
    }
    public function down(): void { /* Preserve legal history and audited grants. */ }
};
