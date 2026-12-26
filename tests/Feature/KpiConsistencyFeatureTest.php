<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDailyReportSubmitted;
use App\Models\Branch;
use App\Models\BranchGroup;
use App\Models\CrmTask;
use App\Models\CrmTaskType;
use App\Models\DailyReport;
use App\Models\KpiEarlyRiskAlert;
use App\Models\KpiPlan;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class KpiConsistencyFeatureTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(EnsureDailyReportSubmitted::class);

        Schema::dropAllTables();
        Schema::create('roles', fn (Blueprint $t) => [$t->id(), $t->string('name'), $t->string('slug')->unique(), $t->timestamps()]);
        Schema::create('branches', fn (Blueprint $t) => [$t->id(), $t->string('name'), $t->timestamps()]);
        Schema::create('branch_groups', fn (Blueprint $t) => [$t->id(), $t->unsignedBigInteger('branch_id'), $t->string('name'), $t->string('contact_visibility_mode')->default('group_only'), $t->timestamps()]);
        Schema::create('users', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('phone')->unique(); $t->unsignedBigInteger('role_id');
            $t->unsignedBigInteger('branch_id')->nullable(); $t->unsignedBigInteger('branch_group_id')->nullable();
            $t->string('status')->default('active'); $t->string('auth_method')->default('password'); $t->softDeletes(); $t->timestamps();
        });
        Schema::create('daily_reports', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->string('role_slug')->nullable(); $t->date('report_date');
            $t->unsignedInteger('calls_count')->default(0); $t->unsignedInteger('ad_count')->default(0); $t->unsignedInteger('meetings_count')->default(0);
            $t->unsignedInteger('shows_count')->default(0); $t->unsignedInteger('new_clients_count')->default(0); $t->unsignedInteger('new_properties_count')->default(0);
            $t->unsignedInteger('deposits_count')->default(0); $t->unsignedInteger('deals_count')->default(0);
            $t->text('comment')->nullable(); $t->text('plans_for_tomorrow')->nullable(); $t->timestamp('submitted_at')->nullable(); $t->timestamps();
        });
        Schema::create('crm_task_types', function (Blueprint $t) { $t->id(); $t->string('code', 64)->unique(); $t->string('name', 128); $t->string('group', 64)->default('kpi'); $t->boolean('is_kpi')->default(false); $t->boolean('is_active')->default(true); $t->timestamps(); });
        Schema::create('crm_tasks', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('task_type_id'); $t->unsignedBigInteger('assignee_id'); $t->unsignedBigInteger('creator_id')->nullable();
            $t->string('title', 255); $t->text('description')->nullable(); $t->string('status', 32)->default('new'); $t->string('result_code', 64)->nullable();
            $t->string('related_entity_type', 32)->nullable(); $t->unsignedBigInteger('related_entity_id')->nullable();
            $t->timestamp('due_at')->nullable(); $t->timestamp('completed_at')->nullable(); $t->string('source', 32)->default('manual'); $t->timestamps();
        });

        Schema::create('kpi_period_locks', function (Blueprint $t) { $t->id(); $t->string('period_type', 16); $t->string('period_key', 32); $t->unsignedBigInteger('branch_id')->nullable(); $t->unsignedBigInteger('branch_group_id')->nullable(); $t->unsignedBigInteger('locked_by'); $t->timestamp('locked_at'); $t->timestamps();});
        Schema::create('kpi_adjustment_logs', function (Blueprint $t) { $t->id(); $t->string('period_type',16); $t->string('period_key',32); $t->unsignedBigInteger('entity_id')->nullable(); $t->string('field_name',64); $t->decimal('old_value',14,4)->nullable(); $t->decimal('new_value',14,4)->nullable(); $t->text('reason'); $t->unsignedBigInteger('changed_by'); $t->timestamp('changed_at'); $t->timestamps(); });

        Schema::create('kpi_plans', function (Blueprint $t) {
            $t->id();
            $t->string('role_slug',64);
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('branch_group_id')->nullable();
            $t->string('metric_key',64);
            $t->decimal('daily_plan',14,4)->default(0);
            $t->decimal('weight',8,4)->default(0);
            $t->string('comment',500)->nullable();
            $t->date('effective_from')->nullable();
            $t->date('effective_to')->nullable();
            $t->timestamps();
        });
        Schema::create('crm_audit_logs', function (Blueprint $t) {
            $t->id();
            $t->string('auditable_type');
            $t->unsignedBigInteger('auditable_id');
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->string('event', 100);
            $t->json('old_values')->nullable();
            $t->json('new_values')->nullable();
            $t->json('context')->nullable();
            $t->text('message')->nullable();
            $t->timestamps();
        });
        Schema::create('kpi_integration_statuses', function (Blueprint $t) { $t->id(); $t->string('code',64)->unique(); $t->string('name',128); $t->string('status',32)->default('unknown'); $t->timestamp('last_checked_at')->nullable(); $t->json('details')->nullable(); $t->timestamps(); });
        Schema::create('kpi_telegram_report_configs', function (Blueprint $t) { $t->id(); $t->boolean('daily_enabled')->default(false); $t->string('daily_time',5)->default('09:00'); $t->boolean('weekly_enabled')->default(true); $t->unsignedTinyInteger('weekly_day')->default(1); $t->string('weekly_time',5)->default('10:00'); $t->string('timezone',64)->default('Asia/Dushanbe'); $t->timestamps(); });
        Schema::create('kpi_quality_issues', function (Blueprint $t) { $t->id(); $t->string('title',255); $t->string('severity',32)->default('medium'); $t->timestamp('detected_at')->nullable(); $t->string('status',32)->default('open'); $t->json('details')->nullable(); $t->timestamps(); });
        Schema::create('kpi_early_risk_alerts', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('user_id')->nullable(); $t->date('alert_date'); $t->string('status',32)->default('acknowledged'); $t->string('message',500)->nullable(); $t->json('meta')->nullable(); $t->timestamps(); });
        Schema::create('kpi_acceptance_runs', function (Blueprint $t) { $t->id(); $t->string('run_type',64)->default('daily'); $t->string('status',32)->default('success'); $t->timestamp('started_at')->nullable(); $t->timestamp('finished_at')->nullable(); $t->json('details')->nullable(); $t->timestamps();});
        Schema::create('kpi_rop_plans', function (Blueprint $t) {
            $t->id();
            $t->string('role_slug', 64);
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('branch_group_id')->nullable();
            $t->string('month', 7);
            $t->json('items');
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });

        Schema::create('personal_access_tokens', function (Blueprint $t) { $t->id(); $t->morphs('tokenable'); $t->string('name'); $t->string('token',64)->unique(); $t->text('abilities')->nullable(); $t->timestamp('last_used_at')->nullable(); $t->timestamp('expires_at')->nullable(); $t->timestamps(); });
        (require database_path('migrations/2026_09_08_120000_create_rop_group_access.php'))->up();
        (require database_path('migrations/2026_09_08_170000_add_kpi_alert_group.php'))->up();
        (require database_path('migrations/2026_09_08_180000_add_kpi_diagnostic_groups.php'))->up();
        (require database_path('migrations/2026_09_08_190000_add_kpi_adjustment_group.php'))->up();
    }

    private function employeeReportProperties(): void
    {
        Schema::create('properties', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('created_by')->nullable(); $table->unsignedBigInteger('agent_id')->nullable();
            $table->unsignedBigInteger('sale_user_id')->nullable(); $table->unsignedBigInteger('sale_agent_id')->nullable();
            $table->unsignedBigInteger('branch_group_id')->nullable(); $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('contract_type_id')->nullable(); $table->string('moderation_status')->nullable();
            $table->string('offer_type')->default('sale'); $table->integer('rooms')->nullable();
            $table->timestamp('sold_at')->nullable(); $table->timestamp('deposit_received_at')->nullable(); $table->timestamps();
            $table->decimal('company_commission_amount', 16, 2)->nullable();
            $table->string('company_commission_currency', 3)->nullable();
        });
        (require database_path('migrations/2026_11_05_140000_create_kpi_result_goals_and_facts.php'))->up();
        (require database_path('migrations/2026_11_07_150000_add_kpi_amount_bases.php'))->up();
        (require database_path('migrations/2026_11_26_120000_add_sale_credits_to_kpi_result_facts.php'))->up();
    }

    public function test_only_confirmed_retention_enters_company_income_on_confirmation_day(): void
    {
        [$admin, $agent, $branch, $group] = $this->fixture();
        $this->employeeIncomeProperties();
        Schema::table('branches', fn (Blueprint $t) => $t->boolean('is_hidden')->default(false));
        Schema::table('roles', fn (Blueprint $t) => $t->json('permissions')->nullable());
        Schema::table('properties', function (Blueprint $t) {
            $t->string('deal_status')->nullable();
            $t->unsignedBigInteger('buyer_client_id')->nullable();
            $t->string('buyer_phone')->nullable();
        });
        (require database_path('migrations/2026_12_12_150000_create_cancelled_deposits.php'))->up();
        (require database_path('migrations/2026_12_12_180000_add_cancelled_deposit_refunds.php'))->up();
        \DB::table('cancelled_deposits')->insert(['id'=>1,'property_log_id'=>1,'property_id'=>7,'branch_id'=>$branch->id,
            'branch_group_id'=>$group->id,'cancelled_at'=>'2026-09-20','snapshot'=>json_encode(['property'=>['offer_type'=>'sale'],
            'listing_creator_id'=>3,'amount'=>'5000','currency'=>'TJS','money_holder'=>'company','branch_name'=>'Main','rops'=>[],'rop_ids'=>[]])]);
        $url = '/api/agent-dashboard?month=2026-10&branch_group_id='.$group->id;
        $this->getJson($url)->assertOk()->assertJsonPath('metrics.0.value', 0);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-10-01 00:30:00','Asia/Dushanbe')->setTimezone(config('app.timezone')));
        $this->postJson('/api/reports/properties/cancelled-deposits/1/refunds', [
            'action'=>'retain','version'=>0,'confirmed'=>true,'amount'=>'125.05','money_from'=>'original',
            'request_id'=>(string)\Illuminate\Support\Str::uuid(),'comment'=>'Основание удержания',
        ])->assertOk();
        $this->travelBack();
        $this->getJson($url.'&kind=sale')->assertOk()->assertJsonPath('metrics.0.value',12505)
            ->assertJsonPath('metrics.0.series.0.value',12505)->assertJsonPath('metrics.1.value',0)
            ->assertJsonPath('cancellations.confirmations.0.property_id',7);
        $this->getJson($url.'&kind=rental')->assertOk()->assertJsonPath('metrics.0.value',0);
        $this->getJson('/api/agent-dashboard?month=2026-09')->assertOk()->assertJsonPath('metrics.0.value',0)
            ->assertJsonPath('cancellations.balances.currencies.TJS.company','4874.95');
        $this->getJson('/api/reports/properties/cancelled-deposits?date_from=2026-09-01&date_to=2026-09-30')
            ->assertOk()->assertJsonPath('balances.currencies.TJS.retained','125.05')->assertJsonCount(0,'confirmations');
        Sanctum::actingAs($agent);
        $this->getJson('/api/agent-dashboard?month=2026-10')->assertOk()->assertJsonPath('cancellations',null);
    }

    public function test_deposit_metrics_match_across_dashboard_and_report(): void
    {
        [$admin, $agent, $branch, $group] = $this->fixture();
        $this->employeeIncomeProperties();
        Schema::table('properties', function (Blueprint $t) {
            $t->unsignedBigInteger('deposit_user_id')->nullable();
            $t->decimal('deposit_amount', 15, 2)->nullable();
            $t->timestamp('deposit_taken_at')->nullable();
            $t->boolean('deposit_confirmed')->nullable();
            $t->string('deal_status')->nullable();
            $t->unsignedBigInteger('buyer_client_id')->nullable();
            $t->string('buyer_phone')->nullable();
        });
        Schema::table('branches', fn (Blueprint $t) => $t->boolean('is_hidden')->default(false));
        (require database_path('migrations/2026_12_12_150000_create_cancelled_deposits.php'))->up();
        \DB::table('cancelled_deposits')->insert(['property_log_id' => 5, 'property_id' => 7, 'branch_id' => $branch->id,
            'cancelled_at' => '2026-10-15', 'snapshot' => json_encode(['property' => ['offer_type' => 'rent']])]);
        $inactive = User::create(['name' => 'Former', 'phone' => '900990006', 'role_id' => $agent->role_id,
            'branch_id' => $branch->id, 'branch_group_id' => $group->id]);
        \DB::table('users')->where('id', $inactive->id)->update(['status' => 'inactive']);
        $base = ['created_by' => $admin->id, 'agent_id' => $admin->id, 'sale_user_id' => $admin->id,
            'branch_id' => $branch->id, 'branch_group_id' => $group->id, 'deposit_user_id' => $agent->id,
            'deposit_received_at' => '2026-10-10', 'deposit_amount' => 100, 'moderation_status' => 'sold',
            'sold_at' => '2026-11-03', 'created_at' => '2026-09-01'];
        foreach ([
            [], ['moderation_status' => 'deposit', 'sold_at' => null], ['deposit_user_id' => $inactive->id],
            ['moderation_status' => 'rented', 'offer_type' => 'rent', 'deposit_received_at' => null,
                'deposit_taken_at' => '2026-10-30', 'deposit_user_id' => null],
            ['deposit_amount' => 0], ['deposit_received_at' => '2026-11-02'],
            ['moderation_status' => 'deleted'], ['moderation_status' => 'approved'], ['deposit_confirmed' => false],
        ] as $changes) {
            \DB::table('properties')->insert($changes + $base);
        }
        $url = '/api/reports/employees?date_from=2026-10-01&date_to=2026-10-31';
        foreach (['all' => [3, 1], 'sale' => [2, 1], 'rental' => [1, 0]] as $kind => [$received, $active]) {
            $filter = $kind === 'all' ? '' : '&offer_type='.($kind === 'sale' ? 'sale' : 'rent');
            $rows = $this->getJson($url.$filter)->assertOk()->assertJsonPath('totals.deposits', $received)
                ->assertJsonPath('totals.active_deposits', $active)->json('data');
            $metrics = collect($this->getJson('/api/agent-dashboard?month=2026-10&kind='.$kind)->assertOk()->json('metrics'))->keyBy('key');
            self::assertSame($kind === 'sale' ? 0 : 1, $metrics['cancelled_deposits']['value']);
            self::assertSame($received, $metrics['deposits']['value']);
            self::assertSame($active, $metrics['active_deposits']['value']);
            self::assertCount($received, collect($rows)->pluck('deposit_records')->collapse());
        }
        $filtered = collect($this->getJson('/api/agent-dashboard?month=2026-10&branch_id='.$branch->id.'&branch_group_id='.$group->id)
            ->assertOk()->json('metrics'))->keyBy('key');
        self::assertSame(2, $filtered['deposits']['value']);
        self::assertSame(1, $filtered['active_deposits']['value']);
        self::assertSame(0, $filtered['cancelled_deposits']['value']);
        $this->getJson($url.'&agent_id='.$agent->id)->assertOk()->assertJsonPath('totals.deposits', 2);
        $this->getJson($url.'&include_inactive=1')->assertOk()->assertJsonPath('totals.deposits', 4);
        Sanctum::actingAs($agent);
        $own = collect($this->getJson('/api/agent-dashboard?month=2026-10')->assertOk()->json('metrics'))->keyBy('key');
        self::assertSame(2, $own['deposits']['value']);
        self::assertFalse($own->has('cancelled_deposits'));
    }

    private function employeeIncomeProperties(): void
    {
        $this->employeeReportProperties();
        Schema::create('property_agent_sales', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('property_id'); $t->unsignedBigInteger('agent_id');
            $t->string('role')->default('main');
            $t->decimal('agent_commission_amount', 16, 2)->nullable();
            $t->string('agent_commission_currency')->nullable();
        });
    }

    public function test_commission_policy_reports_income_to_recipients_and_one_sale_to_seller(): void
    {
        [, $owner, $branch, $group] = $this->fixture();
        $seller = User::create(['name' => 'Seller', 'phone' => '900990003', 'role_id' => $owner->role_id,
            'branch_id' => $branch->id, 'branch_group_id' => $group->id]);
        $this->employeeIncomeProperties();
        Schema::table('property_agent_sales', function (Blueprint $t) { $t->timestamp('agent_paid_at')->nullable(); $t->timestamps(); });
        \DB::table('properties')->insert(['created_by' => $owner->id, 'agent_id' => $owner->id,
            'sale_user_id' => $seller->id, 'branch_id' => $branch->id, 'branch_group_id' => $group->id,
            'moderation_status' => 'sold', 'sold_at' => '2026-10-10 10:00:00', 'created_at' => '2026-10-01',
            'company_commission_amount' => 20000, 'company_commission_currency' => 'TJS']);
        (require database_path('migrations/2026_12_02_150000_add_sale_commission_policy.php'))->up();
        $url = '/api/reports/employees?date_from=2026-10-01&date_to=2026-10-31&kpi_month=2026-10';
        $rows = collect($this->getJson($url)->assertOk()->assertJsonPath('totals.company_income', 10000)
            ->assertJsonPath('totals.agent_income', 10000)->assertJsonPath('totals.sales', 1)->json('data'))->keyBy('employee_id');
        $this->assertEquals(5000, $rows[$owner->id]['agent_income']);
        $this->assertEquals(0, $rows[$owner->id]['result_kpi']['sale']['count']);
        $this->assertEquals(5000, $rows[$seller->id]['agent_income']);
        $this->assertEquals(1, $rows[$seller->id]['result_kpi']['sale']['count']);
        $this->getJson($url.'&agent_id='.$owner->id)->assertOk()
            ->assertJsonPath('totals.company_income', 0)->assertJsonPath('totals.agent_income', 5000)->assertJsonPath('totals.sales', 0);
    }

    public function test_employee_income_totals_use_actual_closed_deals_and_personal_commissions(): void
    {
        [, $seller, $branch, $group] = $this->fixture();
        $helper = User::create(['name' => 'Helper', 'phone' => '900990003', 'role_id' => $seller->role_id,
            'branch_id' => $branch->id, 'branch_group_id' => $group->id]);
        $this->employeeIncomeProperties();
        foreach ([['sold', '2026-10-10', 1200.25, 'USD', 10], ['rented', '2026-10-12', 500.5, 'TJS', null],
            ['sold_by_owner', '2026-10-15', 9000, 'TJS', null], ['deposit', '2026-10-16', 9000, 'TJS', null],
            ['sold', '2026-09-30', 9000, 'TJS', null], ['sold', null, 100, 'TJS', null]] as [$status, $date, $amount, $currency, $rate]) {
            $id = \DB::table('properties')->insertGetId(['created_by' => $helper->id, 'agent_id' => $helper->id,
                'sale_user_id' => $seller->id, 'branch_id' => $branch->id, 'branch_group_id' => $group->id,
                'moderation_status' => $status, 'offer_type' => $status === 'rented' ? 'rent' : 'sale',
                'created_at' => '2026-10-01', 'sold_at' => $date, 'deposit_received_at' => $date,
                'company_commission_amount' => $amount, 'company_commission_currency' => $currency, 'deal_fx_rate' => $rate]);
            foreach ([[$seller, 100.25], [$helper, 50.5]] as [$person, $commission]) {
                \DB::table('property_agent_sales')->insert(['property_id' => $id, 'agent_id' => $person->id,
                    'agent_commission_amount' => $commission, 'agent_commission_currency' => $currency]);
            }
        }
        $url = '/api/reports/employees?date_from=2026-10-01&date_to=2026-10-31';
        $response = $this->getJson($url)->assertOk()->assertJsonPath('meta.income_currency', 'TJS')
            ->assertJsonPath('totals.company_income', 12503)->assertJsonPath('totals.agent_income', 301.5)
            ->assertJsonPath('totals.income_missing.company_income', 0)->assertJsonPath('totals.income_missing.agent_income', 0);
        $rows = collect($response->json('data'))->keyBy('employee_id');
        $this->assertEquals(12503, $rows[$seller->id]['company_income']);
        $this->assertEquals(200.5, $rows[$seller->id]['agent_income']);
        $this->assertEquals(0, $rows[$helper->id]['company_income']);
        $this->assertEquals(101, $rows[$helper->id]['agent_income']);
        $this->getJson($url.'&agent_id='.$helper->id)->assertOk()
            ->assertJsonPath('totals.company_income', 0)->assertJsonPath('totals.agent_income', 101);
        $this->getJson($url.'&moderation_status=rented')->assertOk()
            ->assertJsonPath('totals.company_income', 500.5)->assertJsonPath('totals.agent_income', 150.75);
        $this->getJson($url.'&sold_at_from=2026-10-11&sold_at_to=2026-10-31')->assertOk()
            ->assertJsonPath('totals.company_income', 500.5)->assertJsonPath('totals.agent_income', 150.75);
        $this->getJson('/api/reports/employees')->assertOk()
            ->assertJsonPath('totals.company_income', 21603)->assertJsonPath('totals.agent_income', 603);
    }

    public function test_employee_income_distinguishes_missing_values_and_exchange_rates_from_explicit_zero(): void
    {
        [, $agent, $branch, $group] = $this->fixture();
        $this->employeeIncomeProperties();
        foreach ([[100, 'TJS', null, 25, 'TJS'], [0, 'USD', null, 0, 'USD'],
            [50, 'USD', null, 10, 'USD'], [null, 'TJS', null, null, 'TJS']] as [$company, $currency, $rate, $commission, $agentCurrency]) {
            $id = \DB::table('properties')->insertGetId(['agent_id' => $agent->id, 'branch_id' => $branch->id,
                'branch_group_id' => $group->id, 'moderation_status' => 'sold', 'sold_at' => '2026-10-10',
                'company_commission_amount' => $company, 'company_commission_currency' => $currency, 'deal_fx_rate' => $rate]);
            \DB::table('property_agent_sales')->insert(['property_id' => $id, 'agent_id' => $agent->id,
                'agent_commission_amount' => $commission, 'agent_commission_currency' => $agentCurrency]);
        }
        $this->getJson('/api/reports/employees?date_from=2026-10-01&date_to=2026-10-31&agent_id='.$agent->id)->assertOk()
            ->assertJsonPath('data.0.company_income', 100)->assertJsonPath('data.0.agent_income', 35)
            ->assertJsonPath('data.0.income_missing.company_income', 2)->assertJsonPath('data.0.income_missing.agent_income', 1)
            ->assertJsonPath('totals.income_missing.company_income', 2)->assertJsonPath('totals.income_missing.agent_income', 1);
    }

    public function test_employee_income_scopes_participants_by_current_group_and_inactive_filter(): void
    {
        [$admin, $seller, $branch, $group] = $this->fixture();
        $helperGroup = BranchGroup::create(['name' => 'Helpers', 'branch_id' => $branch->id]);
        $helper = User::create(['name' => 'Helper', 'phone' => '900990003', 'role_id' => $seller->role_id,
            'branch_id' => $branch->id, 'branch_group_id' => $helperGroup->id]);
        $this->employeeIncomeProperties();
        $id = \DB::table('properties')->insertGetId(['agent_id' => $seller->id, 'branch_id' => $branch->id,
            'branch_group_id' => $group->id, 'moderation_status' => 'sold', 'sold_at' => '2026-10-10',
            'company_commission_amount' => 200, 'company_commission_currency' => 'TJS']);
        foreach ([[$seller, 70], [$helper, 30]] as [$person, $amount]) {
            \DB::table('property_agent_sales')->insert(['property_id' => $id, 'agent_id' => $person->id,
                'agent_commission_amount' => $amount, 'agent_commission_currency' => 'TJS']);
        }
        $url = '/api/reports/employees?date_from=2026-10-01&date_to=2026-10-31';
        $this->getJson($url.'&branch_group_id='.$helperGroup->id)->assertOk()
            ->assertJsonPath('totals.company_income', 0)->assertJsonPath('totals.agent_income', 30);
        $role = Role::create(['name' => 'ROP', 'slug' => 'rop']);
        $rop = User::create(['name' => 'Supervisor', 'phone' => '900990004', 'role_id' => $role->id, 'branch_id' => $branch->id]);
        $rop->supervisedGroups()->attach($helperGroup->id);
        Sanctum::actingAs($rop);
        $report = $this->getJson($url)->assertOk()->assertJsonPath('totals.company_income', 0)
            ->assertJsonPath('totals.agent_income', 30);
        $this->assertNotContains($seller->id, array_column($report->json('data'), 'employee_id'));
        $this->getJson($url.'&branch_group_id='.$group->id)->assertForbidden();
        $helper->update(['status' => 'inactive']);
        $this->getJson($url)->assertOk()->assertJsonPath('totals.agent_income', 0);
        Sanctum::actingAs($admin);
        $this->getJson($url.'&include_inactive=1')->assertOk()->assertJsonPath('totals.agent_income', 100);
        Schema::table('branches', fn (Blueprint $t) => $t->boolean('is_hidden')->default(false));
        $hiddenBranch = Branch::create(['name' => 'Hidden']);
        \DB::table('branches')->where('id', $hiddenBranch->id)->update(['is_hidden' => true]);
        $helper->update(['status' => 'active', 'branch_id' => $hiddenBranch->id]);
        $this->getJson($url)->assertOk()->assertJsonPath('totals.agent_income', 70);
    }

    public function test_sale_is_only_sellers_in_daily_weekly_monthly_and_employee_result_reports(): void
    {
        [, $owner, $branch, $group] = $this->fixture();
        $otherGroup = BranchGroup::create(['name' => 'Seller group', 'branch_id' => $branch->id]);
        $seller = User::create(['name' => 'Seller', 'phone' => '900990003', 'role_id' => $owner->role_id,
            'branch_id' => $branch->id, 'branch_group_id' => $otherGroup->id]);
        $this->employeeReportProperties();
        $id = \DB::table('properties')->insertGetId(['created_by' => $owner->id, 'agent_id' => $owner->id,
            'sale_user_id' => $seller->id, 'branch_id' => $branch->id, 'branch_group_id' => $group->id,
            'moderation_status' => 'sold', 'sold_at' => '2026-11-04 12:00:00', 'created_at' => '2026-11-01 12:00:00']);
        foreach ([false, true] as $recorded) {
            if ($recorded) app(\App\Services\Kpi\ResultFactService::class)->record(\App\Models\Property::find($id), 'shared-periods');
            foreach ([$owner, $seller] as $agent) {
                $count = $agent->id === $seller->id ? 1 : 0;
                foreach (['daily?v=2&date=2026-11-04', 'weekly?v=2&date_from=2026-11-02&date_to=2026-11-08', 'monthly?v=2&year=2026&month=11'] as $route) {
                    $this->getJson('/api/kpi/'.$route.'&agent_id='.$agent->id)->assertOk()
                        ->assertJsonPath('data.0.metrics.sales.fact_value', $count)->assertJsonPath('meta.totals.sales', $count);
                }
                $auto = app(\App\Services\DailyReportService::class)->autoMetrics($agent, '2026-11-04');
                $this->assertEquals($count, $auto['sales_count']);
                $this->getJson('/api/reports/employees?date_from=2026-11-01&date_to=2026-11-30&agent_id='.$agent->id)
                    ->assertOk()->assertJsonPath('data.0.result_kpi.sale.count', $count)
                    ->assertJsonPath('data.0.result_kpi.sale.shared_sales_count', 0);
            }
            $this->getJson('/api/kpi/monthly?v=2&year=2026&month=11')->assertOk()->assertJsonPath('meta.totals.sales', 1);
        }
        // A supervisor receives only the share belonging to their group.
        $ropRole = Role::create(['name' => 'ROP', 'slug' => 'rop']);
        $rop = User::create(['name' => 'ROP', 'phone' => '900990004', 'role_id' => $ropRole->id, 'branch_id' => $branch->id]);
        $rop->supervisedGroups()->attach($group->id);
        Sanctum::actingAs($rop);
        $rows = $this->getJson('/api/kpi/monthly?v=2&year=2026&month=11')->assertOk()
            ->assertJsonPath('meta.totals.sales', 0)->json('data');
        $this->assertNotContains($seller->id, array_column($rows, 'employee_id'));
    }

    public function test_employee_listing_statuses_split_publications_and_keep_other_inventory(): void
    {
        [, $agent, $branch, $group] = $this->fixture();
        $this->employeeReportProperties();
        foreach ([['pending', 'sale'], ['approved', 'sale'], ['approved', 'rent'], ['approved', 'rent'], ['sold', 'sale'], ['deleted', 'sale'], ['rented', 'rent']] as [$status, $offer]) {
            \DB::table('properties')->insert(['moderation_status' => $status, 'offer_type' => $offer,
                'created_by' => $agent->id, 'agent_id' => $agent->id, 'sale_agent_id' => $agent->id,
                'branch_id' => $branch->id, 'branch_group_id' => $group->id,
                'created_at' => '2026-10-10 10:00:00', 'sold_at' => '2026-10-12 10:00:00']);
        }
        $expected = ['pending' => 1, 'published_sale' => 1, 'published_rent' => 2, 'sold' => 1];
        $url = '/api/reports/employees?date_from=2026-10-01&date_to=2026-10-31&agent_id='.$agent->id;
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.listing_statuses', $expected)
            ->assertJsonPath('totals.listing_statuses', $expected)->assertJsonPath('totals.total_properties', 7)
            ->assertJsonPath('totals.by_status.deleted', 1)->assertJsonPath('totals.by_status.rented', 1);
        $this->getJson($url.'&offer_type=sale')->assertOk()
            ->assertJsonPath('totals.listing_statuses.published_rent', 0)
            ->assertJsonPath('totals.listing_statuses.published_sale', 1);
    }

    public function test_unified_employee_report_counts_same_complete_rows_and_preserves_canonical_kpi(): void
    {
        [, $author, $branch, $group] = $this->fixture();
        $seller = User::create(['name' => 'Seller', 'phone' => '900990003', 'role_id' => $author->role_id, 'branch_id' => $branch->id, 'branch_group_id' => $group->id]);
        $this->employeeReportProperties();
        $this->report($author, '2026-10-10', ['calls_count' => 30]);
        $this->report($author, '2026-10-11', ['calls_count' => 9]);
        $this->completedCall($author, '2026-10-11');
        foreach ([
            ['moderation_status' => 'approved', 'contract_type_id' => 1],
            ['moderation_status' => 'deleted', 'contract_type_id' => null],
            ['moderation_status' => 'sold', 'sale_agent_id' => $seller->id, 'sold_at' => '2026-10-12 10:00:00', 'created_at' => '2026-08-01 10:00:00', 'contract_type_id' => 2],
            ['moderation_status' => 'rented', 'sale_agent_id' => $seller->id, 'sold_at' => '2026-10-12 10:00:00', 'created_at' => '2026-08-01 10:00:00', 'contract_type_id' => 3],
            ['moderation_status' => 'deposit', 'deposit_received_at' => '2026-10-12 10:00:00', 'created_at' => '2026-08-01 10:00:00', 'contract_type_id' => 1],
            ['moderation_status' => 'sold', 'sale_agent_id' => $seller->id, 'sold_at' => null],
        ] as $values) {
            \DB::table('properties')->insert($values + ['created_by' => $author->id, 'agent_id' => $author->id,
                'created_at' => '2026-10-10 10:00:00', 'branch_id' => $branch->id, 'branch_group_id' => $group->id]);
        }
        $url = '/api/reports/employees?date_from=2026-10-01&date_to=2026-10-31&interval=month';
        $result = $this->getJson($url.'&per_page=1&page=2')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.employees_count', 2)->assertJsonPath('totals.total_properties', 5)
            ->assertJsonPath('totals.objects', 3)->assertJsonPath('totals.calls', 31)
            ->assertJsonPath('totals.sales', 1)->assertJsonPath('totals.rented', 1)
            ->assertJsonPath('totals.by_status.deleted', 1)->assertJsonPath('totals.contracts.unspecified', 1);
        $canonical = $this->getJson('/api/kpi/monthly?v=2&year=2026&month=10')->assertOk();
        foreach ($result->json('data') as $row) {
            $expected = collect($canonical->json('data'))->firstWhere('employee_id', $row['employee_id']);
            foreach (['objects', 'shows', 'clients', 'calls', 'ads'] as $key) $this->assertEquals($expected[$key], $row[$key]);
            // Inventory counts remain whole objects; KPI counts carry each employee's share.
            $this->assertEquals($row['employee_id'] === $seller->id ? 1 : 0, $expected['sales']);
            $this->assertEquals($row['employee_id'] === $seller->id ? 1 : 0, $row['result_kpi']['sale']['count']);
            $this->assertNull($row['kpi_percent']); // Activity plans are not result goals.
            $this->assertSame($row['total_properties'], array_sum($row['by_status']));
            $this->assertSame($row['total_properties'], array_sum($row['contracts']));
        }
        $this->getJson($url.'&agent_id='.$seller->id)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('totals.total_properties', 2)->assertJsonPath('totals.sales', 1)->assertJsonPath('totals.rented', 1);
        $this->getJson($url.'&moderation_status=approved')->assertOk()
            ->assertJsonPath('totals.total_properties', 1)->assertJsonPath('totals.sales', 0)->assertJsonPath('totals.calls', 31);
        $this->getJson('/api/reports/employees')->assertOk()->assertJsonPath('totals.total_properties', 6)
            ->assertJsonPath('totals.sales', 2)->assertJsonPath('meta.quality.undated_sales_count', 1);
    }

    public function test_employee_result_percent_matches_personal_banner_and_ignores_inventory_filters(): void
    {
        [$admin, $agent, $branch, $group] = $this->fixture();
        $this->employeeReportProperties();
        $this->resultGoal($agent, ['mode' => 'count_or_amount', 'count_target' => 3, 'amount_target' => 30000]);
        $this->resultGoal($agent, ['kind' => 'rental', 'mode' => 'count', 'count_target' => 2]);
        foreach (['sold', 'rented'] as $status) {
            \DB::table('properties')->insert(['created_by' => $agent->id, 'agent_id' => $agent->id,
                'branch_id' => $branch->id, 'branch_group_id' => $group->id,
                'moderation_status' => $status, 'created_at' => '2026-10-01 12:00:00', 'sold_at' => '2026-11-06 12:00:00',
                'company_commission_amount' => $status === 'sold' ? 21500 : 500, 'company_commission_currency' => 'TJS']);
        }
        Sanctum::actingAs($agent);
        $personal = $this->getJson('/api/kpi/results?month=2026-11&user_id='.$agent->id)->assertOk()->json('rows.0');
        Sanctum::actingAs($admin);
        foreach (['', '&moderation_status=approved', '&sold_at_from=2026-11-09&sold_at_to=2026-11-10'] as $filter) {
            $response = $this->getJson('/api/reports/employees?date_from=2026-10-10&date_to=2026-11-10&agent_id='.$agent->id.$filter)
                ->assertOk()->assertJsonPath('meta.kpi_month', '2026-11')->assertJsonPath('meta.kpi_basis', 'monthly_results')
                ->assertJsonPath('data.0.kpi_percent', 71.7)->assertJsonPath('data.0.rental_kpi_percent', 50)
                ->assertJsonPath('totals.kpi_percent', 71.7)->assertJsonPath('totals.rental_kpi_percent', 50)
                ->assertJsonPath('meta.scored_employees_count', 1)->assertJsonPath('meta.scored_rental_employees_count', 1);
            $this->assertEquals($personal['sale'], $response->json('data.0.result_kpi.sale'));
            $this->assertEquals($personal['rental'], $response->json('data.0.result_kpi.rental'));
            foreach (['kpi_value', 'overall_progress_pct', 'average_kpi_percent', 'kpi_trace'] as $legacyScore) {
                $this->assertArrayNotHasKey($legacyScore, $response->json('data.0'));
            }
            if ($filter !== '') $response->assertJsonPath('data.0.sales', 0);
        }
    }

    public function test_employee_result_uses_calendar_month_for_day_ranges_and_unbounded_report(): void
    {
        [, $agent] = $this->fixture();
        $this->employeeReportProperties();
        $this->resultGoal($agent, ['count_target' => 3]);
        $this->resultGoal($agent, ['month' => '2026-10-01', 'count_target' => 7]);
        foreach (['2026-10-15', '2026-11-06'] as $date) {
            \DB::table('properties')->insert(['created_by' => $agent->id, 'agent_id' => $agent->id,
                'moderation_status' => 'sold', 'created_at' => $date.' 12:00:00', 'sold_at' => $date.' 12:00:00']);
        }
        foreach (['2026-10-01' => ['2026-10', 14.3], '2026-10-10' => ['2026-10', 14.3], '2026-11-10' => ['2026-11', 33.3]] as $date => [$month, $percent]) {
            $this->getJson('/api/reports/employees?date_from='.$date.'&date_to='.$date)->assertOk()
                ->assertJsonPath('meta.kpi_month', $month)->assertJsonPath('data.0.kpi_percent', $percent);
        }
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-10 12:00:00', 'Asia/Dushanbe'));
        $this->getJson('/api/reports/employees')->assertOk()->assertJsonPath('meta.kpi_month', '2026-11')
            ->assertJsonPath('data.0.kpi_percent', 33.3);
        $this->travelBack();
    }

    public function test_employee_report_accepts_an_independent_result_month_without_changing_activity(): void
    {
        [, $agent] = $this->fixture();
        $this->employeeReportProperties();
        $this->resultGoal($agent, ['count_target' => 3]);
        $this->resultGoal($agent, ['month' => '2026-10-01', 'count_target' => 7]);
        foreach (['2026-10-15', '2026-11-06'] as $date) {
            \DB::table('properties')->insert(['created_by' => $agent->id, 'agent_id' => $agent->id,
                'moderation_status' => 'sold', 'created_at' => $date.' 12:00:00', 'sold_at' => $date.' 12:00:00']);
        }
        $url = '/api/reports/employees?date_from=2026-10-10&date_to=2026-11-10';
        $automatic = $this->getJson($url)->assertOk()->assertJsonPath('meta.kpi_month', '2026-11')
            ->assertJsonPath('data.0.kpi_percent', 33.3)->json();
        $selected = $this->getJson($url.'&kpi_month=2026-10')->assertOk()->assertJsonPath('meta.kpi_month', '2026-10')
            ->assertJsonPath('meta.date_from', '2026-10-10')->assertJsonPath('meta.date_to', '2026-11-10')
            ->assertJsonPath('data.0.kpi_percent', 14.3)->assertJsonPath('data.0.result_kpi.month', '2026-10')->json();
        foreach (['objects', 'total_properties', 'sales', 'shows', 'clients', 'calls', 'ads', 'metrics', 'properties'] as $field) {
            $this->assertEquals($automatic['data'][0][$field], $selected['data'][0][$field], $field);
        }
        $personal = $this->getJson('/api/kpi/results?month=2026-10&user_id='.$agent->id)->assertOk()->json('rows.0.sale');
        $this->assertEquals($personal, $selected['data'][0]['result_kpi']['sale']);
        $this->getJson('/api/reports/employees?kpi_month=2026-10')->assertOk()
            ->assertJsonPath('meta.date_from', null)->assertJsonPath('meta.kpi_month', '2026-10')
            ->assertJsonPath('data.0.kpi_percent', 14.3);
        $this->getJson($url.'&kpi_month=')->assertOk()->assertJsonPath('meta.kpi_month', '2026-11');
    }

    public function test_employee_report_rejects_invalid_result_months(): void
    {
        $this->fixture();
        $this->employeeReportProperties();
        foreach (['2026-13', '2026-00', '2026-11-10', 'November', '2026-1'] as $month) {
            $this->getJson('/api/reports/employees?kpi_month='.$month)->assertUnprocessable()
                ->assertJsonStructure(['details' => ['errors' => ['kpi_month']]]);
        }
    }

    public function test_employee_result_preserves_closed_snapshot_and_missing_amount_state(): void
    {
        [$admin, $agent] = $this->fixture();
        $this->employeeReportProperties();
        $this->resultGoal($agent, ['mode' => 'amount', 'amount_target' => 30000, 'count_target' => null]);
        \DB::table('properties')->insert(['created_by' => $agent->id, 'agent_id' => $agent->id,
            'moderation_status' => 'sold', 'created_at' => '2026-11-02 12:00:00', 'sold_at' => '2026-11-06 12:00:00']);
        $url = '/api/reports/employees?date_from=2026-11-01&date_to=2026-11-30';
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.result_kpi.sale.progress_is_lower_bound', true)
            ->assertJsonPath('data.0.status', 'incomplete')->assertJsonPath('data.0.result_kpi.rental.status', 'no_plan');
        $snapshot = $this->getJson('/api/kpi/results?month=2026-11')->assertOk()->json('rows.0');
        unset($snapshot['closed']);
        \DB::table('kpi_result_periods')->insert(['month' => '2026-11-01', 'user_id' => $agent->id,
            'branch_id' => $agent->branch_id, 'branch_group_id' => $agent->branch_group_id,
            'snapshot' => json_encode($snapshot), 'closed_by' => $admin->id, 'version' => 1]);
        \DB::table('properties')->update(['company_commission_amount' => 30000, 'company_commission_currency' => 'TJS']);
        $row = $this->getJson($url)->assertOk()->assertJsonPath('data.0.result_kpi.closed', true)->json('data.0');
        $this->assertEquals($snapshot['sale'], $row['result_kpi']['sale']);
    }

    public function test_employee_result_does_not_expand_kpi_access_to_property_report_scope(): void
    {
        [$admin, $agent] = $this->fixture();
        $this->employeeReportProperties();
        $this->resultGoal($agent, ['count_target' => 3]);
        Schema::table('roles', fn (Blueprint $t) => $t->json('permissions')->nullable());
        $admin->role->forceFill(['permissions' => ['property_reports.view', 'property_reports.scope.all',
            'kpi.reports.view', 'kpi.reports.scope.own']])->save();
        Sanctum::actingAs($admin->fresh());
        \DB::table('properties')->insert(['created_by' => $agent->id, 'agent_id' => $agent->id,
            'moderation_status' => 'approved', 'created_at' => '2026-11-02 12:00:00']);
        $this->getJson('/api/reports/employees?date_from=2026-11-01&date_to=2026-11-30')->assertOk()
            ->assertJsonPath('data.0.employee_id', $agent->id)->assertJsonPath('data.0.result_kpi', null)
            ->assertJsonPath('data.0.kpi_percent', null)->assertJsonPath('data.0.status', 'unavailable');
    }

    private function resultGoal(User $agent, array $values = []): void
    {
        \DB::table('kpi_result_goals')->insert($values + ['scope_key' => 'user:'.$agent->id,
            'user_id' => $agent->id, 'branch_id' => $agent->branch_id, 'branch_group_id' => $agent->branch_group_id,
            'month' => '2026-11-01', 'kind' => 'sale', 'version' => 1, 'mode' => 'count', 'count_target' => 3,
            'amount_target' => null, 'amount_basis' => 'company_income', 'currency' => 'TJS', 'created_by' => $agent->id]);
    }

    public function test_unified_report_uses_dushanbe_boundaries_and_keeps_zero_activity_people(): void
    {
        [, $agent, $branch, $group] = $this->fixture();
        Config::set('app.timezone', 'UTC');
        $this->employeeReportProperties();
        User::create(['name' => 'Zero', 'phone' => '900990003', 'role_id' => $agent->role_id, 'branch_id' => $branch->id, 'branch_group_id' => $group->id]);
        foreach (['2026-09-30 18:59:59', '2026-09-30 19:00:00', '2026-10-31 18:59:59', '2026-10-31 19:00:00'] as $time) {
            \DB::table('properties')->insert(['moderation_status' => 'approved', 'created_by' => $agent->id, 'agent_id' => $agent->id, 'created_at' => $time]);
        }
        $this->getJson('/api/reports/employees?date_from=2026-10-01&date_to=2026-10-31')->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('totals.total_properties', 2)->assertJsonPath('totals.objects', 2);
        $this->getJson('/api/reports/employees?date_from=2026-10-31&date_to=2026-10-01')->assertUnprocessable();
    }

    public function test_unified_report_moves_all_activity_to_current_group_without_repeating_targets(): void
    {
        [, $agent, $branch, $oldGroup] = $this->fixture();
        $this->employeeReportProperties();
        $secondGroup = BranchGroup::create(['name' => 'Second', 'branch_id' => $branch->id]);
        $newGroup = BranchGroup::create(['name' => 'New', 'branch_id' => $branch->id]);
        $role = Role::create(['name' => 'ROP', 'slug' => 'rop']);
        $rop = User::create(['name' => 'Supervisor', 'phone' => '900990009', 'role_id' => $role->id, 'branch_id' => $branch->id]);
        $rop->supervisedGroups()->attach([$oldGroup->id, $secondGroup->id]);
        $this->report($agent, '2026-10-10', ['calls_count' => 8]);
        $agent->update(['branch_group_id' => $secondGroup->id]);
        $this->report($agent, '2026-10-11', ['calls_count' => 9]);
        $agent->update(['branch_group_id' => $newGroup->id]);
        $this->report($agent, '2026-10-12', ['calls_count' => 100]);
        Sanctum::actingAs($rop);
        $result = $this->getJson('/api/reports/employees?date_from=2026-10-01&date_to=2026-10-31&interval=month&agent_id='.$agent->id)
            ->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/reports/employees?date_from=2026-10-01&date_to=2026-10-31&interval=month&branch_group_id='.$oldGroup->id)
            ->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/reports/employees?date_from=2026-10-01&date_to=2026-10-31&branch_group_id='.$newGroup->id)->assertForbidden();
        $rop->supervisedGroups()->attach($newGroup->id);
        $result = $this->getJson('/api/reports/employees?date_from=2026-10-01&date_to=2026-10-31&interval=month&agent_id='.$agent->id.'&branch_group_id='.$newGroup->id)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.calls', 117)->assertJsonPath('totals.calls', 117);
        $this->assertEquals(31 * config('kpi.v2.targets.calls'), $result->json('data.0.metrics.calls.target_value'));
        $agent->update(['status' => 'inactive']);
        $this->getJson('/api/reports/employees?date_from=2026-10-01&date_to=2026-10-31')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_deposit_is_credited_to_receiver_group_not_author_or_listing_group(): void
    {
        [$admin, $receiver, $branch, $receiverGroup] = $this->fixture();
        $this->employeeReportProperties();
        Schema::table('properties', fn (Blueprint $table) => $table->unsignedBigInteger('deposit_user_id')->nullable());
        $authorGroup = BranchGroup::create(['name' => 'Author group', 'branch_id' => $branch->id]);
        $listingGroup = BranchGroup::create(['name' => 'Listing group', 'branch_id' => $branch->id]);
        $author = User::create(['name' => 'Author', 'phone' => '900990003', 'role_id' => $receiver->role_id,
            'branch_id' => $branch->id, 'branch_group_id' => $authorGroup->id]);
        \DB::table('properties')->insert(['created_by' => $author->id, 'agent_id' => $author->id,
            'deposit_user_id' => $receiver->id, 'branch_id' => $branch->id, 'branch_group_id' => $listingGroup->id,
            'moderation_status' => 'deposit', 'created_at' => '2026-09-01', 'deposit_received_at' => '2026-10-10']);
        $url = '/api/reports/employees?date_from=2026-10-01&date_to=2026-10-31';
        $result = $this->getJson($url.'&branch_group_id='.$receiverGroup->id)->assertOk();
        $row = collect($result->json('data'))->firstWhere('employee_id', $receiver->id);
        $this->assertSame(1, $row['by_status']['deposit']);
        foreach ([$authorGroup->id, $listingGroup->id] as $group) {
            $rows = $this->getJson($url.'&branch_group_id='.$group)->assertOk()->json('data');
            $this->assertEquals(0, collect($rows)->sum(fn ($row) => $row['by_status']['deposit'] ?? 0));
        }
        $this->getJson($url.'&agent_id='.$receiver->id)->assertOk()->assertJsonPath('data.0.by_status.deposit', 1);
        $this->assertSame($listingGroup->id, \DB::table('properties')->value('branch_group_id'));
        Schema::create('bookings', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('branch_group_id')->nullable(); $table->unsignedBigInteger('agent_id')->nullable(); $table->unsignedBigInteger('property_id')->nullable();
            $table->unsignedBigInteger('client_id')->nullable(); $table->unsignedBigInteger('crm_client_id')->nullable(); $table->timestamp('start_time')->nullable();
        });
        $this->getJson('/api/reports/properties/monthly-comparison?month=2026-10&branch_group_id='.$receiverGroup->id)->assertOk()->assertJsonPath('current_month.kpi.deposit_total', 1);
        $this->getJson('/api/reports/properties/monthly-comparison?month=2026-10&branch_group_id='.$authorGroup->id)->assertOk()->assertJsonPath('current_month.kpi.deposit_total', 0);
        $ropRole = Role::create(['name' => 'ROP', 'slug' => 'rop']);
        $rop = User::create(['name' => 'ROP', 'phone' => '900990005', 'role_id' => $ropRole->id, 'branch_id' => $branch->id]);
        $rop->supervisedGroups()->attach($receiverGroup->id);
        Sanctum::actingAs($rop);
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.by_status.deposit', 1);
        $this->getJson($url.'&branch_group_id='.$authorGroup->id)->assertForbidden();
    }

    public function test_sales_remain_in_original_group_and_branch_after_employee_transfer(): void
    {
        [$admin, $seller, $oldBranch, $oldGroup] = $this->fixture();
        $this->employeeReportProperties();
        $branch = Branch::create(['name' => 'Destination']);
        $group = BranchGroup::create(['name' => 'Current', 'branch_id' => $oldBranch->id]);
        $author = User::create(['name' => 'Author', 'phone' => '900990003', 'role_id' => $seller->role_id,
            'branch_id' => $oldBranch->id, 'branch_group_id' => $oldGroup->id]);
        foreach (['2026-09-10', '2026-10-10'] as $date) {
            \DB::table('properties')->insert(['created_by' => $author->id, 'agent_id' => $author->id,
                'sale_user_id' => $seller->id, 'branch_id' => $oldBranch->id, 'branch_group_id' => $oldGroup->id,
                'moderation_status' => 'sold', 'created_at' => $date.' 10:00:00', 'sold_at' => $date.' 12:00:00',
                'company_commission_amount' => 100, 'company_commission_currency' => 'TJS']);
        }
        (require database_path('migrations/2026_12_12_130000_preserve_deal_organization.php'))->up();
        $source = \DB::table('properties')->get()->toJson();
        $allBefore = $this->getJson('/api/reports/employees')->assertOk()->json('totals');
        $seller->update(['branch_id' => $branch->id, 'branch_group_id' => $group->id]);
        $this->assertSame($allBefore, $this->getJson('/api/reports/employees')->assertOk()->json('totals'));
        foreach (['' => 2, '&date_from=2026-10-01&date_to=2026-10-31' => 1] as $period => $count) {
            foreach (['branch_group_id' => [$oldGroup->id, $group->id], 'branch_id' => [$oldBranch->id, $branch->id]] as $filter => [$old, $new]) {
                $oldRows = $this->getJson('/api/reports/employees?'.$filter.'='.$old.$period)->assertOk()->json('data');
                $this->assertSame($count, collect($oldRows)->firstWhere('employee_id', $seller->id)['sales']);
                $this->getJson('/api/reports/employees?'.$filter.'='.$new.$period)->assertOk()
                    ->assertJsonCount(1, 'data')->assertJsonPath('data.0.employee_id', $seller->id)
                    ->assertJsonPath('data.0.sales', 0);
            }
        }
        // The calendar-month banner retains the original deal group as well.
        $bannerRows = $this->getJson('/api/reports/employees?branch_group_id='.$oldGroup->id.'&kpi_month=2026-10')->assertOk()->json('data');
        $banner = collect($bannerRows)->firstWhere('employee_id', $seller->id);
        $this->assertEquals(1, $banner['result_kpi']['sale']['count']);
        $this->assertEquals(100, $banner['result_kpi']['sale']['amount']);
        foreach (['rop', 'branch_director'] as $roleSlug) {
            $role = Role::create(['name' => $roleSlug, 'slug' => $roleSlug]);
            $leader = User::create(['name' => $roleSlug, 'phone' => '90099000'.($roleSlug === 'rop' ? 4 : 5),
                'role_id' => $role->id, 'branch_id' => $oldBranch->id]);
            if ($roleSlug === 'rop') $leader->supervisedGroups()->attach($oldGroup->id);
            Sanctum::actingAs($leader);
            $rows = $this->getJson('/api/reports/employees?kpi_month=2026-10')->assertOk()->json('data');
            $row = collect($rows)->firstWhere('employee_id', $seller->id);
            $this->assertSame(2, $row['sales']);
            $this->assertSame(1, $row['result_kpi']['sale']['count']);
            $this->assertEquals(100, $row['result_kpi']['sale']['amount']);
            // Historical report access stays within the original property group.
            if ($roleSlug === 'rop') {
                $this->getJson('/api/properties/count?report_context=1')->assertOk()->assertJsonPath('count', 2);
            }
        }
        $this->assertSame($source, \DB::table('properties')->get()->toJson());
    }

    public function test_rop_current_roster_keeps_unattributed_inventory_but_not_ungrouped_former_staff(): void
    {
        [, $agent, $branch, $group] = $this->fixture();
        $this->employeeReportProperties();
        $other = BranchGroup::create(['name' => 'Other', 'branch_id' => $branch->id]);
        $role = Role::create(['name' => 'ROP', 'slug' => 'rop']);
        $rop = User::create(['name' => 'Supervisor', 'phone' => '900990003', 'role_id' => $role->id, 'branch_id' => $branch->id]);
        $rop->supervisedGroups()->attach($group->id);
        foreach ([[$agent->id, $group->id], [null, $group->id], [null, $other->id]] as [$owner, $groupId]) {
            \DB::table('properties')->insert(['created_by' => $owner, 'agent_id' => $owner,
                'branch_id' => $branch->id, 'branch_group_id' => $groupId,
                'moderation_status' => 'approved', 'created_at' => '2026-10-10 12:00:00']);
        }
        $agent->update(['branch_group_id' => null]);
        Sanctum::actingAs($rop);
        foreach (['', '?branch_group_id='.$group->id] as $filter) {
            $this->getJson('/api/reports/employees'.$filter)->assertOk()->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.employee_id', 0)->assertJsonPath('totals.total_properties', 1);
        }
    }

    public function test_unified_report_denies_unauthorized_reader_and_inactive_scope(): void
    {
        [, $agent] = $this->fixture();
        $this->employeeReportProperties();
        $role = Role::create(['name' => 'Client', 'slug' => 'client']);
        $agent->update(['role_id' => $role->id]);
        Sanctum::actingAs($agent->fresh());
        $this->getJson('/api/reports/employees')->assertForbidden();
    }

    public function test_unified_report_respects_branch_hidden_and_inactive_scopes(): void
    {
        [$admin, $agent, $branch, $group] = $this->fixture();
        $this->employeeReportProperties();
        Schema::table('branches', fn (Blueprint $table) => $table->boolean('is_hidden')->default(false));
        $foreign = Branch::create(['name' => 'Other']);
        $hidden = Branch::create(['name' => 'Hidden']);
        \DB::table('branches')->where('id', $hidden->id)->update(['is_hidden' => true]);
        foreach ([[$foreign, 'active'], [$hidden, 'active'], [$branch, 'inactive']] as $index => [$location, $status]) {
            User::create(['name' => 'Employee '.$index, 'phone' => '90099001'.$index, 'role_id' => $agent->role_id,
                'branch_id' => $location->id, 'branch_group_id' => $location->id === $branch->id ? $group->id : null, 'status' => $status]);
        }
        $url = '/api/reports/employees?date_from=2026-10-01&date_to=2026-10-31';
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'data');
        $this->getJson($url.'&include_inactive=1')->assertOk()->assertJsonCount(3, 'data');
        $role = Role::create(['name' => 'Director', 'slug' => 'branch_director']);
        $admin->update(['role_id' => $role->id]);
        Sanctum::actingAs($admin->fresh());
        $response = $this->getJson($url)->assertOk();
        $this->assertEquals([$agent->id], collect($response->json('data'))->pluck('employee_id')->all());
        $this->getJson($url.'&branch_id='.$foreign->id)->assertForbidden();
    }

    public function test_unified_report_does_not_include_people_without_targets_in_average(): void
    {
        [, $agent] = $this->fixture();
        $this->employeeReportProperties();
        Config::set('kpi.v2.targets', array_fill_keys(['objects', 'shows', 'ads', 'calls', 'sales'], 0));
        $this->getJson('/api/reports/employees?date_from=2026-10-01&date_to=2026-10-31')->assertOk()
            ->assertJsonPath('data.0.status', 'no_plan')->assertJsonPath('data.0.kpi_percent', null)
            ->assertJsonPath('totals.kpi_percent', null)->assertJsonPath('meta.scored_employees_count', 0)
            ->assertJsonPath('totals.calls', 0);
    }

    public static function alignedReportCases(): array
    {
        $cases = [];
        foreach (['day', 'week', 'next_week', 'month', 'all'] as $period) {
            foreach (['all', 'first', 'second'] as $group) {
                foreach ([false, true] as $inactive) {
                    foreach (['Asia/Dushanbe', 'UTC'] as $timezone) {
                        $cases[$period.'-'.$group.'-'.(int) $inactive.'-'.$timezone] = [$period, $group, $inactive, $timezone];
                    }
                }
            }
        }
        return $cases;
    }

    #[DataProvider('alignedReportCases')]
    public function test_cards_employees_and_drilldown_share_dates_groups_and_inactive_filter(string $period, string $groupFilter, bool $inactive, string $timezone): void
    {
        [$admin, $agent, $branch, $group] = $this->fixture();
        Config::set('app.timezone', $timezone);
        $this->employeeReportProperties();
        $other = BranchGroup::create(['name' => 'Other group', 'branch_id' => $branch->id]);
        $former = User::create(['name' => 'Former', 'phone' => '900990099', 'role_id' => $agent->role_id,
            'branch_id' => $branch->id, 'branch_group_id' => $group->id, 'status' => 'inactive']);
        $admin->update(['name' => 'Office']); // A real owner outside the KPI subject roster.
        $storage = fn ($time) => \Illuminate\Support\Carbon::parse($time, 'Asia/Dushanbe')->setTimezone($timezone)->toDateTimeString();
        $records = [
            1 => ['approved', $agent->id, $group->id, '2026-10-17 00:00:00'],
            2 => ['sold', $agent->id, $group->id, '2026-10-20 12:00:00'],
            3 => ['sold', $agent->id, $other->id, '2026-10-20 12:00:00'],
            4 => ['approved', $former->id, $group->id, '2026-10-17 12:00:00'],
            5 => ['rented', $former->id, $group->id, '2026-10-20 12:00:00'],
            6 => ['sold_by_owner', $admin->id, $group->id, '2026-10-20 12:00:00'],
            7 => ['deposit', $agent->id, $group->id, '2026-10-20 12:00:00'],
            8 => ['deleted', $agent->id, $group->id, '2026-10-17 12:00:00'],
            10 => [null, $agent->id, $group->id, '2026-10-17 12:00:00'],
            11 => ['sold', null, $group->id, '2026-10-20 12:00:00'],
            12 => ['approved', $agent->id, $group->id, '2026-10-16 23:59:59'],
            13 => ['approved', $agent->id, $group->id, '2026-10-24 23:59:59'],
            14 => ['approved', $agent->id, $group->id, '2026-10-25 00:00:00'],
        ];
        foreach ($records as $id => [$status, $owner, $groupId, $event]) {
            $closed = in_array($status, ['sold', 'rented', 'sold_by_owner'], true);
            \DB::table('properties')->insert(['id' => $id, 'moderation_status' => $status,
                'created_by' => $owner, 'agent_id' => $owner, 'sale_agent_id' => $closed ? $owner : null,
                'branch_id' => $branch->id, 'branch_group_id' => $groupId, 'rooms' => 2,
                'created_at' => $storage($closed || $status === 'deposit' ? '2026-09-01 12:00:00' : $event),
                'sold_at' => $closed ? $storage($event) : null,
                'deposit_received_at' => $status === 'deposit' ? $storage($event) : null]);
        }
        $expected = match ($period) {
            'day' => [1, 4, 8, 10],
            'week' => [1, 2, 3, 4, 5, 6, 7, 8, 10, 11, 13],
            'next_week' => [2, 3, 5, 6, 7, 11, 13, 14],
            default => array_keys($records),
        };
        if (! $inactive) $expected = array_values(array_diff($expected, [4, 5]));
        // Even a sale recorded in another group belongs to its seller's current team.
        if ($groupFilter === 'second') $expected = [];
        $query = ['include_inactive' => (int) $inactive];
        if ($period !== 'all') {
            [$query['date_from'], $query['date_to']] = match ($period) {
                'month' => ['2026-10-01', '2026-10-31'],
                'day' => ['2026-10-17', '2026-10-17'], 'week' => ['2026-10-17', '2026-10-24'],
                default => ['2026-10-19', '2026-10-25'],
            };
        }
        if ($groupFilter !== 'all') $query['branch_group_id'] = $groupFilter === 'first' ? $group->id : $other->id;
        $queryString = '?'.http_build_query($query);
        $report = $this->getJson('/api/reports/employees'.$queryString)->assertOk()
            ->assertJsonPath('totals.total_properties', count($expected))->json();
        $this->getJson('/api/reports/properties/summary'.$queryString)->assertOk()->assertExactJson($report['summary']);
        $this->getJson('/api/properties/count'.$queryString.'&report_context=1')->assertOk()->assertJsonPath('count', count($expected));
        $this->assertSame(count($expected), $report['summary']['total']);
        $this->assertSame(count($expected), array_sum(array_column($report['rooms'], 'cnt')));
        $this->assertEqualsCanonicalizing($expected, collect($report['data'])->pluck('properties')->flatten(1)->pluck('id')->all());
        foreach ($report['data'] as $row) {
            $this->assertSame($row['total_properties'], count($row['properties']));
            $this->assertSame($row['total_properties'], array_sum($row['by_status']));
            $this->assertSame($row['sales'], $row['by_status']['sold']);
            if ($row['employee_id'] === $admin->id || $row['employee_id'] === 0) $this->assertNull($row['kpi_percent']);
        }
        foreach (['unknown', 'deposit', 'deleted', 'sold', 'rented', 'sold_by_owner', 'approved'] as $status) {
            $this->getJson('/api/properties/count'.$queryString.'&report_context=1&moderation_status='.$status)
                ->assertOk()->assertJsonPath('count', $report['totals']['by_status'][$status]);
        }
    }

    public function test_report_branch_owner_and_explicit_sale_dates_match_details(): void
    {
        [, $author, $branch, $group] = $this->fixture();
        $this->employeeReportProperties();
        $otherBranch = Branch::create(['name' => 'Other']);
        $seller = User::create(['name' => 'Seller', 'phone' => '900990003', 'role_id' => $author->role_id,
            'branch_id' => $otherBranch->id]);
        foreach (['2026-10-17 23:59:59', '2026-10-18 00:00:00', '2026-10-23 23:59:59', '2026-10-24 00:00:00'] as $id => $soldAt) {
            \DB::table('properties')->insert(['id' => $id + 1, 'created_by' => $author->id, 'sale_agent_id' => $seller->id,
                'branch_id' => $branch->id, 'branch_group_id' => $group->id, 'moderation_status' => 'sold',
                'created_at' => '2026-09-01 12:00:00', 'sold_at' => $soldAt]);
        }
        $range = '?date_from=2026-10-01&date_to=2026-10-31&sold_at_from=2026-10-18&sold_at_to=2026-10-23';
        foreach (['&branch_id='.$otherBranch->id => 2, '&branch_id='.$branch->id => 0,
            '&agent_id='.$seller->id => 2, '&agent_id='.$author->id => 0] as $filter => $count) {
            $this->getJson('/api/reports/employees'.$range.$filter)->assertOk()
                ->assertJsonPath('summary.total', $count)->assertJsonPath('totals.sales', $count);
            $this->getJson('/api/properties/count'.$range.$filter.'&report_context=1')->assertOk()->assertJsonPath('count', $count);
        }
    }

    public function test_group_scoped_drilldown_includes_deleted_and_unknown_but_excludes_foreign_group(): void
    {
        [$actor, $agent, $branch, $group] = $this->fixture();
        $this->employeeReportProperties();
        Schema::table('roles', fn (Blueprint $t) => $t->json('permissions')->nullable());
        $actor->role->forceFill(['permissions' => ['property_reports.view', 'property_reports.scope.group',
            'properties.list.scope.group', 'properties.internal.read']])->save();
        $other = BranchGroup::create(['name' => 'Other', 'branch_id' => $branch->id]);
        foreach ([['deleted', $group->id], [null, $group->id], ['approved', $other->id]] as [$status, $groupId]) {
            \DB::table('properties')->insert(['created_by' => $agent->id, 'agent_id' => $agent->id,
                'branch_id' => $branch->id, 'branch_group_id' => $groupId, 'moderation_status' => $status,
                'created_at' => '2026-10-20 12:00:00']);
        }
        Sanctum::actingAs($actor->fresh());
        $this->getJson('/api/reports/employees')->assertOk()->assertJsonPath('summary.total', 3)->assertJsonPath('totals.total_properties', 3)
            ->assertJsonPath('totals.kpi_percent', null)->assertJsonPath('totals.calls', null);
        $this->getJson('/api/properties/count?report_context=1')->assertOk()->assertJsonPath('count', 2);
        $this->getJson('/api/properties/count')->assertOk()->assertJsonPath('count', 0);
        $this->getJson('/api/properties/count?report_context=1&moderation_status=__no_match__')->assertOk()->assertJsonPath('count', 0);
        $this->getJson('/api/properties/count?report_context=1&branch_group_id='.$other->id)->assertOk()->assertJsonPath('count', 0);
    }

    public static function bookingReportScopes(): iterable
    {
        foreach (['month' => ['2026-10-01', '2026-10-31'], 'week' => ['2026-10-12', '2026-10-18'],
            'day' => ['2026-10-13', '2026-10-13'], 'next_week' => ['2026-10-19', '2026-10-25']] as $period => [$from, $to]) {
            foreach (['all', 'branch_b', 'group_a', 'group_b'] as $scope) {
                foreach ([false, true] as $inactive) foreach (['UTC', 'Asia/Dushanbe'] as $timezone) {
                    yield "$period/$scope/".(int) $inactive."/$timezone" => [$from, $to, $scope, $inactive, $timezone];
                }
            }
        }
    }

    #[DataProvider('bookingReportScopes')]
    public function test_booking_list_matches_employee_shows_for_dates_groups_and_inactive_users(
        string $from, string $to, string $scope, bool $inactive, string $timezone
    ): void {
        config(['app.timezone' => $timezone]);
        [$admin, $agent, $branch, $group] = $this->fixture();
        $this->employeeReportProperties();
        Schema::table('branches', fn (Blueprint $t) => $t->boolean('is_hidden')->default(false));
        $branchB = Branch::create(['name' => 'B']);
        $groupB = BranchGroup::create(['name' => 'B', 'branch_id' => $branchB->id]);
        $hidden = Branch::create(['name' => 'Hidden', 'is_hidden' => true]);
        $hiddenGroup = BranchGroup::create(['name' => 'Hidden', 'branch_id' => $hidden->id]);
        $other = User::create(['name' => 'Other', 'phone' => '900990003', 'role_id' => $agent->role_id,
            'branch_id' => $branchB->id, 'branch_group_id' => $groupB->id]);
        $former = User::create(['name' => 'Former', 'phone' => '900990004', 'role_id' => $agent->role_id,
            'branch_id' => $branch->id, 'branch_group_id' => $group->id, 'status' => 'inactive']);
        Schema::create('bookings', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('property_id')->nullable(); $t->unsignedBigInteger('agent_id');
            $t->unsignedBigInteger('created_by'); $t->unsignedBigInteger('branch_group_id')->nullable();
            $t->unsignedBigInteger('crm_client_id')->nullable(); $t->dateTime('start_time'); $t->dateTime('end_time'); $t->timestamps();
        });
        // A booking-only author outside the KPI roster must not disappear from totals.
        foreach ([$admin, $agent, $other, $former] as $author) {
            foreach (['2026-09-30 18:59:59', '2026-09-30 19:00:00', '2026-10-12 18:59:59',
                '2026-10-12 19:00:00', '2026-10-13 18:59:59', '2026-10-13 19:00:00',
                '2026-10-19 09:00:00', '2026-10-25 18:59:59', '2026-10-25 19:00:00',
                '2026-10-31 18:59:59', '2026-10-31 19:00:00'] as $time) {
                // Attribution and inactive status must follow the author, not the assigned agent.
                \DB::table('bookings')->insert(['agent_id' => $former->id, 'created_by' => $author->id,
                    'branch_group_id' => $author->branch_group_id, 'start_time' => $time, 'end_time' => $time]);
            }
        }
        \DB::table('bookings')->insert(['agent_id' => $agent->id, 'created_by' => $agent->id,
            'branch_group_id' => $hiddenGroup->id, 'start_time' => '2026-10-13 10:00:00', 'end_time' => '2026-10-13 11:00:00']);
        Schema::table('daily_reports', fn (Blueprint $t) => $t->boolean('is_finalized')->default(false));
        $frozen = $this->report($agent, '2026-10-13', ['shows_count' => 0]);
        $frozen->forceFill(['is_finalized' => true])->save();
        $filters = ['date_from' => $from, 'date_to' => $to, 'include_inactive' => (int) $inactive] + match ($scope) {
            'branch_b' => ['branch_id' => $branchB->id],
            'group_a' => ['branch_id' => $branch->id, 'branch_group_id' => $group->id],
            'group_b' => ['branch_id' => $branchB->id, 'branch_group_id' => $groupB->id],
            default => [],
        };
        $report = $this->getJson('/api/reports/employees?'.http_build_query($filters))->assertOk()->json();
        $list = $this->getJson('/api/bookings?'.http_build_query($filters + ['attribution' => 'author', 'per_page' => 100]))->assertOk()->json();
        $expectedPerPerson = $from === '2026-10-01' ? 9 : ($from === '2026-10-12' ? 4 : 2);
        $expectedPeople = match ($scope) {
            'all' => $inactive ? 4 : 3,
            'group_a' => $inactive ? 3 : 2,
            default => 1,
        };
        $this->assertSame($expectedPerPerson * $expectedPeople, $list['total']);
        $this->assertEquals($list['total'], $report['totals']['shows']);
        foreach ($list['data'] as $booking) {
            $this->assertStringEndsWith('+05:00', $booking['start_time']);
            $this->assertGreaterThanOrEqual($from, substr($booking['start_time'], 0, 10));
            $this->assertLessThanOrEqual($to, substr($booking['start_time'], 0, 10));
        }
        foreach ($report['data'] as $row) {
            $employeeList = $this->getJson('/api/bookings?'.http_build_query($filters + [
                'attribution' => 'author', 'agent_id' => $row['employee_id'], 'per_page' => 100,
            ]))->assertOk()->json();
            $this->assertEquals($row['shows'], $employeeList['total']);
            $this->assertEquals($row['shows'], $row['shows_raw']);
            $this->assertSame((string) $row['shows'], $row['shows_display']);
            $this->assertSame($expectedPerPerson, $employeeList['total']);
            if ($row['employee_id'] === $agent->id && $from <= '2026-10-13' && $to >= '2026-10-13') {
                $this->assertEquals($expectedPerPerson - 2, $row['metrics']['shows']['final_value'], 'The locked KPI snapshot must remain unchanged.');
            }
        }
        if ($scope === 'all' && $from === '2026-10-01') {
            $ids = [];
            for ($page = 1; $page <= (int) ceil($list['total'] / 4); $page++) {
                $batch = $this->getJson('/api/bookings?'.http_build_query($filters + ['attribution' => 'author', 'per_page' => 4, 'page' => $page]))->assertOk();
                array_push($ids, ...array_column($batch->json('data'), 'id'));
            }
            $this->assertSame(array_column($list['data'], 'id'), $ids);
            $this->assertCount($list['total'], array_unique($ids));
            $sameTime = collect($list['data'])->groupBy('start_time')->first(fn ($rows) => $rows->count() > 1)->pluck('id')->all();
            $descending = $sameTime; rsort($descending);
            $this->assertSame($descending, $sameTime);
        }
    }

    public static function transferredEmployeePlans(): array
    {
        return [
            'personal plan in previous group' => ['personal_previous'],
            'legacy personal plan without group' => ['personal_ungrouped'],
            'branch common plan' => ['common_branch'],
            'global common plan' => ['common_global'],
        ];
    }

    #[DataProvider('transferredEmployeePlans')]
    public function test_current_team_monthly_reports_use_employee_totals_and_canonical_plans(string $planScope): void
    {
        [$admin, $agent, $branch, $group] = $this->fixture();
        $this->employeeReportProperties();
        $previous = BranchGroup::create(['name' => 'Previous', 'branch_id' => $branch->id]);
        $role = Role::create(['name' => 'ROP', 'slug' => 'rop']);
        $rop = User::create(['name' => 'Supervisor', 'phone' => '900990003', 'role_id' => $role->id, 'branch_id' => $branch->id]);
        $rop->supervisedGroups()->attach($group->id);
        Schema::create('bookings', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('agent_id'); $t->unsignedBigInteger('created_by');
            $t->unsignedBigInteger('branch_group_id')->nullable(); $t->dateTime('start_time'); $t->dateTime('end_time');
        });
        for ($i = 0; $i < 15; $i++) {
            \DB::table('bookings')->insert(['agent_id' => $agent->id, 'created_by' => $agent->id,
                'branch_group_id' => $i === 0 ? $group->id : ($i === 1 ? null : $previous->id),
                'start_time' => '2026-10-10 10:00:00', 'end_time' => '2026-10-10 11:00:00']);
        }
        for ($i = 0; $i < 16; $i++) {
            \DB::table('properties')->insert(['created_by' => $agent->id, 'agent_id' => $agent->id,
                'sale_agent_id' => $agent->id, 'branch_id' => $branch->id, 'branch_group_id' => $group->id,
                'created_at' => '2026-10-10 10:00:00', 'moderation_status' => $i === 15 ? 'sold' : 'approved',
                'sold_at' => $i === 15 ? '2026-10-10 10:00:00' : null]);
        }
        $this->report($agent, '2026-10-10', ['calls_count' => 323, 'ad_count' => 309, 'shows_count' => 1]);
        foreach (['objects' => 15, 'shows' => 20, 'ads' => 200, 'calls' => 200, 'sales' => 2] as $key => $target) {
            KpiPlan::create(['user_id' => str_starts_with($planScope, 'personal') ? $agent->id : null,
                'role_slug' => 'agent', 'branch_id' => $planScope === 'common_global' ? null : $branch->id,
                'branch_group_id' => $planScope === 'personal_previous' ? $previous->id : null,
                'metric_key' => $key, 'daily_plan' => $target, 'weight' => .2, 'effective_from' => '2026-10-01']);
        }
        $query = 'date_from=2026-10-01&date_to=2026-10-31&interval=month&agent_id='.$agent->id;
        $monthly = '/api/kpi/monthly?v=2&year=2026&month=10&agent_id='.$agent->id;
        $expected = $this->getJson('/api/reports/employees?'.$query)->assertOk()
            ->assertJsonPath('data.0.shows', 15)->assertJsonPath('data.0.kpi_percent', null)->json('data.0');
        Sanctum::actingAs($agent);
        $self = $this->getJson($monthly)->assertOk()->json('data.0');
        $this->assertEquals($expected['metrics'], $self['metrics']);
        Sanctum::actingAs($rop);
        foreach (['', '&branch_group_id='.$group->id] as $scope) {
            $report = $this->getJson('/api/reports/employees?'.$query.$scope)->assertOk()
                ->assertJsonPath('data.0.shows', 15)->assertJsonPath('data.0.shows_visible', 1)
                ->assertJsonPath('data.0.kpi_percent', null)->json('data.0');
            $kpi = $this->getJson($monthly.$scope)->assertOk()->assertJsonPath('data.0.kpi_percent', 85)->json('data.0');
            $this->assertEquals($expected['metrics'], $report['metrics']);
            $this->assertEquals($self['metrics'], $kpi['metrics']);
        }
        // Full aggregates do not grant access to the underlying foreign cards/plans.
        $this->getJson('/api/bookings/2')->assertNotFound();
        $this->getJson('/api/bookings/3')->assertNotFound();
        $plan = KpiPlan::firstOrFail();
        $this->getJson('/api/kpi/plans/'.($plan->user_id === null ? 'common/' : '').$plan->id)->assertNotFound();
        // A former employee disappears from the general report, including old bookings.
        $agent->update(['branch_group_id' => $previous->id]);
        $this->getJson('/api/reports/employees?'.$query)->assertOk()
            ->assertJsonCount(0, 'data');
        // Dedicated KPI history still retains its historical group context.
        $this->getJson('/api/kpi/monthly?v=2&year=2026&month=10')->assertOk()->assertJsonPath('data.0.metrics.shows.fact_value', 1);
        // Removing supervision must remove the full employee totals immediately.
        $rop->supervisedGroups()->detach();
        $this->getJson('/api/reports/employees?'.$query)->assertForbidden();
    }

    public function test_legacy_monthly_report_reads_latest_sale_ledger_without_double_counting(): void
    {
        [, $agent, $branch, $group] = $this->fixture();
        $this->employeeReportProperties();
        $facts = app(\App\Services\Kpi\ResultFactService::class);
        foreach (['UTC', 'Asia/Dushanbe'] as $timezone) {
            config(['app.timezone' => $timezone]);
            \DB::table('kpi_result_facts')->delete();
            \DB::table('properties')->delete();
            $ids = [];
            foreach (['2026-10-31 23:59:59', '2026-11-01 00:00:00', '2026-11-30 23:59:59', '2026-12-01 00:00:00'] as $date) {
                $ids[] = \DB::table('properties')->insertGetId([
                    'created_by' => $agent->id, 'agent_id' => $agent->id, 'sale_agent_id' => $agent->id,
                    'branch_id' => $branch->id, 'branch_group_id' => $group->id, 'moderation_status' => 'sold',
                    'sold_at' => \Carbon\Carbon::parse($date, 'Asia/Dushanbe')->setTimezone($timezone)->toDateTimeString(),
                ]);
            }
            foreach (\App\Models\Property::all() as $property) $facts->record($property, 'initial-'.$property->id);
            $monthly = '/api/kpi/monthly?v=2&year=2026&month=11&agent_id='.$agent->id;
            $this->getJson($monthly)->assertOk()->assertJsonPath('data.0.metrics.sales.fact_value', 2);
            $this->getJson('/api/kpi/results?month=2026-11&user_id='.$agent->id)->assertOk()->assertJsonPath('rows.0.sale.count', 2);
            $property = \App\Models\Property::findOrFail($ids[1]);
            $property->moderation_status = 'approved';
            $facts->record($property, 'reopened-'.$property->id);
            $this->getJson($monthly)->assertOk()->assertJsonPath('data.0.metrics.sales.fact_value', 1);
            $this->getJson('/api/kpi/results?month=2026-11&user_id='.$agent->id)->assertOk()->assertJsonPath('rows.0.sale.count', 1);
        }
    }

    private function fixture(string $name = 'Agent'): array
    {
        $adminRole = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
        $agentRole = Role::firstOrCreate(['slug' => 'agent'], ['name' => 'Agent']);
        $branch = Branch::create(['name' => 'Main']);
        $group = BranchGroup::create(['name' => 'G', 'branch_id' => $branch->id]);
        $admin = User::create(['name' => 'Admin', 'phone' => '900990001', 'role_id' => $adminRole->id, 'branch_id' => $branch->id, 'branch_group_id' => $group->id]);
        $agent = User::create(['name' => $name, 'phone' => '900990002', 'role_id' => $agentRole->id, 'branch_id' => $branch->id, 'branch_group_id' => $group->id]);
        Sanctum::actingAs($admin);
        return [$admin, $agent, $branch, $group];
    }

    private function plan(User $agent, string $key, float $target, float $weight, string $from, ?string $to = null): void
    {
        KpiPlan::create(['user_id' => $agent->id, 'role_slug' => 'agent', 'branch_id' => $agent->branch_id,
            'branch_group_id' => $agent->branch_group_id, 'metric_key' => $key, 'daily_plan' => $target,
            'weight' => $weight, 'effective_from' => $from, 'effective_to' => $to]);
    }

    private function report(User $agent, string $date, array $values = []): DailyReport
    {
        return DailyReport::create($values + ['user_id' => $agent->id, 'branch_group_id' => $agent->branch_group_id, 'role_slug' => 'agent', 'report_date' => $date]);
    }

    private function completedCall(User $agent, string $date): void
    {
        $type = CrmTaskType::firstOrCreate(['code' => 'CALL'], ['name' => 'Call']);
        CrmTask::create(['task_type_id' => $type->id, 'assignee_id' => $agent->id, 'title' => 'Call', 'status' => 'done', 'completed_at' => $date.' 10:00:00']);
    }

    public function test_mixed_sources_sum_daily_choices_and_include_days_without_reports(): void
    {
        [, $agent] = $this->fixture();
        $this->report($agent, '2026-10-01', ['calls_count' => 30]);
        $this->report($agent, '2026-10-02', ['calls_count' => 9]);
        $this->completedCall($agent, '2026-10-02');
        $this->completedCall($agent, '2026-10-03');
        $response = $this->getJson('/api/kpi/monthly?v=2&year=2026&month=10&include_breakdown=1')->assertOk();
        $response->assertJsonPath('data.0.metrics.calls.final_value', 32)
            ->assertJsonPath('data.0.metrics.calls.fact_value', 2)
            ->assertJsonPath('data.0.metrics.calls.manual_value', 39)
            ->assertJsonPath('meta.totals.calls', 32)->assertJsonCount(3, 'data.0.breakdown_by_day');
        $this->assertEquals(32, collect($response->json('data.0.breakdown_by_day'))->sum('metrics.calls.final_value'));
    }

    public function test_targets_follow_mid_month_and_cross_month_effective_plans(): void
    {
        [, $agent] = $this->fixture();
        $this->plan($agent, 'calls', 300, .2, '2026-09-01', '2026-09-30');
        $this->plan($agent, 'calls', 310, .2, '2026-10-01', '2026-10-15');
        $this->plan($agent, 'calls', 620, .2, '2026-10-16', '2026-10-31');
        $this->getJson('/api/kpi/daily?v=2&date=2026-10-20')->assertOk()->assertJsonPath('data.0.metrics.calls.target_value', 20);
        $this->getJson('/api/kpi/monthly?v=2&year=2026&month=10')->assertOk()->assertJsonPath('data.0.metrics.calls.target_value', 470);
        $this->getJson('/api/kpi/weekly?v=2&date_from=2026-09-01&date_to=2026-10-31')->assertOk()->assertJsonPath('data.0.metrics.calls.target_value', 770);
    }

    public function test_sales_targets_use_daily_portions_in_every_daily_surface(): void
    {
        [, $agent] = $this->fixture();
        $this->plan($agent, 'sales', 31, .2, '2026-10-01', '2026-10-15');
        $this->plan($agent, 'sales', 62, .2, '2026-10-16', '2026-10-31');

        foreach (['2026-10-10' => 1, '2026-10-20' => 2] as $date => $target) {
            $this->getJson('/api/kpi/daily?v=2&date='.$date)->assertOk()
                ->assertJsonPath('data.0.metrics.sales.target_value', $target);
            $this->getJson('/api/kpi/daily/report?date='.$date.'&employee_id='.$agent->id)->assertOk()
                ->assertJsonPath('metrics.sales.target_value', $target);
            Sanctum::actingAs($agent);
            $this->getJson('/api/kpi/daily/my-progress?date='.$date)->assertOk()
                ->assertJsonPath('metrics.sales.target', $target)
                ->assertJsonPath('metrics.sales.monthly_target_value', $target * 31);
        }
        $this->getJson('/api/kpi/weekly?v=2&day=2026-10-14')->assertOk()
            ->assertJsonPath('data.0.metrics.sales.target_value', 10);
        $this->getJson('/api/kpi/monthly?v=2&year=2026&month=10')->assertOk()
            ->assertJsonPath('data.0.metrics.sales.target_value', 47);
    }

    public function test_each_metric_inherits_target_and_weight_independently(): void
    {
        [, $agent, $branch, $group] = $this->fixture();
        KpiPlan::create(['role_slug' => 'agent', 'branch_id' => $branch->id, 'branch_group_id' => $group->id, 'metric_key' => 'objects', 'daily_plan' => 31, 'weight' => .2, 'effective_from' => '2026-10-01']);
        KpiPlan::create(['role_slug' => 'agent', 'branch_id' => $branch->id, 'metric_key' => 'calls', 'daily_plan' => 310, 'weight' => .6, 'effective_from' => '2026-10-01']);
        $response = $this->getJson('/api/kpi/daily?v=2&date=2026-10-10')->assertOk()
            ->assertJsonPath('data.0.metrics.calls.target_value', 10)
            ->assertJsonPath('data.0.metrics.calls.plan_source', 'common')
            ->assertJsonPath('data.0.metrics.shows.target_value', 2);
        $this->assertEqualsWithDelta(.6 / 1.4, $response->json('data.0.metrics.calls.weight_used'), .00001);
        $this->assertEqualsWithDelta(1, collect($response->json('data.0.metrics'))->sum('weight_used'), .00001);
    }

    public function test_custom_weights_change_score_and_explicit_zero_weight_is_respected(): void
    {
        [, $agent] = $this->fixture();
        foreach (['objects' => .0, 'shows' => .1, 'ads' => .1, 'calls' => .7, 'sales' => .1] as $key => $weight) {
            $this->plan($agent, $key, 31, $weight, '2026-10-01');
        }
        $this->report($agent, '2026-10-10', ['calls_count' => 1]);
        $this->getJson('/api/kpi/daily?v=2&date=2026-10-10')->assertOk()
            ->assertJsonPath('data.0.metrics.calls.weight_used', .7)
            ->assertJsonPath('data.0.metrics.objects.weight_used', 0)
            ->assertJsonPath('data.0.kpi_percent', 70);
    }

    public function test_totals_and_monthly_ranking_are_global_and_roles_filter_before_pagination(): void
    {
        [, $weak, $branch, $group] = $this->fixture('A weak');
        $strong = User::create(['name' => 'Z strong', 'phone' => '900990003', 'role_id' => $weak->role_id, 'branch_id' => $branch->id, 'branch_group_id' => $group->id]);
        $internRole = Role::create(['name' => 'Intern', 'slug' => 'intern']);
        $intern = User::create(['name' => 'AAA hidden', 'phone' => '900990004', 'role_id' => $internRole->id, 'branch_id' => $branch->id, 'branch_group_id' => $group->id]);
        foreach ([$weak, $strong, $intern] as $index => $user) $this->report($user, '2026-10-10', ['calls_count' => [10, 100, 1000][$index]]);
        $first = $this->getJson('/api/kpi/monthly?v=2&year=2026&month=10&per_page=1&page=1')->assertOk()
            ->assertJsonPath('data.0.employee_id', $strong->id)->assertJsonPath('meta.pagination.total', 2)
            ->assertJsonPath('meta.totals.calls', 110)->assertJsonPath('meta.totals.employees_count', 2);
        $second = $this->getJson('/api/kpi/monthly?v=2&year=2026&month=10&per_page=1&page=2')->assertOk()
            ->assertJsonPath('data.0.employee_id', $weak->id);
        $this->assertSame($first->json('meta.totals'), $second->json('meta.totals'));
        $this->getJson('/api/kpi/monthly?v=2&year=2026&month=10&roles[]=mop')->assertOk()
            ->assertJsonPath('meta.pagination.total', 0)->assertJsonPath('meta.totals.calls', 0);
    }

    public function test_daily_report_daily_table_weekly_daily_and_dashboard_share_metrics(): void
    {
        [, $agent] = $this->fixture();
        $this->report($agent, '2026-10-10', ['calls_count' => 30]);
        $this->completedCall($agent, '2026-10-10');
        $daily = $this->getJson('/api/kpi/daily?v=2&date=2026-10-10')->assertOk();
        $weeklyDaily = $this->getJson('/api/kpi/weekly-daily?day=2026-10-10')->assertOk();
        $dashboard = $this->getJson('/api/kpi/dashboard?date=2026-10-10')->assertOk();
        $report = $this->getJson('/api/kpi/daily/report?date=2026-10-10&employee_id='.$agent->id)->assertOk();
        foreach (['objects', 'shows', 'ads', 'calls', 'sales'] as $key) {
            foreach (['final_value', 'target_value', 'weight_used'] as $field) {
                $expected = $daily->json('data.0.metrics.'.$key.'.'.$field);
                $this->assertEquals($expected, $weeklyDaily->json('data.0.metrics.'.$key.'.'.$field));
                $this->assertEquals($expected, $dashboard->json('data.ranking.0.metrics.'.$key.'.'.$field));
                $this->assertEquals($expected, $report->json('metrics.'.$key.'.'.$field));
            }
        }
        $this->assertEquals($daily->json('meta.totals'), $dashboard->json('data.summary.totals'));
    }

    public function test_explicitly_finalized_report_keeps_the_same_snapshot_in_all_kpi_views(): void
    {
        [, $agent] = $this->fixture();
        Schema::table('daily_reports', fn (Blueprint $table) => $table->boolean('is_finalized')->default(false));
        $this->report($agent, '2026-10-10', ['new_properties_count' => 17, 'calls_count' => 30, 'is_finalized' => true]);
        $this->completedCall($agent, '2026-10-10');
        $this->getJson('/api/kpi/daily?v=2&date=2026-10-10')->assertOk()
            ->assertJsonPath('data.0.metrics.objects.final_value', 17)->assertJsonPath('data.0.metrics.calls.final_value', 30);
        $this->getJson('/api/kpi/monthly?v=2&year=2026&month=10')->assertOk()
            ->assertJsonPath('data.0.metrics.objects.final_value', 17)->assertJsonPath('data.0.metrics.calls.final_value', 30);
    }
    public function test_global_totals_for_53_employees_keep_source_queries_bounded(): void
    {
        [, $agent, $branch, $group] = $this->fixture();
        $url = '/api/kpi/monthly?v=2&year=2026&month=10&per_page=50';
        $this->getJson($url)->assertOk();
        \DB::enableQueryLog();
        $this->getJson($url)->assertOk();
        $baseline = count(\DB::getQueryLog());
        \DB::disableQueryLog();
        foreach (range(1, 52) as $index) {
            $extra = User::create(['name' => 'Extra '.$index, 'phone' => '901'.str_pad((string) $index, 6, '0', STR_PAD_LEFT),
                'role_id' => $agent->role_id, 'branch_id' => $branch->id, 'branch_group_id' => $group->id]);
            $this->report($extra, '2026-10-10', ['calls_count' => 1]);
        }
        \DB::flushQueryLog();
        \DB::enableQueryLog();
        $this->getJson($url)->assertOk()->assertJsonCount(50, 'data')
            ->assertJsonPath('meta.pagination.total', 53)->assertJsonPath('meta.totals.calls', 52);
        $queries = \DB::getQueryLog();
        \DB::disableQueryLog();
        $this->assertLessThanOrEqual($baseline + 10, count($queries), 'Global totals must preload sources/plans instead of querying per employee or day.');
    }

    public function test_all_period_includes_an_old_shared_sale_for_the_assigned_listing_agent(): void
    {
        [$admin, $agent, $branch, $group] = $this->fixture();
        $this->employeeReportProperties();
        \DB::table('properties')->insert(['created_by' => $admin->id, 'agent_id' => $agent->id,
            'sale_user_id' => $admin->id, 'branch_id' => $branch->id, 'branch_group_id' => $group->id,
            'moderation_status' => 'sold', 'sold_at' => '2024-01-02 12:00:00', 'created_at' => '2024-01-01 12:00:00']);

        $this->getJson('/api/kpi/weekly?v=2&all_period=1&agent_id='.$agent->id)->assertOk()
            ->assertJsonPath('meta.date_from', '2024-01-02')
            ->assertJsonPath('data.0.metrics.sales.fact_value', 0)
            ->assertJsonPath('meta.totals.sales', 0);
    }

    public function test_all_period_includes_imported_old_facts_and_explicitly_reports_undated_sales(): void
    {
        [$admin, $agent] = $this->fixture();
        Schema::create('properties', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('created_by')->nullable(); $table->unsignedBigInteger('agent_id')->nullable();
            $table->unsignedBigInteger('sale_user_id')->nullable(); $table->string('moderation_status'); $table->timestamp('sold_at')->nullable(); $table->timestamps();
        });
        \DB::table('properties')->insert([
            ['created_by' => $agent->id, 'agent_id' => $agent->id, 'sale_user_id' => $agent->id, 'moderation_status' => 'sold', 'sold_at' => '2024-01-02 23:30:00', 'created_at' => '2024-01-01 23:30:00'],
            ['created_by' => $agent->id, 'agent_id' => $agent->id, 'sale_user_id' => $agent->id, 'moderation_status' => 'sold', 'sold_at' => null, 'created_at' => '2024-01-01 23:30:00'],
        ]);
        $this->getJson('/api/kpi/weekly?v=2&all_period=1&include_breakdown=1')->assertOk()
            ->assertJsonPath('meta.date_from', '2024-01-01')->assertJsonPath('meta.totals.objects', 2)
            ->assertJsonPath('meta.totals.sales', 2)->assertJsonPath('meta.quality.undated_sales_count', 1)
            ->assertJsonCount(2, 'data.0.breakdown_by_day');
        $this->getJson('/api/kpi/weekly?v=2&date_from=2024-01-01&date_to=2024-01-31')->assertOk()
            ->assertJsonPath('meta.totals.sales', 1)->assertJsonPath('meta.quality.undated_sales_count', 0);
        $this->getJson('/api/kpi/daily?v=2&date=2024-01-01')->assertOk()->assertJsonPath('meta.totals.objects', 2);
        $this->getJson('/api/kpi/daily?v=2&date=2024-01-02')->assertOk()->assertJsonPath('meta.totals.sales', 1);
    }

    public function test_global_iso_week_lock_is_consistent_on_row_and_meta(): void
    {
        [$admin, $agent] = $this->fixture();
        \App\Models\KpiPeriodLock::create(['period_type' => 'week', 'period_key' => '2026-W41', 'locked_by' => $admin->id, 'locked_at' => now()]);
        foreach (['', '&branch_id='.$agent->branch_id.'&branch_group_id='.$agent->branch_group_id] as $scope) {
            $this->getJson('/api/kpi/weekly?v=2&day=2026-10-10'.$scope)->assertOk()
                ->assertJsonPath('meta.locked', true)->assertJsonPath('data.0.locked', true);
        }
    }
    public function test_former_team_daily_and_monthly_rows_use_the_same_saved_facts(): void
    {
        [, $agent, $branch, $oldGroup] = $this->fixture();
        $newGroup = BranchGroup::create(['name' => 'New group', 'branch_id' => $branch->id]);
        $role = Role::create(['name' => 'ROP', 'slug' => 'rop']);
        $rop = User::create(['name' => 'Old supervisor', 'phone' => '900990009', 'role_id' => $role->id, 'branch_id' => $branch->id]);
        $rop->supervisedGroups()->attach($oldGroup->id);
        $this->report($agent, '2026-10-10', ['calls_count' => 8, 'new_properties_count' => 17]);
        $agent->update(['branch_group_id' => $newGroup->id]);
        $type = CrmTaskType::create(['code' => 'CALL', 'name' => 'Call']);
        \DB::table('crm_tasks')->insert(['task_type_id' => $type->id, 'assignee_id' => $agent->id,
            'branch_group_id' => $oldGroup->id, 'title' => 'Later CRM correction', 'status' => 'done', 'completed_at' => '2026-10-10 10:00:00']);
        Sanctum::actingAs($rop);
        foreach (['/api/kpi/daily?v=2&date=2026-10-10', '/api/kpi/monthly?v=2&year=2026&month=10'] as $url) {
            $this->getJson($url.'&user_id='.$agent->id)->assertOk()->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.metrics.calls.final_value', 8)
                ->assertJsonPath('data.0.metrics.objects.final_value', 17);
        }
        $this->getJson('/api/kpi/daily/report?date=2026-10-10&employee_id='.$agent->id)->assertOk()
            ->assertJsonPath('metrics.calls.final_value', 8)->assertJsonPath('metrics.objects.final_value', 17);
    }
    public function test_transferred_employee_uses_report_date_plan_context_in_every_daily_view(): void
    {
        [, $agent, $branch, $oldGroup] = $this->fixture();
        $newGroup = BranchGroup::create(['name' => 'New', 'branch_id' => $branch->id]);
        foreach ([[$oldGroup, 31], [$newGroup, 62]] as [$group, $target]) {
            KpiPlan::create(['role_slug' => 'agent', 'branch_id' => $branch->id, 'branch_group_id' => $group->id,
                'metric_key' => 'objects', 'daily_plan' => $target, 'weight' => .2, 'effective_from' => '2026-10-01']);
        }
        $this->report($agent, '2026-10-10', ['new_properties_count' => 17]);
        $agent->update(['branch_group_id' => $newGroup->id]);
        $this->getJson('/api/kpi/daily/report?date=2026-10-10&employee_id='.$agent->id)->assertOk()
            ->assertJsonPath('metrics.objects.target_value', 1)->assertJsonPath('metrics.objects.final_value', 17);
        $this->getJson('/api/kpi/daily/my-progress?date=2026-10-10&user_id='.$agent->id)->assertOk()
            ->assertJsonPath('metrics.objects.target_value', 1)->assertJsonPath('metrics.objects.final_value', 17);
        $this->getJson('/api/kpi/daily?v=2&date=2026-10-10&user_id='.$agent->id)->assertOk()
            ->assertJsonPath('data.0.metrics.objects.target_value', 1)->assertJsonPath('data.0.metrics.objects.final_value', 17);
        $this->getJson('/api/kpi/daily?v=2&date=2026-10-11&user_id='.$agent->id)->assertOk()
            ->assertJsonPath('data.0.metrics.objects.target_value', 2);
    }
    public function test_daily_report_list_batches_live_sources_and_matches_single_day_metrics(): void
    {
        [, $agent] = $this->fixture();
        $this->report($agent, '2026-10-01', ['calls_count' => 30]);
        $url = '/api/daily-reports?per_page=50';
        $this->getJson($url)->assertOk();
        \DB::enableQueryLog();
        $this->getJson($url)->assertOk();
        $baseline = count(\DB::getQueryLog());
        \DB::disableQueryLog();
        for ($offset = 1; $offset < 50; $offset++) {
            $date = \Carbon\Carbon::parse('2026-10-01')->subDays($offset)->toDateString();
            $this->report($agent, $date, ['calls_count' => 9]);
        }
        $this->completedCall($agent, '2026-09-30');
        \DB::flushQueryLog();
        \DB::enableQueryLog();
        $list = $this->getJson($url)->assertOk()->assertJsonCount(50, 'data');
        $queryCount = count(\DB::getQueryLog());
        \DB::disableQueryLog();
        $this->assertLessThanOrEqual($baseline + 10, $queryCount, 'Daily report lists must preload live facts, scopes and plans.');
        foreach (['2026-10-01', '2026-09-30', '2026-09-29'] as $date) {
            $row = collect($list->json('data'))->firstWhere('report_date', $date);
            $daily = $this->getJson('/api/kpi/daily?v=2&date='.$date.'&user_id='.$agent->id)->assertOk();
            foreach (['objects', 'shows', 'ads', 'calls', 'sales'] as $metric) {
                $this->assertEquals($daily->json('data.0.metrics.'.$metric.'.final_value'), $row['metrics'][$metric]['final_value']);
                $this->assertEquals($daily->json('data.0.metrics.'.$metric.'.target_value'), $row['metrics'][$metric]['target_value']);
            }
        }
    }
}
