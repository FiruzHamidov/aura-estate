<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

class GroupSalesReportTest extends \Tests\TestCase
{
    private const REPORT = '/api/reports/properties/group-sales?date_from=2026-12-01&date_to=2026-12-31';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\App\Http\Middleware\EnsureDailyReportSubmitted::class);
        Schema::dropAllTables();
        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('slug');
            $t->json('permissions')->nullable();
            $t->unsignedInteger('permissions_version')->default(0);
            $t->json('permission_expirations')->nullable();
            $t->timestamps();
        });
        Schema::create('branches', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->boolean('is_hidden')->default(false);
        });
        Schema::create('branch_groups', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->unsignedBigInteger('branch_id');
            $t->boolean('is_archived')->default(false);
        });
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->unsignedBigInteger('role_id');
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('branch_group_id')->nullable();
            $t->string('status')->default('active');
            $t->softDeletes();
            $t->unsignedInteger('access_scope_version')->default(0);
            $t->timestamps();
        });
        Schema::create('rop_branch_groups', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('rop_id');
            $t->unsignedBigInteger('branch_group_id');
        });
        Schema::create('properties', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('branch_group_id')->nullable();
            $t->unsignedBigInteger('agent_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->string('moderation_status')->nullable();
            $t->string('title')->default('Квартира');
            $t->string('address')->default('Душанбе');
        });
        Schema::create('role_permission_audits', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('role_id');
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->string('role_name');
            $t->json('before');
            $t->json('after');
            $t->unsignedInteger('version');
            $t->timestamp('created_at');
        });
        foreach (['admin', 'superadmin', 'branch_director', 'rop', 'agent'] as $index => $slug) {
            DB::table('roles')->insert(['id' => $index + 1, 'slug' => $slug, 'name' => $slug]);
        }
        foreach ([1 => 'Айни', 2 => '102', 3 => 'Скрытый', 4 => 'Пустой'] as $id => $name) {
            DB::table('branches')->insert(['id' => $id, 'name' => $name, 'is_hidden' => $id === 3]);
        }
        foreach ([10 => 1, 11 => 1, 12 => 1, 20 => 2, 30 => 3] as $id => $branch) {
            DB::table('branch_groups')->insert(['id' => $id, 'branch_id' => $branch, 'name' => 'Группа '.$id, 'is_archived' => $id === 11]);
        }
        foreach ([[101, 1, 1, null], [102, 2, 1, null], [111, 3, 1, null], [112, 3, null, null],
            [121, 4, 1, null], [122, 4, 1, null], [123, 4, 2, null], [124, 4, 1, null], [125, 4, 1, null],
            [201, 5, 1, 10], [202, 5, 2, 20], [203, 5, 1, null]] as [$id,$role,$branch,$group]) {
            DB::table('users')->insert(['id' => $id, 'role_id' => $role, 'branch_id' => $branch, 'branch_group_id' => $group,
                'name' => 'Сотрудник '.$id, 'status' => in_array($id, [125, 201]) ? 'inactive' : 'active']);
        }
        foreach ([[121, 10], [121, 11], [122, 12], [123, 20], [125, 11]] as [$rop,$group]) {
            DB::table('rop_branch_groups')->insert(['rop_id' => $rop, 'branch_group_id' => $group]);
        }

        Schema::table('properties', function (Blueprint $t) {
            $t->unsignedBigInteger('sale_user_id')->nullable();
            $t->unsignedBigInteger('sale_agent_id')->nullable();
            $t->dateTime('sold_at')->nullable();
        });
        DB::table('properties')->delete();
        $base = ['branch_id'=>1, 'branch_group_id'=>10, 'agent_id'=>201, 'created_by'=>202,
            'moderation_status'=>'sold', 'sold_at'=>'2026-12-01 00:00:00', 'sale_agent_id'=>null, 'sale_user_id'=>202];
        DB::table('properties')->insert([
            ['id'=>1]+$base,
            ['id'=>2]+array_replace($base,['sale_user_id'=>201]),
            ['id'=>3]+array_replace($base,['branch_id'=>2,'branch_group_id'=>20,'agent_id'=>202,'sale_user_id'=>201]),
            ['id'=>4]+array_replace($base,['moderation_status'=>'sold_by_owner']),
            ['id'=>5]+array_replace($base,['moderation_status'=>'rented']),
            ['id'=>6]+array_replace($base,['sold_at'=>'2026-11-30 23:59:59']),
            ['id'=>7]+array_replace($base,['sold_at'=>null]),
            ['id'=>8]+array_replace($base,['sold_at'=>'2026-12-31 23:59:59','sale_agent_id'=>201]),
            ['id'=>9]+array_replace($base,['sold_at'=>'2027-01-01 00:00:00']),
        ]);
    }

    public function test_group_sales_and_details_keep_original_seller_group_after_transfer(): void
    {
        Sanctum::actingAs(User::findOrFail(101));
        (require database_path('migrations/2026_12_12_130000_preserve_deal_organization.php'))->up();
        $before = $this->getJson(self::REPORT)->assertOk()->json('rows');
        DB::table('users')->where('id', 202)->update(['branch_group_id' => 12, 'branch_id' => 1]);
        $this->assertSame($before, $this->getJson(self::REPORT)->assertOk()->json('rows'));
        $this->getJson(self::REPORT.'&source_group_id=10&seller_group_id=20&relation=other')->assertOk()->assertJsonPath('totals.total', 1);
        $this->getJson(self::REPORT.'&details_key=10:20:202')->assertOk()->assertJsonPath('details.objects.0.id', 1);
    }

    public function test_sales_count_whole_objects_once_and_resolve_actual_seller(): void
    {
        Sanctum::actingAs(User::findOrFail(101));
        $json=$this->getJson(self::REPORT)->assertOk()->assertJsonPath('totals.total',4)
            ->assertJsonPath('totals.own',2)->assertJsonPath('totals.other',2)->json();
        $this->assertSame(4,array_sum(array_column($json['rows'],'total')));
        $row=collect($json['rows'])->firstWhere('total',2);
        $this->assertSame(201,$row['employee_id']);
        $this->assertSame(10,$row['source_id']);
        $this->assertSame('Сотрудник 201',$row['employee_name']);
        $this->getJson(self::REPORT.'&source_group_id=10&seller_group_id=20&relation=other')->assertOk()->assertJsonPath('totals.total',1);
    }

    public function test_rop_sees_own_objects_sold_by_other_groups_without_foreign_inventory(): void
    {
        Sanctum::actingAs(User::findOrFail(121));
        $this->getJson(self::REPORT)->assertOk()->assertJsonPath('totals.total',3)->assertJsonPath('totals.other',1);
        $this->getJson(self::REPORT.'&source_group_id=20')->assertForbidden();
        $this->getJson(self::REPORT.'&branch_id=2')->assertForbidden();
        $this->getJson(self::REPORT.'&seller_group_id=20')->assertOk()->assertJsonPath('totals.total',1)->assertJsonPath('rows.0.employee_id',202);
        Sanctum::actingAs(User::findOrFail(124));
        $this->getJson(self::REPORT)->assertOk()->assertJsonPath('totals.total',0);
    }

    public function test_director_agent_and_revocation_boundaries(): void
    {
        Sanctum::actingAs(User::findOrFail(111));
        $this->getJson(self::REPORT)->assertOk()->assertJsonPath('totals.total',3);
        $this->getJson(self::REPORT.'&branch_id=2')->assertForbidden();
        Sanctum::actingAs(User::findOrFail(202));
        $this->getJson(self::REPORT)->assertForbidden();
        DB::table('roles')->where('id',1)->update(['permissions'=>'[]']);
        Sanctum::actingAs(User::findOrFail(101));
        $this->getJson(self::REPORT)->assertForbidden();
    }

    public function test_details_include_only_the_selected_accessible_sales(): void
    {
        Sanctum::actingAs(User::findOrFail(121));
        $this->getJson(self::REPORT.'&details_key=10:20:202')->assertOk()
            ->assertJsonPath('details.total', 1)->assertJsonCount(1, 'details.objects')
            ->assertJsonPath('details.objects.0.id', 1)->assertJsonPath('details.objects.0.title', 'Квартира');
        $this->getJson(self::REPORT.'&details_key=20:10:201')->assertNotFound();
        $this->getJson(self::REPORT.'&relation=own&details_key=10:20:202')->assertNotFound();
        $this->getJson(self::REPORT.'&details_key=10:10:201&page=2')->assertOk()->assertJsonCount(0, 'details.objects');
    }

    public function test_invalid_dates_and_filter_combinations_do_not_return_misleading_results(): void
    {
        Sanctum::actingAs(User::findOrFail(101));
        $this->getJson('/api/reports/properties/group-sales?date_from=2026-12-31&date_to=2026-12-01')->assertUnprocessable();
        $this->getJson(self::REPORT.'&branch_id=1&source_group_id=20')->assertUnprocessable();
        $this->getJson(self::REPORT.'&source_group_id[]=10')->assertUnprocessable();
    }
}
