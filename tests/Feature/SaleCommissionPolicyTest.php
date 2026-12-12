<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use App\Http\Middleware\EnsureDailyReportSubmitted;
use App\Models\Setting;
use App\Services\Kpi\ResultFactService;
use App\Services\SaleCommissionPolicy;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

class SaleCommissionPolicyTest extends \Tests\TestCase
{
    protected User $agent;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(EnsureDailyReportSubmitted::class);
        Carbon::setTestNow(Carbon::parse('2026-11-05 12:00:00', 'Asia/Dushanbe'));
        Schema::dropAllTables();
        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('slug');
            $t->json('permissions')->nullable();
            $t->timestamps();
        });
        Schema::create('branches', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->timestamps();
        });
        Schema::create('branch_groups', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('branch_id');
            $t->string('name');
            $t->timestamps();
        });
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('phone')->nullable();
            $t->unsignedBigInteger('role_id');
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('branch_group_id')->nullable();
            $t->string('status')->default('active');
            $t->softDeletes();
            $t->timestamps();
        });
        Schema::create('properties', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('agent_id')->nullable();
            $t->unsignedBigInteger('sale_user_id')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('branch_group_id')->nullable();
            $t->string('moderation_status')->nullable();
            $t->timestamp('sold_at')->nullable();
            $t->decimal('actual_sale_price', 16, 2)->nullable();
            $t->string('actual_sale_currency')->nullable();
            $t->string('status_comment')->nullable();
            $t->decimal('company_commission_amount', 16, 2)->nullable();
            $t->string('company_commission_currency', 3)->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
        foreach ([
            '2026_05_08_180000_create_motivation_rules_table',
            '2026_05_08_180100_create_motivation_achievements_table',
            '2026_05_08_180200_create_motivation_reward_issues_table',
            '2026_05_08_200000_add_ui_meta_and_reward_type_string_to_motivation_rules_table',
            '2026_11_05_140000_create_kpi_result_goals_and_facts',
            '2026_11_05_150000_extend_motivation_programs',
            '2026_11_06_100000_create_kpi_planning_drafts',
            '2026_11_07_150000_add_kpi_amount_bases',
            '2026_11_26_120000_add_sale_credits_to_kpi_result_facts',
        ] as $migration) {
            (require database_path('migrations/'.$migration.'.php'))->up();
        }
        DB::table('branches')->insert(['id' => 1, 'name' => 'Филиал']);
        DB::table('branch_groups')->insert([['id' => 1, 'branch_id' => 1, 'name' => 'Группа 1'], ['id' => 2, 'branch_id' => 1, 'name' => 'Группа 2']]);
        $this->agent = $this->user('agent', 1);
        $this->admin = $this->user('admin', 1);
        Sanctum::actingAs($this->admin);
Schema::create('settings', function (Blueprint $t) {
            $t->string('key')->primary(); $t->text('value')->nullable(); $t->timestamps();
        });
        Schema::create('property_agent_sales', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('property_id'); $t->unsignedBigInteger('agent_id');
            $t->string('role')->nullable(); $t->decimal('agent_commission_amount', 16, 2)->nullable();
            $t->string('agent_commission_currency')->nullable(); $t->timestamp('agent_paid_at')->nullable(); $t->timestamps();
            $t->unique(['property_id', 'agent_id']);
        });
        (require database_path('migrations/2026_12_02_150000_add_sale_commission_policy.php'))->up();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function user(string $role, int $group): User
    {
        $r = Role::firstOrCreate(['slug' => $role], ['name' => $role]);

        return User::withoutEvents(fn () => User::create([
            'name' => $role, 'role_id' => $r->id, 'branch_id' => 1, 'branch_group_id' => $group, 'status' => 'active',
        ]));
    }

    protected function property(array $changes = []): Property
    {
        return Property::withoutEvents(fn () => Property::create(array_replace([
            'agent_id' => $this->agent->id, 'sale_user_id' => $this->agent->id, 'branch_id' => 1, 'branch_group_id' => 1,
            'moderation_status' => 'sold', 'sold_at' => '2026-11-04 05:00:00',
            'actual_sale_price' => 1000, 'actual_sale_currency' => 'USD',
        ], $changes)));
    }

    public function test_empty_amount_roster_uses_default_split_and_repair_is_idempotent(): void
    {
        $seller = $this->user('agent', 2);
        $property = $this->property(['sale_user_id' => $seller->id,
            'received_commission_amount' => 36960, 'received_commission_currency' => 'TJS',
            'company_commission_amount' => 18480, 'company_commission_currency' => 'TJS',
            'sale_commission_policy' => json_encode(SaleCommissionPolicy::DEFAULTS),
            'sale_commission_participants' => json_encode([['agent_id' => $this->agent->id, 'commission_amount' => null]])]);
        DB::table('properties')->where('id', $property->id)->update([
            'sale_commission_policy' => json_encode(SaleCommissionPolicy::DEFAULTS),
            'sale_commission_participants' => json_encode([['agent_id' => $this->agent->id, 'commission_amount' => null]]),
        ]);
        $property->refresh();
        $policy = app(SaleCommissionPolicy::class);
        self::assertSame([], $policy->manualParticipants($property));
        self::assertEquals([9240, 9240], array_column($policy->calculate($property)['participant_commissions'], 'amount'));
        $migration = require database_path('migrations/2026_12_02_180000_restore_unallocated_sale_commissions.php');
        $migration->up();
        $property->refresh();
        self::assertEquals(36960, $property->received_commission_amount);
        self::assertEquals(18480, $property->company_commission_amount);
        self::assertEquals([9240, 9240], DB::table('property_agent_sales')->where('property_id', $property->id)->pluck('agent_commission_amount')->all());
        $facts = DB::table('kpi_result_facts')->count();
        $migration->up();
        self::assertSame($facts, DB::table('kpi_result_facts')->count());
        $property->sale_user_id = $this->agent->id;
        self::assertEquals([18480], array_column($policy->calculate($property)['participant_commissions'], 'amount'));
        $property->sale_commission_participants = json_encode([['agent_id' => $seller->id, 'commission_amount' => 0], ['agent_id' => $this->agent->id, 'commission_amount' => null]]);
        self::assertCount(2, $policy->manualParticipants($property));
        $manual = $property->sale_commission_participants;
        DB::table('properties')->where('id', $property->id)->update(['sale_commission_participants' => $manual]);
        $migration->up();
        self::assertSame($manual, $property->fresh()->sale_commission_participants);
    }

    public function test_migration_preserves_actual_fee_and_appends_auditable_financial_revision(): void
    {
        $migration = require database_path('migrations/2026_12_02_150000_add_sale_commission_policy.php');
        $migration->down();
        $property = $this->property(['sale_user_id' => $this->user('agent', 2)->id,
            'actual_sale_price' => 1100000, 'actual_sale_currency' => 'TJS',
            'company_commission_amount' => 20000, 'company_commission_currency' => 'TJS']);
        $service = app(ResultFactService::class);
        $service->record($property, 'legacy-received-fee');
        $migration->up();
        $property->refresh();
        $this->assertEquals(20000, $property->received_commission_amount);
        $this->assertEquals(10000, $property->company_commission_amount);
        $this->assertDatabaseCount('kpi_result_facts', 2);
        $this->assertDatabaseHas('kpi_result_facts', ['source_event' => 'legacy-received-fee', 'company_commission_amount' => 20000]);
        $this->assertEquals(20000, $service->amount($service->currentQuery()->sole(), 'TJS', null, 'company_and_agents'));
        $this->assertEquals([5000, 5000], DB::table('property_agent_sales')->pluck('agent_commission_amount')->all());
    }

    public function test_only_superadmin_can_update_validated_settings(): void
    {
        $this->getJson('/api/settings/sale-commission')->assertOk()->assertExactJson(SaleCommissionPolicy::DEFAULTS);
        foreach (['agent', 'rop', 'branch_director', 'admin'] as $role) {
            Sanctum::actingAs($this->user($role, 1));
            $this->putJson('/api/settings/sale-commission', SaleCommissionPolicy::DEFAULTS)->assertForbidden();
        }
        Sanctum::actingAs($this->user('superadmin', 1));
        foreach ([['total_percent' => 0], ['total_percent' => -1], ['company_percent' => 3], ['listing_share_percent' => 101], ['total_percent' => 2.001]] as $bad) {
            $this->putJson('/api/settings/sale-commission', array_replace(SaleCommissionPolicy::DEFAULTS, $bad))->assertUnprocessable();
        }
        $this->putJson('/api/settings/sale-commission', ['total_percent' => 3, 'company_percent' => 1, 'listing_share_percent' => 25])
            ->assertOk()->assertJsonPath('total_percent', 3);
        $this->assertDatabaseCount('sale_commission_policy_history', 1);
    }

    public function test_report_estimate_reads_settings_and_keeps_receipts_separate(): void
    {
        $report = app(\App\Services\PropertyReportCommission::class);
        $policy = app(SaleCommissionPolicy::class);
        $property = new Property(['offer_type' => 'sale', 'moderation_status' => 'deposit', 'price' => 500000,
            'currency' => 'TJS', 'received_commission_amount' => 8000, 'received_commission_currency' => 'TJS']);
        $result = $report->calculate($property, $policy->current());
        $this->assertEquals(10000, $result['expected_amount']);
        $this->assertEquals(8000, $result['received_amount']);
        Setting::create(['key' => SaleCommissionPolicy::KEY, 'value' => json_encode(['total_percent' => 3])]);
        $this->assertEquals(15000, $report->calculate($property, $policy->current())['expected_amount']);
        $property->received_commission_amount = null;
        $this->assertNull($report->calculate($property, $policy->current())['received_amount']);
        $property->received_commission_amount = 0;
        $this->assertSame(0.0, $report->calculate($property, $policy->current())['received_amount']);
        $property->discount_price = 400000;
        $this->assertEquals(12000, $report->calculate($property, $policy->current())['expected_amount']);
        $property->price = null;
        $property->discount_price = null;
        $this->assertNull($report->calculate($property, $policy->current())['expected_amount']);
    }

    public function test_report_uses_closed_deal_snapshot_price_and_currency_without_converting_receipts(): void
    {
        $report = app(\App\Services\PropertyReportCommission::class);
        $property = new Property(['offer_type' => 'sale', 'moderation_status' => 'sold', 'price' => 500000,
            'currency' => 'TJS', 'actual_sale_price' => 45000, 'actual_sale_currency' => 'USD',
            'received_commission_amount' => 850, 'received_commission_currency' => 'USD']);
        $property->sale_commission_policy = json_encode(SaleCommissionPolicy::DEFAULTS);
        $result = $report->calculate($property, ['total_percent' => 3]);
        $this->assertEquals(900, $result['expected_amount']);
        $this->assertEquals('USD', $result['expected_currency']);
        $this->assertEquals(850, $result['received_amount']);
        $this->assertEquals('USD', $result['received_currency']);
        $this->assertEquals('deal', $result['rate_source']);
        $this->assertEquals('actual_sale', $result['price_basis']);
        $property->actual_sale_price = '100.25';
        $this->assertEquals(2.01, $report->calculate($property, ['total_percent' => 3])['expected_amount']);
        $property->offer_type = 'rent';
        $this->assertNull($report->calculate($property, ['total_percent' => 3]));
    }

    public function test_income_split_and_rounding_preserve_total_and_snapshot_rates(): void
    {
        $seller = $this->user('agent', 2);
        $property = $this->property(['sale_user_id' => $seller->id, 'actual_sale_price' => 1100000, 'actual_sale_currency' => 'TJS', 'company_commission_amount' => 20000, 'company_commission_currency' => 'TJS']);
        $policy = app(SaleCommissionPolicy::class);
        $policy->prepare($property);
        $snapshot = $policy->calculate($property);
        $this->assertEquals(10000, $snapshot['company_commission_amount']);
        $this->assertEquals([5000, 5000], array_column($snapshot['participant_commissions'], 'amount'));
        $policy->syncParticipants($property);
        $this->assertDatabaseHas('property_agent_sales', ['property_id' => $property->id, 'agent_id' => $seller->id, 'agent_commission_amount' => 5000]);
        $this->assertDatabaseHas('property_agent_sales', ['property_id' => $property->id, 'agent_id' => $this->agent->id, 'agent_commission_amount' => 5000]);
        Setting::create(['key' => SaleCommissionPolicy::KEY, 'value' => json_encode(['total_percent' => 3, 'company_percent' => 2, 'listing_share_percent' => 20])]);
        $policy->prepare($property);
        $this->assertEquals($snapshot, $policy->calculate($property));
        $property->received_commission_amount = 2.02;
        $snapshot = $policy->calculate($property);
        $this->assertEquals([0.5, 0.51], array_column($snapshot['participant_commissions'], 'amount'));
        $this->assertEquals(2.02, $snapshot['company_commission_amount'] + array_sum(array_column($snapshot['participant_commissions'], 'amount')));
        $property->agent_id = $seller->id;
        $this->assertEquals([1.01], array_column($policy->calculate($property)['participant_commissions'], 'amount'));
    }

    public function test_fx_missing_data_and_sale_facts_use_same_financials(): void
    {
        $property = $this->property(['sale_user_id' => $this->user('agent', 2)->id, 'actual_sale_price' => 100000, 'actual_sale_currency' => 'USD', 'company_commission_amount' => 2000, 'company_commission_currency' => 'USD']);
        $policy = app(SaleCommissionPolicy::class);
        $policy->prepare($property);
        $this->assertNull($policy->calculate($property)['company_commission_amount']);
        $property->deal_fx_rate = 10;
        $policy->prepare($property);
        $this->assertEquals(10000, $policy->calculate($property)['company_commission_amount']);
        app(ResultFactService::class)->record($property, 'policy-financials');
        $fact = app(ResultFactService::class)->forPeriod('2026-11-01', '2026-11-30')->sole();
        $this->assertEquals(1, $fact->sale_credit);
        $this->assertEquals(20000, app(ResultFactService::class)->amount($fact, 'TJS', null, 'company_and_agents'));
        $this->assertEquals(10000, app(ResultFactService::class)->amount($fact, 'TJS', null, 'company_income'));
    }
}
