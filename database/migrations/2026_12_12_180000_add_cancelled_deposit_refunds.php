<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public function up(): void
    {
        Schema::table('cancelled_deposits', function (Blueprint $t) {
            $t->unsignedInteger('refund_version')->default(0);
            $t->text('money_location')->nullable();
            $t->json('allocations')->nullable();
        });
        Schema::create('cancelled_deposit_refunds', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('cancelled_deposit_id')->index();
            $t->uuid('request_id')->unique();
            $t->string('request_hash', 64);
            $t->string('action');
            $t->json('allocations')->nullable();
            $t->decimal('amount', 18, 2)->default(0);
            $t->string('currency', 10)->nullable();
            $t->string('recipient', 250)->nullable();
            $t->date('returned_at')->nullable();
            $t->string('money_from', 500)->nullable();
            $t->text('money_location')->nullable();
            $t->text('comment')->nullable();
            $t->unsignedBigInteger('actor_id');
            $t->string('actor_name');
            $t->timestamp('created_at');
        });
        Schema::create('property_deposit_custody', function (Blueprint $t) {
            $t->unsignedBigInteger('property_id')->primary();
            $t->unsignedInteger('version')->default(1);
            $t->string('currency', 10);
            $t->json('allocations');
            $t->text('comment')->nullable();
        });
        Schema::create('property_deposit_custody_events', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('property_id')->index();
            $t->json('snapshot'); $t->unsignedBigInteger('actor_id'); $t->string('actor_name'); $t->timestamp('created_at');
        });
        DB::transaction(function () {
            foreach (DB::table('roles')->whereIn('slug',['accountant','admin','superadmin'])->whereNotNull('permissions')->lockForUpdate()->get() as $role) {
                $before=json_decode($role->permissions,true);
                if (!in_array('property_reports.cancelled_deposits.view',$before,true)) continue;
                $after=array_values(array_unique([...$before,'property_reports.cancelled_deposits.refund','properties.deposit.custody']));
                if ($before===$after) continue;
                $after=array_values(array_unique([...$after,'properties.closed.view']));
                $version=$role->permissions_version+1;
                DB::table('roles')->where('id',$role->id)->update(['permissions'=>json_encode($after),'permissions_version'=>$version,'updated_at'=>now()]);
                DB::table('role_permission_audits')->insert(['role_id'=>$role->id,'actor_id'=>null,'role_name'=>$role->name,'before'=>json_encode($before),'after'=>json_encode($after),'version'=>$version,'created_at'=>now()]);
            }
        });
    }
    public function down(): void { /* Financial history and audited grants are retained. */ }
};
