<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AgentWorkspace\RatingLedger;
use App\Services\AgentWorkspace\RatingSources;
use App\Services\Kpi\ResultFactService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/** Listing-based reporting plus regression coverage for the separate review ledger. */
class AgentRatingFeatureTest extends KpiResultsFeatureTest
{
    private User $confirmer;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(Carbon::getTestNow());
        (require database_path('migrations/2026_11_25_120000_create_agent_rating_ledger.php'))->up();
        foreach (['2026_05_04_120000_create_kpi_module_tables', '2026_05_05_180000_extend_kpi_plans_for_personal_periods', '2026_05_06_140000_extend_kpi_plans_for_common_scope', '2026_05_09_162458_add_plan_period_to_kpi_plans'] as $migration) {
            (require database_path('migrations/'.$migration.'.php'))->up();
        }
        $this->confirmer = $this->user('superadmin', 1);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function source(User $agent, string $commission = '10000', string $kind = 'sold'): object
    {
        $property = $this->property(['sale_user_id' => $agent->id, 'moderation_status' => $kind, 'company_commission_amount' => $commission, 'company_commission_currency' => 'TJS']);
        app(ResultFactService::class)->record($property, (string) Str::uuid());
        app(RatingSources::class)->sync();

        return DB::table('agent_rating_sources')->where('property_id', $property->id)->latest('id')->first();
    }

    private function draft(object $source, array $participants, array $overrides = []): object
    {
        $commission = json_decode($source->financials, true)['commission'];

        return app(RatingLedger::class)->draft($this->admin, $source->id, array_replace([
            'event_key' => (string) Str::uuid(), 'source_version' => $source->source_version,
            'commission' => (string) $commission, 'refund' => '0', 'currency' => 'TJS', 'reason' => 'Проверка финансов сделки',
            'participants' => $participants,
        ], $overrides));
    }

    private function confirm(object $source, User $agent): void
    {
        $revision = $this->draft($source, [['agent_id' => $agent->id, 'side' => 'closing', 'share_bps' => 10000]]);
        app(RatingLedger::class)->confirm($this->confirmer, $revision->id);
    }

    public function test_invalid_shares_and_excess_refunds_are_rejected(): void
    {
        $s = $this->source($this->agent);
        $body = ['event_key' => (string) Str::uuid(), 'source_version' => $s->source_version, 'reason' => 'Проверка долей', 'commission' => '100', 'refund' => '0', 'currency' => 'TJS',
            'participants' => [['agent_id' => $this->agent->id, 'side' => 'listing', 'share_bps' => 4000], ['agent_id' => $this->agent->id, 'side' => 'closing', 'share_bps' => 7000]]];
        $this->postJson('/api/agent-ratings/sources/'.$s->id.'/revisions', $body)->assertUnprocessable()->assertJsonValidationErrors('participants', 'details.errors');
        $body['participants'][1]['share_bps'] = 6000;
        $body['refund'] = '101';
        $body['correction_reference'] = 'Возврат';
        $this->postJson('/api/agent-ratings/sources/'.$s->id.'/revisions', $body)->assertUnprocessable()->assertJsonValidationErrors('refund', 'details.errors');
    }

    public function test_source_revision_invalidates_approval_and_reopening_creates_a_new_cycle(): void
    {
        $source = $this->source($this->agent);
        $this->confirm($source, $this->agent);
        $p = \App\Models\Property::find($source->property_id);
        $p->company_commission_amount = 12000;
        app(ResultFactService::class)->record($p, (string) Str::uuid());
        $this->getJson('/api/agent-ratings?month=2026-11')->assertOk()->assertJsonPath('data_quality', 'partial')->assertJsonPath('rows.0.rank', null);
        $p->moderation_status = 'approved';
        app(ResultFactService::class)->record($p, (string) Str::uuid());
        $p->moderation_status = 'rented';
        app(ResultFactService::class)->record($p, (string) Str::uuid());
        app(RatingSources::class)->sync();
        self::assertSame(2, DB::table('agent_rating_sources')->where('property_id', $p->id)->count());
        self::assertSame('reversed', DB::table('agent_rating_sources')->find($source->id)->state);
    }

    public function test_crm_records_share_one_canonical_cycle_and_ambiguous_links_require_review(): void
    {
        $this->crmFixture();
        $source = $this->source($this->agent);
        $deal = $this->crmDeal(['primary_property_id' => $source->property_id, 'closed_at' => CarbonImmutable::parse($source->closed_at, 'UTC')->setTimezone(config('app.timezone'))->toDateTimeString()]);
        app(RatingSources::class)->sync(true);
        self::assertSame(1, DB::table('agent_rating_sources')->count());
        self::assertSame($deal, (int) DB::table('agent_rating_sources')->find($source->id)->deal_id);
        $other = $this->crmDeal(['primary_property_id' => $source->property_id, 'closed_at' => '2026-11-04 10:00:00']);
        app(RatingSources::class)->sync(true);
        $duplicate = DB::table('agent_rating_sources')->where('deal_id', $other)->first();
        self::assertSame('needs_link', $duplicate->state);
        app(RatingLedger::class)->link($this->admin, $duplicate->id, $source->id, 'Подтверждён тот же договор');
        app(RatingSources::class)->sync(true);
        self::assertSame('duplicate', DB::table('agent_rating_sources')->find($duplicate->id)->state);
        $this->confirm($source, $this->agent);
        $this->getJson('/api/agent-ratings?month=2026-11')->assertOk()->assertJsonPath('summary.deal_count', 1)->assertJsonPath('excluded_count', 1);
    }

    public function test_crm_reopen_creates_new_cycle_deletion_removes_it_and_unknown_date_stays_partial(): void
    {
        $this->crmFixture();
        $id = $this->crmDeal(['closed_at' => '2026-11-04 10:00:00']);
        app(RatingSources::class)->sync(true);
        $source = DB::table('agent_rating_sources')->where('deal_id', $id)->first();
        self::assertSame('unknown', $source->kind);
        $revision = $this->draft($source, [['agent_id' => $this->agent->id, 'side' => 'closing', 'share_bps' => 10000]], ['kind' => 'sale']);
        app(RatingLedger::class)->confirm($this->confirmer, $revision->id);
        DB::table('agent_rating_sources')->where('id', $source->id)->update(['financials' => json_encode(['fx_rate' => null, 'currency' => 'TJS', 'commission' => 10000])]);
        app(RatingSources::class)->sync(true);
        self::assertSame((int) $revision->id, (int) DB::table('agent_rating_sources')->find($source->id)->approved_revision_id);
        DB::table('crm_deals')->where('id', $id)->update(['stage_id' => 2, 'closed_at' => null]);
        app(RatingSources::class)->sync(true);
        self::assertSame('reversed', DB::table('agent_rating_sources')->find($source->id)->state);
        DB::table('crm_deals')->where('id', $id)->update(['stage_id' => 1, 'closed_at' => '2026-11-05 06:00:00']);
        app(RatingSources::class)->sync(true);
        self::assertSame(2, DB::table('agent_rating_sources')->count());
        self::assertNull(DB::table('agent_rating_sources')->where('deal_id', $id)->first()->approved_revision_id);
        DB::table('crm_deals')->where('id', $id)->update(['deleted_at' => now()]);
        $this->crmDeal(['closed_at' => null]);
        app(RatingSources::class)->sync(true);
        self::assertSame('reversed', DB::table('agent_rating_sources')->where('deal_id', $id)->first()->state);
        $this->getJson('/api/agent-ratings?month=2026-11')->assertOk()->assertJsonPath('excluded_count', 0)->assertJsonPath('data_quality', 'complete');
    }

    public function test_service_pipeline_sources_are_excluded_without_removing_audit_or_property_results(): void
    {
        $this->crmFixture();
        $property = $this->source($this->agent);
        $this->confirm($property, $this->agent);
        $linked = $this->crmDeal(['primary_property_id' => $property->property_id, 'closed_at' => CarbonImmutable::parse($property->closed_at, 'UTC')->setTimezone(config('app.timezone'))->toDateTimeString()]);
        $independent = $this->crmDeal([]);
        app(RatingSources::class)->sync(true);
        $crmSource = DB::table('agent_rating_sources')->where('deal_id', $independent)->first();
        $revision = $this->draft($crmSource, [['agent_id' => $this->agent->id, 'side' => 'closing', 'share_bps' => 10000]], ['kind' => 'sale']);
        app(RatingLedger::class)->confirm($this->confirmer, $revision->id);
        self::assertSame($linked, (int) DB::table('agent_rating_sources')->find($property->id)->deal_id);
        DB::table('crm_deal_pipelines')->where('id', 1)->update(['code' => 'property_control']);
        app(RatingSources::class)->sync(true);
        $excluded = DB::table('agent_rating_sources')->find($crmSource->id);
        self::assertSame('excluded', $excluded->state);
        self::assertNull($excluded->approved_revision_id);
        self::assertTrue(DB::table('agent_rating_revisions')->where('id', $revision->id)->exists());
        self::assertTrue(DB::table('agent_rating_approvals')->where('revision_id', $revision->id)->exists());
        self::assertNull(DB::table('agent_rating_sources')->find($property->id)->deal_id);
        $this->getJson('/api/agent-ratings?month=2026-11')->assertOk()->assertJsonPath('excluded_count', 1)
            ->assertJsonPath('summary.score_minor', 0)->assertJsonPath('summary.deal_count', 1);
        $this->getJson('/api/agent-ratings/sources?month=2026-11')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $property->id);
        app(RatingSources::class)->sync(true);
        self::assertSame((int) $excluded->source_version, (int) DB::table('agent_rating_sources')->find($crmSource->id)->source_version);
        // Reproduce an old service source referencing the same property: a later KPI
        // correction must update the property cycle, never reactivate that service source.
        DB::table('agent_rating_sources')->where('id', $crmSource->id)->update(['property_id' => $property->property_id]);
        $p = \App\Models\Property::find($property->property_id);
        $p->company_commission_amount = '15000';
        app(ResultFactService::class)->record($p, (string) Str::uuid());
        app(RatingSources::class)->sync(true);
        self::assertSame('excluded', DB::table('agent_rating_sources')->find($crmSource->id)->state);
        self::assertSame(15000, json_decode(DB::table('agent_rating_sources')->find($property->id)->financials, true)['commission']);
    }

    public function test_service_pipelines_are_never_ingested_and_reclassification_requires_new_review(): void
    {
        $this->crmFixture();
        $id = $this->crmDeal(['meta' => json_encode(['transaction_kind' => 'sale'])]);
        foreach (['property_control', 'hr_recruitment'] as $code) {
            DB::table('crm_deal_pipelines')->where('id', 1)->update(['code' => $code]);
            app(RatingSources::class)->sync(true);
            self::assertSame(0, DB::table('agent_rating_sources')->count());
        }
        DB::table('crm_deal_pipelines')->where('id', 1)->update(['code' => null]);
        app(RatingSources::class)->sync(true);
        $source = DB::table('agent_rating_sources')->where('deal_id', $id)->first();
        $this->confirm($source, $this->agent);
        DB::table('crm_deal_pipelines')->where('id', 1)->update(['code' => 'property_control']);
        app(RatingSources::class)->sync(true);
        DB::table('crm_deal_pipelines')->where('id', 1)->update(['code' => null]);
        app(RatingSources::class)->sync(true);
        $restored = DB::table('agent_rating_sources')->find($source->id);
        self::assertSame('closed', $restored->state);
        self::assertNull($restored->approved_revision_id);
        self::assertNull($restored->pending_revision_id);
        self::assertGreaterThan($source->source_version, $restored->source_version);
    }

    private function participant(object $property, User $agent, ?string $amount, string $role = 'main', string $currency = 'TJS'): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('property_agent_sales')) {
            (require database_path('migrations/2025_12_31_115529_create_property_agent_sales_table.php'))->up();
        }
        DB::table('property_agent_sales')->insert(['property_id' => $property->id, 'agent_id' => $agent->id,
            'role' => $role, 'agent_commission_amount' => $amount, 'agent_commission_currency' => $currency]);
    }

    public function test_rating_uses_moderation_participants_without_crm_or_financial_approval(): void
    {
        $helper = $this->user('agent', 2);
        $p = $this->property(['company_commission_amount' => 99000, 'company_commission_currency' => 'TJS']);
        $this->participant($p, $this->agent, '2000');
        $this->participant($p, $helper, '800', 'assistant');
        $response = $this->getJson('/api/agent-ratings?month=2026-11')->assertOk()
            ->assertJsonPath('data_source', 'listing_participants')->assertJsonPath('data_quality', 'complete')
            ->assertJsonPath('summary.score_minor', 280000)->assertJsonPath('summary.deal_count', 1)
            ->assertJsonPath('summary.agent_count', 2)->assertJsonPath('rows.0.agent_id', $this->agent->id)
            ->assertJsonPath('rows.1.agent_id', $helper->id)->assertJsonPath('rows.1.score_minor', 80000)
            ->assertJsonPath('rows.0.deal_count', 1)->assertJsonPath('rows.1.deal_count', 0)
            ->assertJsonPath('show_personal_result', false);
        $this->getJson('/api/agent-ratings/'.$helper->id.'/breakdown?snapshot_id='.$response->json('snapshot_id'))
            ->assertOk()->assertJsonPath('rows.0.property_id', $p->id)->assertJsonPath('rows.0.role', 'assistant')
            ->assertJsonPath('total_minor', 80000)->assertJsonPath('rows.0.counts_as_deal', false);
        $this->getJson('/api/agent-ratings/'.$this->agent->id.'/breakdown?snapshot_id='.$response->json('snapshot_id'))
            ->assertOk()->assertJsonPath('rows.0.property_id', $p->id)->assertJsonPath('rows.0.counts_as_deal', true)
            ->assertJsonPath('rows.0.teams', ['sale', 'listing']);
        $this->getJson('/api/agent-ratings/rules?version='.$response->json('rules_version'))
            ->assertOk()->assertJsonPath('version', 'aura-company-summary-v7');
        self::assertSame(0, DB::table('agent_rating_sources')->count());
        self::assertSame(0, DB::table('agent_rating_approvals')->count());
    }

    public function test_participant_list_takes_precedence_over_seller_and_listing_owner(): void
    {
        $participant = $this->user('agent', 2);
        $p = $this->property();
        $this->participant($p, $participant, '1234.56', 'partner');
        $this->getJson('/api/agent-ratings?month=2026-11')->assertOk()->assertJsonCount(1, 'rows')
            ->assertJsonPath('rows.0.agent_id', $participant->id)->assertJsonPath('rows.0.score_minor', 123456);
        Sanctum::actingAs($this->agent);
        $this->getJson('/api/agent-ratings?month=2026-11')->assertOk()->assertJsonPath('me.deal_count', 1);
        Sanctum::actingAs($participant);
        $metrics = collect($this->getJson('/api/agent-dashboard?month=2026-11')->assertOk()->json('metrics'))->keyBy('key');
        self::assertSame(123456, $metrics['revenue']['value']);
        self::assertSame(0, $metrics['deals']['value']);
        self::assertSame(123456, array_sum(array_column($metrics['revenue']['series'], 'value')));
    }

    public function test_roles_rental_and_scope_filters_use_the_participant_data(): void
    {
        $helper = $this->user('agent', 2);
        $p = $this->property();
        $this->participant($p, $this->agent, '1000', 'main');
        $this->participant($p, $helper, '200', 'partner');
        $rent = $this->property(['moderation_status' => 'rented']);
        $this->participant($rent, $helper, '50', 'assistant');
        foreach (['main' => 100000, 'partner' => 20000, 'assistant' => 5000, 'rental' => 5000] as $category => $score) {
            $this->getJson('/api/agent-ratings?month=2026-11&category='.$category)->assertOk()
                ->assertJsonPath('summary.score_minor', $score)->assertJsonPath('summary.deal_count', in_array($category, ['partner', 'listing'], true) ? 0 : 1);
        }
        Sanctum::actingAs($helper);
        $this->getJson('/api/agent-ratings?month=2026-11')->assertOk()
            ->assertJsonPath('me.score_minor', 25000)->assertJsonPath('me.deal_count', 1)->assertJsonPath('me.rank', 2)
            ->assertJsonPath('me.closed_count', 0)->assertJsonPath('me.listing_count', 0);
        $this->getJson('/api/agent-ratings?month=2026-11&scope=all')->assertForbidden();
        $this->getJson('/api/agent-ratings?month=2026-11&scope=branch:999')->assertForbidden();
    }

    public function test_breakdown_preserves_explicit_sides_without_duplicating_credit(): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasColumn('properties', 'sale_commission_participants')) {
            \Illuminate\Support\Facades\Schema::table('properties', fn ($table) => $table->json('sale_commission_participants')->nullable());
        }
        $helper = $this->user('agent', 2);
        $sale = $this->property();
        DB::table('properties')->where('id', $sale->id)->update(['sale_commission_participants' => json_encode([
            ['agent_id' => $this->agent->id, 'team' => 'sale'],
            ['agent_id' => $this->agent->id, 'team' => 'listing'],
            ['agent_id' => $helper->id, 'team' => 'listing'],
        ])]);
        $this->participant($sale, $this->agent, '2500');
        $this->participant($sale, $helper, '800', 'assistant');
        $snapshot = $this->getJson('/api/agent-ratings?month=2026-11')->assertOk()
            ->assertJsonPath('rows.0.closed_count', 1)->assertJsonPath('rows.0.listing_count', 1)
            ->assertJsonPath('rows.1.closed_count', 0)->assertJsonPath('rows.1.listing_count', 1)
            ->json('snapshot_id');
        $this->getJson('/api/agent-ratings/'.$this->agent->id.'/breakdown?snapshot_id='.$snapshot)
            ->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.teams', ['sale', 'listing'])
            ->assertJsonPath('total_minor', 250000);
        $this->getJson('/api/agent-ratings/'.$helper->id.'/breakdown?snapshot_id='.$snapshot)
            ->assertOk()->assertJsonPath('rows.0.teams', ['listing'])->assertJsonPath('rows.0.is_closer', false);
    }

    public function test_listing_and_closing_tabs_follow_actual_attribution_not_participant_role(): void
    {
        $seller = $this->user('agent', 2);
        $helper = $this->user('agent', 3);
        $sale = $this->property(['sale_user_id' => $seller->id]);
        $this->participant($sale, $this->agent, '100', 'partner');
        $this->participant($sale, $seller, '200', 'assistant');
        $this->participant($sale, $helper, '300', 'main');
        $rent = $this->property(['moderation_status' => 'rented']);
        $this->participant($rent, $this->agent, '400', 'main');
        foreach (['listing' => [$this->agent->id, 10000], 'closing' => [$seller->id, 20000], 'rental' => [$this->agent->id, 40000]] as $category => [$id, $amount]) {
            $this->getJson('/api/agent-ratings?month=2026-11&category='.$category)->assertOk()
                ->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.agent_id', $id)
                ->assertJsonPath('summary.score_minor', $amount)->assertJsonPath('summary.deal_count', in_array($category, ['partner', 'listing'], true) ? 0 : 1);
        }
        $this->getJson('/api/agent-ratings?month=2026-11')->assertOk()
            ->assertJsonPath('summary.score_minor', 100000)->assertJsonPath('summary.deal_count', 2);
    }

    public function test_same_agent_on_both_sides_is_not_doubled_and_unknown_commission_stays_visible(): void
    {
        $sale = $this->property();
        $this->participant($sale, $this->agent, '100');
        foreach (['all', 'listing', 'closing'] as $category) {
            $this->getJson('/api/agent-ratings?month=2026-11&category='.$category)->assertOk()
                ->assertJsonPath('summary.score_minor', 10000)->assertJsonPath('summary.deal_count', 1);
        }
        DB::table('property_agent_sales')->delete();
        $this->property(['sold_at' => null]);
        foreach (['all', 'listing', 'closing', 'offices'] as $category) {
            $response = $this->getJson('/api/agent-ratings?month=2026-11&category='.$category)->assertOk()
                ->assertJsonPath('summary.missing_commission_count', 1)->assertJsonPath('period_incomplete_count', 1)
                ->assertJsonPath('undated_count', 1)->assertJsonPath('summary.deal_count', 1)->assertJsonPath('total_ranked', 0);
            $key = $category === 'offices' ? 'office_rows' : 'rows';
            $response->assertJsonCount(1, $key)->assertJsonPath($key.'.0.rank', null)->assertJsonPath($key.'.0.missing_commission_count', 1);
        }
    }

    public function test_offices_sum_commissions_but_deduplicate_deals_and_keep_snapshot_pagination(): void
    {
        $helper = $this->user('agent', 2);
        $remote = $this->user('agent', 3);
        DB::table('branches')->insert(['id' => 2, 'name' => 'Второй офис']);
        $remote->forceFill(['branch_id' => 2])->save();
        $sale = $this->property();
        $this->participant($sale, $this->agent, '100');
        $this->participant($sale, $helper, '50');
        $this->participant($sale, $remote, '150');
        $result = $this->getJson('/api/agent-ratings?month=2026-11&category=offices')->assertOk()
            ->assertJsonCount(0, 'rows')->assertJsonCount(2, 'office_rows')->assertJsonPath('show_personal_result', false)
            ->assertJsonPath('summary.score_minor', 30000)->assertJsonPath('summary.deal_count', 1)->assertJsonPath('summary.agent_count', 3)
            ->assertJsonPath('office_rows.0.score_minor', 15000)->assertJsonPath('office_rows.0.deal_count', 1)
            ->assertJsonPath('office_rows.0.agent_count', 2)->assertJsonPath('office_rows.0.rank', 1)
            ->assertJsonPath('office_rows.1.rank', 1)->assertJsonPath('office_rows.1.shared_rank', true);
        DB::table('property_agent_sales')->update(['agent_commission_amount' => 999]);
        $this->getJson('/api/agent-ratings/participants?snapshot_id='.$result->json('snapshot_id'))->assertOk()
            ->assertJsonPath('office_rows.0.score_minor', 15000)->assertJsonCount(2, 'office_rows');
        $this->getJson('/api/agent-ratings/'.$this->agent->id.'/breakdown?snapshot_id='.$result->json('snapshot_id'))->assertNotFound();
    }

    public function test_office_totals_respect_group_and_branch_access(): void
    {
        $helper = $this->user('agent', 2);
        $sale = $this->property();
        $this->participant($sale, $this->agent, '100');
        $this->participant($sale, $helper, '500');
        $this->agent->role->forceFill(['permissions' => ['agent_rating.view', 'agent_rating.scope.group', 'agent_rating.scope.own']])->save();
        $this->agent->unsetRelation('role');
        Sanctum::actingAs($this->agent);
        $this->getJson('/api/agent-ratings?month=2026-11&category=offices&scope=group:1')->assertForbidden();
        $this->getJson('/api/agent-ratings?month=2026-11&category=offices&scope=all')->assertForbidden();
        $this->getJson('/api/agent-ratings?month=2026-11&category=offices&scope=own')->assertForbidden();
    }

    public function test_missing_commissions_do_not_hide_closings_and_somoni_needs_no_rate(): void
    {
        $p = $this->property();
        $this->participant($p, $this->agent, null);
        $usd = $this->property();
        $this->participant($usd, $this->agent, '100', 'main', 'USD');
        $zero = $this->property();
        $this->participant($zero, $this->agent, '0', 'main', 'USD');
        $this->property(); // legacy closing without participants
        $this->getJson('/api/agent-ratings?month=2026-11')->assertOk()
            ->assertJsonPath('summary.deal_count', 4)->assertJsonPath('summary.score_minor', 10000)
            ->assertJsonPath('excluded_count', 2)->assertJsonPath('data_quality', 'partial')->assertJsonCount(1, 'rows');
        Sanctum::actingAs($this->agent);
        $metrics = collect($this->getJson('/api/agent-dashboard?month=2026-11')->assertOk()->json('metrics'))->keyBy('key');
        self::assertSame(4, $metrics['deals']['value']);
        self::assertSame('complete', $metrics['deals']['status']);
        self::assertSame('partial', $metrics['revenue']['status']);
        $result = $this->getJson('/api/agent-ratings?month=2026-11')->assertOk();
        $this->getJson('/api/agent-ratings/'.$this->agent->id.'/breakdown?snapshot_id='.$result->json('snapshot_id'))
            ->assertOk()->assertJsonPath('rows.0.credit_minor', null)->assertJsonPath('rows.2.credit_minor', 0);
    }

    public function test_legacy_usd_label_means_entered_somoni_and_does_not_use_company_income(): void
    {
        $p = $this->property(['deal_fx_rate' => '10.12345678', 'company_commission_amount' => '99999']);
        $this->participant($p, $this->agent, '10.01', 'main', 'USD');
        $this->getJson('/api/agent-ratings?month=2026-11')->assertOk()->assertJsonPath('summary.score_minor', 1001);
    }

    public function test_rates_do_not_change_somoni_commissions_in_rating_or_dashboard(): void
    {
        foreach ([null, '2000', '928', '9.25'] as $rate) {
            $property = $this->property(['deal_fx_rate' => $rate]);
            $this->participant($property, $this->agent, '100.25', 'main', 'USD');
        }
        $result = $this->getJson('/api/agent-ratings?month=2026-11')->assertOk()
            ->assertJsonPath('summary.score_minor', 40100)->assertJsonPath('summary.deal_count', 4)
            ->assertJsonPath('invalid_fx_count', 0)->assertJsonPath('excluded_count', 0)
            ->assertJsonPath('data_quality', 'complete');
        $this->getJson('/api/agent-ratings/'.$this->agent->id.'/breakdown?snapshot_id='.$result->json('snapshot_id'))
            ->assertOk()->assertJsonPath('total_minor', 40100)
            ->assertJsonPath('rows.0.credit_minor', 10025)->assertJsonPath('rows.0.currency', 'TJS');
        Sanctum::actingAs($this->agent);
        $metrics = collect($this->getJson('/api/agent-dashboard?month=2026-11')->assertOk()->json('metrics'))->keyBy('key');
        self::assertSame(40100, $metrics['revenue']['value']);
        self::assertSame('complete', $metrics['revenue']['status']);
        self::assertSame(40100, array_sum(array_column($metrics['revenue']['series'], 'value')));
        Sanctum::actingAs($this->admin);
        DB::table('properties')->where('id', $property->id)->update(['deal_fx_rate' => '10']);
        $this->getJson('/api/agent-ratings?month=2026-11')->assertOk()->assertJsonPath('summary.score_minor', 40100);
    }

    public function test_currency_correction_preserves_amounts_and_audit_and_appends_current_financial_revision_once(): void
    {
        $helper = $this->user('agent', 2);
        $property = $this->property(['company_commission_amount' => 900, 'company_commission_currency' => 'USD', 'deal_fx_rate' => 10]);
        $this->participant($property, $this->agent, '1250.50', 'main', 'USD');
        $this->participant($property, $helper, '0', 'assistant', 'USD');
        $missing = $this->property();
        $this->participant($missing, $this->agent, null, 'main', 'USD');
        $local = $this->property();
        $this->participant($local, $this->agent, '25', 'main', 'TJS');
        $facts = app(ResultFactService::class);
        $facts->record($property, 'original-closing');
        $original = $facts->currentQuery()->sole();
        $legacy = json_encode([
            ['user_id' => $this->agent->id, 'amount' => '1250.50', 'currency' => 'USD'],
            ['user_id' => $helper->id, 'amount' => '0', 'currency' => 'USD'],
        ]);
        DB::table('kpi_result_facts')->where('id', $original->id)->update(['participant_commissions' => $legacy]);
        $before = DB::table('property_agent_sales')->orderBy('id')->get()->keyBy('id');
        $migration = require database_path('migrations/2026_12_02_080000_correct_participant_commissions_to_tjs.php');
        $migration->up();
        self::assertSame(['TJS'], DB::table('property_agent_sales')->distinct()->pluck('agent_commission_currency')->all());
        foreach (DB::table('property_agent_sales')->get() as $row) {
            self::assertSame($before[$row->id]->agent_commission_amount, $row->agent_commission_amount);
            self::assertSame($before[$row->id]->updated_at, $row->updated_at);
        }
        $this->assertDatabaseCount('property_commission_currency_corrections', 3);
        $this->assertDatabaseHas('property_commission_currency_corrections', ['property_id' => $property->id, 'previous_currency' => 'USD', 'amount' => 1250.5]);
        self::assertSame($legacy, DB::table('kpi_result_facts')->find($original->id)->participant_commissions);
        $current = $facts->currentQuery()->sole();
        self::assertEquals($original->id, $current->supersedes_id);
        foreach (['closed_at', 'amount', 'currency', 'fx_rate', 'state', 'branch_group_id', 'sale_credits', 'company_commission_amount', 'company_commission_currency'] as $field) {
            self::assertSame($original->$field, $current->$field, $field);
        }
        self::assertSame('TJS', json_decode($current->participant_commissions, true)[0]['currency']);
        self::assertSame(10250.5, $facts->amount($current, 'TJS', null, 'company_and_agents'));
        $migration->up();
        $this->assertDatabaseCount('kpi_result_facts', 2);
        $this->assertDatabaseCount('property_commission_currency_corrections', 3);
        $migration->down();
        self::assertSame('TJS', DB::table('property_agent_sales')->value('agent_commission_currency'));
    }

    public function test_currency_correction_keeps_reversed_facts_and_former_participants_without_reopening_the_sale(): void
    {
        $property = $this->property();
        $this->participant($property, $this->agent, '50.25', 'main', 'USD');
        $facts = app(ResultFactService::class);
        $facts->record($property, 'original-closing');
        $property->moderation_status = 'approved';
        $facts->record($property, 'reopened');
        $previous = $facts->currentQuery()->sole();
        // The participant has already been removed from the current roster.
        $legacy = json_encode([['user_id' => $this->agent->id, 'amount' => '50.25', 'currency' => 'USD']]);
        DB::table('kpi_result_facts')->where('id', $previous->id)->update(['participant_commissions' => $legacy]);
        DB::table('property_agent_sales')->where('property_id', $property->id)->delete();
        $this->assertDatabaseCount('property_agent_sales', 0);

        $migration = require database_path('migrations/2026_12_02_080000_correct_participant_commissions_to_tjs.php');
        $migration->up();
        $current = $facts->currentQuery()->sole();
        self::assertSame('reversed', $current->state);
        self::assertEquals($previous->id, $current->supersedes_id);
        self::assertSame($previous->closed_at, $current->closed_at);
        self::assertSame([['user_id' => $this->agent->id, 'amount' => '50.25', 'currency' => 'TJS']], json_decode($current->participant_commissions, true));
        self::assertSame($legacy, DB::table('kpi_result_facts')->find($previous->id)->participant_commissions);
        $this->assertDatabaseCount('property_commission_currency_corrections', 0);
        $migration->up();
        $this->assertDatabaseCount('kpi_result_facts', 3);
    }

    public function test_old_currency_rating_snapshots_require_refresh(): void
    {
        $property = $this->property();
        $this->participant($property, $this->agent, '100');
        $snapshot = $this->getJson('/api/agent-ratings?month=2026-11')->assertOk()->json('snapshot_id');
        $hash = DB::table('agent_rating_snapshots')->where('id', $snapshot)->value('content_hash');
        $payload = json_decode(DB::table('agent_rating_snapshot_contents')->where('hash', $hash)->value('payload'), true);
        $payload['rules_version'] = 'aura-listing-participants-v3';
        DB::table('agent_rating_snapshot_contents')->where('hash', $hash)->update(['payload' => json_encode($payload)]);
        $this->getJson('/api/agent-ratings/participants?snapshot_id='.$snapshot)->assertStatus(410);
    }

    public function test_participant_edits_reopening_and_deletion_update_new_snapshots_only(): void
    {
        $p = $this->property();
        $this->participant($p, $this->agent, '100');
        $snapshot = $this->getJson('/api/agent-ratings?month=2026-11')->assertOk()->json('snapshot_id');
        DB::table('property_agent_sales')->where('property_id', $p->id)->update(['agent_commission_amount' => 200]);
        $this->getJson('/api/agent-ratings?month=2026-11')->assertOk()->assertJsonPath('summary.score_minor', 20000);
        $this->getJson('/api/agent-ratings/participants?snapshot_id='.$snapshot)->assertOk()->assertJsonPath('summary.score_minor', 10000);
        DB::table('properties')->where('id', $p->id)->update(['moderation_status' => 'approved']);
        $this->getJson('/api/agent-ratings?month=2026-11')->assertOk()->assertJsonPath('summary.deal_count', 0);
        DB::table('properties')->where('id', $p->id)->update(['moderation_status' => 'sold', 'sold_at' => '2026-11-05 09:00:00']);
        $this->getJson('/api/agent-ratings?month=2026-11')->assertOk()->assertJsonPath('summary.deal_count', 1);
        DB::table('properties')->where('id', $p->id)->update(['deleted_at' => now()]);
        $this->getJson('/api/agent-ratings?month=2026-11')->assertOk()->assertJsonPath('summary.deal_count', 0);
    }

    public function test_admin_company_summary_is_independent_of_missing_participant_payouts(): void
    {
        $p = $this->property(['company_commission_amount' => 18480, 'company_commission_currency' => 'TJS']);
        $this->participant($p, $this->agent, null);
        $this->participant($p, $this->user('agent', 2), null, 'assistant');
        foreach ([$this->admin, $this->confirmer] as $actor) {
            Sanctum::actingAs($actor);
            $this->getJson('/api/agent-ratings?month=2026-11')->assertOk()
                ->assertJsonPath('summary.income_basis', 'company')
                ->assertJsonPath('summary.company_income_minor', 1848000)
                ->assertJsonPath('summary.missing_company_income_count', 0)
                ->assertJsonPath('summary.score_minor', 0);
            $metrics = collect($this->getJson('/api/agent-dashboard?month=2026-11')->assertOk()->json('metrics'))->keyBy('key');
            self::assertSame(1848000, $metrics['revenue']['value']);
            self::assertSame('complete', $metrics['revenue']['status']);
        }
        DB::table('properties')->where('id', $p->id)->update(['company_commission_amount' => null]);
        $this->getJson('/api/agent-ratings?month=2026-11')->assertOk()
            ->assertJsonPath('summary.missing_company_income_count', 1);
        Sanctum::actingAs($this->agent);
        $this->getJson('/api/agent-ratings?month=2026-11&scope=own')->assertForbidden();
    }

    public function test_company_dashboard_and_agent_dashboard_use_consistent_listing_counts(): void
    {
        $helper = $this->user('agent', 2);
        $p = $this->property(['company_commission_amount' => 18480, 'company_commission_currency' => 'TJS']);
        DB::table('properties')->where('id', $p->id)->update(['created_at' => '2026-11-04 12:00:00']);
        $this->participant($p, $this->agent, '100');
        $this->participant($p, $helper, '50', 'assistant');
        $response = $this->getJson('/api/agent-dashboard?month=2026-11')->assertOk()
            ->assertJsonPath('scope', 'all')->assertJsonPath('scope_label', 'Вся компания')->assertJsonCount(0, 'goals');
        $metrics = collect($response->json('metrics'))->keyBy('key');
        self::assertSame(1848000, $metrics['revenue']['value']);
        self::assertSame('Доход компании', $metrics['revenue']['label']);
        self::assertSame(1, $metrics['deals']['value']);
        self::assertSame(1, $metrics['objects']['value']);
        self::assertSame([['property_id' => $p->id, 'date' => '2026-11-04']], $metrics['objects']['events']);
        foreach (['objects', 'shows', 'contracts', 'deposits', 'active_deposits'] as $key) {
            self::assertCount($metrics[$key]['value'] ?? 0, $metrics[$key]['events']);
        }
        foreach ($metrics as $metric) {
            if ($metric['status'] !== 'unavailable') {
                self::assertSame($metric['value'], array_sum(array_column($metric['series'], 'value')));
            }
        }
        Sanctum::actingAs($helper);
        $personal = $this->getJson('/api/agent-dashboard?month=2026-11')->assertOk()->assertJsonPath('scope', 'own');
        self::assertSame(5000, collect($personal->json('metrics'))->firstWhere('key', 'revenue')['value']);
    }

    public function test_dashboard_event_details_follow_agent_scope_and_keep_repeated_shows(): void
    {
        Schema::table('properties', function ($table) {
            $table->integer('deposit_user_id')->nullable();
            $table->integer('contract_type_id')->nullable();
            $table->timestamp('deposit_received_at')->nullable();
            $table->timestamp('contract_signed_at')->nullable();
        });
        Schema::create('bookings', function ($table) {
            $table->id();
            $table->integer('property_id');
            $table->integer('agent_id');
            $table->string('client_name')->nullable();
            $table->integer('client_id')->nullable();
            $table->integer('crm_client_id')->nullable();
            $table->integer('co_agent_id')->nullable();
            $table->string('status');
            $table->timestamp('start_time');
        });
        $day = '2026-11-04 12:00:00';
        $ids = [];
        foreach ([$this->agent, $this->user('agent', 2)] as $agent) {
            $id = $this->property(['agent_id' => $agent->id, 'moderation_status' => 'deposit'])->id;
            $ids[] = $id;
            DB::table('properties')->where('id', $id)->update(['created_at' => $day, 'deposit_user_id' => $agent->id,
                'deposit_received_at' => $day, 'contract_type_id' => 2, 'contract_signed_at' => $day]);
            foreach (['completed', 'completed', 'cancelled'] as $index => $status) {
                DB::table('bookings')->insert(['agent_id' => $agent->id, 'property_id' => $id,
                    'status' => $status, 'start_time' => $index ? '2026-11-04 13:30:00' : $day,
                    'client_name' => 'Клиент '.$index, 'co_agent_id' => $index ? $this->confirmer->id : null]);
            }
        }
        Sanctum::actingAs($this->agent);
        $metrics = collect($this->getJson('/api/agent-dashboard?month=2026-11')->assertOk()->json('metrics'))->keyBy('key');
        $event = ['property_id' => $ids[0], 'date' => '2026-11-04'];
        foreach (['objects', 'contracts', 'deposits', 'active_deposits'] as $key) {
            self::assertSame([$event], $metrics[$key]['events'], $key);
        }
        self::assertSame([
            $event + ['time'=>'18:30', 'agent_name'=>$this->agent->name, 'co_agent_name'=>$this->confirmer->name, 'client_name'=>'Клиент 1'],
            $event + ['time'=>'17:00', 'agent_name'=>$this->agent->name, 'co_agent_name'=>null, 'client_name'=>'Клиент 0'],
        ], $metrics['shows']['events']);
        $private = $this->withHeader('X-Aura-Client-Presentation', '1')->getJson('/api/agent-dashboard?month=2026-11');
        if ($private->status() !== 403) {
            $privateEvents = collect($private->assertOk()->json('metrics'))->keyBy('key')['shows']['events'];
            self::assertSame([$event + ['restricted'=>true], $event + ['restricted'=>true]], $privateEvents);
        } else {
            $private->assertForbidden();
        }
    }

    public function test_dashboard_filters_by_visible_branch_and_group_without_double_counting(): void
    {
        \Illuminate\Support\Facades\Schema::table('branches', fn ($t) => $t->boolean('is_hidden')->default(false));
        \Illuminate\Support\Facades\Schema::table('properties', fn ($t) => $t->string('offer_type')->default('sale'));
        DB::table('branches')->insert(['id' => 2, 'name' => 'Второй']);
        DB::table('branches')->insert(['id' => 3, 'name' => 'Скрытый', 'is_hidden' => true]);
        DB::table('branch_groups')->insert(['id' => 3, 'branch_id' => 2, 'name' => 'Группа 3']);
        \Illuminate\Support\Facades\Schema::table('branch_groups', fn ($t) => $t->boolean('is_archived')->default(false));
        DB::table('branch_groups')->insert(['id' => 4, 'branch_id' => 1, 'name' => 'Архив', 'is_archived' => true]);
        $closer = $this->user('agent', 3);
        $closer->forceFill(['branch_id' => 2])->saveQuietly();
        $sale = $this->property(['sale_user_id' => $closer->id, 'company_commission_amount' => 3340, 'company_commission_currency' => 'TJS']);
        $this->participant($sale, $this->agent, '50', 'partner');
        $this->participant($sale, $closer, '100');
        $rent = $this->property(['moderation_status' => 'rented', 'company_commission_amount' => 100, 'company_commission_currency' => 'TJS']);
        DB::table('properties')->where('id', $rent->id)->update(['offer_type' => 'rent']);
        $this->participant($rent, $this->agent, '50');
        $url = '/api/agent-dashboard?month=2026-11';
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'branches')->assertJsonCount(3, 'groups')->assertJsonPath('metrics.0.value', 344000);
        $this->getJson($url.'&branch_group_id=4')->assertForbidden();
        foreach (['all' => 1, 'sale' => 1, 'rental' => 0] as $kind => $count) {
            $response = $this->getJson($url.'&kind='.$kind.'&branch_id=2&branch_group_id=3')->assertOk()
                ->assertJsonPath('scope_label', 'Второй · Группа 3')->assertJsonPath('metrics.0.value', 334000 * $count)
                ->assertJsonPath('metrics.1.value', $count)->assertJsonCount($count, 'metrics.1.listings');
            self::assertSame(334000 * $count, array_sum(array_column($response->json('metrics.0.series'), 'value')));
        }
        $this->getJson($url.'&branch_id=1')->assertOk()->assertJsonPath('metrics.0.value', 10000);
        $this->getJson($url.'&branch_group_id=2')->assertOk()->assertJsonPath('metrics.1.value', 0);
        $this->getJson($url.'&branch_id=1&branch_group_id=3')->assertForbidden();
        $this->getJson($url.'&branch_id=3')->assertForbidden();
        Sanctum::actingAs($this->agent);
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'branches')->assertJsonCount(0, 'groups');
        $this->getJson($url.'&branch_id=1')->assertForbidden();
    }

    public function test_dashboard_keeps_sales_and_company_income_in_the_group_at_closing(): void
    {
        (require database_path('migrations/2026_12_12_130000_preserve_deal_organization.php'))->up();
        $sale = $this->property(['company_commission_amount' => 5000, 'company_commission_currency' => 'TJS']);
        app(ResultFactService::class)->record($sale, (string) Str::uuid());
        $this->assertDatabaseHas('property_deal_organizations', [
            'property_id' => $sale->id, 'user_id' => $this->agent->id, 'branch_group_id' => 1,
        ]);
        $url = '/api/agent-dashboard?month=2026-11&kind=sale';
        $assertSale = function () use ($url, $sale) {
            $response = $this->getJson($url.'&branch_id=1&branch_group_id=1')->assertOk()
                ->assertJsonPath('metrics.0.value', 500000)->assertJsonPath('metrics.1.value', 1)
                ->assertJsonPath('metrics.0.listings.0.property_id', $sale->id)
                ->assertJsonPath('metrics.1.listings.0.property_id', $sale->id);
            self::assertSame(500000, array_sum(array_column($response->json('metrics.0.series'), 'value')));
            $this->getJson($url.'&branch_group_id=2')->assertOk()
                ->assertJsonPath('metrics.0.value', 0)->assertJsonPath('metrics.1.value', 0)
                ->assertJsonCount(0, 'metrics.1.listings');
        };
        $this->agent->forceFill(['branch_group_id' => 2])->saveQuietly();
        $assertSale();
        $this->agent->forceFill(['branch_group_id' => 1])->saveQuietly();
        $assertSale();

        // Legacy deals can have a KPI fact without a separate organization snapshot.
        DB::table('property_deal_organizations')->where('property_id', $sale->id)->delete();
        DB::table('branches')->insert(['id' => 2, 'name' => 'Второй']);
        $this->agent->forceFill(['branch_id' => 2, 'branch_group_id' => null])->saveQuietly();
        $assertSale();
        $this->getJson($url.'&branch_id=2')->assertOk()->assertJsonPath('metrics.1.value', 0);
    }

    public function test_accounting_dashboard_matches_admin_without_rating_or_admin_access(): void
    {
        DB::table('branches')->insert(['id' => 2, 'name' => 'Бухгалтерия']);
        $accountant = $this->user('accountant', 2);
        $accountant->forceFill(['branch_id' => 2, 'branch_group_id' => null])->saveQuietly();
        $grants = ['kpi.reports.view', 'kpi.reports.scope.own', 'property_reports.scope.all', 'properties.reports.economics'];
        $accountant->role->forceFill(['permissions' => $grants])->save();
        $sale = $this->property(['company_commission_amount' => 18480, 'company_commission_currency' => 'TJS']);
        $this->participant($sale, $this->agent, '100');
        $url = '/api/agent-dashboard?month=2026-11';
        $admin = $this->getJson($url)->assertOk()->json('metrics');

        Sanctum::actingAs($accountant);
        $response = $this->getJson($url)->assertOk()->assertJsonPath('scope', 'all')
            ->assertJsonPath('can_view_rating', false)->assertJsonCount(0, 'goals');
        self::assertSame($admin, $response->json('metrics'));
        self::assertSame(1848000, collect($admin)->firstWhere('key', 'revenue')['value']);
        $this->getJson('/api/agent-ratings?month=2026-11')->assertForbidden();
        $this->getJson('/api/rbac/roles/'.$accountant->role_id.'/history')->assertForbidden();

        foreach (['property_reports.scope.all', 'properties.reports.economics'] as $permission) {
            $accountant->role->forceFill(['permissions' => array_values(array_diff($grants, [$permission]))])->save();
            $this->getJson($url)->assertOk()->assertJsonPath('scope', 'own');
        }
        $accountant->role->forceFill(['permissions' => [...$grants, 'data.scope.assigned_groups']])->save();
        $this->getJson($url)->assertOk()->assertJsonPath('scope', 'own');
    }

    public function test_advertising_report_filters_receipts_and_preserves_whole_payment_totals(): void
    {
        (require database_path('migrations/2026_12_26_193000_create_advertising_payments.php'))->up();
        (require database_path('migrations/2026_12_26_200000_add_target_to_advertising_payments.php'))->up();
        $accountant = $this->user('accountant', 1);
        $second = $this->user('agent', 2);
        $url = '/api/reports/advertising?date_from=2026-11-01&date_to=2026-11-30';
        Sanctum::actingAs($second);
        $this->getJson($url)->assertForbidden();
        Sanctum::actingAs($accountant);
        $this->getJson('/api/reports/advertising?date_from=2026-11-02&date_to=2026-11-01')->assertUnprocessable();
        $this->getJson($url)->assertOk()->assertJsonPath('summary.gross_minor', 0);
        $record = function (int $property, string $date, int $group, bool $split, bool $void = false) use ($accountant, $second) {
            $id = DB::table('advertising_payments')->insertGetId([
                'request_id'=>(string) Str::uuid(), 'property_id'=>$property, 'kind'=>'sale', 'paid_on'=>$date,
                'received_by'=>$accountant->id, 'gross_minor'=>100001, 'target_minor'=>$split ? 20000 : 0, 'company_minor'=>$split ? 50000 : 100001,
                'created_at'=>now(), 'branch_id'=>1, 'branch_group_id'=>$group, 'voided_at'=>$void ? now() : null,
            ]);
            if ($split) DB::table('advertising_payouts')->insert([
                ['payment_id'=>$id, 'agent_id'=>$this->agent->id, 'amount_minor'=>20000],
                ['payment_id'=>$id, 'agent_id'=>$second->id, 'amount_minor'=>10001],
            ]);
        };
        $record(51, '2026-11-01', 1, true);
        $record(51, '2026-11-30', 1, false);
        $record(52, '2026-11-10', 2, true);
        $record(51, '2026-11-11', 1, true, true);
        $record(51, '2026-10-31', 1, true);
        $this->getJson($url)->assertOk()->assertJsonPath('summary.object_count', 2)
            ->assertJsonPath('summary.payment_count', 3)->assertJsonPath('summary.gross_minor', 300003)
            ->assertJsonPath('summary.target_minor', 40000)->assertJsonPath('summary.company_minor', 200001)->assertJsonPath('summary.agents_minor', 60002)
            ->assertJsonPath('objects.0.property_id', 51)->assertJsonCount(2, 'objects.0.payments')
            ->assertJsonCount(2, 'objects.0.payments.1.agents');
        $this->getJson($url.'&branch_id=1&branch_group_id=1&agent_id='.$second->id)->assertOk()
            ->assertJsonCount(1, 'objects')->assertJsonPath('objects.0.selected_minor', 10001)
            ->assertJsonPath('summary.selected_minor', 10001)->assertJsonPath('summary.gross_minor', 100001)
            ->assertJsonPath('summary.agents_minor', 30001)->assertJsonPath('objects.0.target_minor', 20000)->assertJsonPath('summary.company_minor', 50000);
        $this->getJson($url.'&branch_id=2')->assertJsonCount(0, 'objects');
        $this->getJson($url.'&property_id=51')->assertJsonPath('summary.payment_count', 2);
        foreach (range(60, 70) as $id) $record($id, '2026-11-18', 1, false);
        $this->getJson($url.'&page=2&per_page=10')->assertJsonCount(3, 'objects')
            ->assertJsonPath('summary.object_count', 13)->assertJsonPath('summary.payment_count', 14);
    }

    public function test_advertising_is_income_without_a_closing_and_private_to_each_agent(): void
    {
        (require database_path('migrations/2026_12_26_193000_create_advertising_payments.php'))->up();
        (require database_path('migrations/2026_12_26_200000_add_target_to_advertising_payments.php'))->up();
        $other = $this->user('agent', 2);
        $id = DB::table('advertising_payments')->insertGetId([
            'request_id'=>(string) Str::uuid(), 'property_id'=>111, 'kind'=>'rental', 'paid_on'=>'2026-11-01',
            'received_by'=>$this->confirmer->id, 'gross_minor'=>120001, 'target_minor'=>20000, 'company_minor'=>70000,
            'created_at'=>now(), 'branch_id'=>1, 'branch_group_id'=>1,
        ]);
        DB::table('advertising_payouts')->insert([
            ['payment_id'=>$id, 'agent_id'=>$this->agent->id, 'amount_minor'=>20000],
            ['payment_id'=>$id, 'agent_id'=>$other->id, 'amount_minor'=>10001],
        ]);
        $url = '/api/agent-dashboard?month=2026-11';
        Sanctum::actingAs($this->confirmer);
        $this->getJson($url)->assertOk()->assertJsonPath('metrics.0.value', 70000)
            ->assertJsonPath('metrics.1.value', 0)->assertJsonPath('advertising.0.target_minor', 20000)->assertJsonPath('advertising.0.gross_minor', 120001);
        $this->getJson($url.'&branch_id=1&branch_group_id=1')->assertOk()->assertJsonPath('metrics.0.value', 70000);
        $this->getJson($url.'&branch_group_id=2')->assertOk()->assertJsonPath('metrics.0.value', 0);
        $this->getJson('/api/agent-dashboard?month=2026-10')->assertOk()->assertJsonCount(0, 'advertising');
        $this->getJson($url.'&kind=sale')->assertJsonPath('metrics.0.value', 0);
        Sanctum::actingAs($this->agent);
        $this->getJson($url.'&kind=rental')->assertOk()->assertJsonPath('metrics.0.value', 20000)
            ->assertJsonCount(1,'advertising')->assertJsonMissingPath('advertising.0.gross_minor');
        DB::table('advertising_payments')->where('id',$id)->update(['voided_at'=>now()]);
        $this->getJson($url)->assertJsonPath('metrics.0.value', 0);
    }

    public function test_dashboard_details_reconcile_totals_and_do_not_expose_other_agents_income(): void
    {
        $helper = $this->user('agent', 2);
        $p = $this->property(['company_commission_amount' => 18480, 'company_commission_currency' => 'TJS']);
        $this->participant($p, $this->agent, '9240');
        $this->participant($p, $helper, '9240', 'assistant');
        $undated = $this->property(['sold_at' => null]);
        $this->participant($undated, $this->agent, '50');
        $deleted = $this->property();
        DB::table('properties')->where('id', $deleted->id)->update(['deleted_at' => now()]);
        $this->participant($deleted, $this->agent, '100');
        $rental = $this->property(['moderation_status' => 'rented', 'company_commission_amount' => null]);
        $this->participant($rental, $this->agent, null);
        $metrics = collect($this->getJson('/api/agent-dashboard?month=2026-11&kind=sale')->assertOk()->json('metrics'))->keyBy('key');
        self::assertSame('complete', $metrics['deals']['status']);
        self::assertSame('complete', $metrics['revenue']['status']);
        $this->getJson('/api/agent-dashboard?month=2026-11')->assertOk()
            ->assertJsonPath('undated_closings.sale', 1)->assertJsonPath('undated_closings.rental', 0)
            ->assertJsonPath('metrics.1.label', 'Закрытые сделки');
        $this->getJson('/api/agent-dashboard?month=2026-11&kind=rental')->assertOk()
            ->assertJsonPath('undated_closings.sale', 0)->assertJsonPath('metrics.1.label', 'Арендные сделки')
            ->assertJsonPath('metrics.0.status', 'partial');
        self::assertSame([$p->id], array_column($metrics['deals']['listings'], 'property_id'));
        self::assertCount($metrics['deals']['value'], $metrics['deals']['listings']);
        self::assertSame($metrics['revenue']['value'], array_sum(array_column($metrics['revenue']['listings'], 'amount_minor')));
        self::assertSame(1848000, $metrics['revenue']['listings'][0]['amount_minor']);
        $rentalMetrics = collect($this->getJson('/api/agent-dashboard?month=2026-11&kind=rental')->assertOk()->json('metrics'))->keyBy('key');
        self::assertSame([$rental->id], array_column($rentalMetrics['deals']['listings'], 'property_id'));
        self::assertNull($rentalMetrics['revenue']['listings'][0]['amount_minor']);
        self::assertTrue($rentalMetrics['revenue']['listings'][0]['amount_incomplete']);
        Sanctum::actingAs($helper);
        $own = collect($this->getJson('/api/agent-dashboard?month=2026-11')->assertOk()->json('metrics'))->keyBy('key');
        self::assertSame([], $own['deals']['listings']);
        self::assertSame([$p->id], array_column($own['revenue']['listings'], 'property_id'));
        self::assertSame(924000, $own['revenue']['listings'][0]['amount_minor']);
    }

    public function test_month_boundaries_future_and_undated_closings_are_handled_in_dushanbe_time(): void
    {
        config(['app.timezone' => 'UTC']);
        foreach (['2026-10-31 18:59:59', '2026-10-31 19:00:00', '2026-11-30 19:00:00', '2026-11-10 00:00:00', null] as $date) {
            $p = $this->property(['sold_at' => $date]);
            $this->participant($p, $this->agent, '100');
        }
        $this->getJson('/api/agent-ratings?month=2026-11')->assertOk()->assertJsonPath('summary.deal_count', 1)
            ->assertJsonPath('summary.score_minor', 10000)->assertJsonPath('excluded_count', 1);
        Sanctum::actingAs($this->agent);
        $metrics = collect($this->getJson('/api/agent-dashboard?month=2026-11')->assertOk()->json('metrics'))->keyBy('key');
        self::assertSame(1, $metrics['deals']['value']);
        self::assertSame('2026-11-01', $metrics['revenue']['series'][0]['date']);
        self::assertSame(10000, $metrics['revenue']['series'][0]['value']);
    }

    public function test_ties_top_fifteen_and_zero_amount_have_stable_ranks(): void
    {
        for ($i = 0; $i < 18; $i++) {
            $agent = $this->user('agent', 1);
            $p = $this->property();
            $this->participant($p, $agent, $i < 14 ? (string) (20000 - $i * 100) : ($i === 17 ? '0' : '1000'));
        }
        $result = $this->getJson('/api/agent-ratings?month=2026-11')->assertOk()->json();
        self::assertCount(17, $result['rows']);
        self::assertSame([15, 15, 15], array_column(array_slice($result['rows'], 14), 'rank'));
        self::assertSame(17, $result['total_ranked']);
        $this->getJson('/api/agent-ratings/participants?snapshot_id='.$result['snapshot_id'])->assertOk()->assertJsonCount(19, 'rows');
    }

    public function test_rating_amounts_are_private_in_leaders_pages_offices_and_breakdowns(): void
    {
        $other = $this->user('agent', 2);
        $p = $this->property();
        $this->participant($p, $this->agent, '100');
        $this->participant($p, $other, '555', 'assistant');
        $url = '/api/agent-ratings?month=2026-11';
        Sanctum::actingAs($this->agent);
        $snapshot = $this->getJson($url)->assertOk()->assertJsonPath('rows.0.rank', 1)
            ->assertJsonPath('rows.0.score_minor', null)->assertJsonPath('rows.0.can_view_details', false)
            ->assertJsonPath('leaders.0.score_minor', null)->assertJsonPath('me.score_minor', 10000)
            ->assertJsonPath('rows.1.score_minor', 10000)->assertJsonPath('summary', null)->json('snapshot_id');
        $this->getJson('/api/agent-ratings/participants?snapshot_id='.$snapshot)->assertOk()
            ->assertJsonPath('rows.0.score_minor', null)->assertJsonPath('leaders.0.score_minor', null);
        $this->getJson($url.'&category=offices')->assertForbidden();
        $this->getJson('/api/agent-ratings/'.$other->id.'/breakdown?snapshot_id='.$snapshot)->assertForbidden();
        $this->getJson('/api/agent-ratings/'.$this->agent->id.'/breakdown?snapshot_id='.$snapshot)
            ->assertOk()->assertJsonPath('total_minor', 10000);
        Sanctum::actingAs($this->user('owner', 1));
        $this->getJson($url)->assertOk()->assertJsonPath('summary', null)->assertJsonPath('rows.0.score_minor', null);
        $this->getJson($url.'&category=offices')->assertForbidden();
        foreach ([$this->user('accountant', 1), $this->admin, $this->confirmer] as $actor) {
            Sanctum::actingAs($actor);
            $this->getJson($url.'&category=offices')->assertOk()->assertJsonPath('office_rows.0.score_minor', 65500);
            $id = $this->getJson($url)->assertOk()->assertJsonPath('leaders.0.score_minor', 55500)
                ->assertJsonPath('summary.score_minor', 65500)->json('snapshot_id');
            $this->getJson('/api/agent-ratings/'.$other->id.'/breakdown?snapshot_id='.$id)
                ->assertOk()->assertJsonPath('total_minor', 55500);
        }
    }

    public function test_rating_limits_managers_to_current_members_even_after_transfer(): void
    {
        Schema::create('rop_branch_groups', function ($table) {
            $table->integer('rop_id');
            $table->integer('branch_group_id');
        });
        $rop = $this->user('rop', 1);
        DB::table('rop_branch_groups')->insert(['rop_id' => $rop->id, 'branch_group_id' => 1]);
        $director = $this->user('branch_director', 1);
        $p = $this->property();
        $other = $this->user('agent', 2);
        $this->participant($p, $this->agent, '100');
        $this->participant($p, $other, '555', 'assistant');
        $url = '/api/agent-ratings?month=2026-11';
        Sanctum::actingAs($rop);
        $id = $this->getJson($url)->assertOk()->assertJsonCount(1, 'rows')
            ->assertJsonPath('rows.0.score_minor', 10000)->json('snapshot_id');
        $this->getJson('/api/agent-ratings/'.$other->id.'/breakdown?snapshot_id='.$id)->assertForbidden();
        $this->getJson($url.'&category=offices')->assertForbidden();
        $this->agent->forceFill(['branch_group_id' => 2])->saveQuietly();
        $this->getJson('/api/agent-ratings/participants?snapshot_id='.$id)->assertForbidden();
        Sanctum::actingAs($director);
        $this->getJson($url.'&category=offices')->assertForbidden();
        $id = $this->getJson($url)->assertOk()->assertJsonCount(2, 'rows')
            ->assertJsonPath('rows.0.score_minor', 55500)->assertJsonPath('rows.1.score_minor', 10000)->json('snapshot_id');
        DB::table('branches')->insert(['id' => 2, 'name' => 'Другой филиал']);
        $other->forceFill(['branch_id' => 2])->saveQuietly();
        $this->getJson('/api/agent-ratings/'.$other->id.'/breakdown?snapshot_id='.$id)->assertForbidden();
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.score_minor', 10000);
    }

    public function test_snapshot_access_revocation_and_peer_financial_details_remain_protected(): void
    {
        $p = $this->property();
        $other = $this->user('agent', 2);
        $this->participant($p, $other, '100');
        Sanctum::actingAs($this->agent);
        $id = $this->getJson('/api/agent-ratings?month=2026-11')->assertOk()->json('snapshot_id');
        $this->getJson('/api/agent-ratings/'.$other->id.'/breakdown?snapshot_id='.$id)->assertForbidden();
        $this->agent->role->forceFill(['permissions' => ['agent_rating.view', 'agent_rating.scope.own']])->save();
        $this->agent->unsetRelation('role');
        $this->getJson('/api/agent-ratings/participants?snapshot_id='.$id)->assertForbidden();
    }

    public function test_hidden_branches_are_excluded_and_crm_only_commissions_do_not_enter_rating(): void
    {
        $this->crmFixture();
        $this->crmDeal(['meta' => json_encode(['transaction_kind' => 'sale'])]);
        app(RatingSources::class)->sync(true);
        $this->getJson('/api/agent-ratings?month=2026-11')->assertOk()->assertJsonPath('summary.score_minor', 0)->assertJsonPath('data_quality', 'complete');
        (require database_path('migrations/2026_10_16_010000_add_branch_visibility.php'))->up();
        $p = $this->property();
        $this->participant($p, $this->agent, '100');
        DB::table('branches')->where('id', 1)->update(['is_hidden' => true]);
        $this->getJson('/api/agent-ratings?month=2026-11')->assertOk()->assertJsonPath('summary.deal_count', 0);
        $metrics = collect($this->getJson('/api/agent-dashboard?month=2026-11')->assertOk()->json('metrics'))->keyBy('key');
        self::assertSame(0, $metrics['deals']['value']);
        self::assertSame([], $metrics['deals']['listings']);
        self::assertSame([], $metrics['revenue']['listings']);
    }

    private function crmFixture(): void
    {
        \Illuminate\Support\Facades\Schema::create('crm_deal_pipelines', function ($t) {
            $t->id();
            $t->string('code')->nullable();
        });
        \Illuminate\Support\Facades\Schema::create('crm_deal_stages', function ($t) {
            $t->id();
            $t->boolean('is_closed');
            $t->boolean('is_lost')->default(false);
        });
        \Illuminate\Support\Facades\Schema::create('crm_deals', function ($t) {
            $t->id();
            $t->unsignedBigInteger('pipeline_id');
            $t->unsignedBigInteger('stage_id');
            $t->unsignedBigInteger('primary_property_id')->nullable();
            $t->unsignedBigInteger('responsible_agent_id');
            $t->unsignedBigInteger('branch_id');
            $t->unsignedBigInteger('branch_group_id')->nullable();
            $t->decimal('actual_company_income', 16, 2)->nullable();
            $t->string('actual_company_income_currency')->nullable();
            $t->json('meta')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
        DB::table('crm_deal_pipelines')->insert(['id' => 1, 'code' => null]);
        DB::table('crm_deal_stages')->insert([['id' => 1, 'is_closed' => true], ['id' => 2, 'is_closed' => false]]);
    }

    private function crmDeal(array $overrides): int
    {
        return DB::table('crm_deals')->insertGetId(array_replace(['pipeline_id' => 1, 'stage_id' => 1, 'primary_property_id' => null,
            'responsible_agent_id' => $this->agent->id, 'branch_id' => 1, 'branch_group_id' => 1, 'actual_company_income' => 10000,
            'actual_company_income_currency' => 'TJS', 'meta' => '{}', 'closed_at' => '2026-11-04 10:00:00'], $overrides));
    }
}
