<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

class CancelledDepositReportTest extends \Tests\TestCase
{
    private const REPORT = '/api/reports/properties/cancelled-deposits?date_from=2026-12-01&date_to=2026-12-31';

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
            $t->string('deal_status')->nullable();
            $t->unsignedBigInteger('buyer_client_id')->nullable();
            $t->string('buyer_phone')->nullable();
            $t->string('title')->default('Квартира');
            $t->string('address')->default('Душанбе');
        });
        Schema::create('property_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('property_id');
            $t->json('changes');
        });
        Schema::create('clients', function (Blueprint $t) {
            $t->id();
            $t->string('full_name');
            $t->string('phone')->nullable();
            $t->string('additional_phone')->nullable();
            $t->timestamps();
            $t->softDeletes();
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

    }

    private function seedCancellations(): void
    {
        (require database_path('migrations/2026_12_12_150000_create_cancelled_deposits.php'))->up();
        foreach ([[1, 1, 10, 121, 'TJS', 1000], [2, 1, 10, 121, 'USD', 200], [3, 2, 20, 123, 'TJS', 3000], [4, 3, 30, 123, 'TJS', 4000]] as [$id, $branch, $group, $rop, $currency, $amount]) {
            DB::table('cancelled_deposits')->insert(['id'=>$id, 'property_log_id'=>$id, 'property_id'=>1,
                'branch_id'=>$branch, 'branch_group_id'=>$group, 'cancelled_at'=>'2026-12-15 10:00:00',
                'snapshot'=>json_encode(['amount'=>$amount, 'currency'=>$currency, 'rops'=>[['id'=>$rop,'name'=>'РОП '.$rop]],
                    'rop_ids'=>[$rop], 'branch_name'=>'Филиал '.$branch])]);
        }
    }

    public function test_recorder_preserves_cancelled_deposit_snapshot_and_ignores_successful_sales(): void
    {
        (require database_path('migrations/2026_12_12_150000_create_cancelled_deposits.php'))->up();
        $recorder = app(\App\Services\CancelledDepositRecorder::class);
        $before = ['deal_status'=>'deposit', 'moderation_status'=>'deposit', 'deposit_user_id'=>201, 'created_by'=>202, 'agent_id'=>203,
            'deposit_amount'=>1500, 'deposit_currency'=>'USD', 'deposit_received_at'=>'2026-12-01 10:00:00'];
        $log = new \App\Models\PropertyLog;
        $log->forceFill(['id'=>100, 'property_id'=>55, 'user_id'=>101, 'created_at'=>'2026-12-12 10:00:00',
            'changes'=>['deal_status'=>['old'=>'deposit','new'=>'available'], 'moderation_status'=>['old'=>'deposit','new'=>'approved'],
                'status_comment'=>['old'=>null,'new'=>'Отказ покупателя']]]);
        $recorder->record($log, $before);
        $snapshot = json_decode(DB::table('cancelled_deposits')->first()->snapshot, true);
        $this->assertSame('Сотрудник 202', $snapshot['listing_creator_name']);
        $this->assertSame('Сотрудник 201', $snapshot['employee_name']);
        $this->assertSame('Сотрудник 101', $snapshot['cancelled_by_name']);
        DB::table('users')->where('id', 202)->update(['name'=>'Renamed']);
        Sanctum::actingAs(User::findOrFail(101));
        $this->getJson(self::REPORT)->assertOk()->assertJsonPath('data.0.listing_creator_name', 'Сотрудник 202');
        $this->assertSame(1500, $snapshot['amount']);
        $this->assertSame([121], $snapshot['rop_ids']);
        $this->assertSame('Отказ покупателя', $snapshot['reason']);
        DB::table('users')->where('id',201)->update(['branch_id'=>2, 'branch_group_id'=>20]);
        DB::table('rop_branch_groups')->delete();
        $recorder->record($log, $before);
        $this->assertSame($snapshot, json_decode(DB::table('cancelled_deposits')->first()->snapshot, true));
        $log->id = 101;
        $log->changes = ['deal_status'=>['old'=>'deposit','new'=>'sold'], 'moderation_status'=>['old'=>'deposit','new'=>'sold']];
        $recorder->record($log, $before);
        $this->assertSame(1, DB::table('cancelled_deposits')->count());
    }

    public function test_legacy_rows_use_the_creator_even_after_reassignment(): void
    {
        $this->seedCancellations();
        Sanctum::actingAs(User::findOrFail(101));
        DB::table('properties')->insert(['id'=>1, 'created_by'=>201, 'agent_id'=>203]);
        $this->getJson(self::REPORT.'&per_page=20')->assertOk()->assertJsonPath('per_page', 20);
        $this->getJson(self::REPORT.'&per_page=999')->assertUnprocessable();
        foreach (['', '&export=1'] as $suffix) {
            $this->getJson(self::REPORT.$suffix)->assertOk()
                ->assertJsonPath('data.0.listing_creator_id', 201)
                ->assertJsonPath('data.0.listing_creator_name', 'Сотрудник 201');
        }
        DB::table('properties')->delete();
        $this->getJson(self::REPORT)->assertOk()->assertJsonPath('data.0.listing_creator_name', null);
    }

    public function test_report_counts_events_and_distinct_objects_and_separates_currencies(): void
    {
        $this->seedCancellations();
        Sanctum::actingAs(User::findOrFail(101));
        $this->getJson(self::REPORT)->assertOk()->assertJsonPath('totals.cancellations', 3)
            ->assertJsonPath('totals.objects', 1)->assertJsonPath('totals.amounts.TJS', 4000)
            ->assertJsonPath('totals.amounts.USD', 200)->assertJsonCount(2, 'by_rop');
        DB::table('users')->where('id', 201)->update(['branch_id'=>2, 'branch_group_id'=>20]);
        DB::table('properties')->delete();
        $this->getJson(self::REPORT.'&rop_id=121')->assertOk()->assertJsonPath('totals.cancellations', 2);
        $this->getJson(self::REPORT.'&page=2')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('totals.cancellations', 3);
    }

    public function test_sale_to_depositor_excludes_cancellation_from_report_and_export_until_reopened(): void
    {
        $this->seedCancellations();
        Sanctum::actingAs(User::findOrFail(101));
        DB::table('cancelled_deposits')->where('id', 3)->update(['property_id' => 8298, 'property_log_id' => 13]);
        DB::table('properties')->insert(['id' => 8298, 'moderation_status' => 'sold', 'buyer_client_id' => 42]);
        DB::table('property_logs')->insert([
            ['id' => 11, 'property_id' => 8298, 'changes' => json_encode(['buyer_client_id' => ['old' => null, 'new' => 42]])],
            ['id' => 13, 'property_id' => 8298, 'changes' => json_encode(['deal_status' => ['old' => 'deposit', 'new' => 'available']])],
        ]);

        foreach (['', '&export=1'] as $suffix) {
            $this->getJson(self::REPORT.$suffix)->assertOk()->assertJsonCount(2, 'data')
                ->assertJsonMissing(['property_id' => 8298])
                ->assertJsonPath('totals.cancellations', 2)->assertJsonPath('totals.objects', 1)
                ->assertJsonPath('totals.amounts.TJS', 1000)->assertJsonCount(1, 'by_rop')
                ->assertJsonCount(1, 'options.branches');
        }

        // Two earlier cancellations on the same listing, one with a different client and one without evidence.
        DB::table('cancelled_deposits')->whereIn('id', [1, 2])->update(['property_id' => 8298]);
        DB::table('property_logs')->insert([
            'id' => 2, 'property_id' => 8298, 'changes' => json_encode([
                'buyer_client_id' => ['old' => 41, 'new' => null],
                'buyer_phone' => ['old' => '900123456', 'new' => null],
            ]),
        ]);
        DB::table('properties')->where('id', 8298)->update(['buyer_phone' => '+992 90 012 34 56']);
        $this->getJson(self::REPORT)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', 2)->assertJsonPath('data.1.id', 1);

        DB::table('properties')->where('id', 8298)->update(['buyer_client_id' => null]);
        $this->getJson(self::REPORT)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', 3)->assertJsonPath('data.1.id', 1);

        DB::table('properties')->where('id', 8298)->update(['moderation_status' => 'approved']);
        $this->getJson(self::REPORT)->assertOk()->assertJsonPath('totals.cancellations', 3);
    }

    public function test_recreated_buyer_with_deposit_number_as_additional_phone(): void
    {
        $this->seedCancellations();
        Sanctum::actingAs(User::findOrFail(101));
        DB::table('properties')->insert(['id' => 1, 'deal_status' => 'sold', 'buyer_client_id' => 52]);
        DB::table('clients')->insert(['id' => 51, 'full_name' => 'Покупатель', 'deleted_at' => '2026-12-18']);
        DB::table('clients')->insert(['id' => 52, 'full_name' => 'Покупатель', 'created_at' => '2026-12-19',
            'additional_phone' => '+992900123456']);
        DB::table('property_logs')->insert(['id' => 3, 'property_id' => 1, 'changes' => json_encode([
            'buyer_client_id' => ['old' => 51, 'new' => null],
            'buyer_phone' => ['old' => '90 012 34 56', 'new' => null],
        ])]);

        foreach (['', '&export=1'] as $suffix) {
            $this->getJson(self::REPORT.$suffix)->assertOk()->assertJsonPath('data.*.id', [2, 1])
                ->assertJsonPath('totals.cancellations', 2)->assertJsonCount(2, 'data');
        }
        $new = DB::table('clients')->where('id', 52);
        foreach (['additional_phone' => null, 'full_name' => 'Другой', 'phone' => '+992900123457',
            'created_at' => '2026-12-01'] as $field => $value) {
            $original = $new->value($field);
            $new->update([$field => $value]);
            $this->getJson(self::REPORT)->assertOk()->assertJsonPath('totals.cancellations', 3);
            $new->update([$field => $original]);
        }
        DB::table('clients')->where('id', 51)->update(['deleted_at' => null]);
        $this->getJson(self::REPORT)->assertOk()->assertJsonPath('totals.cancellations', 3);
    }

    public function test_export_includes_all_pages_and_cancellation_dates_use_dushanbe_boundaries(): void
    {
        config(['app.timezone'=>'UTC']);
        $this->seedCancellations();
        $base = (array) DB::table('cancelled_deposits')->where('id',1)->first();
        for ($id=10; $id<70; $id++) DB::table('cancelled_deposits')->insert(array_replace($base, ['id'=>$id, 'property_log_id'=>$id]));
        DB::table('cancelled_deposits')->where('id',10)->update(['cancelled_at'=>'2026-11-30 19:00:00']);
        DB::table('cancelled_deposits')->where('id',11)->update(['cancelled_at'=>'2026-11-30 18:59:59']);
        DB::table('cancelled_deposits')->where('id',12)->update(['cancelled_at'=>'2026-12-31 19:00:00']);
        Sanctum::actingAs(User::findOrFail(101));
        $this->getJson(self::REPORT)->assertOk()->assertJsonCount(50,'data')->assertJsonPath('totals.cancellations',61);
        $this->getJson(self::REPORT.'&export=1')->assertOk()->assertJsonCount(61,'data');
    }

    public function test_report_scope_cannot_be_widened_by_filters(): void
    {
        $this->seedCancellations();
        Sanctum::actingAs(User::findOrFail(121));
        $this->getJson(self::REPORT)->assertOk()->assertJsonPath('totals.cancellations', 2);
        $this->getJson(self::REPORT.'&branch_id=2')->assertForbidden();
        DB::table('users')->where('id',201)->update(['status'=>'active']);
        Sanctum::actingAs(User::findOrFail(201));
        $this->getJson(self::REPORT)->assertForbidden();
    }

    public function test_accountant_gets_only_dedicated_report_and_dates_are_validated(): void
    {
        $this->seedCancellations();
        DB::table('roles')->insert(['id'=>9,'name'=>'Бухгалтер','slug'=>'accountant','permissions'=>json_encode(['properties.view'])]);
        DB::table('users')->where('id',101)->update(['role_id'=>9]);
        (require database_path('migrations/2026_12_12_150100_enable_cancelled_deposit_report.php'))->up();
        $user = User::findOrFail(101);
        Sanctum::actingAs($user);
        $this->assertFalse($user->hasPermission('property_reports.view'));
        $this->getJson(self::REPORT)->assertOk()->assertJsonPath('totals.cancellations',3);
        $this->getJson('/api/reports/properties/cancelled-deposits?date_from=2026-12-31&date_to=2026-12-01')->assertUnprocessable();
    }
    public function test_security_can_read_cancelled_deposits_and_revocation_is_enforced(): void
    {
        $this->seedCancellations();
        DB::table('roles')->insert(['id'=>9,'slug'=>'security','name'=>'СБ']);
        DB::table('users')->where('id',101)->update(['role_id'=>9]);
        Sanctum::actingAs(User::findOrFail(101));
        $this->getJson(self::REPORT)->assertOk()->assertJsonPath('totals.cancellations',3);
        DB::table('roles')->where('id',9)->update(['permissions'=>json_encode(['property_reports.scope.all'])]);
        Sanctum::actingAs(User::findOrFail(101));
        $this->getJson(self::REPORT)->assertForbidden();
    }

}
