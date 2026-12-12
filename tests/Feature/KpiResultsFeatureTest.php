<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDailyReportSubmitted;
use App\Models\MotivationAchievement;
use App\Models\MotivationRule;
use App\Models\Property;
use App\Models\Role;
use App\Models\User;
use App\Services\Kpi\ResultFactService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class KpiResultsFeatureTest extends TestCase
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

    protected function goal(array $changes = []): array
    {
        return array_replace([
            'month' => '2026-11', 'kind' => 'sale', 'user_id' => $this->agent->id, 'expected_version' => 0,
            'mode' => 'count_or_amount', 'count_target' => 3, 'amount_target' => 1000, 'currency' => 'TJS',
            'amount_basis' => 'deal_value',
        ], $changes);
    }

    protected function program(): MotivationRule
    {
        return MotivationRule::create([
            'scope' => 'agent', 'metric_key' => 'result_goal', 'threshold_value' => 1, 'reward_type' => 'trip_tashkent',
            'name' => 'Ташкент', 'period_type' => 'month', 'date_from' => '2026-11-01', 'date_to' => '2026-11-30', 'is_active' => true,
            'condition' => ['kind' => 'sale', 'mode' => 'count', 'count_target' => 1, 'currency' => 'TJS'],
        ]);
    }

    public function test_sale_counts_only_for_seller_in_legacy_and_recorded_facts(): void
    {
        $seller = $this->user('agent', 2);
        $property = $this->property(['sale_user_id' => $seller->id, 'actual_sale_currency' => 'TJS']);
        foreach ([$this->agent, $seller] as $user) {
            $this->postJson('/api/kpi/results/goals', $this->goal(['user_id' => $user->id, 'mode' => 'count', 'count_target' => 1]))->assertCreated();
        }
        $service = app(ResultFactService::class);
        foreach (['legacy', 'recorded', 'fractional-ledger', 'old-ledger'] as $stage) {
            if ($stage === 'recorded') $service->record($property, 'shared-sale');
            if ($stage === 'fractional-ledger') DB::table('kpi_result_facts')->update(['sale_credits' => json_encode([
                ['user_id' => $seller->id, 'sale_credit' => 0.5, 'credit_role' => 'seller'],
                ['user_id' => $this->agent->id, 'sale_credit' => 0.5, 'credit_role' => 'listing_agent'],
            ])]);
            if ($stage === 'old-ledger') DB::table('kpi_result_facts')->update(['sale_credits' => null]);
            $report = $this->getJson('/api/kpi/results?month=2026-11')->assertOk();
            $rows = collect($report->json('rows'))->keyBy('user_id');
            foreach ([$this->agent, $seller] as $user) {
                $row = $rows[$user->id];
                $expected = $user->id === $seller->id ? 1 : 0;
                $this->assertEquals($expected, $row['sale']['count'], $stage);
                $this->assertEquals($expected * 100, $row['sale']['progress_percent']);
                $this->assertEquals(1 - $expected, $row['sale']['remaining_count']);
                $this->assertSame(0, $row['sale']['shared_sales_count']);
                $this->assertCount($expected, $row['deals']);
            }
            $this->assertEquals(1, $report->json('totals.sales_count'));
            $this->assertEquals(0, $rows[$this->agent->id]['sale']['amount']);
            $this->assertEquals(1000, $rows[$seller->id]['sale']['amount']);
        }
        // Each agent may see only their own share, including cross-group sales.
        foreach ([$this->agent, $seller] as $user) {
            Sanctum::actingAs($user);
            $this->getJson('/api/kpi/results?month=2026-11')->assertOk()->assertJsonCount(1, 'rows')
                ->assertJsonPath('rows.0.user_id', $user->id)->assertJsonPath('rows.0.sale.count', $user->id === $seller->id ? 1 : 0);
        }
    }

    public function test_shared_sale_snapshot_preserves_scope_and_revisions_reallocate_or_reverse_both_shares(): void
    {
        $seller = $this->user('agent', 2);
        $property = $this->property(['sale_user_id' => $seller->id]);
        $service = app(ResultFactService::class);
        $service->record($property, 'joint-1');
        $service->record($property, 'joint-1');
        $this->assertDatabaseCount('kpi_result_facts', 1);
        $this->agent->forceFill(['branch_group_id' => 2])->save();
        $property->actual_sale_price = 2000;
        $service->record($property, 'joint-2');
        $facts = $service->forPeriod('2026-11-01', '2026-11-30')->keyBy('user_id');
        $this->assertFalse($facts->has($this->agent->id));
        $this->assertSame(2, $facts[$seller->id]->branch_group_id);
        $this->assertEquals(1, $facts->sum('sale_credit'));
        $property->agent_id = $seller->id;
        $service->record($property, 'joint-3');
        $fact = $service->forPeriod('2026-11-01', '2026-11-30')->sole();
        $this->assertSame($seller->id, $fact->user_id);
        $this->assertEquals(1, $fact->sale_credit);
        $property->moderation_status = 'approved';
        $service->record($property, 'joint-4');
        $this->assertCount(0, $service->forPeriod('2026-11-01', '2026-11-30'));
    }

    public function test_joint_sale_earns_seller_reward_without_double_company_totals(): void
    {
        $seller = $this->user('agent', 1);
        $this->property(['sale_user_id' => $seller->id, 'actual_sale_currency' => 'TJS']);
        $facts = app(ResultFactService::class)->forPeriod('2026-11-01', '2026-11-30');
        $rule = $this->program();
        $eligibility = app(\App\Services\Kpi\MotivationEligibility::class);
        foreach ([$this->agent, $seller] as $user) {
            $result = $eligibility->evaluate($rule, $facts, $user);
            $this->assertEquals($user->id === $seller->id ? 1 : 0, $result['count']);
            $this->assertSame($user->id === $seller->id, $result['eligible']);
        }
        $rule->scope = 'company';
        $result = $eligibility->evaluate($rule, $facts);
        $this->assertEquals(1, $result['count']);
        $this->assertEquals(1000, $result['amount']);
        $this->assertCount(1, $result['source_events']);
    }

    public function test_motivation_overview_preserves_fractional_remaining_count(): void
    {
        $seller = $this->user('agent', 1);
        $this->property(['sale_user_id' => $seller->id]);
        $this->program();
        $overview = app(\App\Services\MotivationService::class)->buildOverview($this->agent, 'month', '2026-11-01', '2026-11-30');
        $this->assertEquals(1, $overview['cards'][0]['remaining']);
        $this->assertStringContainsString('1 сделк', $overview['cards'][0]['message_preview']);
        $this->assertSame('in_progress', $overview['cards'][0]['status']);
    }

    public function test_closed_month_keeps_shared_sale_snapshot_until_reviewed_adjustment(): void
    {
        $seller = $this->user('agent', 1);
        $property = $this->property(['sale_user_id' => $seller->id]);
        $service = app(ResultFactService::class);
        $service->record($property, 'shared-before-close');
        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'Asia/Dushanbe'));
        $this->postJson('/api/kpi/results/close', ['month' => '2026-11', 'user_id' => $seller->id])
            ->assertOk()->assertJsonPath('data.sale.count', 1);
        $property->moderation_status = 'approved';
        $service->record($property, 'shared-reopened');
        $this->getJson('/api/kpi/results?month=2026-11&user_id='.$seller->id)->assertOk()
            ->assertJsonPath('rows.0.sale.count', 1)->assertJsonPath('rows.0.sale.shared_sales_count', 0)
            ->assertJsonPath('rows.0.closed', true);
        $this->postJson('/api/kpi/results/adjust', ['month' => '2026-11', 'user_id' => $seller->id, 'preview' => true])
            ->assertOk()->assertJsonPath('data.before.sale.count', 1)->assertJsonPath('data.after.sale.count', 0);
    }

    public function test_sale_credit_migration_can_roll_back_and_old_ledger_keeps_both_shares(): void
    {
        $seller = $this->user('agent', 1);
        $property = $this->property(['sale_user_id' => $seller->id]);
        $service = app(ResultFactService::class);
        $service->record($property, 'before-rollback');
        $migration = require database_path('migrations/2026_11_26_120000_add_sale_credits_to_kpi_result_facts.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('kpi_result_facts', 'sale_credits'));
        $migration->up();
        $facts = $service->forPeriod('2026-11-01', '2026-11-30');
        $this->assertEquals([1.0], $facts->pluck('sale_credit')->all());
        $this->assertDatabaseCount('kpi_result_facts', 1);
    }

    public function test_month_boundaries_match_for_legacy_and_ledger_in_each_storage_timezone(): void
    {
        $facts = app(ResultFactService::class);
        foreach (['UTC', 'Asia/Dushanbe'] as $timezone) {
            config(['app.timezone' => $timezone]);
            DB::table('kpi_result_facts')->delete();
            DB::table('properties')->delete();
            foreach (['2026-10-31 23:59:59', '2026-11-01 00:00:00', '2026-11-30 23:59:59', '2026-12-01 00:00:00'] as $localDate) {
                $this->property(['sold_at' => Carbon::parse($localDate, 'Asia/Dushanbe')->setTimezone($timezone)->toDateTimeString()]);
            }
            $legacyIds = $facts->forPeriod('2026-11-01', '2026-11-30')->pluck('property_id')->all();
            $this->assertCount(2, $legacyIds, $timezone);
            foreach (Property::all() as $property) {
                $facts->record($property, $timezone.'-'.$property->id);
            }
            $ledgerIds = $facts->forPeriod('2026-11-01', '2026-11-30')->pluck('property_id')->all();
            $this->assertSame($legacyIds, $ledgerIds, $timezone);
        }
    }

    public function test_hidden_branches_do_not_reappear_through_historical_facts(): void
    {
        Schema::table('branches', fn (Blueprint $t) => $t->boolean('is_hidden')->default(false));
        $property = $this->property();
        app(ResultFactService::class)->record($property, 'hidden-branch');
        DB::table('branches')->where('id', 1)->update(['is_hidden' => true]);
        $this->getJson('/api/kpi/results?month=2026-11')->assertOk()->assertJsonCount(0, 'rows');
        $this->assertDatabaseCount('kpi_result_facts', 1);
    }

    public function test_rop_can_verify_only_assigned_group_and_revocation_closes_access(): void
    {
        (require database_path('migrations/2026_09_08_120000_create_rop_group_access.php'))->up();
        $rop = $this->user('rop', 1);
        $rop->supervisedGroups()->attach(1);
        $other = $this->user('agent', 2);
        $this->property();
        $this->property(['agent_id' => $other->id, 'sale_user_id' => $other->id, 'branch_group_id' => 2]);
        $rule = $this->program();
        $preview = $this->postJson('/api/motivation/recalculate', ['rule_id' => $rule->id, 'preview' => true])->assertOk()->json('data');
        $this->postJson('/api/motivation/recalculate', ['rule_id' => $rule->id, 'preview_token' => $preview['preview_token']])->assertOk();
        $own = MotivationAchievement::where('user_id', $this->agent->id)->sole();
        $foreign = MotivationAchievement::where('user_id', $other->id)->sole();
        Sanctum::actingAs($rop->fresh());
        $this->postJson('/api/kpi/results/goals', $this->goal())->assertCreated();
        $this->postJson('/api/kpi/results/goals', $this->goal(['user_id' => $other->id]))->assertForbidden();
        $this->getJson('/api/kpi/results?month=2026-11')->assertOk()->assertJsonPath('totals.sales_count', 1);
        $this->getJson('/api/motivation/achievements')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own->id);
        $this->postJson('/api/motivation/achievements/'.$own->id.'/transition', ['action' => 'verify', 'expected_version' => 1])->assertOk();
        $this->postJson('/api/motivation/achievements/'.$foreign->id.'/transition', ['action' => 'verify', 'expected_version' => 1])->assertForbidden();
        $this->postJson('/api/motivation/achievements/'.$own->id.'/transition', ['action' => 'approve', 'expected_version' => 2])->assertForbidden();
        $rop->supervisedGroups()->detach();
        Sanctum::actingAs($rop->fresh());
        $this->getJson('/api/motivation/achievements/'.$own->id.'/history')->assertForbidden();
    }

    public function test_own_plan_view_includes_applied_group_template_but_never_foreign_template(): void
    {
        $groupGoal = $this->goal(['branch_group_id' => 1]);
        unset($groupGoal['user_id']);
        $this->postJson('/api/kpi/results/goals', $groupGoal)->assertCreated();
        $this->postJson('/api/kpi/results/goals', array_replace($groupGoal, ['branch_group_id' => 2]))->assertCreated();
        Sanctum::actingAs($this->agent);
        $this->getJson('/api/kpi/results/goals?month=2026-11')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.branch_group_id', 1);
        $this->postJson('/api/kpi/results/goals', $groupGoal)->assertForbidden();
    }

    public function test_own_result_report_applies_group_goal_without_exposing_other_employees(): void
    {
        $other = $this->user('agent', 2);
        $goal = $this->goal(['branch_group_id' => 1, 'mode' => 'count', 'count_target' => 2]);
        unset($goal['user_id']);
        $goalId = $this->postJson('/api/kpi/results/goals', $goal)->assertCreated()->json('data.id');
        $this->postJson('/api/kpi/results/goals', array_replace($goal, ['branch_group_id' => 2, 'count_target' => 5]))->assertCreated();
        $this->property();

        // A personal report reader does not need access to group plan administration.
        $readerRole = Role::create(['name' => 'Personal report reader', 'slug' => 'personal-report-reader']);
        $readerRole->forceFill(['permissions' => ['kpi.reports.view', 'kpi.reports.scope.own']])->save();
        foreach ([$this->agent->role_id, $readerRole->id] as $roleId) {
            $this->agent->forceFill(['role_id' => $roleId])->save();
            Sanctum::actingAs($this->agent->fresh());
            $this->getJson('/api/kpi/results?month=2026-11')->assertOk()
                ->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.user_id', $this->agent->id)
                ->assertJsonPath('rows.0.sale.goal.id', $goalId)
                ->assertJsonPath('rows.0.sale.goal.scope_key', 'group:1')
                ->assertJsonPath('rows.0.sale.count', 1)
                ->assertJsonPath('rows.0.sale.progress_percent', 50)
                ->assertJsonPath('rows.0.sale.remaining_count', 1);
            $this->getJson('/api/kpi/results?month=2026-11&user_id='.$other->id)
                ->assertOk()->assertJsonCount(0, 'rows');
        }
        $this->getJson('/api/kpi/results/goals?month=2026-11')->assertForbidden();
    }

    public function test_branch_director_can_publish_branch_program_but_not_global_or_foreign_branch(): void
    {
        $director = $this->user('branch_director', 1);
        DB::table('branches')->insert(['id' => 2, 'name' => 'Другой филиал']);
        Sanctum::actingAs($director);
        $program = ['scope' => 'agent', 'metric_key' => 'result_goal', 'threshold_value' => 1, 'reward_type' => 'gift',
            'name' => 'Цель филиала', 'period_type' => 'month', 'date_from' => '2026-12-01', 'date_to' => '2026-12-31',
            'branch_id' => 1, 'condition' => ['source' => 'independent', 'kind' => 'sale', 'mode' => 'count', 'count_target' => 3, 'currency' => 'TJS']];
        $id = $this->postJson('/api/motivation/rules', $program)->assertCreated()->assertJsonPath('data.branch_id', 1)->json('data.id');
        $this->patchJson('/api/motivation/rules/'.$id, ['is_active' => false, 'expected_version' => 1])->assertOk();
        $this->postJson('/api/motivation/rules', array_replace($program, ['branch_id' => 2]))->assertForbidden();
        $this->postJson('/api/motivation/rules', array_replace($program, ['branch_id' => null]))->assertForbidden();
    }

    public function test_earned_linked_goal_is_frozen_when_employee_moves_groups(): void
    {
        $goal = $this->goal(['branch_group_id' => 1, 'mode' => 'count', 'count_target' => 1]);
        unset($goal['user_id']);
        $this->postJson('/api/kpi/results/goals', $goal)->assertCreated();
        $this->postJson('/api/kpi/results/goals', array_replace($goal, ['branch_group_id' => 2, 'count_target' => 5]))->assertCreated();
        $property = $this->property();
        app(ResultFactService::class)->record($property, 'before-transfer');
        $rule = $this->program();
        $rule->condition = ['source' => 'kpi_goal', 'kind' => 'sale', 'mode' => 'count', 'currency' => 'TJS'];
        $rule->save();
        $preview = $this->postJson('/api/motivation/recalculate', ['rule_id' => $rule->id, 'preview' => true])->assertOk()->json('data');
        $this->postJson('/api/motivation/recalculate', ['rule_id' => $rule->id, 'preview_token' => $preview['preview_token']])->assertOk();
        $award = MotivationAchievement::sole();
        $this->agent->forceFill(['branch_group_id' => 2])->save();
        $this->postJson('/api/motivation/recalculate', ['rule_id' => $rule->id, 'preview' => true])->assertOk()->assertJsonCount(0, 'data.changes');
        $this->postJson('/api/motivation/achievements/'.$award->id.'/transition', ['action' => 'verify', 'expected_version' => 1])->assertOk();
        $this->assertEquals(1, $award->fresh()->meta['eligibility']['condition']['count_target']);
        $this->assertEquals(1, $award->fresh()->meta['scope']['branch_group_id']);
    }

    public function test_managers_can_revise_current_sales_but_not_past_sales_or_current_rentals(): void
    {
        $this->postJson('/api/kpi/results/goals', $this->goal())->assertCreated()->assertJsonPath('data.version', 1);
        $this->postJson('/api/kpi/results/goals', $this->goal())->assertConflict();
        $this->postJson('/api/kpi/results/goals', $this->goal(['expected_version' => 1, 'count_target' => 5]))
            ->assertCreated()->assertJsonPath('data.version', 2);
        $this->postJson('/api/kpi/results/goals', $this->goal(['expected_version' => 1]))->assertConflict();
        $this->postJson('/api/kpi/results/goals', $this->goal(['month' => '2026-10']))->assertUnprocessable();
        $rental = $this->goal(['kind' => 'rental', 'mode' => 'count']);
        $this->postJson('/api/kpi/results/goals', $rental)->assertCreated();
        $this->postJson('/api/kpi/results/goals', array_replace($rental, ['expected_version' => 1]))->assertUnprocessable();
        $future = $this->goal(['month' => '2026-12']);
        $this->postJson('/api/kpi/results/goals', $future)->assertCreated();
        $this->postJson('/api/kpi/results/goals', array_replace($future, ['expected_version' => 1, 'count_target' => 5]))
            ->assertCreated()->assertJsonPath('data.version', 2);
        $this->assertDatabaseCount('kpi_result_goals', 5);
        Sanctum::actingAs($this->agent);
        $this->postJson('/api/kpi/results/goals', $this->goal(['expected_version' => 2]))->assertForbidden();
        $this->postJson('/api/kpi/results/goals', $this->goal(['month' => '2027-01']))->assertForbidden();
    }

    public function test_rental_bases_and_unknown_fx_are_separate_from_sale_and_commission(): void
    {
        $this->postJson('/api/kpi/results/goals', $this->goal())->assertCreated();
        $this->postJson('/api/kpi/results/goals', $this->goal(['kind' => 'rental', 'mode' => 'amount', 'rental_basis' => 'contract_total']))->assertCreated();
        $this->property();
        $this->property(['moderation_status' => 'rented', 'actual_sale_currency' => 'TJS', 'rental_monthly_amount' => 200, 'rental_contract_amount' => 2400]);
        $this->property(['moderation_status' => 'rented', 'actual_sale_currency' => 'TJS']);
        Sanctum::actingAs($this->agent);
        $row = $this->getJson('/api/kpi/results?month=2026-11')->assertOk()->assertJsonCount(1, 'rows')->json('rows.0');
        $this->assertSame(1, $row['sale']['count']);
        $this->assertSame(1, $row['sale']['missing_amounts']);
        $this->assertSame(2, $row['rental']['count']);
        $this->assertEquals(2400, $row['rental']['amount']);
        $rentalDeal = collect($row['deals'])->firstWhere('kind', 'rental');
        $this->assertEquals(2400, $rentalDeal['kpi_amount']);
        $this->assertSame('TJS', $rentalDeal['kpi_currency']);
        $this->assertSame('contract_total', $rentalDeal['rental_basis']);
        $this->assertTrue($row['rental']['achieved']);
        $this->assertFalse($row['rental']['amount_complete']);
    }

    public function test_fact_events_are_idempotent_and_reopening_preserves_history_and_scope(): void
    {
        $p = $this->property(['deal_fx_rate' => 10]);
        $service = app(ResultFactService::class);
        $service->record($p, 'event-1');
        $service->record($p, 'event-1');
        $this->assertDatabaseCount('kpi_result_facts', 1);
        $this->agent->forceFill(['branch_group_id' => 2])->save();
        $p->actual_sale_price = 2000;
        $service->record($p, 'event-2');
        $this->assertSame(1, (int) $service->currentQuery()->first()->branch_group_id);
        $p->moderation_status = 'approved';
        $service->record($p, 'event-3');
        $this->assertCount(0, $service->forPeriod('2026-11-01', '2026-11-30'));
        $p->moderation_status = 'sold';
        $service->record($p, 'event-4');
        $fact = $service->forPeriod('2026-11-01', '2026-11-30')->sole();
        $this->assertSame(1, (int) $fact->branch_group_id);
        $this->assertSame(20000.0, $service->amount($fact, 'TJS', null));
        $this->assertDatabaseCount('kpi_result_facts', 4);
    }

    public function test_partial_month_program_keeps_issued_status_in_monthly_overview(): void
    {
        $this->property();
        $rule = $this->program();
        $rule->update(['date_to' => '2026-11-10']);
        $award = MotivationAchievement::create([
            'rule_id' => $rule->id, 'user_id' => $this->agent->id, 'company_scope' => false,
            'won_at' => now(), 'period_type' => 'month', 'date_from' => '2026-11-01', 'date_to' => '2026-11-10',
            'snapshot_value' => 1, 'status' => 'issued', 'issued_at' => now(),
        ]);
        foreach ([['2026-11-01', '2026-11-30'], ['2026-11-03', '2026-11-05']] as [$from, $to]) {
            $overview = app(\App\Services\MotivationService::class)->buildOverview($this->agent, 'month', $from, $to);
            $this->assertSame($award->id, $overview['cards'][0]['achievement_id']);
            $this->assertSame('issued', $overview['cards'][0]['status']);
            $this->assertNull($overview['next_reward']);
        }
    }

    public function test_reward_requires_preview_verification_approval_and_idempotent_issue(): void
    {
        $this->property();
        $rule = $this->program();
        $preview = $this->postJson('/api/motivation/recalculate', ['rule_id' => $rule->id, 'preview' => true])->assertOk()->json('data');
        $this->assertDatabaseCount('motivation_achievements', 0);
        $this->postJson('/api/motivation/recalculate', ['rule_id' => $rule->id, 'preview_token' => $preview['preview_token'], 'reason' => 'Проверено'])->assertOk();
        $award = MotivationAchievement::sole();
        $url = '/api/motivation/achievements/'.$award->id.'/transition';
        $this->postJson($url, ['action' => 'approve', 'expected_version' => 1])->assertConflict();
        $this->postJson($url, ['action' => 'verify', 'expected_version' => 1])->assertOk();
        $this->postJson($url, ['action' => 'approve', 'expected_version' => 2])->assertUnprocessable();
        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'Asia/Dushanbe'));
        $this->postJson($url, ['action' => 'approve', 'expected_version' => 2])->assertOk();
        $issue = ['action' => 'issue', 'expected_version' => 3, 'issued_at' => now()->toIso8601String(), 'method' => 'trip', 'proof' => 'Билет № 0123', 'idempotency_key' => '631fa1f3-1622-4efb-a0cb-8707a4be5430'];
        $this->postJson($url, $issue)->assertOk()->assertJsonPath('data.status', 'issued');
        $this->postJson($url, $issue)->assertOk();
        $this->postJson($url, array_replace($issue, ['idempotency_key' => '631fa1f3-1622-4efb-a0cb-8707a4be5431']))->assertConflict();
        $this->assertDatabaseCount('motivation_reward_issues', 1);
        DB::table('properties')->update(['moderation_status' => 'approved']);
        $preview = $this->postJson('/api/motivation/recalculate', ['rule_id' => $rule->id, 'preview' => true])->assertOk()->json('data');
        $this->assertSame('issued_review', $preview['changes'][0]['action']);
        $this->postJson('/api/motivation/recalculate', ['rule_id' => $rule->id, 'preview_token' => $preview['preview_token']])->assertOk();
        $this->assertSame('issued', $award->fresh()->status);
        $this->assertTrue($award->fresh()->meta['review_required']);
        $version = $award->fresh()->meta['version'];
        $this->postJson($url, ['action' => 'resolve_review', 'expected_version' => $version])->assertUnprocessable();
        $this->postJson($url, ['action' => 'resolve_review', 'expected_version' => $version, 'reason' => 'Обратная сделка проверена. Выдача остаётся в истории.'])->assertOk();
        $this->assertSame('issued', $award->fresh()->status);
        $this->assertFalse($award->fresh()->meta['review_required']);
        $this->postJson('/api/motivation/recalculate', ['rule_id' => $rule->id, 'preview' => true])->assertOk()->assertJsonCount(0, 'data.changes');
        $this->assertDatabaseCount('motivation_reward_issues', 1);
    }

    public function test_amount_program_rejects_preview_when_facts_change_and_manage_is_not_approval(): void
    {
        $this->property();
        $rule = $this->program();
        $token = $this->postJson('/api/motivation/recalculate', ['rule_id' => $rule->id, 'preview' => true])->assertOk()->json('data.preview_token');
        DB::table('properties')->update(['moderation_status' => 'approved']);
        $this->postJson('/api/motivation/recalculate', ['rule_id' => $rule->id, 'preview_token' => $token])->assertConflict();
        $this->assertDatabaseCount('motivation_achievements', 0);
    }

    public function test_cash_program_can_link_individual_kpi_without_inventing_a_shared_target(): void
    {
        $payload = [
            'scope' => 'agent', 'metric_key' => 'result_goal', 'threshold_value' => 1,
            'reward_type' => 'cash', 'name' => 'Премия по личному плану', 'period_type' => 'month',
            'date_from' => '2026-12-01', 'date_to' => '2026-12-31', 'is_active' => true,
            'condition' => ['source' => 'kpi_goal', 'kind' => 'sale', 'mode' => 'count_or_amount', 'currency' => 'TJS'],
            'reward_amount' => 500, 'reward_currency' => 'TJS',
        ];
        $id = $this->postJson('/api/motivation/rules', $payload)->assertCreated()->json('data.id');
        $this->postJson('/api/motivation/rules', array_replace($payload, ['name' => 'Вторая независимая премия']))->assertCreated();
        $this->patchJson('/api/motivation/rules/'.$id, ['is_active' => false, 'expected_version' => 1])->assertOk();
        $this->patchJson('/api/motivation/rules/'.$id, ['is_active' => true, 'expected_version' => 1])->assertConflict();
        $this->postJson('/api/motivation/rules', array_replace($payload, ['date_from' => '2026-12-02']))->assertUnprocessable();
    }

    public function test_participant_income_scope_and_leaders_are_frozen_and_migration_preserves_existing_facts(): void
    {
        (require database_path('migrations/2026_09_08_120000_create_rop_group_access.php'))->up();
        Schema::create('property_agent_sales', function (Blueprint $t) {
            $t->unsignedBigInteger('property_id');
            $t->unsignedBigInteger('agent_id');
        });
        $helper = $this->user('agent', 2);
        $rop = $this->user('rop', 1);
        $rop->supervisedGroups()->attach(1);
        $property = $this->property();
        DB::table('property_agent_sales')->insert(['property_id' => $property->id, 'agent_id' => $helper->id]);
        app(ResultFactService::class)->record($property, 'before-migration');
        $original = DB::table('kpi_result_facts')->get()->toJson();
        (require database_path('migrations/2026_12_12_130000_preserve_deal_organization.php'))->up();
        $this->assertSame($original, DB::table('kpi_result_facts')->get()->toJson());
        $this->agent->update(['branch_group_id' => 2]);
        $helper->update(['branch_group_id' => 1]);
        $service = app(\App\Services\DealOrganization::class);
        foreach ([$this->agent->id => 1, $helper->id => 2] as $id => $expected) {
            $expression = $service->expression('branch_group_id', (string) $id);
            $this->assertEquals($expected, DB::table('properties')->where('id', $property->id)->selectRaw($expression.' as scope')->value('scope'));
        }
        // A newly entered backdated sale also restores the previous ROP assignment.
        $rop->supervisedGroups()->detach();
        DB::table('group_access_audit_logs')->insert([
            'event' => 'rop_groups_replaced', 'subject_type' => 'user', 'subject_id' => $rop->id,
            'actor_id' => $this->admin->id, 'old_values' => json_encode(['group_ids' => [1]]),
            'new_values' => json_encode(['group_ids' => []]), 'created_at' => '2026-11-15 12:00:00',
        ]);
        $this->assertSame([$rop->id], $service->leadersAt(1, \Carbon\CarbonImmutable::parse('2026-11-10', config('app.timezone'))));
        $this->assertSame([], $service->leadersAt(1, \Carbon\CarbonImmutable::parse('2026-11-20', config('app.timezone'))));
    }

    public function test_backdated_sales_keep_sale_date_group_and_rop_after_transfer(): void
    {
        (require database_path('migrations/2026_09_08_120000_create_rop_group_access.php'))->up();
        (require database_path('migrations/2026_12_12_130000_preserve_deal_organization.php'))->up();
        $rop = $this->user('rop', 1);
        $rop->supervisedGroups()->attach(1);
        $this->agent->update(['branch_group_id' => 2]);
        DB::table('group_access_audit_logs')->insert([
            'event' => 'employee_group_transferred', 'subject_type' => 'user', 'subject_id' => $this->agent->id,
            'actor_id' => $this->admin->id, 'old_values' => json_encode(['branch_id' => 1, 'branch_group_id' => 1]),
            'new_values' => json_encode(['branch_id' => 1, 'branch_group_id' => 2]), 'created_at' => '2026-11-15 12:00:00',
        ]);
        Carbon::setTestNow(Carbon::parse('2026-11-20 12:00:00', config('app.timezone')));
        $before = $this->property(['sold_at' => '2026-11-10 12:00:00']);
        $after = $this->property(['sold_at' => '2026-11-18 12:00:00']);
        $facts = app(ResultFactService::class);
        $facts->record($before, 'backdated-before');
        $facts->record($after, 'backdated-after');
        $this->assertEquals(1, $facts->currentQuery()->where('property_id', $before->id)->value('branch_group_id'));
        $this->assertEquals(2, $facts->currentQuery()->where('property_id', $after->id)->value('branch_group_id'));
        $this->assertSame([$rop->id], json_decode(DB::table('property_deal_organizations')->where('property_id', $before->id)->value('rop_ids'), true));
        $rop->supervisedGroups()->detach();
        $before->actual_sale_price = 2000;
        $facts->record($before, 'financial-correction');
        $this->assertSame([$rop->id], json_decode(DB::table('property_deal_organizations')->where('property_id', $before->id)->value('rop_ids'), true));
        $report = app(\App\Services\Kpi\ResultReportService::class);
        foreach ([1, 2] as $group) {
            $this->assertEquals(1, $report->report($this->admin, ['month' => '2026-11', 'branch_group_id' => $group])['rows']->sum('sale.count'));
            $request = new \Illuminate\Http\Request(['branch_group_id' => $group]);
            $request->setUserResolver(fn () => $this->admin);
            $query = Property::query();
            app(\App\Services\PropertyReportQuery::class)->applyBranchAccessFilter($request, $query,
                reportOwnerExpression: app(\App\Services\SalesAttributionService::class)->primarySellerExpression(), currentEmployeeScope: true);
            $this->assertSame([$group === 1 ? $before->id : $after->id], $query->pluck('id')->all());
        }
        // Explicit date correction re-resolves attribution rather than freezing the wrong date.
        $before->sold_at = '2026-11-19 12:00:00';
        $facts->record($before, 'date-correction');
        $this->assertEquals(2, $facts->currentQuery()->where('property_id', $before->id)->value('branch_group_id'));
    }

    public function test_general_report_preserves_historical_group_and_closed_snapshots_after_transfer(): void
    {
        (require database_path('migrations/2026_09_08_120000_create_rop_group_access.php'))->up();
        $rop = $this->user('rop', 2);
        $rop->supervisedGroups()->attach(2);
        $property = $this->property(['company_commission_amount' => 150, 'company_commission_currency' => 'TJS']);
        app(ResultFactService::class)->record($property, 'before-transfer');
        $service = app(\App\Services\Kpi\ResultReportService::class);
        $filters = ['month' => '2026-11', 'user_id' => $this->agent->id, 'current_employee_scope' => true];
        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'Asia/Dushanbe'));
        $service->close($this->admin, '2026-11', $this->agent->id);
        $factsBefore = DB::table('kpi_result_facts')->get()->toJson();
        $periodsBefore = DB::table('kpi_result_periods')->get()->toJson();
        $this->agent->update(['branch_group_id' => 2]);
        $this->assertSame(0, $service->report($rop, $filters)['rows']->sum('sale.count'));
        $row = $service->report($this->admin, $filters + ['branch_group_id' => 1])['rows']->sole();
        $this->assertSame(1, $row['branch_group_id']);
        $this->assertSame('Группа 1', $row['branch_group_name']);
        $this->assertTrue($row['closed']);
        $this->assertSame(1, $row['sale']['count']);
        $this->assertEquals(150, $row['sale']['amount']);
        $this->assertSame(0, $service->report($this->admin, $filters + ['branch_group_id' => 2])['rows']->sum('sale.count'));
        // Dedicated financial history keeps the original period and access rules.
        $historical = $service->report($this->admin, ['month' => '2026-11', 'user_id' => $this->agent->id])['rows']->sole();
        $this->assertSame(1, $historical['branch_group_id']);
        $this->assertCount(0, $service->report($rop, ['month' => '2026-11', 'user_id' => $this->agent->id])['rows']->filter(fn ($r) => $r['sale']['count'] > 0));
        $this->assertSame($factsBefore, DB::table('kpi_result_facts')->get()->toJson());
        $this->assertSame($periodsBefore, DB::table('kpi_result_periods')->get()->toJson());
        $rop->supervisedGroups()->detach();
        $this->assertCount(0, $service->report($rop, $filters)['rows']);
        // Moving out of a hidden source branch must not expose its closed facts.
        Schema::table('branches', fn (Blueprint $t) => $t->boolean('is_hidden')->default(false));
        DB::table('branches')->insert(['id' => 2, 'name' => 'Visible', 'is_hidden' => false]);
        DB::table('branch_groups')->where('id', 2)->update(['branch_id' => 2]);
        $this->agent->update(['branch_id' => 2]);
        DB::table('branches')->where('id', 1)->update(['is_hidden' => true]);
        $row = $service->report($this->admin, $filters)['rows']->sole();
        $this->assertFalse($row['closed']);
        $this->assertSame(0, $row['sale']['count']);
    }

    public function test_closed_result_is_immutable_until_reviewed_correction_with_history(): void
    {
        $this->postJson('/api/kpi/results/goals', $this->goal())->assertCreated();
        $property = $this->property(['actual_sale_currency' => 'TJS']);
        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'Asia/Dushanbe'));
        $this->postJson('/api/kpi/results/close', ['month' => '2026-11', 'user_id' => $this->agent->id])->assertOk();
        DB::table('properties')->where('id', $property->id)->update(['actual_sale_price' => 2500]);
        $this->getJson('/api/kpi/results?month=2026-11&user_id='.$this->agent->id)->assertOk()->assertJsonPath('rows.0.sale.amount', 1000)->assertJsonPath('rows.0.closed', true);
        $data = ['month' => '2026-11', 'user_id' => $this->agent->id, 'preview' => true];
        $preview = $this->postJson('/api/kpi/results/adjust', $data)->assertOk()->assertJsonPath('data.after.sale.amount', 2500)->json('data');
        $this->postJson('/api/kpi/results/adjust', array_replace($data, ['preview' => false, 'preview_token' => $preview['preview_token'], 'reason' => 'Исправлена цена договора']))->assertOk();
        $this->getJson('/api/kpi/results?month=2026-11&user_id='.$this->agent->id)->assertOk()->assertJsonPath('rows.0.sale.amount', 2500)->assertJsonPath('rows.0.period_version', 2);
        $this->assertDatabaseCount('kpi_result_period_revisions', 1);
        $this->postJson('/api/kpi/results/adjust', array_replace($data, ['preview' => false, 'preview_token' => $preview['preview_token'], 'reason' => 'Повтор']))->assertConflict();
        Sanctum::actingAs($this->agent);
        $this->postJson('/api/kpi/results/adjust', $data)->assertForbidden();
    }

    public function test_foreign_group_and_approval_permissions_are_enforced_on_server(): void
    {
        $this->property();
        $rule = $this->program();
        $preview = $this->postJson('/api/motivation/recalculate', ['rule_id' => $rule->id, 'preview' => true])->json('data');
        $this->postJson('/api/motivation/recalculate', ['rule_id' => $rule->id, 'preview_token' => $preview['preview_token']])->assertOk();
        $award = MotivationAchievement::sole();
        $operator = $this->user('custom_kpi', 2);
        $operator->role->forceFill(['permissions' => [
            'motivation.manage', 'motivation.verify', 'motivation.approve', 'motivation.achievements.view',
            'motivation.achievements.scope.group', 'kpi.reports.view', 'kpi.reports.scope.group',
        ]])->save();
        Sanctum::actingAs($operator->fresh());
        $this->getJson('/api/motivation/achievements')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/motivation/achievements/'.$award->id.'/transition', ['action' => 'verify', 'expected_version' => 1])->assertForbidden();
        $this->getJson('/api/kpi/results?month=2026-11&user_id='.$this->agent->id)->assertOk()->assertJsonCount(0, 'rows');
        $operator->forceFill(['branch_group_id' => 1])->save();
        $operator->role->forceFill(['permissions' => [
            'motivation.manage', 'motivation.achievements.view', 'motivation.achievements.scope.all',
        ]])->save();
        Sanctum::actingAs($operator->fresh());
        $this->postJson('/api/motivation/achievements/'.$award->id.'/transition', ['action' => 'approve', 'expected_version' => 1])->assertForbidden();
    }

    private function planningDraft(array $payload, string $type = 'goal', int $step = 2): array
    {
        return $this->postJson('/api/kpi/planning/drafts', ['type' => $type, 'payload' => $payload, 'step' => $step, 'revision' => 0])
            ->assertCreated()->json('data');
    }

    private function planningPreview(array $draft): array
    {
        return $this->postJson('/api/kpi/planning/drafts/'.$draft['id'].'/preview', ['revision' => $draft['revision']])->assertOk()->json('data');
    }

    private function planningProgram(array $changes = []): array
    {
        return array_replace([
            'audience' => 'group', 'branch_group_id' => 1, 'scope' => 'agent', 'metric_key' => 'result_goal',
            'threshold_value' => 1, 'name' => 'Премия', 'reward_type' => 'cash', 'reward_amount' => 500, 'reward_currency' => 'TJS',
            'period_type' => 'month', 'date_from' => '2026-12-01', 'date_to' => '2026-12-31', 'is_active' => true,
            'condition' => ['source' => 'kpi_goal', 'kind' => 'sale', 'mode' => 'count_or_amount', 'currency' => 'TJS'],
        ], $changes);
    }

    public function test_planning_partial_drafts_are_shared_only_with_managers_and_never_applied_to_results(): void
    {
        $draft = $this->planningDraft(['month' => '2026-12', 'user_id' => $this->agent->id, 'kind' => 'sale', 'mode' => 'amount', 'currency' => 'USD']);
        $this->getJson('/api/kpi/planning/roster?month=2026-12')->assertOk()->assertJsonPath('data.counts.sale.draft', 1);
        $this->getJson('/api/kpi/results/goals?month=2026-12')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/kpi/planning/drafts/'.$draft['id'].'/preview', ['revision' => 1])->assertUnprocessable()->assertJsonStructure(['details' => ['errors' => ['amount_target']]]);
        Sanctum::actingAs($this->agent);
        $this->getJson('/api/kpi/planning/drafts?type=goal')->assertForbidden();
        $this->getJson('/api/kpi/planning/roster?month=2026-12')->assertForbidden();
        $this->postJson('/api/kpi/planning/drafts/'.$draft['id'].'/preview', ['revision' => 1])->assertForbidden();
        $this->assertDatabaseCount('kpi_result_goals', 0);
    }

    public function test_planning_group_review_excludes_personal_goals_and_new_members_inherit(): void
    {
        $other = $this->user('agent', 1);
        $this->postJson('/api/kpi/results/goals', $this->goal(['month' => '2026-12']))->assertCreated();
        $payload = $this->goal(['month' => '2026-12', 'branch_group_id' => 1]);
        unset($payload['user_id']);
        $draft = $this->planningDraft($payload);
        $preview = $this->planningPreview($draft);
        $this->assertSame([$this->agent->id], array_column($preview['excluded'], 'user_id'));
        $this->assertSame([$other->id], array_column($preview['recipients'], 'user_id'));
        $this->postJson('/api/kpi/planning/drafts/'.$draft['id'].'/publish', ['revision' => 1, 'preview_token' => $preview['preview_token']])->assertCreated();
        $new = $this->user('agent', 1);
        $service = app(\App\Services\Kpi\ResultGoalService::class);
        $this->assertSame($this->agent->id, $service->resolve($this->agent->id, 1, '2026-12', 'sale')['user_id']);
        $this->assertNull($service->resolve($new->id, 1, '2026-12', 'sale')['user_id']);
        $this->assertDatabaseMissing('kpi_planning_drafts', ['id' => $draft['id']]);
    }

    public function test_planning_publication_rechecks_membership_and_does_not_silently_overwrite(): void
    {
        $payload = $this->goal(['month' => '2026-12', 'branch_group_id' => 1]);
        unset($payload['user_id']);
        $draft = $this->planningDraft($payload);
        $preview = $this->planningPreview($draft);
        $this->user('agent', 1);
        $this->postJson('/api/kpi/planning/drafts/'.$draft['id'].'/publish', ['revision' => 1, 'preview_token' => $preview['preview_token']])
            ->assertConflict()->assertJsonPath('code', 'PUBLICATION_PREVIEW_CHANGED');
        $this->assertDatabaseCount('kpi_result_goals', 0);
        $this->postJson('/api/kpi/results/goals', $payload)->assertCreated();
        $this->postJson('/api/kpi/planning/drafts/'.$draft['id'].'/preview', ['revision' => 1])
            ->assertConflict()->assertJsonPath('code', 'KPI_GOAL_VERSION_CONFLICT')->assertJsonPath('current.version', 1);
        $this->assertDatabaseHas('kpi_planning_drafts', ['id' => $draft['id'], 'revision' => 1]);
    }

    public function test_planning_draft_revision_collision_preserves_the_other_edit(): void
    {
        $payload = $this->goal(['month' => '2026-12']);
        $draft = $this->planningDraft($payload);
        $payload['count_target'] = 9;
        $request = ['type' => 'goal', 'payload' => $payload, 'step' => 2, 'revision' => 1];
        $this->putJson('/api/kpi/planning/drafts/'.$draft['id'], $request)->assertOk()->assertJsonPath('data.revision', 2);
        $request['payload']['count_target'] = 10;
        $this->putJson('/api/kpi/planning/drafts/'.$draft['id'], $request)->assertConflict()->assertJsonPath('current.payload.count_target', 9);
        $this->postJson('/api/kpi/planning/drafts', $request)->assertConflict()->assertJsonPath('code', 'DRAFT_ALREADY_EXISTS');
    }

    public function test_planning_copy_month_creates_only_drafts_and_preserves_destination_goals_and_drafts(): void
    {
        $sale = $this->goal();
        $rental = $this->goal(['kind' => 'rental', 'rental_basis' => 'contract_total']);
        $this->postJson('/api/kpi/results/goals', $sale)->assertCreated();
        $this->postJson('/api/kpi/results/goals', $rental)->assertCreated();
        $this->postJson('/api/kpi/results/goals', array_replace($sale, ['month' => '2026-12', 'count_target' => 7]))->assertCreated();
        $this->postJson('/api/kpi/planning/copy-month', ['from' => '2026-11', 'to' => '2026-12', 'branch_group_id' => 1])
            ->assertOk()->assertJsonCount(1, 'data.created_ids')->assertJsonCount(1, 'data.skipped');
        $this->assertDatabaseCount('kpi_result_goals', 3);
        $this->assertDatabaseCount('kpi_planning_drafts', 1);
        $this->postJson('/api/kpi/planning/copy-month', ['from' => '2026-11', 'to' => '2026-12', 'branch_group_id' => 1])
            ->assertOk()->assertJsonCount(0, 'data.created_ids')->assertJsonCount(2, 'data.skipped');
        $this->assertSame('contract_total', \App\Models\KpiPlanningDraft::sole()->payload['rental_basis']);
    }

    public function test_planning_motivation_readiness_counts_only_published_goals_and_warns_additive_rewards(): void
    {
        $draftAgent = $this->user('agent', 1);
        $missingAgent = $this->user('agent', 1);
        $this->postJson('/api/kpi/results/goals', $this->goal(['month' => '2026-12']))->assertCreated();
        $this->planningDraft($this->goal(['month' => '2026-12', 'user_id' => $draftAgent->id]));
        $program = $this->planningProgram();
        $existing = $program;
        unset($existing['audience']);
        $this->postJson('/api/motivation/rules', $existing)->assertCreated();
        $draft = $this->planningDraft($program, 'program', 3);
        $preview = $this->planningPreview($draft);
        $this->assertCount(1, $preview['ready']);
        $this->assertCount(2, $preview['waiting']);
        $this->assertSame(['draft', 'no_goal'], array_column($preview['waiting'], 'status'));
        $this->assertEquals(1500, $preview['potential_amount']);
        $this->assertCount(1, $preview['overlaps']);
        $this->assertEquals(1000, $preview['combined_rewards'][0]['totals']['TJS']);
        $this->assertDatabaseCount('motivation_rules', 1);
        $this->assertDatabaseCount('motivation_achievements', 0);
        $this->postJson('/api/kpi/planning/drafts/'.$draft['id'].'/publish', ['revision' => 1, 'preview_token' => $preview['preview_token']])->assertCreated();
        $this->assertDatabaseCount('motivation_rules', 2);
        $this->assertDatabaseCount('motivation_achievements', 0);
    }

    public function test_planning_program_draft_never_enters_scheduler_and_retains_trip_fields(): void
    {
        $data = $this->planningProgram(['name' => 'Поездка', 'reward_type' => 'trip_tashkent', 'reward_amount' => null, 'reward_currency' => null,
            'ui_meta' => ['reward_details' => ['title' => 'Ташкент', 'included' => 'Дорога и проживание', 'arrangement' => 'Даты согласуем после подведения итогов']]]);
        $draft = $this->planningDraft($data, 'program', 3);
        $this->getJson('/api/motivation/rules')->assertOk()->assertJsonCount(0, 'data');
        app(\App\Services\Kpi\MotivationRecalculation::class)->run(['preview' => true], null);
        $this->assertDatabaseCount('motivation_achievements', 0);
        $preview = $this->planningPreview($draft);
        $this->postJson('/api/kpi/planning/drafts/'.$draft['id'].'/publish', ['revision' => 1, 'preview_token' => $preview['preview_token']])
            ->assertCreated()->assertJsonPath('data.published.ui_meta.reward_details.included', 'Дорога и проживание');
        $overview = app(\App\Services\MotivationService::class)->buildOverview($this->agent, 'month', '2026-12-01', '2026-12-31');
        $this->assertCount(1, $overview['cards']);
        $this->assertSame('no_plan', $overview['cards'][0]['progress']['status']);
        $this->assertFalse($overview['cards'][0]['progress']['eligible']);
        $this->assertSame('Руководитель ещё не назначил цель KPI на этот период.', $overview['cards'][0]['message_preview']);
        $this->assertSame('Дорога и проживание', $overview['cards'][0]['ui_meta']['reward_details']['included']);
    }

    public function test_planning_rop_empty_groups_foreign_drafts_and_revocation(): void
    {
        (require database_path('migrations/2026_09_08_120000_create_rop_group_access.php'))->up();
        $rop = $this->user('rop', 1);
        $rop->supervisedGroups()->attach([1, 2]);
        Sanctum::actingAs($rop->fresh());
        $this->getJson('/api/kpi/planning/catalog?type=goal')->assertOk()->assertJsonCount(2, 'data.groups');
        $draft = $this->planningDraft($this->goal(['month' => '2026-12']));
        $preview = $this->planningPreview($draft);
        $rop->supervisedGroups()->detach(1);
        Sanctum::actingAs($rop->fresh());
        $this->getJson('/api/kpi/planning/drafts?type=goal')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/kpi/planning/drafts/'.$draft['id'].'/publish', ['revision' => 1, 'preview_token' => $preview['preview_token']])->assertForbidden();
        $this->assertDatabaseCount('kpi_result_goals', 0);
    }

    public function test_planning_started_program_and_current_rental_goal_are_immutable(): void
    {
        $this->postJson('/api/kpi/results/goals', $this->goal(['kind' => 'rental', 'mode' => 'count']))->assertCreated();
        $draft = $this->planningDraft($this->goal(['kind' => 'rental', 'mode' => 'count', 'expected_version' => 1]));
        $this->postJson('/api/kpi/planning/drafts/'.$draft['id'].'/preview', ['revision' => 1])->assertUnprocessable();
        $program = $this->program();
        $payload = $this->planningProgram(['expected_version' => $program->version]);
        $draft = $this->postJson('/api/kpi/planning/drafts', ['type' => 'program', 'payload' => $payload, 'entity_id' => $program->id, 'step' => 4, 'revision' => 0])->assertCreated()->json('data');
        $this->postJson('/api/kpi/planning/drafts/'.$draft['id'].'/preview', ['revision' => 1])->assertUnprocessable();
        $this->assertDatabaseCount('motivation_rules', 1);
    }

    public function test_planning_readiness_uses_requested_kind_and_preserves_currency_totals(): void
    {
        $this->postJson('/api/kpi/results/goals', $this->goal(['month' => '2026-12']))->assertCreated();
        $this->getJson('/api/kpi/planning/readiness?audience=group&branch_group_id=1&month=2026-12&kind=sale')->assertOk()->assertJsonPath('data.ready', 1);
        $this->getJson('/api/kpi/planning/readiness?audience=group&branch_group_id=1&month=2026-12&kind=rental')->assertOk()->assertJsonPath('data.waiting', 1);
        $usd = $this->planningProgram(['reward_currency' => 'USD', 'reward_amount' => 100]);
        unset($usd['audience']);
        $this->postJson('/api/motivation/rules', $usd)->assertCreated();
        $draft = $this->planningDraft($this->planningProgram(), 'program');
        $preview = $this->planningPreview($draft);
        $this->assertEquals(['TJS' => 500, 'USD' => 100], $preview['combined_rewards'][0]['totals']);
        $another = $this->planningProgram();
        unset($another['audience']);
        $this->postJson('/api/motivation/rules', $another)->assertCreated();
        $this->postJson('/api/kpi/planning/drafts/'.$draft['id'].'/publish', ['revision' => 1, 'preview_token' => $preview['preview_token']])->assertConflict()->assertJsonPath('code', 'PUBLICATION_PREVIEW_CHANGED');
        $this->assertDatabaseCount('motivation_rules', 2);
    }

    public function test_planning_director_cannot_access_foreign_audience_or_retarget_foreign_draft(): void
    {
        DB::table('branches')->insert(['id' => 2, 'name' => 'Чужой филиал']);
        DB::table('branch_groups')->insert(['id' => 3, 'branch_id' => 2, 'name' => 'Чужая группа']);
        $foreign = $this->planningDraft($this->planningProgram(['branch_group_id' => 3]), 'program');
        $director = $this->user('branch_director', 1);
        Sanctum::actingAs($director);
        $this->getJson('/api/kpi/planning/drafts?type=program')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/kpi/planning/readiness?audience=branch&branch_id=2&month=2026-12&kind=sale')->assertForbidden();
        $this->getJson('/api/kpi/planning/readiness?audience=company&month=2026-12&kind=sale')->assertForbidden();
        $this->postJson('/api/kpi/planning/copy-month', ['from' => '2026-11', 'to' => '2026-12', 'branch_group_id' => 3])->assertForbidden();
        $this->putJson('/api/kpi/planning/drafts/'.$foreign['id'], ['type' => 'program', 'payload' => $this->planningProgram(), 'step' => 2, 'revision' => 1])->assertForbidden();
        $own = $this->planningDraft($this->planningProgram(['audience' => 'branch', 'branch_id' => 1, 'branch_group_id' => null]), 'program');
        $this->planningPreview($own);
    }

    public function test_current_group_sale_can_be_revised_then_overridden_for_one_employee(): void
    {
        $group = $this->goal(['branch_group_id' => 1, 'mode' => 'count', 'count_target' => 2]);
        unset($group['user_id']);
        $this->postJson('/api/kpi/results/goals', $group)->assertCreated();
        $this->property();
        $other = $this->user('agent', 1);
        (require database_path('migrations/2026_09_08_120000_create_rop_group_access.php'))->up();
        $rop = $this->user('rop', 1);
        DB::table('rop_branch_groups')->insert(['rop_id' => $rop->id, 'branch_group_id' => 1]);
        Sanctum::actingAs($rop);
        $draft = $this->planningDraft(array_replace($group, ['expected_version' => 1, 'count_target' => 4]));
        $preview = $this->planningPreview($draft);
        $this->assertEquals(2, $preview['current']['count_target']);
        $this->assertEquals(4, $preview['condition']['count_target']);
        $this->postJson('/api/kpi/planning/drafts/'.$draft['id'].'/publish', ['revision' => 1, 'preview_token' => $preview['preview_token']])->assertCreated();
        $report = '/api/kpi/results?month=2026-11&user_id='.$this->agent->id;
        $this->getJson($report)->assertOk()->assertJsonPath('rows.0.sale.progress_percent', 25);
        $draft = $this->planningDraft($this->goal(['mode' => 'count', 'count_target' => 5]));
        $preview = $this->planningPreview($draft);
        $this->assertEquals(4, $preview['effective'][0]['goal']['count_target']);
        $this->postJson('/api/kpi/planning/drafts/'.$draft['id'].'/publish', ['revision' => 1, 'preview_token' => $preview['preview_token']])->assertCreated();
        $this->getJson($report)->assertOk()->assertJsonPath('rows.0.sale.count', 1)->assertJsonPath('rows.0.sale.progress_percent', 20);
        $this->getJson('/api/kpi/results?month=2026-11&user_id='.$other->id)->assertOk()->assertJsonPath('rows.0.sale.goal.count_target', 4);
        $this->assertDatabaseHas('kpi_result_goals', ['scope_key' => 'group:1', 'version' => 1, 'count_target' => 2]);
    }

    public function test_planning_private_unassigned_program_resumes_without_becoming_global(): void
    {
        $director = $this->user('branch_director', 1);
        Sanctum::actingAs($director);
        $draft = $this->planningDraft(['name' => 'Начатая программа', 'audience' => 'group'], 'program', 1);
        $this->getJson('/api/kpi/planning/drafts?type=program')->assertOk()->assertJsonPath('data.0.payload.name', 'Начатая программа');
        Sanctum::actingAs($this->admin);
        $this->getJson('/api/kpi/planning/drafts?type=program')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/kpi/planning/drafts/'.$draft['id'].'/preview', ['revision' => 1])->assertForbidden();
        $this->assertDatabaseCount('motivation_rules', 0);
    }

    private function bulkPayload(array $ids, array $changes = []): array
    {
        return array_replace([
            'month' => '2026-12', 'kind' => 'sale', 'mode' => 'count_or_amount', 'currency' => 'TJS',
            'amount_basis' => 'deal_value',
            'rows' => array_map(fn ($id) => ['user_id' => $id, 'expected_version' => 0, 'count_target' => 3, 'amount_target' => '1000000.00'], $ids),
        ], $changes);
    }

    public function test_bulk_goal_preview_is_read_only_and_publication_keeps_individual_values(): void
    {
        $second = $this->user('agent', 1);
        $data = $this->bulkPayload([$this->agent->id, $second->id]);
        $data['rows'][1]['count_target'] = 5;
        $preview = $this->postJson('/api/kpi/planning/bulk-goals/preview', $data)->assertOk()->json('data');
        $this->assertDatabaseCount('kpi_result_goals', 0);
        $this->assertDatabaseCount('kpi_planning_drafts', 0);
        $this->postJson('/api/kpi/planning/bulk-goals/publish', $data + ['preview_token' => $preview['preview_token']])
            ->assertCreated()->assertJsonPath('data.count', 2);
        $this->assertDatabaseHas('kpi_result_goals', ['user_id' => $second->id, 'count_target' => 5]);
        $this->postJson('/api/kpi/planning/bulk-goals/publish', $data + ['preview_token' => $preview['preview_token']])->assertConflict();
        $this->assertDatabaseCount('kpi_result_goals', 2);
    }

    public function test_bulk_goals_validate_every_row_and_rental_basis(): void
    {
        $data = $this->bulkPayload([$this->agent->id], ['kind' => 'rental', 'mode' => 'amount']);
        $this->postJson('/api/kpi/planning/bulk-goals/preview', $data)->assertUnprocessable();
        $data['rental_basis'] = 'contract_total';
        $preview = $this->postJson('/api/kpi/planning/bulk-goals/preview', $data)->assertOk()->json('data');
        $this->postJson('/api/kpi/planning/bulk-goals/publish', $data + ['preview_token' => $preview['preview_token']])->assertCreated();
        $this->assertDatabaseHas('kpi_result_goals', ['rental_basis' => 'contract_total', 'count_target' => null]);
        $duplicate = $this->bulkPayload([$this->agent->id, $this->agent->id]);
        $this->postJson('/api/kpi/planning/bulk-goals/preview', $duplicate)->assertUnprocessable();
        $invalid = $this->bulkPayload([$this->agent->id]);
        $invalid['rows'][0]['count_target'] = null;
        $this->postJson('/api/kpi/planning/bulk-goals/preview', $invalid)->assertUnprocessable();
    }

    public function test_bulk_goals_recheck_payload_membership_and_published_goals(): void
    {
        $data = $this->bulkPayload([$this->agent->id]);
        $preview = $this->postJson('/api/kpi/planning/bulk-goals/preview', $data)->assertOk()->json('data');
        $changed = $data;
        $changed['rows'][0]['count_target'] = 10;
        $this->postJson('/api/kpi/planning/bulk-goals/publish', $changed + ['preview_token' => $preview['preview_token']])->assertConflict();
        DB::table('users')->where('id', $this->agent->id)->update(['branch_group_id' => 2]);
        $this->postJson('/api/kpi/planning/bulk-goals/publish', $data + ['preview_token' => $preview['preview_token']])->assertConflict();
        $this->assertDatabaseCount('kpi_result_goals', 0);
    }

    public function test_bulk_goals_do_not_overwrite_drafts_or_locked_periods(): void
    {
        $data = $this->bulkPayload([$this->agent->id]);
        $preview = $this->postJson('/api/kpi/planning/bulk-goals/preview', $data)->assertOk()->json('data');
        $this->planningDraft($this->goal(['month' => '2026-12']));
        $this->postJson('/api/kpi/planning/bulk-goals/publish', $data + ['preview_token' => $preview['preview_token']])->assertUnprocessable();
        $this->postJson('/api/kpi/results/goals', $this->goal())->assertCreated();
        $this->postJson('/api/kpi/planning/bulk-goals/preview', $this->bulkPayload([$this->agent->id], ['month' => '2026-11']))->assertConflict();
        $this->postJson('/api/kpi/planning/bulk-goals/preview', $this->bulkPayload([$this->agent->id], ['month' => '2026-10']))->assertUnprocessable();
        $current = $this->bulkPayload([$this->agent->id], ['month' => '2026-11']);
        $current['rows'][0]['expected_version'] = 1;
        $current['rows'][0]['count_target'] = 8;
        $token = $this->postJson('/api/kpi/planning/bulk-goals/preview', $current)->assertOk()->json('data.preview_token');
        $this->postJson('/api/kpi/planning/bulk-goals/publish', $current + ['preview_token' => $token])
            ->assertCreated()->assertJsonPath('data.published.0.version', 2);
        $this->assertDatabaseCount('kpi_result_goals', 2);
    }

    public function test_bulk_goals_reject_agents_and_out_of_scope_members(): void
    {
        $data = $this->bulkPayload([$this->agent->id]);
        Sanctum::actingAs($this->agent);
        $this->postJson('/api/kpi/planning/bulk-goals/preview', $data)->assertForbidden();
        $director = $this->user('branch_director', 1);
        $outsider = $this->user('agent', 2);
        DB::table('branches')->insert(['id' => 2, 'name' => 'Другой филиал']);
        DB::table('users')->where('id', $outsider->id)->update(['branch_id' => 2]);
        Sanctum::actingAs($director);
        $this->postJson('/api/kpi/planning/bulk-goals/preview', $this->bulkPayload([$this->agent->id, $outsider->id]))->assertForbidden();
        $this->assertDatabaseCount('kpi_result_goals', 0);
    }

    public function test_bulk_goals_roll_back_all_rows_when_later_insert_fails(): void
    {
        $second = $this->user('agent', 1);
        $data = $this->bulkPayload([$this->agent->id, $second->id]);
        $preview = $this->postJson('/api/kpi/planning/bulk-goals/preview', $data)->assertOk()->json('data');
        DB::statement("CREATE TRIGGER fail_bulk_second BEFORE INSERT ON kpi_result_goals WHEN NEW.user_id = {$second->id} BEGIN SELECT RAISE(ABORT, 'test failure'); END");
        $this->postJson('/api/kpi/planning/bulk-goals/publish', $data + ['preview_token' => $preview['preview_token']])->assertStatus(500);
        $this->assertDatabaseCount('kpi_result_goals', 0);
    }

    public function test_income_basis_is_consistent_in_report_deal_and_motivation(): void
    {
        $condition = $this->goal(['amount_basis' => 'company_income', 'count_target' => 2, 'amount_target' => 20000]);
        $this->postJson('/api/kpi/results/goals', $condition)->assertCreated();
        $this->property(['actual_sale_price' => 280000, 'actual_sale_currency' => 'TJS',
            'company_commission_amount' => 12000, 'company_commission_currency' => 'TJS']);
        $row = $this->getJson('/api/kpi/results?month=2026-11&user_id='.$this->agent->id)->assertOk()->json('rows.0');
        $this->assertEquals(12000, $row['sale']['amount']);
        $this->assertEquals(60, $row['sale']['progress_percent']);
        $this->assertFalse($row['sale']['achieved']);
        $this->assertEquals(12000, $row['deals'][0]['kpi_amount']);
        $this->assertSame('company_income', $row['deals'][0]['amount_basis']);
        $rule = $this->program();
        $facts = app(ResultFactService::class)->forPeriod('2026-11-01', '2026-11-30');
        foreach ([$condition, ['source' => 'kpi_goal', 'kind' => 'sale']] as $criteria) {
            $rule->condition = $criteria;
            $progress = app(\App\Services\Kpi\MotivationEligibility::class)->evaluate($rule, $facts, $this->agent);
            $this->assertEquals(60, $progress['progress_percent']);
            $this->assertFalse($progress['eligible']);
        }
    }

    public function test_financial_revisions_preserve_zero_missing_and_participant_only_changes(): void
    {
        Schema::create('property_agent_sales', function (Blueprint $t) {
            $t->unsignedBigInteger('property_id');
            $t->unsignedBigInteger('agent_id');
            $t->decimal('agent_commission_amount', 16, 2)->nullable();
            $t->string('agent_commission_currency')->nullable();
        });
        $p = $this->property(['company_commission_amount' => 12000, 'company_commission_currency' => 'TJS', 'deal_fx_rate' => 10]);
        $facts = app(ResultFactService::class);
        $facts->record($p, 'company-only');
        DB::table('property_agent_sales')->insert(['property_id' => $p->id, 'agent_id' => $this->agent->id,
            'agent_commission_amount' => 800, 'agent_commission_currency' => 'USD']);
        $facts->record($p, 'participant-added', financialChangeOnly: true);
        $this->assertEquals(12800, $facts->amount($facts->currentQuery()->sole(), 'TJS', null, 'company_and_agents'));
        $facts->record($p, 'no-change', financialChangeOnly: true);
        $this->assertDatabaseCount('kpi_result_facts', 2);
        DB::table('property_agent_sales')->update(['agent_commission_amount' => 0]);
        $facts->record($p, 'zero', financialChangeOnly: true);
        $this->assertEquals(12000, $facts->amount($facts->currentQuery()->sole(), 'TJS', null, 'company_and_agents'));
        DB::table('property_agent_sales')->update(['agent_commission_amount' => null]);
        $facts->record($p, 'unknown', financialChangeOnly: true);
        $this->assertNull($facts->amount($facts->currentQuery()->sole(), 'TJS', null, 'company_and_agents'));
        $this->assertDatabaseCount('kpi_result_facts', 4);
        $this->assertCount(1, $facts->forPeriod('2026-11-01', '2026-11-30'));
        $this->assertSame('[]', DB::table('kpi_result_facts')->orderBy('id')->first()->participant_commissions);
    }

    public function test_upgrade_versions_only_current_goals_and_preserves_closed_reports_and_rewards(): void
    {
        $goalId = $this->postJson('/api/kpi/results/goals', $this->goal(['count_target' => 2, 'amount_target' => 20000]))->assertCreated()->json('data.id');
        $futureId = $this->postJson('/api/kpi/results/goals', $this->goal(['month' => '2026-12']))->assertCreated()->json('data.id');
        $p = $this->property(['actual_sale_price' => 280000, 'actual_sale_currency' => 'TJS',
            'company_commission_amount' => 12000, 'company_commission_currency' => 'TJS']);
        app(ResultFactService::class)->record($p, 'pre-upgrade');
        DB::table('kpi_result_facts')->update(['company_commission_amount' => null, 'company_commission_currency' => null, 'participant_commissions' => null]);
        $rule = $this->program();
        $original = (array) DB::table('kpi_result_goals')->find($goalId);
        $award = MotivationAchievement::create(['rule_id' => $rule->id, 'user_id' => $this->agent->id, 'company_scope' => false,
            'won_at' => now(), 'period_type' => 'month', 'date_from' => '2026-11-01', 'date_to' => '2026-11-30',
            'snapshot_value' => 1, 'status' => 'issued', 'issued_at' => now(), 'meta' => ['eligibility' => ['condition' => $original]]]);
        DB::table('kpi_result_periods')->insert(['month' => '2026-10-01', 'user_id' => $this->agent->id,
            'branch_id' => 1, 'branch_group_id' => 1, 'snapshot' => '{"sale":{"amount":280000}}', 'closed_by' => $this->admin->id]);
        $savedAward = $award->fresh()->getRawOriginal();
        $savedPeriod = (array) DB::table('kpi_result_periods')->sole();
        $upgrade = app(\App\Services\Kpi\ResultAmountUpgrade::class);
        $result = $upgrade->run('2026-11');
        $this->assertCount(1, $result['goal_revisions']);
        $this->assertSame(1, $result['financial_snapshots']);
        $goal = app(\App\Services\Kpi\ResultGoalService::class)->resolve($this->agent->id, 1, '2026-11', 'sale');
        $this->assertSame('company_income', $goal['amount_basis']);
        $this->assertEquals(2, $goal['count_target']);
        $this->assertEquals(20000, $goal['amount_target']);
        $this->assertSame($original, (array) DB::table('kpi_result_goals')->find($goalId));
        $this->assertSame('deal_value', DB::table('kpi_result_goals')->find($futureId)->amount_basis);
        $this->assertSame($savedAward, $award->fresh()->getRawOriginal());
        $this->postJson('/api/motivation/recalculate', ['rule_id' => $rule->id, 'preview' => true])->assertOk()->assertJsonCount(0, 'data.changes');
        $this->assertSame($savedPeriod, (array) DB::table('kpi_result_periods')->sole());
        $this->assertSame(['month' => '2026-11', 'financial_snapshots' => 0, 'goal_revisions' => []], $upgrade->run('2026-11'));
    }

    public function test_amount_basis_is_required_and_survives_draft_and_bulk_publication(): void
    {
        $payload = $this->goal(['month' => '2026-12', 'kind' => 'rental', 'amount_basis' => 'company_income']);
        $this->postJson('/api/kpi/results/goals', array_replace($payload, ['amount_basis' => null]))->assertUnprocessable();
        $this->postJson('/api/kpi/results/goals', array_replace($payload, ['amount_basis' => 'net_profit']))->assertUnprocessable();
        $draft = $this->planningDraft($payload);
        $this->assertSame('company_income', $draft['payload']['amount_basis']);
        $preview = $this->planningPreview($draft);
        $this->assertSame('company_income', $preview['condition']['amount_basis']);
        $other = $this->user('agent', 1);
        $bulk = $this->bulkPayload([$other->id], ['kind' => 'rental', 'amount_basis' => 'company_and_agents']);
        $preview = $this->postJson('/api/kpi/planning/bulk-goals/preview', $bulk)->assertOk()->json('data');
        $this->postJson('/api/kpi/planning/bulk-goals/publish', $bulk + ['preview_token' => $preview['preview_token']])->assertCreated();
        $this->assertDatabaseHas('kpi_result_goals', ['user_id' => $other->id, 'amount_basis' => 'company_and_agents', 'rental_basis' => null]);
    }

    public function test_new_independent_rental_program_uses_commission_without_contract_period(): void
    {
        $condition = ['source' => 'independent', 'kind' => 'rental', 'mode' => 'amount',
            'amount_target' => 10000, 'currency' => 'TJS', 'amount_basis' => 'company_and_agents'];
        $payload = $this->planningProgram(['condition' => $condition]);
        $draft = $this->planningDraft($payload, 'program', 3);
        $preview = $this->planningPreview($draft);
        $this->assertSame('company_and_agents', $preview['program']['condition']['amount_basis']);
        $this->postJson('/api/kpi/planning/drafts/'.$draft['id'].'/publish', [
            'revision' => $draft['revision'], 'preview_token' => $preview['preview_token'],
        ])->assertCreated();
        $this->assertSame('company_and_agents', MotivationRule::sole()->condition['amount_basis']);
        $incomeGoal = $this->goal(['amount_basis' => 'company_income']);
        $this->postJson('/api/kpi/results/goals', $incomeGoal)->assertCreated();
        $this->postJson('/api/kpi/planning/copy-month', ['from' => '2026-11', 'to' => '2026-12', 'branch_group_id' => 1])->assertOk();
        $copy = \App\Models\KpiPlanningDraft::where('type', 'goal')->sole();
        $this->assertSame('company_income', $copy->payload['amount_basis']);
    }
}
