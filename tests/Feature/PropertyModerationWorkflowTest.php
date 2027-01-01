<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsurePropertyModerationIdempotency;
use App\Models\Property;
use App\Models\PropertyDuplicateCandidate;
use App\Models\PropertyModerationCase;
use App\Models\PropertyPromotion;
use App\Models\Role;
use App\Models\User;
use App\Services\PropertyDuplicateService;
use App\Services\PropertyModeration\PropertyModerationAccess;
use App\Services\PropertyModeration\PropertyModerationService;
use App\Services\PropertyModeration\PropertyPromotionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PropertyModerationWorkflowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Property::unsetEventDispatcher();
        Schema::dropAllTables();
        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->timestamps();
        });
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('phone')->unique();
            $table->string('password')->nullable();
            $table->foreignId('role_id');
            $table->foreignId('branch_id')->nullable();
            $table->foreignId('branch_group_id')->nullable();
            $table->string('status')->default('active');
            $table->rememberToken();
            $table->timestamps();
        });
        Schema::create('properties', function (Blueprint $table): void {
            $table->id();
            $table->string('title')->nullable();
            $table->text('description')->nullable();
            $table->unsignedBigInteger('type_id')->nullable();
            $table->unsignedBigInteger('status_id')->nullable();
            $table->unsignedBigInteger('location_id')->nullable();
            $table->unsignedBigInteger('repair_type_id')->nullable();
            $table->decimal('price', 15, 2);
            $table->decimal('discount_price', 15, 2)->nullable();
            $table->string('currency', 3)->default('TJS');
            $table->string('offer_type')->default('sale');
            $table->integer('rooms')->nullable();
            $table->decimal('total_area', 10, 2)->nullable();
            $table->integer('floor')->nullable();
            $table->integer('total_floors')->nullable();
            $table->string('district')->nullable();
            $table->string('address')->nullable();
            $table->string('owner_phone')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('agent_id')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('branch_group_id')->nullable();
            $table->string('moderation_status')->default('pending');
            $table->string('listing_type')->default('regular');
            $table->timestamps();
        });
        Schema::create('property_photos', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('property_id');
            $table->string('file_path');
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('branches', function (Blueprint $table): void {
            $table->id(); $table->string('name'); $table->timestamps();
        });
        DB::table('branches')->insert([['id' => 1, 'name' => 'One'], ['id' => 2, 'name' => 'Two']]);
        (require database_path('migrations/2026_03_09_120000_create_branch_groups_table.php'))->up();
        DB::table('branch_groups')->insert(['id' => 1, 'branch_id' => 1, 'name' => 'Assigned']);
        (require database_path('migrations/2026_09_08_120000_create_rop_group_access.php'))->up();
        (require database_path('migrations/2026_09_04_100000_add_property_moderation_workflow.php'))->up();
        (require database_path('migrations/2026_11_16_100000_add_escalated_at_to_property_moderation_cases.php'))->up();
        (require database_path('migrations/2025_06_23_004510_create_notifications_table.php'))->up();
        (require database_path('migrations/2026_04_04_180000_expand_notifications_table.php'))->up();
    }

    public function test_migration_backfills_published_state_and_price_baseline(): void
    {
        [$agent] = $this->users();
        $migration = require database_path('migrations/2026_09_04_100000_add_property_moderation_workflow.php');
        $migration->down();
        $id = DB::table('properties')->insertGetId([
            'price' => 100000, 'currency' => 'TJS', 'created_by' => $agent->id,
            'moderation_status' => 'approved', 'listing_type' => 'vip',
        ]);
        $migration->up();
        $property = Property::findOrFail($id);

        $this->assertSame('published', $property->publication_status);
        $this->assertSame('100000.00', $property->approved_effective_price);
        $this->assertSame('regular', $property->listing_type);
        $this->assertDatabaseHas('property_promotions', [
            'property_id' => $id, 'type' => 'vip', 'status' => 'requested', 'source' => 'system_backfill',
        ]);
    }

    public function test_protected_publication_and_promotion_fields_are_rejected(): void
    {
        [$agent] = $this->users();
        $service = $this->moderation();

        try {
            $service->assertNoProtectedFields(Request::create('/', 'PUT', [
                'moderation_status' => 'approved',
                'listing_type' => 'vip',
            ]), [], $agent);
            $this->fail('Protected fields must be rejected.');
        } catch (HttpResponseException $exception) {
            $this->assertSame(422, $exception->getResponse()->getStatusCode());
            $this->assertSame('PROMOTION_PROTECTED_FIELD', json_decode($exception->getResponse()->getContent(), true)['code']);
            $this->assertDatabaseHas('property_moderation_events', [
                'property_id' => null,
                'event_type' => 'protected_field_attempt',
                'actor_id' => $agent->id,
            ]);
        }
    }

    public function test_price_increase_is_unpublished_until_an_independent_moderator_approves(): void
    {
        [$agent, $rop] = $this->users();
        $service = $this->moderation();
        $property = Property::create($this->propertyPayload($agent, [
            'moderation_status' => 'approved',
            'publication_status' => 'published',
            'approved_price' => 100_000,
            'approved_effective_price' => 100_000,
            'approved_currency' => 'TJS',
            'approved_content_snapshot' => ['price' => 100_000, 'currency' => 'TJS'],
            'moderation_version' => 1,
        ]));
        $promotion = PropertyPromotion::create([
            'property_id' => $property->id,
            'type' => 'vip',
            'status' => PropertyPromotion::STATUS_ACTIVE,
            'requested_by' => $agent->id,
            'requested_at' => now(),
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(6),
            'version' => 1,
        ]);

        $property->price = 130_000;
        $outcome = $service->evaluateUpdate($property, $agent);
        $property->save();
        $service->recordUpdateOutcome($property, $agent, $outcome);

        $this->assertSame('pending', $property->fresh()->publication_status);
        $this->assertSame(PropertyPromotion::STATUS_SUSPENDED, $promotion->fresh()->status);
        $case = PropertyModerationCase::where('property_id', $property->id)->where('type', 'price_increase')->firstOrFail();
        $approved = $service->approveCase($case, $rop, 'Цена подтверждена владельцем');
        $this->assertSame('published', $approved->publication_status);
        $this->assertSame('130000.00', $approved->approved_effective_price);
        $this->assertSame(PropertyPromotion::STATUS_SUSPENDED, $promotion->fresh()->status);
        $this->assertSame('regular', $approved->fresh()->listing_type);
    }

    public function test_owner_price_update_does_not_change_public_price_or_start_moderation(): void
    {
        (require database_path('migrations/2026_11_05_100000_add_owner_price_to_properties.php'))->up();
        [$agent] = $this->users();
        $property = Property::create($this->propertyPayload($agent, [
            'owner_price' => 80000, 'moderation_status' => 'approved', 'publication_status' => 'published',
            'approved_price' => 100000, 'approved_effective_price' => 100000, 'approved_currency' => 'TJS',
            'approved_content_snapshot' => ['price' => 100000, 'currency' => 'TJS'], 'moderation_version' => 1,
        ]));
        $property->owner_price = 85000;
        $outcome = $this->moderation()->evaluateUpdate($property, $agent);
        $property->save();
        $this->moderation()->recordUpdateOutcome($property, $agent, $outcome);

        $this->assertSame('published', $property->fresh()->publication_status);
        $this->assertSame('100000.00', $property->fresh()->approved_effective_price);
        $this->assertSame('85000.00', $property->fresh()->owner_price);
        $this->assertArrayNotHasKey('owner_price', $property->fresh()->approved_content_snapshot);
        $this->assertDatabaseCount('property_moderation_cases', 0);
    }

    public function test_price_decrease_stays_published_and_becomes_the_new_baseline(): void
    {
        [$agent] = $this->users();
        $service = $this->moderation();
        $property = Property::create($this->propertyPayload($agent, [
            'moderation_status' => 'approved',
            'publication_status' => 'published',
            'approved_price' => 100_000,
            'approved_effective_price' => 100_000,
            'approved_currency' => 'TJS',
            'moderation_version' => 1,
        ]));

        $property->price = 90_000;
        $outcome = $service->evaluateUpdate($property, $agent);
        $property->save();
        $service->recordUpdateOutcome($property, $agent, $outcome);

        $this->assertSame('published', $property->fresh()->publication_status);
        $this->assertSame('90000.00', $property->fresh()->approved_effective_price);
        $this->assertDatabaseCount('property_moderation_cases', 0);
    }

    public function test_one_somoni_tjs_increase_stays_published_and_becomes_the_new_baseline(): void
    {
        [$agent] = $this->users();
        $service = $this->moderation();
        $property = Property::create($this->propertyPayload($agent, [
            'moderation_status' => 'approved',
            'publication_status' => 'published',
            'approved_price' => 100_000,
            'approved_effective_price' => 100_000,
            'approved_currency' => 'TJS',
            'approved_content_snapshot' => ['price' => 100_000, 'currency' => 'TJS'],
            'moderation_version' => 1,
        ]));

        $property->price = 100_001;
        $outcome = $service->evaluateUpdate($property, $agent);
        $property->save();
        $service->recordUpdateOutcome($property, $agent, $outcome);

        $this->assertSame('published', $property->fresh()->publication_status);
        $this->assertSame('100001.00', $property->fresh()->approved_effective_price);
        $this->assertDatabaseCount('property_moderation_cases', 0);
    }

    public function test_repeated_price_increases_keep_one_case_and_the_original_approved_baseline(): void
    {
        [$agent] = $this->users();
        $service = $this->moderation();
        $property = Property::create($this->propertyPayload($agent, [
            'publication_status' => 'published',
            'moderation_status' => 'approved',
            'approved_price' => 100_000,
            'approved_effective_price' => 100_000,
            'approved_currency' => 'TJS',
            'approved_content_snapshot' => ['price' => 100_000, 'currency' => 'TJS'],
            'moderation_version' => 1,
        ]));

        foreach ([100_002, 102_000, 103_000] as $price) {
            $property = $property->fresh();
            $property->price = $price;
            $outcome = $service->evaluateUpdate($property, $agent);
            $property->save();
            $service->recordUpdateOutcome($property, $agent, $outcome);
        }

        $case = PropertyModerationCase::query()->where('property_id', $property->id)->where('type', PropertyModerationCase::TYPE_PRICE_INCREASE)->firstOrFail();
        $this->assertSame('pending', $property->fresh()->publication_status);
        $this->assertSame(1, PropertyModerationCase::query()->where('property_id', $property->id)->where('type', PropertyModerationCase::TYPE_PRICE_INCREASE)->count());
        $this->assertSame(100000.0, (float) $case->baseline_snapshot['effective_price']);
        $this->assertSame(103000.0, (float) $case->proposed_snapshot['effective_price']);
    }

    public function test_currency_change_discount_removal_and_marketing_anchor_increase_require_review(): void
    {
        [$agent] = $this->users();
        $service = $this->moderation();

        $currency = Property::create($this->propertyPayload($agent, [
            'publication_status' => 'published',
            'moderation_status' => 'approved',
            'approved_price' => 100_000,
            'approved_effective_price' => 100_000,
            'approved_currency' => 'TJS',
        ]));
        $currency->currency = 'USD';
        $this->assertNotEmpty($service->evaluateUpdate($currency, $agent)['cases']);

        $discount = Property::create($this->propertyPayload($agent, [
            'price' => 120_000,
            'discount_price' => 90_000,
            'publication_status' => 'published',
            'moderation_status' => 'approved',
            'approved_price' => 120_000,
            'approved_discount_price' => 90_000,
            'approved_effective_price' => 90_000,
            'approved_currency' => 'TJS',
        ]));
        $discount->discount_price = null;
        $this->assertNotEmpty($service->evaluateUpdate($discount, $agent)['cases']);

        $anchor = Property::create($this->propertyPayload($agent, [
            'price' => 100_000,
            'publication_status' => 'published',
            'moderation_status' => 'approved',
            'approved_price' => 100_000,
            'approved_effective_price' => 100_000,
            'approved_currency' => 'TJS',
        ]));
        $anchor->price = 130_000;
        $anchor->discount_price = 90_000;
        $caseData = $service->evaluateUpdate($anchor, $agent)['cases'][0];
        $this->assertContains('display_price_increased', $caseData['reason_codes']);
    }

    public function test_returning_a_pending_price_to_the_approved_baseline_withdraws_the_case(): void
    {
        [$agent] = $this->users();
        $service = $this->moderation();
        $property = Property::create($this->propertyPayload($agent, [
            'moderation_status' => 'approved',
            'publication_status' => 'published',
            'approved_price' => 100_000,
            'approved_effective_price' => 100_000,
            'approved_currency' => 'TJS',
            'approved_content_snapshot' => ['price' => 100_000, 'currency' => 'TJS'],
            'moderation_version' => 1,
        ]));

        $property->price = 130_000;
        $outcome = $service->evaluateUpdate($property, $agent);
        $property->save();
        $service->recordUpdateOutcome($property, $agent, $outcome);

        $property = $property->fresh();
        $property->price = 100_000;
        $outcome = $service->evaluateUpdate($property, $agent);
        $property->save();
        $service->recordUpdateOutcome($property, $agent, $outcome);

        $this->assertSame('published', $property->fresh()->publication_status);
        $this->assertSame('100000.00', $property->fresh()->approved_effective_price);
        $this->assertDatabaseHas('property_moderation_cases', [
            'property_id' => $property->id,
            'type' => PropertyModerationCase::TYPE_PRICE_INCREASE,
            'status' => PropertyModerationCase::STATUS_WITHDRAWN,
        ]);
    }

    public function test_rejected_price_can_restore_the_approved_snapshot(): void
    {
        [$agent, $rop] = $this->users();
        $service = $this->moderation();
        $property = Property::create($this->propertyPayload($agent, [
            'price' => 130_000,
            'moderation_status' => 'pending',
            'publication_status' => 'pending',
            'approved_price' => 100_000,
            'approved_effective_price' => 100_000,
            'approved_currency' => 'TJS',
            'approved_content_snapshot' => ['price' => 100_000, 'currency' => 'TJS'],
            'moderation_version' => 2,
        ]));
        $case = PropertyModerationCase::create([
            'property_id' => $property->id,
            'type' => PropertyModerationCase::TYPE_PRICE_INCREASE,
            'status' => PropertyModerationCase::STATUS_OPEN,
            'blocking' => true,
            'submitted_by' => $agent->id,
            'submitted_at' => now(),
            'version' => 1,
        ]);

        $restored = $service->rejectCase($case, $rop, 'Повышение не подтверждено', 1, 'restore_and_publish');

        $this->assertSame('published', $restored->publication_status);
        $this->assertSame(100000.0, (float) $restored->price);
        $this->assertSame(PropertyModerationCase::STATUS_REJECTED, $case->fresh()->status);
    }

    public function test_vip_requires_a_request_and_cannot_be_self_approved(): void
    {
        [$agent, $rop] = $this->users();
        $moderation = $this->moderation();
        $promotions = new PropertyPromotionService(new PropertyModerationAccess, $moderation);
        $property = Property::create($this->propertyPayload($agent, [
            'moderation_status' => 'approved',
            'publication_status' => 'published',
        ]));

        $request = $promotions->request($property, $agent, 'vip', 'Нужна рекламная позиция', 7, (int) $property->moderation_version);
        $this->assertSame('regular', $property->fresh()->listing_type);
        $approved = $promotions->approve($request, $rop, 7, 'Одобрено', 1);

        $this->assertSame(PropertyPromotion::STATUS_ACTIVE, $approved->status);
        $this->assertSame('vip', $property->fresh()->listing_type);
    }

    public function test_eager_promotion_visibility_is_batched_and_blocked_properties_are_regular(): void
    {
        [$agent] = $this->users();
        $property = Property::create($this->propertyPayload($agent, ['publication_status' => 'published', 'moderation_status' => 'approved']));
        PropertyPromotion::create(['property_id' => $property->id, 'type' => 'vip', 'status' => 'active',
            'requested_by' => $agent->id, 'requested_at' => now(), 'starts_at' => now()->subDay(), 'ends_at' => now()->addDay()]);
        $loaded = Property::with('activePromotion')->findOrFail($property->id);
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $this->assertSame('vip', $loaded->listing_type);
            $this->assertSame([], DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        PropertyModerationCase::create(['property_id' => $property->id, 'type' => 'initial_review', 'status' => 'open',
            'blocking' => true, 'submitted_by' => $agent->id, 'submitted_at' => now()]);
        $this->assertSame('regular', Property::with('activePromotion')->findOrFail($property->id)->listing_type);
    }

    public function test_expired_promotion_is_removed_from_authoritative_listing_type(): void
    {
        [$agent, $rop] = $this->users();
        $moderation = $this->moderation();
        $promotions = new PropertyPromotionService(new PropertyModerationAccess, $moderation);
        $property = Property::create($this->propertyPayload($agent, [
            'publication_status' => 'published',
            'moderation_status' => 'approved',
            'listing_type' => 'vip',
        ]));
        $promotion = PropertyPromotion::create([
            'property_id' => $property->id,
            'type' => 'vip',
            'status' => PropertyPromotion::STATUS_ACTIVE,
            'requested_by' => $agent->id,
            'requested_at' => now()->subDays(8),
            'decided_by' => $rop->id,
            'decided_at' => now()->subDays(8),
            'starts_at' => now()->subDays(8),
            'ends_at' => now()->subMinute(),
            'version' => 1,
        ]);

        $this->assertSame('regular', $property->fresh()->listing_type);
        $this->assertSame(1, $promotions->expireDue());
        $this->assertSame(PropertyPromotion::STATUS_EXPIRED, $promotion->fresh()->status);
        $this->assertSame('regular', $property->fresh()->listing_type);
    }

    public function test_duplicate_confirmation_without_comment_deletes_only_duplicate_on_both_routes(): void
    {
        [$agent, $admin] = $this->users();
        $admin = $this->duplicateAdmin();
        $this->actingAs($admin);
        foreach (['generic', 'property'] as $route) {
            $original = $this->publishedProperty($admin);
            $duplicate = $this->publishedProperty($agent);
            $case = PropertyModerationCase::create([
                'property_id' => $duplicate->id, 'type' => PropertyModerationCase::TYPE_DUPLICATE,
                'status' => PropertyModerationCase::STATUS_OPEN, 'blocking' => true,
                'submitted_by' => $agent->id, 'submitted_at' => now(), 'version' => 1,
            ]);
            $candidate = PropertyDuplicateCandidate::create([
                'moderation_case_id' => $case->id, 'candidate_property_id' => $original->id, 'score' => 99,
            ]);
            $url = $route === 'generic'
                ? "/api/property-duplicate-candidates/{$candidate->id}/decision"
                : "/api/properties/{$duplicate->id}/duplicates/{$candidate->id}/confirm";
            $payload = ['version' => 1, 'decision' => 'confirmed_duplicate'];
            if ($route === 'property') unset($payload['decision']);
            $this->postJson($url, $payload, ['Idempotency-Key' => "duplicate-no-comment-{$route}"])
                ->assertOk()->assertJsonPath('data.moderation_status', 'deleted')
                ->assertJsonPath('data.publication_status', 'archived');
            $this->assertDatabaseHas('properties', ['id' => $duplicate->id, 'duplicate_of_property_id' => $original->id]);
            $this->assertFalse(Property::query()->publicSearchable()->whereKey($duplicate->id)->exists());
            $this->assertSame('published', $original->fresh()->publication_status);
            $this->assertSame('approved', $original->fresh()->moderation_status);
            $this->assertSame(PropertyDuplicateCandidate::DECISION_CONFIRMED, $candidate->fresh()->decision);
        }
    }

    public function test_confirmed_duplicate_blocks_withdraw_and_publication(): void
    {
        [$agent, $admin] = $this->users();
        $admin = $this->duplicateAdmin();
        $service = $this->moderation();
        $original = Property::create($this->propertyPayload($admin, ['publication_status' => 'published', 'moderation_status' => 'approved']));
        $duplicate = Property::create($this->propertyPayload($agent, ['publication_status' => 'pending']));
        $case = PropertyModerationCase::create([
            'property_id' => $duplicate->id,
            'type' => PropertyModerationCase::TYPE_DUPLICATE,
            'status' => PropertyModerationCase::STATUS_OPEN,
            'blocking' => true,
            'submitted_by' => $agent->id,
            'submitted_at' => now(),
            'version' => 1,
        ]);
        $candidate = PropertyDuplicateCandidate::create([
            'moderation_case_id' => $case->id,
            'candidate_property_id' => $original->id,
            'score' => 99,
        ]);

        $service->decideDuplicate($candidate, $admin, PropertyDuplicateCandidate::DECISION_CONFIRMED, 'Один владелец и адрес');
        $this->assertSame('archived', $duplicate->fresh()->publication_status);
        $this->assertSame('deleted', $duplicate->fresh()->moderation_status);
        $this->assertSame($original->id, $duplicate->fresh()->duplicate_of_property_id);

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $service->withdrawChanges($duplicate->fresh(), $agent, (int) $duplicate->fresh()->moderation_version);
    }

    public function test_independent_positive_appeal_reverses_duplicate_block_and_trust_penalty(): void
    {
        [$agent, $admin, $director] = $this->users();
        $admin = $this->duplicateAdmin();
        $director = $this->duplicateAdmin('superadmin');
        $service = $this->moderation();
        $original = Property::create($this->propertyPayload($director, ['publication_status' => 'published', 'moderation_status' => 'approved']));
        $duplicate = Property::create($this->propertyPayload($agent, [
            'publication_status' => 'pending',
            'approved_price' => 100_000,
            'approved_effective_price' => 100_000,
            'approved_currency' => 'TJS',
            'approved_content_snapshot' => ['price' => 100_000, 'currency' => 'TJS'],
        ]));
        $case = PropertyModerationCase::create([
            'property_id' => $duplicate->id,
            'type' => PropertyModerationCase::TYPE_DUPLICATE,
            'status' => PropertyModerationCase::STATUS_OPEN,
            'blocking' => true,
            'submitted_by' => $agent->id,
            'submitted_at' => now(),
            'version' => 1,
        ]);
        $candidate = PropertyDuplicateCandidate::create([
            'moderation_case_id' => $case->id,
            'candidate_property_id' => $original->id,
            'score' => 99,
        ]);
        $service->decideDuplicate($candidate, $admin, PropertyDuplicateCandidate::DECISION_CONFIRMED, 'Совпадение', 1);
        $appeal = $service->appeal($case->fresh(), $agent, 'Это разные квартиры', (int) $case->fresh()->version);

        $this->assertTrue(app(PropertyModerationAccess::class)->capabilities($director, $duplicate->fresh())['can_approve']);
        $this->assertFalse(app(PropertyModerationAccess::class)->capabilities($admin, $duplicate->fresh())['can_approve']);

        $resolved = $service->approveCase($appeal, $director, 'Апелляция подтверждена', 1);

        $this->assertSame('published', $resolved->publication_status);
        $this->assertNull($resolved->duplicate_of_property_id);
        $this->assertNotNull($candidate->fresh()->reversed_at);
        $this->assertDatabaseHas('employee_trust_events', [
            'moderation_case_id' => $appeal->id,
            'type' => 'duplicate_confirmation_reversed',
            'points_delta' => 15,
        ]);
    }

    public function test_case_withdraw_restores_snapshot_without_removing_other_history(): void
    {
        [$agent] = $this->users();
        $service = $this->moderation();
        $property = Property::create($this->propertyPayload($agent, [
            'price' => 120_000,
            'publication_status' => 'pending',
            'approved_price' => 100_000,
            'approved_effective_price' => 100_000,
            'approved_currency' => 'TJS',
            'approved_content_snapshot' => ['price' => 100_000, 'currency' => 'TJS'],
            'moderation_version' => 3,
        ]));
        $case = PropertyModerationCase::create([
            'property_id' => $property->id,
            'type' => PropertyModerationCase::TYPE_PRICE_INCREASE,
            'status' => PropertyModerationCase::STATUS_OPEN,
            'blocking' => true,
            'submitted_by' => $agent->id,
            'submitted_at' => now(),
            'version' => 2,
        ]);

        $restored = $service->withdrawCase($case, $agent, 2);

        $this->assertSame('published', $restored->publication_status);
        $this->assertSame(100000.0, (float) $restored->price);
        $this->assertSame(PropertyModerationCase::STATUS_WITHDRAWN, $case->fresh()->status);
    }

    public function test_ownership_actions_and_cross_branch_assignment_are_independent_permissions(): void
    {
        Schema::table('properties', fn (Blueprint $table) => $table->unsignedBigInteger('co_owner_user_id')->nullable());
        [$actor, , $target] = $this->users();
        $foreign = User::forceCreate(['name' => 'Other branch', 'phone' => '900000099', 'role_id' => $target->role_id, 'branch_id' => 2, 'status' => 'active']);
        $property = Property::create($this->propertyPayload($actor, ['moderation_version' => 1]));
        (require database_path('migrations/2026_10_10_000000_add_role_permissions.php'))->up();
        $role = Role::create(['name' => 'Ownership operator', 'slug' => 'ownership_operator', 'permissions' => ['properties.edit', 'properties.moderate']]);
        $actor->forceFill(['role_id' => $role->id])->save();
        $grant = function (array $permissions) use ($role, $actor): void {
            $role->forceFill(['permissions' => ['properties.edit', 'properties.moderate', ...$permissions]])->save();
            $this->actingAs($actor->fresh());
        };
        $patch = fn (?int $id) => $this->patchJson('/api/properties/'.$property->id.'/co-owner', [
            'co_owner_user_id' => $id, 'reason' => 'Проверка назначения', 'version' => $property->fresh()->moderation_version,
        ]);
        $transfer = fn (int $id) => $this->postJson('/api/properties/'.$property->id.'/transfer', [
            'agent_id' => $id, 'reason' => 'Проверка передачи', 'version' => $property->fresh()->moderation_version,
        ]);
        $grant([]);
        $access = app(PropertyModerationAccess::class);
        $this->assertFalse($access->capabilities($actor->fresh(), $property)['can_manage_co_owner']);
        $this->assertFalse($access->capabilities($actor->fresh(), $property)['can_transfer']);
        $patch($target->id)->assertForbidden();
        $transfer($target->id)->assertForbidden();
        $grant(['properties.co_owner.manage']);
        $this->assertTrue($access->capabilities($actor->fresh(), $property)['can_manage_co_owner']);
        $patch($target->id)->assertOk();
        $this->assertSame($target->id, $property->fresh()->co_owner_user_id);
        $patch($foreign->id)->assertForbidden();
        $grant(['properties.co_owner.manage', 'properties.ownership.assign_across_branches']);
        $patch($foreign->id)->assertOk();
        $transfer($target->id)->assertForbidden();
        $grant(['properties.transfer']);
        $this->assertTrue($access->capabilities($actor->fresh(), $property)['can_transfer']);
        $this->assertFalse($access->capabilities($actor->fresh(), $property)['can_manage_co_owner']);
        $patch(null)->assertForbidden();
        $transfer($target->id)->assertOk();
        $this->assertSame($target->id, $property->fresh()->agent_id);
        $grant([]);
        $transfer($actor->id)->assertForbidden();
        $this->assertSame($foreign->id, $property->fresh()->co_owner_user_id);
    }

    public function test_transfer_cannot_remove_the_responsible_employee(): void
    {
        [$agent, $rop] = $this->users();
        $property = Property::create($this->propertyPayload($agent, ['agent_id' => $agent->id, 'moderation_version' => 1]));
        try {
            $this->moderation()->transfer($property, $rop, ['agent_id' => null], 'Нельзя оставить без ответственного', 1);
            $this->fail('Removing responsibility must fail');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
            $this->assertSame('Выберите действующего ответственного за объявление.', $e->getMessage());
        }
        $this->assertSame($agent->id, $property->fresh()->agent_id);
        $this->assertSame(1, $property->fresh()->moderation_version);
    }

    public function test_transfer_requires_independent_moderator_and_preserves_moderation_history(): void
    {
        [$agent, $rop, $director] = $this->users();
        $service = $this->moderation();
        $property = Property::create($this->propertyPayload($agent, [
            'publication_status' => 'pending',
            'moderation_version' => 4,
        ]));
        $case = PropertyModerationCase::create([
            'property_id' => $property->id,
            'type' => PropertyModerationCase::TYPE_CONTENT,
            'status' => PropertyModerationCase::STATUS_OPEN,
            'blocking' => true,
            'submitted_by' => $agent->id,
            'submitted_at' => now(),
            'version' => 1,
        ]);

        $transferred = $service->transfer($property, $rop, ['agent_id' => $director->id], 'Смена ответственного', 4);

        $this->assertSame($director->id, $transferred->agent_id);
        $this->assertSame($agent->id, $case->fresh()->submitted_by);
        $this->assertSame(PropertyModerationCase::STATUS_OPEN, $case->fresh()->status);
        $this->assertDatabaseHas('property_moderation_events', [
            'property_id' => $property->id,
            'event_type' => 'property_transferred',
            'actor_id' => $rop->id,
        ]);
    }

    public function test_merge_moves_safe_user_references_to_the_canonical_property(): void
    {
        Schema::create('favorites', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id');
            $table->foreignId('property_id')->nullable();
            $table->string('entity_type')->default('property');
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'property_id']);
        });
        Schema::create('selections', function (Blueprint $table): void {
            $table->id();
            $table->json('property_ids');
            $table->timestamps();
        });

        [$agent, $admin, $director] = $this->users();
        $admin = $this->duplicateAdmin();
        $canonical = Property::create($this->propertyPayload($director, ['publication_status' => 'published', 'moderation_status' => 'approved']));
        $duplicate = Property::create($this->propertyPayload($agent, ['publication_status' => 'pending']));
        $case = PropertyModerationCase::create([
            'property_id' => $duplicate->id,
            'type' => PropertyModerationCase::TYPE_DUPLICATE,
            'status' => PropertyModerationCase::STATUS_OPEN,
            'blocking' => true,
            'submitted_by' => $agent->id,
            'submitted_at' => now(),
            'version' => 1,
        ]);
        $candidate = PropertyDuplicateCandidate::create([
            'moderation_case_id' => $case->id,
            'candidate_property_id' => $canonical->id,
            'score' => 99,
        ]);
        DB::table('favorites')->insert([
            ['user_id' => $agent->id, 'property_id' => $duplicate->id, 'entity_type' => 'property', 'entity_id' => $duplicate->id, 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $admin->id, 'property_id' => $duplicate->id, 'entity_type' => 'property', 'entity_id' => $duplicate->id, 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $admin->id, 'property_id' => $canonical->id, 'entity_type' => 'property', 'entity_id' => $canonical->id, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $selectionId = DB::table('selections')->insertGetId([
            'property_ids' => json_encode([$duplicate->id, $canonical->id]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $service = $this->moderation();
        $service->decideDuplicate($candidate, $admin, PropertyDuplicateCandidate::DECISION_CONFIRMED, 'Подтверждённый дубль', 1);
        $merged = $service->mergeDuplicate(
            $candidate->fresh(),
            $admin,
            'Объединить с каноническим объектом',
            (int) $case->fresh()->version,
        );

        $this->assertSame('archived', $merged->publication_status);
        $this->assertDatabaseMissing('favorites', ['property_id' => $duplicate->id]);
        $this->assertSame(2, DB::table('favorites')->where('property_id', $canonical->id)->count());
        $this->assertSame([$canonical->id], json_decode((string) DB::table('selections')->where('id', $selectionId)->value('property_ids'), true));
        $this->assertSame(1, DB::table('employee_trust_events')->where('moderation_case_id', $case->id)->where('type', 'confirmed_duplicate')->count());
    }

    public function test_clean_new_draft_submit_is_server_published_but_withdrawn_listing_requires_review(): void
    {
        [$agent] = $this->users();
        $service = $this->moderation();
        $draft = Property::create($this->propertyPayload($agent, [
            'publication_status' => 'draft',
            'moderation_status' => 'draft',
            'moderation_version' => 1,
        ]));

        $published = $service->submit($draft, $agent, [], 1);
        $this->assertSame('published', $published->publication_status);
        $this->assertNotNull($published->approved_content_snapshot);

        $published->forceFill(['publication_status' => 'draft', 'moderation_status' => 'draft'])->save();
        $submitted = $service->submit($published->fresh(), $agent, [], (int) $published->fresh()->moderation_version);
        $this->assertSame('pending', $submitted->publication_status);
        $this->assertDatabaseHas('property_moderation_cases', [
            'property_id' => $published->id,
            'type' => PropertyModerationCase::TYPE_INITIAL,
            'status' => PropertyModerationCase::STATUS_OPEN,
        ]);
    }

    public function test_idempotency_key_replays_the_original_response_without_repeating_the_action(): void
    {
        [$agent] = $this->users();
        $middleware = new EnsurePropertyModerationIdempotency;
        $calls = 0;
        $makeRequest = function () use ($agent): Request {
            $request = Request::create('/api/properties/99/withdraw', 'POST', [
                'target' => 'draft',
                'version' => 3,
            ]);
            $request->headers->set('Idempotency-Key', 'moderation-test-key-0001');
            $request->setUserResolver(fn () => $agent);

            return $request;
        };
        $action = function () use (&$calls) {
            $calls++;

            return response()->json(['data' => ['version' => 4]], 200);
        };

        $first = $middleware->handle($makeRequest(), $action);
        $replayed = $middleware->handle($makeRequest(), $action);

        $this->assertSame(1, $calls);
        $this->assertSame($first->getContent(), $replayed->getContent());
        $this->assertSame('true', $replayed->headers->get('Idempotent-Replayed'));
    }

    public function test_rop_foreign_property_routes_return_404_before_payload_validation(): void
    {
        [$agent, $rop] = $this->users();
        $foreign = Property::create($this->propertyPayload($agent, ['branch_group_id' => null]));
        $before = $foreign->fresh()->getAttributes();
        $this->actingAs($rop);
        foreach ([['PUT', ''], ['DELETE', ''], ['PATCH', '/co-owner'], ['POST', '/deal'], ['POST', '/transfer'], ['POST', '/withdraw'], ['POST', '/promotions'], ['POST', '/photos'], ['PUT', '/photos/reorder'], ['POST', '/refresh-listing-date'], ['GET', '/logs'], ['GET', '/matching-clients']] as [$method, $suffix]) {
            $this->json($method, '/api/properties/'.$foreign->id.$suffix, [])->assertNotFound();
        }
        $this->assertSame($before, $foreign->fresh()->getAttributes());
        $this->assertDatabaseCount('property_moderation_events', 0);
    }

    public function test_rop_idempotency_replay_never_returns_a_saved_private_snapshot(): void
    {
        [, $rop] = $this->users();
        $middleware = new EnsurePropertyModerationIdempotency;
        $request = Request::create('/api/properties', 'POST', ['price' => 100]);
        $request->headers->set('Idempotency-Key', 'rop-private-replay-0001');
        $request->setUserResolver(fn () => $rop);
        $calls = 0;
        $action = function () use (&$calls) { $calls++; return response()->json(['owner_phone' => 'private original phone']); };
        $this->assertSame(200, $middleware->handle($request, $action)->getStatusCode());
        $rop->supervisedGroups()->detach();
        $response = $middleware->handle($request, $action);
        $this->assertSame(409, $response->getStatusCode());
        $this->assertStringNotContainsString('private original phone', $response->getContent());
        $this->assertSame('IDEMPOTENCY_RESULT_REQUIRES_REFRESH', json_decode($response->getContent(), true)['code']);
        $this->assertSame(1, $calls);
    }

    public function test_moderation_notification_subscription_follows_custom_permissions_and_branch_scope(): void
    {
        [$agent, $rop, $director] = $this->users();
        (require database_path('migrations/2026_10_10_000000_add_role_permissions.php'))->up();
        $role = Role::forceCreate(['name' => 'Custom notifications', 'slug' => 'custom_moderation_notifications', 'permissions' => ['notifications.receive.property_moderation']]);
        $subscriber = User::forceCreate(['name' => 'Subscriber', 'phone' => '900000099', 'role_id' => $role->id, 'branch_id' => 1, 'status' => 'active']);
        $notifier = app(\App\Services\PropertyModeration\PropertyModerationNotifier::class);
        $send = function (array $overrides = []) use ($notifier, $agent) {
            $property = Property::forceCreate($this->propertyPayload($agent, $overrides));
            $notifier->moderationEvent($property, 'property_sent_to_moderation', $agent);
            return DB::table('notifications')->where('subject_id', $property->id)->pluck('user_id')->all();
        };
        $this->assertContains($subscriber->id, $send());
        $this->assertNotContains($subscriber->id, $send(['branch_id' => 2, 'branch_group_id' => null]));
        $role->forceFill(['permissions' => ['notifications.receive.property_moderation', 'notifications.receive.property_moderation.all_branches']])->save();
        $this->assertContains($subscriber->id, $send(['branch_id' => 2, 'branch_group_id' => null]));
        $role->forceFill(['permissions' => ['notifications.receive.property_moderation', 'notifications.receive.property_moderation.all_branches', 'data.scope.assigned_groups']])->save();
        $this->assertNotContains($subscriber->id, $send());
        $subscriber->supervisedGroups()->attach(1);
        $this->assertContains($subscriber->id, $send());
        $this->assertNotContains($subscriber->id, $send(['branch_id' => 2, 'branch_group_id' => null]));
        $role->forceFill(['permissions' => ['notifications.receive.property_moderation.all_branches']])->save();
        $recipients = $send();
        $this->assertNotContains($subscriber->id, $recipients);
        $this->assertContains($agent->id, $recipients);
        $director->role->forceFill(['permissions' => []])->save();
        $this->assertNotContains($director->id, $send());
    }

    public function test_moderation_notifications_use_a_numeric_priority_and_are_deduplicated(): void
    {
        [$agent, $rop, $director] = $this->users();
        $property = Property::create($this->propertyPayload($agent));
        $notifier = app(\App\Services\PropertyModeration\PropertyModerationNotifier::class);
        $notifier->moderationEvent($property, 'duplicate_review_opened', $agent);
        $notifier->moderationEvent($property, 'duplicate_review_opened', $agent);

        $notifications = DB::table('notifications')->get();
        $this->assertEqualsCanonicalizing([$agent->id, $rop->id, $director->id], $notifications->pluck('user_id')->all());
        foreach ($notifications as $notification) {
            $this->assertTrue(is_numeric($notification->priority), 'Notification priority must match the integer database column.');
            $this->assertContains((int) $notification->priority, \App\Support\Notifications\NotificationPriority::all());
        }
    }

    public function test_rendered_server_error_rolls_back_writes_and_allows_retry_with_the_same_key(): void
    {
        [$agent] = $this->users();
        $request = Request::create('/api/properties', 'POST');
        $request->headers->set('Idempotency-Key', 'failed-property-create-0001');
        $request->setUserResolver(fn () => $agent);
        $middleware = new EnsurePropertyModerationIdempotency;
        $failed = $middleware->handle($request, function () use ($agent) {
            Property::create($this->propertyPayload($agent));
            // Laravel's routing pipeline can render an exception before it reaches this middleware.
            return response()->json(['message' => 'Server Error.'], 500);
        });
        $this->assertSame(500, $failed->getStatusCode());
        $this->assertDatabaseCount('properties', 0);
        $this->assertDatabaseCount('property_moderation_idempotency_keys', 0);

        $calls = 0;
        $action = function () use ($agent, &$calls) {
            $calls++;
            return response()->json(['id' => Property::create($this->propertyPayload($agent))->id], 201);
        };
        $retried = $middleware->handle($request, $action);
        $replayed = $middleware->handle($request, $action);
        $this->assertSame(201, $retried->getStatusCode());
        $this->assertSame($retried->getContent(), $replayed->getContent());
        $this->assertSame(1, $calls);
        $this->assertDatabaseCount('properties', 1);
    }

    public function test_vip_and_urgent_creation_wait_for_listing_and_promotion_approval(): void
    {
        [$agent, $rop] = $this->users();
        $service = $this->moderation();
        $promotions = app(\App\Services\PropertyModeration\PropertyPromotionService::class);
        foreach (['vip', 'urgent'] as $type) {
            $property = Property::create($service->creationState($this->propertyPayload($agent), collect(), [], true));
            $service->recordCreation($property, $agent, collect(), [], true);
            $promotion = $promotions->request($property, $agent, $type, 'Выбрано при добавлении', 7, $property->moderation_version);
            $this->assertSame('pending', $property->fresh()->publication_status);
            $this->assertSame('regular', $property->fresh()->listing_type);
            $this->assertSame('requested', $promotion->status);
            $case = $property->moderationCases()->where('type', 'initial_review')->firstOrFail();
            try {
                $promotions->approve($promotion, $rop, 7, null, $promotion->version);
                $this->fail('Promotion must not activate before listing approval.');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $this->assertSame(409, $e->getStatusCode());
            }
            $service->approveCase($case, $rop, 'Объявление проверено');
            $this->assertSame('published', $property->fresh()->publication_status);
            $promotions->approve($promotion, $rop, 7, 'Продвижение подтверждено', $promotion->version);
            $this->assertSame($type, $property->fresh()->listing_type);
            $this->assertSame('active', $promotion->fresh()->status);
        }
    }

    public function test_custom_role_promotion_request_and_management_are_independent(): void
    {
        [$actor] = $this->users();
        $property = Property::create($this->propertyPayload($actor, ['publication_status' => 'published', 'moderation_status' => 'approved', 'moderation_version' => 1]));
        (require database_path('migrations/2026_10_10_000000_add_role_permissions.php'))->up();
        $role = Role::create(['name' => 'Promotion worker', 'slug' => 'promotion_worker', 'permissions' => []]);
        $actor->forceFill(['role_id' => $role->id])->save();
        $grant = function (array $permissions) use ($role, $actor): User {
            $role->forceFill(['permissions' => ['properties.edit', 'properties.moderate', ...$permissions]])->save();
            $fresh = $actor->fresh();
            $this->actingAs($fresh);
            return $fresh;
        };
        $denied = function (callable $action): void {
            try { $action(); $this->fail('The promotion action must require its permission.'); }
            catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $this->assertSame(403, $e->getStatusCode()); }
        };
        $service = app(PropertyPromotionService::class);
        $access = app(PropertyModerationAccess::class);
        $fresh = $grant([]);
        $denied(fn () => $service->request($property, $fresh, 'vip', 'Проверка доступа', 7, 1));
        $fresh = $grant(['properties.promotions.request']);
        $promotion = $service->request($property, $fresh, 'vip', 'Проверка доступа', 7, 1);
        $this->assertSame('requested', $promotion->status);
        $this->assertTrue($access->capabilities($fresh, $property->fresh())['can_withdraw_promotion_request']);
        $denied(fn () => $service->approve($promotion, $fresh, 7, 'Проверено', $promotion->version));
        $fresh = $grant(['properties.promotions.manage']);
        $this->assertTrue($access->capabilities($fresh, $property->fresh())['can_approve_promotion']);
        $this->assertFalse($access->capabilities($fresh, $property->fresh())['can_manage_promotion_directly']);
        $promotion = $service->approve($promotion, $fresh, 7, 'Проверено', $promotion->version);
        $this->assertSame('active', $promotion->status);
        $stale = $fresh;
        $fresh = $grant([]);
        $denied(fn () => $service->revoke($promotion, $fresh, 'Отмена', $promotion->version));
        $denied(fn () => $service->setType($property->fresh(), $stale, 'regular', 7, 'Отмена', $property->fresh()->moderation_version));
        $this->assertSame('active', $promotion->fresh()->status);
        $fresh = $grant(['properties.promotions.manage']);
        $service->revoke($promotion, $fresh, 'Отмена', $promotion->version);
        $this->assertSame('regular', $property->fresh()->listing_type);
    }

    public function test_owner_can_cancel_pending_promotion_but_cannot_revoke_active_promotion(): void
    {
        [$agent, $rop] = $this->users();
        $property = $this->publishedProperty($agent);
        $service = app(\App\Services\PropertyModeration\PropertyPromotionService::class);
        $promotion = $service->request($property, $agent, 'vip', 'Заявка на VIP', 7, $property->moderation_version);
        $service->revoke($promotion, $agent, 'Выбран обычный тип', $promotion->version);
        $this->assertSame('revoked', $promotion->fresh()->status);
        $promotion = $service->request($property->fresh(), $agent, 'urgent', 'Заявка на срочное', 7, $property->fresh()->moderation_version);
        $service->approve($promotion, $rop, 7, null, $promotion->version);
        try {
            $service->revoke($promotion->fresh(), $agent, 'Отмена', $promotion->fresh()->version);
            $this->fail('Owner cannot revoke approved promotion.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $service->revoke($promotion->fresh(), $rop, 'Выбран обычный тип', $promotion->fresh()->version);
        $this->assertSame('regular', $property->fresh()->listing_type);
    }

    private function moderation(): PropertyModerationService
    {
        return new PropertyModerationService(new PropertyDuplicateService, new PropertyModerationAccess);
    }

    public function test_content_change_while_price_is_pending_cannot_be_published_by_returning_price(): void
    {
        [$agent] = $this->users();
        $service = $this->moderation();
        $property = $this->publishedProperty($agent);
        $this->saveChanges($service, $property, $agent, ['price' => 110_000]);
        $this->saveChanges($service, $property, $agent, ['address' => 'Другой объект']);
        $this->saveChanges($service, $property, $agent, ['price' => 100_000]);

        $this->assertSame('pending', $property->fresh()->publication_status);
        $this->assertDatabaseHas('property_moderation_cases', [
            'property_id' => $property->id, 'type' => 'content_review', 'status' => 'open',
        ]);
    }

    public function test_small_description_edits_are_compared_to_approved_content_even_with_price_decreases(): void
    {
        [$agent] = $this->users();
        $service = $this->moderation();
        $property = $this->publishedProperty($agent, ['description' => str_repeat('a', 100)]);
        foreach ([10, 20, 30, 40] as $changed) {
            $this->saveChanges($service, $property, $agent, [
                'description' => str_repeat('b', $changed).str_repeat('a', 100 - $changed),
                'price' => 100_000 - $changed,
            ]);
        }

        $this->assertSame('pending', $property->fresh()->publication_status);
        $this->assertSame(str_repeat('a', 100), $property->fresh()->approved_content_snapshot['description']);
    }

    public function test_duplicate_evidence_is_immutable_on_repeated_search(): void
    {
        [$agent] = $this->users();
        $canonical = Property::create($this->propertyPayload($agent));
        $service = $this->moderation();
        $property = $this->publishedProperty($agent);
        foreach ([['score' => 80, 'signals' => ['original']], ['score' => 99, 'signals' => ['changed']]] as $evidence) {
            $service->recordUpdateOutcome($property, $agent, [
                'cases' => [['type' => 'duplicate_review', 'reason_codes' => ['duplicate_candidates']]],
                'duplicates' => collect([array_merge(['id' => $canonical->id], $evidence)]),
                'withdraw_case_types' => [], 'event' => null,
            ]);
        }

        $candidate = PropertyDuplicateCandidate::firstOrFail();
        $this->assertSame(['original'], $candidate->signals);
        $this->assertSame(80, $candidate->candidate_snapshot['score']);
        $this->assertSame(1, PropertyDuplicateCandidate::count());
    }

    public function test_withdraw_changes_keeps_unresolved_duplicate_case_blocking(): void
    {
        [$agent] = $this->users();
        $service = $this->moderation();
        $property = $this->publishedProperty($agent);
        $case = PropertyModerationCase::create([
            'property_id' => $property->id, 'type' => 'duplicate_review', 'status' => 'open',
            'blocking' => true, 'submitted_by' => $agent->id, 'submitted_at' => now(), 'version' => 1,
        ]);
        $property->forceFill(['publication_status' => 'pending', 'approved_content_snapshot' => ['price' => 100_000, 'currency' => 'TJS']])->save();
        $result = $service->withdrawChanges($property, $agent, $property->moderation_version);

        $this->assertSame('pending', $result->publication_status);
        $this->assertTrue($case->fresh()->blocking);
        $this->assertSame('open', $case->fresh()->status);
    }

    public function test_rop_can_approve_a_case_they_subsequently_edited(): void
    {
        [$agent, $rop] = $this->users();
        $service = $this->moderation();
        $property = $this->publishedProperty($agent);
        $this->saveChanges($service, $property, $agent, ['price' => 110_000]);
        $this->saveChanges($service, $property, $rop, ['price' => 120_000]);
        $case = $property->moderationCases()->firstOrFail();

        $this->assertTrue(app(PropertyModerationAccess::class)->canDecideCase($rop, $case));
        $this->assertSame("published", $service->approveAllCases($property->fresh(), $rop, $property->fresh()->moderation_version)->publication_status);
        $this->assertSame($agent->id, $case->submitted_by);
    }

    public function test_rejection_cannot_be_overridden_by_approving_another_case(): void
    {
        [$agent, $rop] = $this->users();
        $service = $this->moderation();
        $property = $this->publishedProperty($agent);
        $this->saveChanges($service, $property, $agent, ['price' => 110000, 'address' => 'Другой адрес']);
        $price = $property->moderationCases()->where('type', 'price_increase')->firstOrFail();
        $content = $property->moderationCases()->where('type', 'content_review')->firstOrFail();
        $service->rejectCase($price, $rop, 'Цена не подтверждена', $price->version);
        $service->approveCase($content, $rop, 'Адрес подтверждён', $content->version);

        $this->assertFalse($service->isPublic($property->fresh()));
        $this->assertSame('100000.00', $property->fresh()->approved_price);
    }

    public function test_withdraw_restores_approved_owner_details(): void
    {
        [$agent] = $this->users();
        $service = $this->moderation();
        $property = $this->publishedProperty($agent, ['owner_phone' => '900111111']);
        $this->saveChanges($service, $property, $agent, ['owner_phone' => '900222222']);
        $restored = $service->withdrawChanges($property, $agent, $property->fresh()->moderation_version);

        $this->assertSame('900111111', $restored->owner_phone);
        $this->assertSame('published', $restored->publication_status);
    }

    public function test_agent_can_return_to_draft_but_cannot_delete_own_listing(): void
    {
        [$agent, $rop] = $this->users();
        $property = $this->publishedProperty($agent);
        $access = app(PropertyModerationAccess::class);
        $this->assertFalse($access->capabilities($agent, $property)['can_archive_listing']);
        $this->actingAs($agent);
        $url = "/api/properties/{$property->id}";
        $version = (int) $property->moderation_version;
        foreach (['moderation/withdraw-listing', 'withdraw'] as $i => $path) {
            $this->postJson("$url/$path", ['target' => 'archived', 'version' => $version],
                ['Idempotency-Key' => "agent-archive-denied-$i"])->assertForbidden();
        }
        $this->deleteJson($url)->assertForbidden();
        $this->assertSame('published', $property->fresh()->publication_status);
        $draft = $this->moderation()->withdrawListing($property, $agent, 'draft', $version);
        $this->assertSame('draft', $draft->moderation_status);
        $this->assertTrue($access->capabilities($rop, $draft)['can_archive_listing']);
        $archived = $this->moderation()->withdrawListing($draft, $rop, 'archived');
        $this->assertSame('deleted', $archived->moderation_status);
    }

    public function test_editor_can_open_moderation_controls_without_self_approval(): void
    {
        [$agent] = $this->users();
        $service = $this->moderation();
        $property = $this->publishedProperty($agent);
        $this->saveChanges($service, $property, $agent, ['price' => 110000]);

        $capabilities = app(PropertyModerationAccess::class)->capabilities($agent, $property->fresh());

        $this->assertTrue($capabilities['can_moderate']);
        $this->assertFalse($capabilities['can_approve']);
        $this->assertTrue($capabilities['can_withdraw_changes']);
        $this->assertTrue($capabilities['can_withdraw_listing']);
    }

    public function test_custom_role_edit_expansions_are_independent_and_require_edit_permission(): void
    {
        [$agent, , $actor] = $this->users();
        $actor->forceFill(['branch_group_id' => 1])->save();
        (require database_path('migrations/2026_10_10_000000_add_role_permissions.php'))->up();
        $role = Role::create(['name' => 'Custom editor', 'slug' => 'custom_editor', 'permissions' => []]);
        $actor->forceFill(['role_id' => $role->id])->save();
        $own = Property::create($this->propertyPayload($actor));
        $group = Property::create($this->propertyPayload($agent));
        $branch = Property::create($this->propertyPayload($agent, ['branch_group_id' => 2]));
        $foreign = Property::create($this->propertyPayload($agent, ['branch_id' => 2, 'branch_group_id' => 3]));
        $access = app(PropertyModerationAccess::class);
        foreach ([
            [[], [false, false, false, false]],
            [['properties.edit.group', 'properties.edit.branch'], [false, false, false, false]],
            [['properties.edit'], [true, false, false, false]],
            [['properties.edit', 'properties.edit.group'], [true, true, false, false]],
            [['properties.edit', 'properties.edit.branch'], [true, true, true, false]],
            [['properties.edit', 'properties.edit.group', 'properties.edit.branch'], [true, true, true, false]],
            [['properties.edit', 'properties.manage_all'], [true, true, true, true]],
            [['properties.edit'], [true, false, false, false]],
        ] as [$permissions, $expected]) {
            $role->forceFill(['permissions' => $permissions])->save();
            $fresh = $actor->fresh();
            $this->assertSame($expected, array_map(fn ($property) => $access->canEdit($fresh, $property), [$own, $group, $branch, $foreign]), implode(',', $permissions));
        }
    }

    public function test_closed_card_grant_keeps_rop_group_boundary(): void
    {
        [$agent, $rop] = $this->users();
        $ownGroup = Property::create($this->propertyPayload($agent, ['moderation_status' => 'sold']));
        $otherGroup = Property::create($this->propertyPayload($agent, ['moderation_status' => 'sold', 'branch_group_id' => 2]));
        (require database_path('migrations/2026_10_10_000000_add_role_permissions.php'))->up();
        $rop->role->forceFill(['permissions' => ['data.scope.assigned_groups', 'properties.closed.view', 'properties.history.view', 'properties.manage_all']])->save();
        $access = app(PropertyModerationAccess::class);
        $actor = $rop->fresh();
        $this->assertTrue($access->canViewClosedProperty($actor, $ownGroup));
        $this->assertTrue($access->canViewHistory($actor, $ownGroup));
        $this->assertFalse($access->canViewClosedProperty($actor, $otherGroup));
        $this->assertFalse($access->canViewHistory($actor, $otherGroup));
        $this->assertFalse($access->canEdit($actor, $ownGroup));
    }

    public function test_moderation_queue_requires_action_and_preserves_rop_groups_with_global_grant(): void
    {
        [$agent, $rop, $director] = $this->users();
        $ownGroup = Property::create($this->propertyPayload($agent));
        $otherGroup = Property::create($this->propertyPayload($agent, ['branch_group_id' => 2]));
        (require database_path('migrations/2026_10_10_000000_add_role_permissions.php'))->up();
        $access = app(PropertyModerationAccess::class);
        $rop->role->forceFill(['permissions' => ['data.scope.assigned_groups', 'properties.moderate', 'properties.manage_all']])->save();
        $this->assertSame([$ownGroup->id], $access->scopeModeratable(Property::query(), $rop->fresh())->pluck('id')->all());
        $this->assertFalse($access->canModerate($rop->fresh(), $otherGroup));
        $director->role->forceFill(['permissions' => ['properties.manage_all']])->save();
        $this->assertFalse($access->scopeModeratable(Property::query(), $director->fresh())->exists());
    }

    public function test_queue_scope_does_not_follow_creator_into_another_branch(): void
    {
        [$agent, $rop] = $this->users();
        $foreignProperty = Property::create($this->propertyPayload($agent, ['branch_id' => 2]));
        $access = app(PropertyModerationAccess::class);

        $this->assertFalse($access->canModerate($rop, $foreignProperty));
        $this->assertFalse($access->scopeModeratable(Property::query(), $rop)->whereKey($foreignProperty->id)->exists());
        $rop->forceFill(['branch_id' => null])->save();
        $this->assertFalse($access->scopeModeratable(Property::query(), $rop)->exists());
    }

    public function test_deleted_approved_photos_can_be_restored_after_multiple_pending_mutations(): void
    {
        [$agent] = $this->users();
        $this->actingAs($agent);
        \Storage::fake('public');
        $service = $this->moderation();
        $property = $this->publishedProperty($agent);
        foreach ([0, 1] as $position) {
            $path = "properties/approved-{$position}.jpg";
            \Storage::disk('public')->put($path, "approved-content-{$position}");
            $property->photos()->create(['file_path' => $path, 'position' => $position]);
        }
        $service->recordCreation($property, $agent, collect());
        $this->saveChanges($service, $property, $agent, ['price' => 110000]);
        $photos = $property->photos()->get();
        $controller = app(\App\Http\Controllers\PropertyPhotoController::class);
        foreach ($photos as $photo) {
            $request = Request::create('/', 'DELETE', ['version' => $property->fresh()->moderation_version]);
            $controller->destroy($request, $property->fresh(), $photo);
            \Storage::disk('public')->assertExists($photo->file_path);
        }
        $restored = $service->withdrawChanges($property->fresh(), $agent, $property->fresh()->moderation_version);

        $this->assertSame('published', $restored->publication_status);
        $this->assertSame(2, $restored->photos()->count());
        $snapshot = $service->photoSnapshot($restored);
        $this->assertSame(hash('sha256', 'approved-content-0'), $snapshot[0]['hash']);
    }

    public function test_photo_removal_batch_rejects_foreign_ids_and_preserves_files_on_rollback(): void
    {
        [$agent] = $this->users();
        \Illuminate\Support\Facades\Storage::fake('public');
        $property = Property::create($this->propertyPayload($agent));
        $foreign = Property::create($this->propertyPayload($agent));
        $ownPhoto = $property->photos()->create(['file_path' => 'properties/own.jpg', 'position' => 0]);
        $foreignPhoto = $foreign->photos()->create(['file_path' => 'properties/foreign.jpg', 'position' => 0]);
        \Illuminate\Support\Facades\Storage::disk('public')->put($ownPhoto->file_path, 'own bytes');
        $method = new \ReflectionMethod(\App\Http\Controllers\PropertyController::class, 'storePhotosFromRequest');
        $controller = app(\App\Http\Controllers\PropertyController::class);
        foreach ([[$ownPhoto->id, $foreignPhoto->id], [$ownPhoto->id]] as $ids) {
            try {
                DB::transaction(function () use ($method, $controller, $property, $ids) {
                    $method->invoke($controller, Request::create('/', 'POST', ['delete_photo_ids' => $ids]), $property);
                    throw new \RuntimeException('Synthetic late failure');
                });
                $this->fail('Expected failure');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
                $this->assertSame(404, $error->getStatusCode());
            } catch (\RuntimeException $error) {
                $this->assertSame('Synthetic late failure', $error->getMessage());
            }
            $this->assertNotNull($ownPhoto->fresh());
            $this->assertNotNull($foreignPhoto->fresh());
            \Illuminate\Support\Facades\Storage::disk('public')->assertExists($ownPhoto->file_path);
        }
    }

    public function test_photo_reorder_rejects_foreign_ids_atomically_and_rop_foreign_root_is_404(): void
    {
        [$agent, $rop] = $this->users();
        $property = Property::create($this->propertyPayload($agent));
        $foreign = Property::create($this->propertyPayload($agent, ['branch_group_id' => null]));
        $ownPhoto = $property->photos()->create(['file_path' => 'properties/own.jpg', 'position' => 7]);
        $foreignPhoto = $foreign->photos()->create(['file_path' => 'properties/foreign.jpg', 'position' => 4]);
        $controller = app(\App\Http\Controllers\PropertyPhotoController::class);
        $this->actingAs($agent);
        $before = $property->fresh()->getAttributes();
        try {
            $controller->reorder(Request::create('/', 'PUT', ['version' => $property->fresh()->moderation_version,
                'photo_order' => [$ownPhoto->id, $foreignPhoto->id]]), $property);
            $this->fail('Mixed photo batch must be rejected.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
            $this->assertSame(404, $error->getStatusCode());
        }
        $this->assertSame(7, $ownPhoto->fresh()->position);
        $this->assertSame(4, $foreignPhoto->fresh()->position);
        $this->assertSame($before, $property->fresh()->getAttributes());
        $this->actingAs($rop);
        foreach (['store', 'reorder', 'destroy'] as $method) {
            try {
                $controller->$method(Request::create('/', 'POST'), $foreign, $foreignPhoto);
                $this->fail('Unclassified root must be hidden.');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
                $this->assertSame(404, $error->getStatusCode());
            }
        }
    }

    public function test_withdrawing_price_case_restores_price_even_when_content_case_stays_open(): void
    {
        [$agent, $rop] = $this->users();
        $service = $this->moderation();
        $property = $this->publishedProperty($agent);
        $this->saveChanges($service, $property, $agent, ['price' => 110000, 'address' => 'Другой адрес']);
        $price = $property->moderationCases()->where('type', 'price_increase')->firstOrFail();
        $service->withdrawCase($price, $agent, $price->version);
        $content = $property->moderationCases()->where('type', 'content_review')->firstOrFail();
        $service->approveCase($content, $rop, 'Проверено', $content->version);

        $this->assertEquals(100000, $property->fresh()->price);
        $this->assertSame('100000.00', $property->fresh()->approved_price);
    }

    public function test_independent_moderator_can_approve_all_open_cases_and_publish_once(): void
    {
        [$agent, $rop] = $this->users();
        $service = $this->moderation();
        $property = $this->publishedProperty($agent);
        $this->saveChanges($service, $property, $agent, ['price' => 110000, 'address' => 'Новый подтверждённый адрес']);
        $property->refresh();

        $this->assertSame('pending', $property->publication_status);
        $this->assertCount(2, $property->moderationCases()->open()->get());

        $approved = $service->approveAllCases($property, $rop, $property->moderation_version, 'Проверено полностью');

        $this->assertSame('published', $approved->publication_status);
        $this->assertDatabaseMissing('property_moderation_cases', ['property_id' => $property->id, 'status' => 'open']);
        $this->assertDatabaseCount('property_moderation_cases', 2);
    }

    public function test_owner_cannot_bulk_approve_own_cases(): void
    {
        [$agent] = $this->users();
        $service = $this->moderation();
        $property = $this->publishedProperty($agent);
        $this->saveChanges($service, $property, $agent, ['price' => 110000, 'address' => 'Новый адрес']);
        $property->refresh();

        try {
            $service->approveAllCases($property, $agent, $property->moderation_version, 'Самопроверка');
            $this->fail('Owner must not approve own moderation cases.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertSame('pending', $property->fresh()->publication_status);
        $this->assertCount(2, $property->moderationCases()->open()->get());
    }

    public function test_moderation_http_flow_exposes_case_rights_rejects_stale_version_and_publishes(): void
    {
        [$agent, $rop] = $this->users();
        $service = $this->moderation();
        $property = $this->publishedProperty($agent);
        $this->saveChanges($service, $property, $agent, ['price' => 115000, 'address' => 'Адрес для HTTP E2E']);
        $property->refresh();

        $this->actingAs($rop);
        $queue = $this->getJson('/api/property-moderation-cases');
        $queue->assertOk();
        $queuedCases = collect($queue->json('data'))->where('property_id', $property->id)->values();
        $this->assertCount(2, $queuedCases);
        $this->assertTrue($queuedCases->every(fn (array $case): bool => $case['can_decide'] === true && $case['blocked_reason'] === null));

        $headers = ['Idempotency-Key' => 'moderation-http-e2e-stale'];
        $this->postJson("/api/properties/{$property->id}/moderation/approve-all", [
            'version' => $property->moderation_version - 1,
            'comment' => 'Проверка устаревшей версии',
        ], $headers)->assertStatus(409)->assertJson(['code' => 'MODERATION_VERSION_CONFLICT']);

        $this->postJson("/api/properties/{$property->id}/moderation/approve-all", [
            'version' => $property->moderation_version,
            'comment' => 'Полный HTTP E2E пройден',
        ], ['Idempotency-Key' => 'moderation-http-e2e-success'])
            ->assertOk()
            ->assertJsonPath('data.publication_status', 'published')
            ->assertJsonPath('data.moderation_version', $property->fresh()->moderation_version);

        $this->assertSame('published', $property->fresh()->publication_status);
        $this->assertDatabaseMissing('property_moderation_cases', ['property_id' => $property->id, 'status' => 'open']);
    }

    public function test_property_payload_marks_own_cases_as_not_decidable(): void
    {
        [$agent] = $this->users();
        $service = $this->moderation();
        $property = $this->publishedProperty($agent);
        $this->saveChanges($service, $property, $agent, ['price' => 112000]);

        $this->actingAs($agent);
        $response = $this->getJson("/api/properties/{$property->id}");
        $response->assertOk()
            ->assertJsonPath('capabilities.can_approve', false)
            ->assertJsonPath('capabilities.can_approve_all', false)
            ->assertJsonPath('open_moderation_cases.0.can_decide', false)
            ->assertJsonPath('open_moderation_cases.0.blocked_reason', 'outside_moderation_scope');
    }

    public function test_reject_and_restore_discards_multiple_proposals_and_preserves_comments(): void
    {
        [$agent, $rop] = $this->users();
        $service = $this->moderation();
        $property = $this->publishedProperty($agent);
        $oldAddress = $property->address;
        $this->saveChanges($service, $property, $agent, ['price' => 150000, 'address' => 'Изменённый адрес']);
        $price = $property->moderationCases()->where('type', 'price_increase')->firstOrFail();
        $content = $property->moderationCases()->where('type', 'content_review')->firstOrFail();
        $service->rejectCase($content, $rop, 'Адрес не подтверждён', $content->version);
        $restored = $service->rejectCase($price, $rop, 'Цена не подтверждена', $price->version, 'restore_and_publish');
        $this->assertSame('published', $restored->publication_status);
        $this->assertSame(100000.0, (float) $restored->price);
        $this->assertSame($oldAddress, $restored->address);
        $this->assertSame('Адрес не подтверждён', $content->fresh()->decision_comment);
        $this->assertSame('Цена не подтверждена', $price->fresh()->decision_comment);
        $this->assertSame(0, $property->moderationCases()->where('blocking', true)->count());
    }

    public function test_rop_direct_promotion_returns_current_version_and_agent_cannot_use_it(): void
    {
        [$agent, $rop] = $this->users();
        $property = $this->publishedProperty($rop);
        $this->actingAs($rop);
        $response = $this->postJson("/api/properties/{$property->id}/promotion-settings", [
            'version' => $property->moderation_version, 'type' => 'vip', 'days' => 14,
        ], ['Idempotency-Key' => 'direct-vip-regression']);
        $response->assertOk()->assertJsonPath('data.listing_type', 'vip')
            ->assertJsonPath('data.capabilities.can_manage_promotion_directly', true);
        $this->assertSame($property->fresh()->moderation_version, $response->json('data.moderation_version'));
        $this->postJson("/api/properties/{$property->id}/promotion-settings", [
            'version' => $response->json('data.moderation_version'), 'type' => 'regular', 'days' => 7,
        ], ['Idempotency-Key' => 'direct-regular-regression'])->assertOk()->assertJsonPath('data.listing_type', 'regular');
        $this->actingAs($agent);
        $this->postJson("/api/properties/{$property->id}/promotion-settings", [
            'version' => $property->fresh()->moderation_version, 'type' => 'urgent', 'days' => 7,
        ], ['Idempotency-Key' => 'agent-direct-denied'])->assertForbidden();
        $rop->update(['branch_id' => 99]);
        $this->actingAs($rop);
        $this->postJson("/api/properties/{$property->id}/promotion-settings", [
            'version' => $property->fresh()->moderation_version, 'type' => 'urgent', 'days' => 7,
        ], ['Idempotency-Key' => 'foreign-branch-denied'])->assertNotFound();
    }

    public function test_all_four_leadership_roles_can_approve_their_own_proposals(): void
    {
        [, $leader] = $this->users();
        foreach (['rop', 'branch_director', 'admin', 'superadmin'] as $slug) {
            $role = Role::firstOrCreate(['slug' => $slug], ['name' => $slug]);
            $leader->update(['role_id' => $role->id]);
            $leader->unsetRelation('role');
            $property = $this->publishedProperty($leader);
            $service = $this->moderation();
            $this->saveChanges($service, $property, $leader, ['price' => 150000, 'address' => 'Новый адрес']);
            $approved = $service->approveAllCases($property->fresh(), $leader, $property->fresh()->moderation_version);
            $this->assertSame('published', $approved->publication_status, $slug);
            $promotion = app(PropertyPromotionService::class)->request($approved, $leader, 'urgent', 'Продвижение руководителем', 7, $approved->moderation_version);
            $this->assertSame('active', $promotion->status, $slug);
        }
    }

    private function publishedProperty(User $agent, array $overrides = []): Property
    {
        $service = $this->moderation();
        $property = Property::create($service->creationState($this->propertyPayload($agent, $overrides), collect()));
        $service->recordCreation($property, $agent, collect());

        return $property->fresh();
    }

    private function saveChanges(PropertyModerationService $service, Property $property, User $actor, array $changes): void
    {
        $property->refresh()->fill($changes);
        $outcome = $service->evaluateUpdate($property, $actor);
        $property->save();
        $service->recordUpdateOutcome($property, $actor, $outcome);
    }

    public function test_director_can_view_pending_property_in_own_branch_but_guests_and_other_branches_cannot(): void
    {
        [$agent, , $director] = $this->users();
        $property = Property::create($this->propertyPayload($agent));
        $this->moderation()->publicOrFail($property, $director);
        $this->assertTrue(app(PropertyModerationAccess::class)->canModerate($director, $property));

        foreach ([null, tap(clone $director, fn ($user) => $user->branch_id = 2)] as $viewer) {
            try {
                $this->moderation()->publicOrFail($property, $viewer);
                $this->fail('Unpublished listing must not be exposed outside its authorized scope.');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
                $this->assertSame(404, $exception->getStatusCode());
            }
        }
    }

    private function crossGroupDuplicateReview(): array
    {
        [$source, $target, $rop, $agent] = $this->detectedDuplicateFixture();
        DB::table('branch_groups')->insert(['id' => 2, 'branch_id' => 1, 'name' => 'Other']);
        $target->forceFill(['branch_group_id' => 2, 'owner_phone' => '900999888'])->saveQuietly();
        $source->forceFill(['moderation_status' => 'pending', 'publication_status' => 'pending'])->saveQuietly();
        $case = PropertyModerationCase::create(['property_id' => $source->id, 'type' => 'duplicate_review',
            'status' => 'open', 'blocking' => true, 'submitted_by' => $agent->id, 'submitted_at' => now(), 'version' => 1]);
        $candidate = $case->duplicateCandidates()->create(['candidate_property_id' => $target->id, 'score' => 90,
            'candidate_snapshot' => ['owner_phone' => '900999888', 'photos' => ['private-photo.jpg']]]);

        return [$source, $target, $case, $candidate, $rop, $agent];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('caseDuplicateDecisions')]
    public function test_only_admin_can_resolve_persisted_cross_group_match_on_own_listing(string $decision, string $publication): void
    {
        [$source, $target, $case, $candidate] = $this->crossGroupDuplicateReview();
        $originalState = $target->fresh()->getAttributes();
        $card = $this->getJson("/api/properties/{$source->id}/duplicate-candidates")->assertOk()
            ->assertJsonPath('cases.0.duplicate_candidates', [])->assertJsonPath('cases.0.can_decide', false)
            ->assertJsonMissingPath('cases.0.restricted_duplicate_candidates');
        $this->getJson('/api/property-moderation-cases')->assertOk()->assertJsonCount(0, 'data');
        $this->assertStringNotContainsString('900999888', $card->getContent());
        $this->assertStringNotContainsString('private-photo.jpg', $card->getContent());
        $payload = ['version' => 1, 'comment' => 'Проверено', 'decision' => $decision];
        $this->postJson("/api/property-duplicate-candidates/{$candidate->id}/merge", $payload)->assertNotFound();
        $this->postJson("/api/properties/{$source->id}/duplicates/{$candidate->id}/reject", $payload)->assertNotFound();
        $url = "/api/property-duplicate-candidates/{$candidate->id}/decision";
        $this->postJson($url, $payload)->assertForbidden();
        $this->assertSame('pending', $candidate->fresh()->decision);
        $this->assertTrue($case->fresh()->blocking);
        $this->actingAs($this->duplicateAdmin());
        $this->postJson($url, ['version' => 5] + $payload)->assertConflict();
        $this->postJson($url, $payload)->assertOk();
        $this->postJson($url, $payload)->assertConflict();
        $this->assertSame($publication, $source->fresh()->publication_status);
        $this->assertFalse($case->fresh()->blocking);
        $this->assertSame($decision, $candidate->fresh()->decision);
        $this->assertSame($originalState, $target->fresh()->getAttributes());
    }

    public static function caseDuplicateDecisions(): array
    {
        return [['not_duplicate', 'published'], ['confirmed_duplicate', 'archived']];
    }

    public function test_duplicate_is_already_in_admin_queue_without_rop_handoff(): void
    {
        [$source, $target, $case, $candidate, $rop, $agent] = $this->crossGroupDuplicateReview();
        $adminRole = Role::create(['slug' => 'admin', 'name' => 'Admin']);
        $admin = User::forceCreate(['name' => 'Admin', 'phone' => '900000004', 'role_id' => $adminRole->id, 'status' => 'active']);
        $url = "/api/property-duplicate-candidates/{$candidate->id}";
        $payload = ['version' => 1, 'decision' => 'not_duplicate', 'comment' => 'Объекты разные'];
        $this->actingAs($agent)->postJson("$url/escalate", ['version' => 1])->assertForbidden();
        $this->postJson("$url/decision", $payload)->assertForbidden();
        $this->actingAs($rop)->postJson("$url/escalate", ['version' => 1])->assertForbidden();
        $this->assertTrue($case->fresh()->blocking);
        $this->assertSame('pending', $candidate->fresh()->decision);
        $this->assertSame('pending', $source->fresh()->publication_status);
        $this->getJson("/api/properties/{$source->id}/duplicate-candidates")->assertOk()
            ->assertJsonPath('cases.0.blocked_reason', 'duplicate_admin_required')->assertJsonMissingPath('cases.0.restricted_duplicate_candidates');
        $this->postJson("$url/decision", $payload)->assertForbidden();
        $this->actingAs($admin)->getJson('/api/property-moderation-cases')->assertOk()
            ->assertJsonPath('data.0.id', $case->id)->assertJsonPath('data.0.can_decide', true);
        $this->getJson("/api/properties/{$source->id}/duplicate-candidates")->assertOk()
            ->assertJsonPath('cases.0.duplicate_candidates.0.candidate_property.owner_phone', '900999888');
        $this->postJson("$url/decision", $payload)->assertOk();
        $this->assertSame('published', $source->fresh()->publication_status);
    }

    public function test_rop_losing_source_group_cannot_act_on_a_known_candidate(): void
    {
        [$source, , $case, $candidate, $rop] = $this->crossGroupDuplicateReview();
        $rop->supervisedGroups()->detach();
        $url = "/api/property-duplicate-candidates/{$candidate->id}";
        $this->postJson("$url/escalate", ['version' => 1])->assertNotFound();
        $this->postJson("$url/decision", ['version' => 1, 'decision' => 'confirmed_duplicate'])->assertNotFound();
        $this->assertSame(1, $case->fresh()->version);
        $this->assertSame('pending', $source->fresh()->publication_status);
    }

    public function test_duplicate_search_scans_all_groups_and_branches_beyond_recent_candidates(): void
    {
        [$source, $original, $rop, $agent] = $this->detectedDuplicateFixture();
        DB::table('branch_groups')->insert(['id' => 2, 'branch_id' => 2, 'name' => 'Other branch']);
        $original->forceFill(['branch_id' => 2, 'branch_group_id' => 2, 'created_at' => now()->subYear()])->saveQuietly();
        for ($i = 0; $i < 260; $i++) {
            $copy = $source->replicate();
            $copy->floor = 9;
            $copy->saveQuietly();
        }
        $matches = app(PropertyDuplicateService::class)->find($source->getAttributes(), $source->id);
        $this->assertSame([$original->id], $matches->pluck('id')->all());
        $state = $this->moderation()->creationState($this->propertyPayload($agent), $matches);
        $this->assertSame('pending', $state['publication_status']);
        $response = $this->getJson("/api/properties/{$source->id}/duplicate-candidates")->assertOk();
        $match = collect($response->json('duplicates'))->sole();
        $this->assertSame($original->id, $match['id']);
        $this->assertTrue($match['details_restricted']);
        $this->assertNotEmpty($match['scope_notice']);
        foreach (['owner_phone', 'owner_name', 'address', 'description', 'photos', 'links', 'signals'] as $key) {
            $this->assertArrayNotHasKey($key, $match);
        }
    }

    public function test_duplicate_search_excludes_inactive_listings_across_branches(): void
    {
        [$source, $original] = $this->detectedDuplicateFixture();
        foreach (['deleted', 'rejected', 'denied', 'draft', 'archived', 'sold', 'rented', 'sold_by_owner'] as $status) {
            $copy = $original->replicate();
            $copy->moderation_status = $status;
            $copy->saveQuietly();
        }
        $matches = app(PropertyDuplicateService::class)->find($source->getAttributes(), $source->id);
        $this->assertSame([$original->id], $matches->pluck('id')->all());
        $projected = app(\App\Services\GroupAccess\GroupDataProjection::class)->duplicateResults($matches, auth()->user());
        $this->assertSame($matches->all(), $projected->all());
    }

    public function test_contact_clicks_are_atomic_validated_and_do_not_change_listing_date(): void
    {
        (require database_path('migrations/2026_10_10_080000_add_property_contact_counters.php'))->up();
        (require database_path('migrations/2026_10_10_090000_create_property_analytics_daily.php'))->up();
        (require database_path('migrations/2026_10_19_090000_add_non_client_property_views.php'))->up();
        Schema::table('properties', fn (Blueprint $table) => $table->unsignedInteger('views_count')->default(0));
        [$agent] = $this->users();
        $property = $this->publishedProperty($agent);
        $before = $property->getRawOriginal('updated_at');
        foreach (['phone', 'phone', 'chat', 'whatsapp'] as $action) {
            $this->postJson("/api/properties/{$property->id}/contact-click", compact('action'))->assertNoContent();
        }
        $this->postJson("/api/properties/{$property->id}/contact-click", ['action' => 'views_count'])->assertUnprocessable();
        $property->refresh();
        $this->assertEquals(2, $property->phone_clicks);
        $this->assertEquals(1, $property->chat_clicks);
        $this->assertEquals(1, $property->whatsapp_clicks);
        $this->assertSame($before, $property->getRawOriginal('updated_at'));
        $property->forceFill(['publication_status' => 'draft', 'moderation_status' => 'draft'])->saveQuietly();
        $this->postJson("/api/properties/{$property->id}/contact-click", ['action' => 'phone'])->assertNotFound();
        $this->assertEquals(2, $property->fresh()->phone_clicks);
    }

    public function test_analytics_explicit_grants_work_for_any_role_and_rop_keeps_group_boundaries(): void
    {
        (require database_path('migrations/2026_10_10_080000_add_property_contact_counters.php'))->up();
        (require database_path('migrations/2026_10_10_090000_create_property_analytics_daily.php'))->up();
        (require database_path('migrations/2026_10_19_090000_add_non_client_property_views.php'))->up();
        Schema::table('properties', fn (Blueprint $table) => $table->unsignedInteger('views_count')->default(0));
        Schema::table('roles', fn (Blueprint $table) => $table->json('permissions')->nullable());
        [$agent, $rop, $director] = $this->users();
        $own = $this->publishedProperty($agent, ['branch_id' => 1, 'branch_group_id' => 1]);
        $foreign = $this->publishedProperty($director, ['branch_id' => 2, 'branch_group_id' => 2]);
        $url = '/api/marketing/property-contact-analytics';
        foreach (['client', 'external_agent', 'accountant', 'custom_analytics'] as $slug) {
            DB::table('roles')->where('id', $agent->role_id)->update(['slug' => $slug, 'permissions' => json_encode([])]);
            $this->actingAs($agent->fresh())->getJson($url)->assertForbidden();
            DB::table('roles')->where('id', $agent->role_id)->update(['permissions' => json_encode(['properties.analytics.view'])]);
            $this->actingAs($agent->fresh())->getJson($url)->assertOk()->assertJsonCount(2, 'data');
            DB::table('roles')->where('id', $agent->role_id)->update(['permissions' => json_encode([])]);
            $this->actingAs($agent->fresh())->getJson($url)->assertForbidden();
        }
        DB::table('roles')->where('id', $rop->role_id)->update(['permissions' => json_encode(['data.scope.assigned_groups', 'properties.analytics.view'])]);
        $this->actingAs($rop->fresh())->getJson($url)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own->id)
            ->assertJsonCount(1, 'branches')->assertJsonPath('branches.0.id', 1)
            ->assertJsonCount(1, 'groups')->assertJsonPath('groups.0.id', 1)
            ->assertJsonCount(1, 'agents')->assertJsonPath('agents.0.id', $agent->id);
        $rop->supervisedGroups()->detach();
        $this->actingAs($rop->fresh())->getJson($url)->assertOk()
            ->assertJsonCount(0, 'data')->assertJsonCount(0, 'branches')->assertJsonCount(0, 'groups')->assertJsonCount(0, 'agents');
    }

    public function test_contact_analytics_is_limited_to_marketing_and_admins_and_sorts_globally(): void
    {
        (require database_path('migrations/2026_10_10_080000_add_property_contact_counters.php'))->up();
        (require database_path('migrations/2026_10_10_090000_create_property_analytics_daily.php'))->up();
        (require database_path('migrations/2026_10_19_090000_add_non_client_property_views.php'))->up();
        Schema::table('properties', fn (Blueprint $table) => $table->unsignedInteger('views_count')->default(0));
        [$agent, $rop] = $this->users();
        $first = $this->publishedProperty($agent);
        $second = $this->publishedProperty($agent, ['branch_id' => 2, 'title' => 'Unique listing']);
        DB::table('properties')->where('id', $second->id)->update(['phone_clicks' => 3, 'whatsapp_clicks' => 2]);
        $url = '/api/marketing/property-contact-analytics';
        $this->getJson($url)->assertUnauthorized();
        foreach (['agent', 'rop', 'intern', 'mop', 'branch_director', 'hr'] as $slug) {
            $role = Role::firstOrCreate(['slug' => $slug], ['name' => $slug]);
            $rop->forceFill(['role_id' => $role->id])->save();
            $rop->unsetRelation('role');
            $this->actingAs($rop)->getJson($url)->assertForbidden();
        }
        foreach (['marketing', 'admin', 'superadmin'] as $slug) {
            $role = Role::firstOrCreate(['slug' => $slug], ['name' => $slug]);
            $rop->forceFill(['role_id' => $role->id])->save();
            $rop->unsetRelation('role');
            $this->actingAs($rop)->getJson($url.'?sort=total_clicks')->assertOk()
                ->assertJsonPath('data.0.id', $second->id)->assertJsonPath('data.0.total_clicks', 5);
        }
        $this->getJson($url.'?search=Unique')->assertOk()->assertJsonPath('total', 1);
        $this->getJson($url.'?sort=owner_phone')->assertUnprocessable();
    }

    public function test_analytics_periods_and_branch_group_filters_preserve_lifetime_totals(): void
    {
        (require database_path('migrations/2026_10_10_080000_add_property_contact_counters.php'))->up();
        (require database_path('migrations/2026_10_10_090000_create_property_analytics_daily.php'))->up();
        (require database_path('migrations/2026_10_19_090000_add_non_client_property_views.php'))->up();
        Schema::table('properties', fn (Blueprint $table) => $table->unsignedInteger('views_count')->default(0));
        [$agent, $admin] = $this->users();
        $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
        $admin->forceFill(['role_id' => $role->id])->save();
        $admin->unsetRelation('role');
        DB::table('branch_groups')->insert(['id' => 2, 'branch_id' => 2, 'name' => 'Other']);
        $first = $this->publishedProperty($agent);
        $second = $this->publishedProperty($agent, ['branch_id' => 2, 'branch_group_id' => 2]);
        DB::table('properties')->where('id', $first->id)->update(['phone_clicks' => 100]);
        foreach (['2026-09-30' => 8, '2026-10-04' => 4, '2026-10-05' => 2, '2026-10-10' => 1] as $day => $count) {
            DB::table('property_analytics_daily')->insert(['property_id' => $first->id, 'day' => $day, 'phone_clicks' => $count, 'views_count' => $count]);
        }
        DB::table('property_analytics_daily')->insert(['property_id' => $second->id, 'day' => '2026-10-10', 'phone_clicks' => 9]);
        $this->travelTo(\Carbon\Carbon::parse('2026-10-09 20:00:00', 'UTC'));
        try {
            $this->actingAs($admin);
            $url = '/api/marketing/property-contact-analytics?sort=phone_clicks&branch_id=1&group_id=1';
            foreach (['today' => 1, 'week' => 3, 'month' => 7, 'all' => 100] as $period => $expected) {
                $this->getJson($url.'&period='.$period)->assertOk()->assertJsonPath('total', 1)
                    ->assertJsonPath('data.0.phone_clicks', $expected);
            }
            $this->getJson($url.'&period=custom&date_from=2026-10-04&date_to=2026-10-05')->assertOk()->assertJsonPath('data.0.phone_clicks', 6);
            $this->getJson('/api/marketing/property-contact-analytics?period=today&sort=phone_clicks&branch_id=2&group_id=2')->assertOk()->assertJsonPath('data.0.id', $second->id);
            $this->getJson($url.'&period=custom&date_from=2026-10-11&date_to=2026-10-01')->assertUnprocessable();
            $this->getJson($url.'&period=custom')->assertUnprocessable();
            $this->getJson('/api/marketing/property-contact-analytics?branch_id=1&group_id=2')->assertUnprocessable();
            $this->postJson("/api/properties/{$first->id}/view")->assertNoContent();
            $this->postJson("/api/properties/{$first->id}/view")->assertNoContent();
            $this->postJson("/api/properties/{$first->id}/contact-click", ['action' => 'whatsapp'])->assertNoContent();
            $this->assertDatabaseHas('property_analytics_daily', ['property_id' => $first->id, 'day' => '2026-10-10', 'views_count' => 2, 'whatsapp_clicks' => 1]);
            $this->assertEquals(1, $first->fresh()->views_count);
        } finally { $this->travelBack(); }
    }

    public function test_analytics_agent_filter_uses_assignee_with_creator_fallback_and_combines_scopes(): void
    {
        (require database_path('migrations/2026_10_10_080000_add_property_contact_counters.php'))->up();
        (require database_path('migrations/2026_10_10_090000_create_property_analytics_daily.php'))->up();
        (require database_path('migrations/2026_10_19_090000_add_non_client_property_views.php'))->up();
        Schema::table('properties', fn (Blueprint $table) => $table->unsignedInteger('views_count')->default(0));
        [$agent, $admin] = $this->users();
        $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
        $admin->forceFill(['role_id' => $role->id])->save();
        $admin->unsetRelation('role');
        $other = User::forceCreate(['name' => 'Other agent', 'phone' => '900000099', 'role_id' => $agent->role_id, 'branch_id' => 2, 'status' => 'active']);
        DB::table('branch_groups')->insert(['id' => 2, 'branch_id' => 2, 'name' => 'Other']);
        $own = $this->publishedProperty($agent);
        $fallback = $this->publishedProperty($agent, ['agent_id' => null]);
        $reassigned = $this->publishedProperty($agent, ['agent_id' => $other->id, 'branch_id' => 2, 'branch_group_id' => 2]);
        DB::table('property_analytics_daily')->insert(['property_id' => $own->id, 'day' => '2026-10-10', 'phone_clicks' => 7]);
        $this->actingAs($admin);
        $url = '/api/marketing/property-contact-analytics';
        $response = $this->getJson($url.'?agent_id='.$agent->id)->assertOk()->assertJsonPath('total', 2);
        $this->assertEqualsCanonicalizing([$own->id, $fallback->id], array_column($response->json('data'), 'id'));
        $this->getJson($url.'?agent_id='.$agent->id.'&period=custom&date_from=2026-10-10&date_to=2026-10-10&branch_id=1&group_id=1&sort=phone_clicks')
            ->assertOk()->assertJsonPath('data.0.phone_clicks', 7)->assertJsonCount(1, 'agents')->assertJsonPath('agents.0.id', $agent->id);
        $this->getJson($url.'?agent_id='.$other->id.'&branch_id=2&group_id=2')->assertOk()->assertJsonPath('data.0.id', $reassigned->id);
        $this->getJson($url.'?agent_id='.$other->id.'&branch_id=1')->assertOk()->assertJsonPath('total', 0);
        $this->getJson($url.'?agent_id=999999')->assertUnprocessable();
    }

    public function test_views_split_by_authenticated_role_keep_daily_deduplication_and_totals(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-10-19 10:00:00', 'Asia/Dushanbe'));
        (require database_path('migrations/2026_10_10_080000_add_property_contact_counters.php'))->up();
        (require database_path('migrations/2026_10_10_090000_create_property_analytics_daily.php'))->up();
        (require database_path('migrations/2026_10_19_090000_add_non_client_property_views.php'))->up();
        Schema::table('properties', fn (Blueprint $table) => $table->unsignedInteger('views_count')->default(0));
        Schema::create('personal_access_tokens', function (Blueprint $table) {
            $table->id();
            $table->morphs('tokenable');
            $table->string('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
        [$agent] = $this->users();
        $property = $this->publishedProperty($agent);
        $before = $property->getRawOriginal('updated_at');
        $url = "/api/properties/{$property->id}/view";
        $this->postJson($url, ['non_client_views_count' => 999], ['User-Agent' => 'Guest'])->assertNoContent();
        $this->postJson($url, [], ['User-Agent' => 'Guest'])->assertNoContent();
        $expected = 0;
        foreach (['client', 'agent', 'admin', 'external_agent', 'custom', null] as $index => $slug) {
            $role = $slug ? Role::firstOrCreate(['slug' => $slug], ['name' => $slug]) : null;
            $viewer = User::forceCreate(['name' => 'Viewer', 'phone' => '90100000'.$index, 'role_id' => $role?->id ?? 9999, 'branch_id' => 1]);
            $token = $viewer->createToken('View test')->plainTextToken;
            $headers = ['Authorization' => 'Bearer '.$token, 'User-Agent' => 'Viewer-'.$index];
            app('auth')->forgetGuards();
            $this->postJson($url, [], $headers)->assertNoContent();
            $this->postJson($url, [], $headers)->assertNoContent();
            if ($slug && $slug !== 'client') $expected++;
            $this->assertEquals($index + 2, $property->fresh()->views_count);
            $this->assertEquals($expected, $property->fresh()->non_client_views_count);
        }
        $this->assertDatabaseHas('property_analytics_daily', ['property_id' => $property->id, 'day' => '2026-10-19', 'views_count' => 7, 'non_client_views_count' => 4]);
        $this->assertSame($before, $property->fresh()->getRawOriginal('updated_at'));
        $this->assertArrayNotHasKey('non_client_views_count', $property->fresh()->toArray());
        // A counted guest view is not counted again or retroactively reclassified after login.
        app('auth')->forgetGuards();
        $token = $agent->createToken('Agent view')->plainTextToken;
        $headers = ['Authorization' => 'Bearer '.$token, 'User-Agent' => 'Guest'];
        $this->postJson($url, [], $headers)->assertNoContent();
        $this->assertEquals(4, $property->fresh()->non_client_views_count);
        $this->travelTo(\Carbon\Carbon::parse('2026-10-19 20:00:00', 'UTC'));
        $this->postJson($url, [], $headers)->assertNoContent();
        $this->assertDatabaseHas('property_analytics_daily', ['property_id' => $property->id, 'day' => '2026-10-20', 'views_count' => 1, 'non_client_views_count' => 1]);
        $this->assertEquals(8, $property->fresh()->views_count);
        $this->assertEquals(5, $property->fresh()->non_client_views_count);
        $this->postJson("/api/properties/{$property->id}/contact-click", ['action' => 'phone'], $headers)->assertNoContent();
        $this->assertEquals(5, $property->fresh()->non_client_views_count);
        $this->travelBack();
    }

    public function test_non_client_analytics_sort_period_scope_and_unknown_history(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-10-19 10:00:00', 'Asia/Dushanbe'));
        (require database_path('migrations/2026_10_10_080000_add_property_contact_counters.php'))->up();
        (require database_path('migrations/2026_10_10_090000_create_property_analytics_daily.php'))->up();
        Schema::table('properties', fn (Blueprint $table) => $table->unsignedInteger('views_count')->default(0));
        [$agent, $admin] = $this->users();
        $first = $this->publishedProperty($agent);
        DB::table('properties')->where('id', $first->id)->update(['views_count' => 100]);
        $migration = require database_path('migrations/2026_10_19_090000_add_non_client_property_views.php');
        $migration->up();
        $this->assertEquals(100, $first->fresh()->views_count);
        $this->assertEquals(0, $first->fresh()->non_client_views_count);
        $second = $this->publishedProperty($agent);
        $foreign = $this->publishedProperty($agent, ['branch_id' => 2]);
        foreach ([$first->id => 2, $second->id => 8, $foreign->id => 20] as $id => $count) {
            DB::table('properties')->where('id', $id)->update(['non_client_views_count' => $count]);
            DB::table('property_analytics_daily')->insert(['property_id' => $id, 'day' => '2026-10-19', 'views_count' => $count + 1, 'non_client_views_count' => $count]);
        }
        $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
        $admin->forceFill(['role_id' => $role->id])->save();
        $this->actingAs($admin->fresh());
        $url = '/api/marketing/property-contact-analytics?sort=non_client_views_count&branch_id=1';
        foreach (['all', 'today', 'week', 'month', 'custom&date_from=2026-10-18&date_to=2026-10-19'] as $period) {
            $this->getJson($url.'&period='.$period)->assertOk()->assertJsonPath('total', 2)
                ->assertJsonPath('data.0.id', $second->id)->assertJsonPath('data.0.non_client_views_count', 8)
                ->assertJsonPath('data.1.non_client_views_count', 2)
                ->assertJsonPath('non_client_views_started_at', '2026-10-19T10:00:00+05:00');
        }
        $this->getJson($url.'&period=custom&date_from=2026-10-01&date_to=2026-10-18')->assertOk()
            ->assertJsonPath('data.0.non_client_views_count', null)->assertJsonPath('data.0.views_count', 0);
        $this->getJson($url.'&agent_id='.$agent->id.'&group_id=1')->assertOk()->assertJsonPath('data.0.non_client_views_count', 8);
        $migration->down();
        $this->assertFalse(Schema::hasColumn('properties', 'non_client_views_count'));
        $this->assertEquals(100, $first->fresh()->views_count);
        $this->travelBack();
    }

    private function detectedDuplicateFixture(): array
    {
        Schema::table('properties', fn (Blueprint $table) => $table->string('landmark')->nullable());
        [$agent, $rop] = $this->users();
        $fields = ['type_id' => 1, 'location_id' => 1, 'rooms' => 2, 'total_area' => 65,
            'floor' => 4, 'total_floors' => 14, 'address' => 'Рудаки 10 квартира 22', 'owner_phone' => '900111222'];
        $original = $this->publishedProperty($agent, $fields);
        $duplicate = $this->publishedProperty($agent, $fields);
        $this->actingAs($rop);

        return [$duplicate, $original, $rop, $agent];
    }

    public function test_only_admin_can_confirm_detected_duplicate_without_preexisting_case(): void
    {
        [$duplicate, $original, $rop, $agent] = $this->detectedDuplicateFixture();
        $originalState = $original->getAttributes();
        $this->assertSame(0, $duplicate->moderationCases()->count());
        $this->assertFalse(app(PropertyModerationAccess::class)->capabilities($rop, $duplicate)['can_resolve_duplicate']);
        $this->assertFalse(app(PropertyModerationAccess::class)->capabilities($rop, $duplicate)['can_mark_duplicate']);
        $url = "/api/properties/{$duplicate->id}/detected-duplicates/{$original->id}/confirm";
        $this->postJson($url, ['version' => $duplicate->moderation_version])->assertForbidden();
        $this->assertSame(0, $duplicate->moderationCases()->count());
        $this->actingAs($this->duplicateAdmin())->postJson($url, ['version' => $duplicate->moderation_version])->assertOk();
        $this->assertSame('deleted', $duplicate->fresh()->moderation_status);
        $this->assertSame($original->id, $duplicate->fresh()->duplicate_of_property_id);
        $this->assertSame($originalState, $original->fresh()->getAttributes());
        $this->assertSame('confirmed_duplicate', PropertyDuplicateCandidate::sole()->decision);
        $this->assertDatabaseHas('employee_trust_events', ['property_id' => $duplicate->id, 'user_id' => $agent->id, 'type' => 'confirmed_duplicate']);
        $this->assertDatabaseMissing('employee_trust_events', ['user_id' => $rop->id]);
        $this->assertDatabaseHas('property_moderation_events', ['property_id' => $duplicate->id, 'event_type' => 'duplicate_confirmed']);
        $this->postJson($url, ['version' => $duplicate->moderation_version])->assertConflict();
        $this->assertSame(1, PropertyDuplicateCandidate::count());
    }

    public static function detectedDuplicateRejections(): array
    {
        return array_map(fn ($case) => [$case], ['foreign_original', 'foreign_source', 'foreign_branch', 'revoked', 'agent', 'stale', 'changed_match', 'self', 'appeal', 'previous_rejection']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('detectedDuplicateRejections')]
    public function test_detected_duplicate_rejections_preserve_both_properties(string $scenario): void
    {
        [$duplicate, $original, $rop, $agent] = $this->detectedDuplicateFixture();
        $version = (int) $duplicate->moderation_version;
        $status = 409;
        if (in_array($scenario, ['stale', 'changed_match', 'appeal', 'previous_rejection'], true)) $this->actingAs($this->duplicateAdmin());
        if (in_array($scenario, ['foreign_original', 'foreign_source', 'foreign_branch'], true)) {
            DB::table('branch_groups')->insert(['id' => 2, 'name' => 'Other', 'branch_id' => $scenario === 'foreign_branch' ? 2 : 1]);
            ($scenario === 'foreign_source' ? $duplicate : $original)->forceFill([
                'branch_group_id' => 2, 'branch_id' => $scenario === 'foreign_branch' ? 2 : 1])->saveQuietly();
            $status = 404;
        } elseif ($scenario === 'revoked') {
            $rop->supervisedGroups()->detach(); $status = 404;
        } elseif ($scenario === 'agent') {
            $this->actingAs($agent); $status = 403;
        } elseif ($scenario === 'stale') {
            $version += 100;
        } elseif ($scenario === 'changed_match') {
            $original->forceFill(['rooms' => 5])->saveQuietly();
        } elseif ($scenario === 'self') {
            $original = $duplicate; $status = 422;
        } elseif ($scenario === 'appeal') {
            PropertyModerationCase::create(['property_id' => $duplicate->id, 'type' => 'appeal', 'status' => 'open', 'blocking' => true, 'version' => 1, 'submitted_at' => now()]);
        } elseif ($scenario === 'previous_rejection') {
            $case = PropertyModerationCase::create(['property_id' => $duplicate->id, 'type' => 'duplicate_review', 'status' => 'approved', 'blocking' => false, 'version' => 2, 'submitted_at' => now()]);
            PropertyDuplicateCandidate::create(['moderation_case_id' => $case->id, 'candidate_property_id' => $original->id, 'score' => 99, 'decision' => 'not_duplicate']);
        }
        $sourceState = $duplicate->fresh()->getAttributes();
        $originalState = $original->fresh()->getAttributes();
        $count = PropertyModerationCase::count();
        $this->postJson("/api/properties/{$duplicate->id}/detected-duplicates/{$original->id}/confirm", ['version' => $version])->assertStatus($status);
        $this->assertSame($sourceState, $duplicate->fresh()->getAttributes());
        $this->assertSame($originalState, $original->fresh()->getAttributes());
        $this->assertSame($count, PropertyModerationCase::count());
    }

    public static function sameGroupTransferRoles(): array
    {
        return ['branch director' => ['branch_director'], 'ROP' => ['rop']];
    }

    public static function promotedRopTransferActors(): array
    {
        return [['self'], ['admin'], ['branch_director']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('promotedRopTransferActors')]
    public function test_promoted_rop_can_keep_properties_then_redistribute_them_by_choice(string $actorRole): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->softDeletes());
        Schema::table('properties', fn (Blueprint $table) => $table->unsignedBigInteger('co_owner_user_id')->nullable());
        [$employee, $rop, $director] = $this->users();
        $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
        $admin = User::forceCreate(['name' => 'Admin', 'phone' => '900000005', 'role_id' => $adminRole->id, 'status' => 'active']);
        $recipient = User::forceCreate(['name' => 'Recipient', 'phone' => '900000004',
            'role_id' => $employee->role_id, 'branch_id' => 1, 'branch_group_id' => 1, 'status' => 'active']);
        $property = Property::create($this->propertyPayload($employee, [
            'moderation_status' => 'approved', 'publication_status' => 'published', 'moderation_version' => 1,
        ]));
        $kept = Property::create($this->propertyPayload($employee));
        $propertyBefore = $property->fresh()->getAttributes();
        $keptBefore = $kept->fresh()->getAttributes();
        \Laravel\Sanctum\Sanctum::actingAs($admin);
        $this->patchJson('/api/user/'.$employee->id, ['role_id' => $rop->role_id])->assertOk();
        $employee = $employee->fresh();
        $this->assertSame($propertyBefore, $property->fresh()->getAttributes());
        $this->assertSame($keptBefore, $kept->fresh()->getAttributes());
        $url = '/api/group-transfers/properties/'.$property->id;
        \Laravel\Sanctum\Sanctum::actingAs($employee);
        $this->getJson($url)->assertNotFound();
        \Laravel\Sanctum\Sanctum::actingAs($admin);
        $this->putJson('/api/users/'.$employee->id.'/supervised-groups', [
            'branch_group_ids' => [1], 'version' => $employee->access_scope_version,
        ])->assertOk();
        Schema::create('crm_deals', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('primary_property_id')->nullable();
            $table->string('control_kind')->nullable(); $table->timestamp('closed_at')->nullable(); $table->softDeletes();
        });
        $actor = match ($actorRole) { 'self' => $employee->fresh(), 'admin' => $admin, default => $director };
        \Laravel\Sanctum\Sanctum::actingAs($actor);
        $preview = $this->getJson($url)->assertOk()->assertJsonPath('responsible_user_id', $employee->id)->json();
        $this->postJson($url, ['branch_group_id' => 1, 'responsible_user_id' => $recipient->id,
            'revision' => $preview['revision'], 'reason' => 'Распределение объектов после повышения'])->assertOk();
        $this->assertDatabaseHas('properties', ['id' => $property->id, 'agent_id' => $recipient->id,
            'created_by' => $employee->id, 'branch_group_id' => 1, 'moderation_status' => 'approved',
            'publication_status' => 'published', 'moderation_version' => 2]);
        $this->assertSame($keptBefore, $kept->fresh()->getAttributes());
        $this->assertDatabaseHas('property_moderation_events', ['property_id' => $property->id,
            'actor_id' => $actor->id, 'event_type' => 'property_transferred']);
        $this->assertDatabaseHas('group_access_audit_logs', ['subject_type' => 'properties',
            'subject_id' => $property->id, 'actor_id' => $actor->id, 'event' => 'record_group_transferred']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('sameGroupTransferRoles')]
    public function test_manager_can_transfer_property_within_current_group(string $role): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->softDeletes());
        Schema::table('properties', fn (Blueprint $table) => $table->unsignedBigInteger('co_owner_user_id')->nullable());
        [$agent, $rop, $director] = $this->users();
        $actor = $role === 'rop' ? $rop : $director;
        $recipient = User::forceCreate(['name' => 'Recipient', 'phone' => '900000004',
            'role_id' => $agent->role_id, 'branch_id' => 1, 'branch_group_id' => 1, 'status' => 'active']);
        $property = Property::create($this->propertyPayload($agent, [
            'co_owner_user_id' => $recipient->id, 'moderation_status' => 'approved',
            'publication_status' => 'published', 'moderation_version' => 1,
        ]));
        Schema::create('crm_deals', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('primary_property_id')->nullable();
            $table->string('control_kind')->nullable(); $table->timestamp('closed_at')->nullable();
            $table->softDeletes();
        });
        Schema::create('crm_tasks', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('branch_group_id'); $table->unsignedBigInteger('assignee_id');
            $table->string('related_entity_type'); $table->unsignedBigInteger('related_entity_id');
            $table->string('status'); $table->timestamp('completed_at')->nullable(); $table->timestamps();
        });
        foreach ([['id' => 1, 'status' => 'todo', 'completed_at' => null], ['id' => 2, 'status' => 'done', 'completed_at' => now()]] as $task) {
            DB::table('crm_tasks')->insert($task + ['branch_group_id' => 1, 'assignee_id' => $agent->id,
                'related_entity_type' => 'property', 'related_entity_id' => $property->id]);
        }
        \Laravel\Sanctum\Sanctum::actingAs($actor);
        $url = '/api/group-transfers/properties/'.$property->id;
        $preview = $this->getJson($url)->assertOk()->assertJsonPath('branch_group_id', 1)->json();
        $payload = ['branch_group_id' => 1, 'responsible_user_id' => $recipient->id,
            'revision' => $preview['revision'], 'reason' => 'Передача внутри группы'];
        $this->postJson($url, $payload)->assertOk();
        $this->assertDatabaseHas('properties', ['id' => $property->id, 'branch_id' => 1, 'branch_group_id' => 1,
            'agent_id' => $recipient->id, 'created_by' => $agent->id, 'co_owner_user_id' => null,
            'moderation_status' => 'approved', 'publication_status' => 'published', 'moderation_version' => 2]);
        $this->assertDatabaseHas('crm_tasks', ['id' => 1, 'branch_group_id' => 1, 'assignee_id' => $recipient->id]);
        $this->assertDatabaseHas('crm_tasks', ['id' => 2, 'branch_group_id' => 1, 'assignee_id' => $agent->id]);
        $event = \App\Models\PropertyModerationEvent::where('event_type', 'property_transferred')->sole();
        $this->assertSame($actor->id, $event->actor_id);
        $this->assertSame($payload['reason'], $event->payload['reason']);
        $this->assertSame($agent->id, $event->payload['old']['agent_id']);
        $this->assertSame($recipient->id, $event->payload['new']['agent_id']);
        $this->assertDatabaseHas('group_access_audit_logs', ['subject_id' => $property->id, 'actor_id' => $actor->id,
            'subject_type' => 'properties', 'event' => 'record_group_transferred', 'reason' => $payload['reason']]);
        $this->postJson($url, $payload)->assertConflict();
        $this->assertDatabaseCount('property_moderation_events', 1);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('sameGroupTransferRoles')]
    public function test_same_group_property_transfer_rejects_invalid_recipients(string $role): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->softDeletes());
        [$agent, $rop, $director] = $this->users();
        $actor = $role === 'rop' ? $rop : $director;
        $recipient = User::forceCreate(['name' => 'Recipient', 'phone' => '900000004',
            'role_id' => $agent->role_id, 'branch_id' => 1, 'branch_group_id' => 1, 'status' => 'inactive']);
        DB::table('branch_groups')->insert(['id' => 2, 'branch_id' => 1, 'name' => 'Other']);
        $property = Property::create($this->propertyPayload($agent));
        $before = $property->fresh()->getAttributes();
        \Laravel\Sanctum\Sanctum::actingAs($actor);
        $url = '/api/group-transfers/properties/'.$property->id;
        $preview = $this->getJson($url)->assertOk()->json();
        $payload = ['branch_group_id' => 1, 'responsible_user_id' => $recipient->id,
            'revision' => $preview['revision'], 'reason' => 'Передача внутри группы'];
        $this->postJson($url, $payload)->assertStatus($role === 'rop' ? 403 : 422);
        $recipient->forceFill(['status' => 'active', 'branch_group_id' => 2])->saveQuietly();
        $this->postJson($url, $payload)->assertStatus($role === 'rop' ? 403 : 422);
        $recipient->forceFill(['branch_group_id' => 1, 'branch_id' => 2])->saveQuietly();
        $this->postJson($url, $payload)->assertStatus($role === 'rop' ? 403 : 422);
        $this->assertSame($before, $property->fresh()->getAttributes());
        $this->assertDatabaseCount('property_moderation_events', 0);
        $this->assertDatabaseCount('group_access_audit_logs', 0);
    }

    public function test_authenticated_public_catalog_preserves_all_public_listings_and_scopes_call_controls(): void
    {
        (require database_path('migrations/2026_12_02_140000_create_property_owner_calls.php'))->up();
        [$agent] = $this->users();
        $other = User::forceCreate(['name' => 'Other', 'phone' => '900000099', 'role_id' => $agent->role_id,
            'branch_id' => 1, 'branch_group_id' => 1, 'status' => 'active']);
        $own = $this->publishedProperty($agent);
        $foreign = $this->publishedProperty($other);
        $hidden = Property::forceCreate($this->propertyPayload($agent, ['moderation_status' => 'draft', 'publication_status' => 'draft']));
        $service = app(\App\Services\Crm\OwnerCallService::class);
        foreach ([$own, $foreign] as $property) $service->sync($property);
        DB::table('property_call_controls')->update(['due_at' => now()->subHour()]);

        foreach ([0, 1] as $compact) {
            $response = $this->actingAs($agent)->getJson('/api/properties?public_catalog=1&compact='.$compact)->assertOk();
            $rows = collect($response->json('data'))->keyBy('id');
            $this->assertEqualsCanonicalizing([$own->id, $foreign->id], $rows->keys()->all());
            $this->assertSame('overdue', $rows[$own->id]['owner_call_control']['status']);
            $this->assertArrayNotHasKey('owner_call_control', $rows[$foreign->id]);
            $this->assertArrayNotHasKey('owner_phone', $rows[$own->id]);
            $this->assertFalse($rows->has($hidden->id));
            $presentation = $this->withHeader('X-Aura-Client-Presentation', '1')
                ->getJson('/api/properties?public_catalog=1&compact='.$compact)->assertOk();
            foreach ($presentation->json('data') as $row) $this->assertArrayNotHasKey('owner_call_control', $row);
            $this->flushHeaders();
        }
    }

    private function duplicateAdmin(string $slug = 'admin'): User
    {
        $role = Role::firstOrCreate(['slug' => $slug], ['name' => $slug]);
        return User::forceCreate(['name' => $slug, 'phone' => $slug === 'admin' ? '900000008' : '900000009', 'role_id' => $role->id, 'branch_id' => 1, 'status' => 'active']);
    }

    private function users(): array
    {
        $agentRole = Role::firstOrCreate(['slug' => 'agent'], ['name' => 'Agent']);
        $ropRole = Role::firstOrCreate(['slug' => 'rop'], ['name' => 'ROP']);
        $directorRole = Role::firstOrCreate(['slug' => 'branch_director'], ['name' => 'Director']);
        $agent = User::forceCreate(['name' => 'Agent', 'phone' => '900000001', 'role_id' => $agentRole->id, 'branch_id' => 1, 'status' => 'active']);
        $rop = User::forceCreate(['name' => 'ROP', 'phone' => '900000002', 'role_id' => $ropRole->id, 'branch_id' => 1, 'status' => 'active']);
        $director = User::forceCreate(['name' => 'Director', 'phone' => '900000003', 'role_id' => $directorRole->id, 'branch_id' => 1, 'status' => 'active']);

        $agent->forceFill(['branch_group_id' => 1])->save();
        $rop->supervisedGroups()->attach(1);

        return [$agent, $rop, $director];
    }

    private function propertyPayload(User $creator, array $overrides = []): array
    {
        return array_merge([
            'title' => 'Квартира',
            'price' => 100_000,
            'currency' => 'TJS',
            'offer_type' => 'sale',
            'created_by' => $creator->id,
            'agent_id' => $creator->id,
            'branch_id' => 1,
            'branch_group_id' => 1,
            'moderation_status' => 'pending',
            'publication_status' => 'pending',
            'deal_status' => 'available',
            'listing_type' => 'regular',
        ], $overrides);
    }

    public function test_reopen_preserves_previous_deal_clears_current_close_and_restores_guest_access(): void
    {
        [$property, $agent, $rop, , $service] = $this->reopeningFixture();
        $property->saleAgents()->attach($agent->id, ['role' => 'main', 'agent_commission_amount' => 1500]);
        $createdAt = $property->getRawOriginal('created_at');
        $this->assertFalse($service->isPublic($property));
        $version = (int) $property->moderation_version;
        $result = $service->reopenListing($property, $rop, 'Владелец подтвердил повторную продажу', $version);
        $this->assertNull($result->sold_at);
        $this->assertNull($result->buyer_full_name);
        $this->assertNull($result->actual_sale_price);
        $this->assertSame('TJS', $result->actual_sale_currency);
        $this->assertSame('available', $result->deal_status);
        $this->assertSame('published', $result->publication_status);
        $this->assertSame($createdAt, $result->getRawOriginal('created_at'));
        $this->assertNotNull($result->getRawOriginal('listing_updated_at'));
        $this->assertSame($version + 1, (int) $result->moderation_version);
        $this->assertTrue($service->isPublic($result));
        $service->publicOrFail($result, null);
        $log = \App\Models\PropertyLog::where('action', 'listing_reopened')->sole();
        $this->assertSame((int) $rop->id, (int) $log->user_id);
        $this->assertSame('Владелец подтвердил повторную продажу', $log->comment);
        $this->assertSame('2026-05-20 11:34:46', $log->changes['sold_at']['old']);
        $this->assertSame('Прежний клиент', $log->changes['buyer_full_name']['old']);
        $this->assertSame('USD', $log->changes['actual_sale_currency']['old']);
        $this->assertSame(0, $result->saleAgents()->count());
        $this->assertSame((int) $agent->id, $log->changes['sale_agents']['old'][0]['agent_id']);
        $this->assertEquals(1500, $log->changes['sale_agents']['old'][0]['agent_commission_amount']);
        $this->assertFalse(app(PropertyModerationAccess::class)->capabilities($rop, $result)['can_reopen_listing']);
        // A later deal gets its own date; the old close remains in the immutable log.
        $result->forceFill(['sold_at' => now(), 'deal_status' => 'rented', 'publication_status' => 'archived'])->save();
        $this->assertFalse($service->isPublic($result));
        $this->assertSame('2026-05-20 11:34:46', $log->fresh()->changes['sold_at']['old']);
    }

    public function test_reopen_repairs_legacy_available_with_remaining_close_date(): void
    {
        [$property, , , $director, $service] = $this->reopeningFixture();
        $property->forceFill(['deal_status' => 'available', 'publication_status' => 'published', 'moderation_status' => 'approved'])->save();
        $this->assertTrue($property->needsReopening());
        $result = $service->reopenListing($property, $director, 'Исправление возврата старого объявления', (int) $property->moderation_version);
        $this->assertTrue($service->isPublic($result));
        $this->assertNull($result->sold_at);
    }

    public function test_reopen_rejects_agent_stale_version_repeat_and_empty_reason_without_mutation(): void
    {
        [$property, $agent, $rop, , $service] = $this->reopeningFixture();
        foreach ([[$agent, 'Причина возврата объявления', (int) $property->moderation_version, 403],
            [$rop, 'Причина возврата объявления', 999, 409]] as [$actor, $reason, $version, $status]) {
            try { $service->reopenListing($property, $actor, $reason, $version); $this->fail('Must reject'); }
            catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $this->assertSame($status, $e->getStatusCode()); }
            $this->assertNotNull($property->fresh()->sold_at);
        }
        try { $service->reopenListing($property, $rop, '          ', (int) $property->moderation_version); $this->fail('Must require a reason'); }
        catch (\Illuminate\Validation\ValidationException $e) { $this->assertArrayHasKey('reason', $e->errors()); }
        $result = $service->reopenListing($property, $rop, 'Объект снова доступен для продажи', (int) $property->moderation_version);
        try { $service->reopenListing($result, $rop, 'Повторный возврат того же объекта', (int) $result->moderation_version); $this->fail('Must reject repeat'); }
        catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $this->assertSame(409, $e->getStatusCode()); }
        $this->assertSame(1, \App\Models\PropertyLog::where('action', 'listing_reopened')->count());
    }

    public function test_reopen_does_not_bypass_blocking_case_or_rop_scope(): void
    {
        [$property, , $rop, , $service] = $this->reopeningFixture();
        $case = PropertyModerationCase::forceCreate(['property_id' => $property->id, 'type' => 'initial_review', 'status' => 'rejected', 'blocking' => true, 'version' => 1, 'submitted_at' => now()]);
        try { $service->reopenListing($property, $rop, 'Владелец подтвердил доступность', (int) $property->moderation_version); $this->fail('Must reject blocking case'); }
        catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $this->assertSame(409, $e->getStatusCode()); }
        $case->delete();
        $rop->supervisedGroups()->detach();
        try { $service->reopenListing($property, $rop->fresh(), 'Владелец подтвердил доступность', (int) $property->moderation_version); $this->fail('Must reject out of scope'); }
        catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $this->assertSame(403, $e->getStatusCode()); }
        $this->assertNotNull($property->fresh()->sold_at);
        $this->assertSame(0, \App\Models\PropertyLog::count());
    }

    public function test_reopen_with_unapproved_content_returns_to_review_instead_of_publishing(): void
    {
        [$property, , $rop, , $service] = $this->reopeningFixture();
        $property->forceFill(['price' => 200000])->save();
        $result = $service->reopenListing($property, $rop, 'Владелец вернул объект с новой ценой', (int) $property->moderation_version);
        $this->assertSame('available', $result->deal_status);
        $this->assertNull($result->sold_at);
        $this->assertSame('pending', $result->publication_status);
        $this->assertFalse($service->isPublic($result));
        $this->assertTrue($result->moderationCases()->where('status', 'open')->where('blocking', true)->exists());
    }

    public function test_reopening_requires_an_active_current_responsible_even_for_legacy_author_only_listings(): void
    {
        [$property, $agent, $rop, , $service] = $this->reopeningFixture();
        $agent->forceFill(['status' => 'inactive'])->save();
        foreach ([$agent->id, null] as $responsibleId) {
            $property->forceFill(['agent_id' => $responsibleId])->save();
            try {
                $service->reopenListing($property, $rop, 'Владелец вернул объект в продажу', (int) $property->moderation_version);
                $this->fail('An inactive employee must not receive reopened work');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $this->assertSame(422, $e->getStatusCode());
                $this->assertSame('Перед возвратом объявления назначьте действующего ответственного.', $e->getMessage());
            }
            $this->assertNotNull($property->fresh()->sold_at);
            $this->assertTrue($property->fresh()->needsReopening());
        }
    }

    public function test_reopening_legacy_listing_explicitly_assigns_its_active_author(): void
    {
        [$property, $agent, $rop, , $service] = $this->reopeningFixture();
        $property->forceFill(['agent_id' => null])->save();

        $result = $service->reopenListing($property, $rop, 'Владелец вернул объект в продажу', (int) $property->moderation_version);

        $this->assertSame($agent->id, $result->agent_id);
        $this->assertSame($agent->id, $result->created_by);
        $log = $result->logs()->where('action', 'listing_reopened')->sole();
        $this->assertSame(['old' => null, 'new' => $agent->id], $log->changes['agent_id']);
    }

    public function test_reopen_http_contract_and_legacy_deal_endpoint_guard(): void
    {
        [$property, $agent, $rop] = $this->reopeningFixture();
        $route = app('router')->getRoutes()->match(Request::create("/api/properties/{$property->id}/reopen", 'POST'));
        $this->withoutMiddleware(array_values(array_filter(app('router')->gatherRouteMiddleware($route),
            fn ($middleware) => $middleware !== \Illuminate\Routing\Middleware\SubstituteBindings::class)));
        $this->actingAs($agent);
        $this->postJson("/api/properties/{$property->id}/reopen", ['version' => $property->moderation_version, 'reason' => 'Объект возвращается в продажу'])->assertForbidden();
        $this->actingAs($rop);
        $this->postJson("/api/properties/{$property->id}/deal", ['version' => $property->moderation_version, 'deal_status' => 'available'])->assertConflict();
        $this->postJson("/api/properties/{$property->id}/reopen", ['version' => $property->moderation_version, 'reason' => ''])->assertUnprocessable();
        $this->postJson("/api/properties/{$property->id}/reopen", ['version' => $property->moderation_version, 'reason' => 'Объект возвращается в продажу'])
            ->assertOk()->assertJsonPath('data.publication_status', 'published')->assertJsonPath('data.sold_at', null);
    }

    public function test_reopen_suspends_promotions_and_starts_normal_refresh_cooldown(): void
    {
        [$property, $agent, $rop, , $service] = $this->reopeningFixture();
        $promotion = PropertyPromotion::forceCreate(['property_id' => $property->id, 'type' => 'vip', 'status' => 'active',
            'requested_by' => $agent->id, 'requested_at' => now(), 'decided_by' => $rop->id, 'starts_at' => now()->subDay(), 'ends_at' => now()->addDays(5), 'version' => 1]);
        $result = $service->reopenListing($property, $rop, 'Повторная продажа по просьбе владельца', (int) $property->moderation_version);
        $this->assertSame('suspended', $promotion->fresh()->status);
        $this->assertSame('regular', $result->listing_type);
        $controller = app(\App\Http\Controllers\PropertyController::class);
        $state = new \ReflectionMethod($controller, 'listingDateRefreshState');
        $this->assertFalse($state->invoke($controller, $result)['available']);
        $this->travel(25)->hours();
        $this->assertTrue($state->invoke($controller, $result)['available']);
        $this->travelBack();
    }

    public function test_reopen_clears_legacy_closed_catalog_status(): void
    {
        [$property, , $rop, , $service] = $this->reopeningFixture();
        Schema::create('property_statuses', function (Blueprint $table): void { $table->id(); $table->string('slug'); });
        $statusId = DB::table('property_statuses')->insertGetId(['slug' => 'rented']);
        $property->forceFill(['status_id' => $statusId])->save();
        $result = $service->reopenListing($property, $rop, 'Срок аренды закончился, сдаём повторно', (int) $property->moderation_version);
        $this->assertNull($result->status_id);
        $this->assertTrue($service->isPublic($result));
        $this->assertSame($statusId, \App\Models\PropertyLog::where('action', 'listing_reopened')->sole()->changes['status_id']['old']);
    }

    public function test_reopen_rolls_back_deal_and_participants_when_history_cannot_be_saved(): void
    {
        [$property, $agent, $rop, , $service] = $this->reopeningFixture();
        $property->saleAgents()->attach($agent->id, ['role' => 'main', 'agent_commission_amount' => 1500]);
        Schema::rename('property_logs', 'unavailable_property_logs');
        try { $service->reopenListing($property, $rop, 'Объект возвращается в продажу', (int) $property->moderation_version); $this->fail('Must roll back without history'); }
        catch (\Illuminate\Database\QueryException) {
            $this->assertNotNull($property->fresh()->sold_at);
            $this->assertSame('sold', $property->fresh()->deal_status);
            $this->assertSame(1, $property->saleAgents()->count());
        }
    }

    public static function closedPublicationTransitions(): iterable
    {
        $states = [
            'sold' => ['deal_status' => 'sold'],
            'owner_sold' => ['deal_status' => 'sold_by_owner'],
            'rented' => ['deal_status' => 'rented'],
            'refused' => ['deal_status' => 'client_denied'],
            'sale_date_only' => ['sold_at' => '2026-10-24 14:57:19'],
            'legacy_sold' => ['status_id' => 2],
            'legacy_rented' => ['status_id' => 3],
            'closed_moderation_only' => ['moderation_status' => 'sold'],
            'archived_only' => ['publication_status' => 'archived'],
            'deleted_only' => ['moderation_status' => 'deleted'],
        ];
        foreach ($states as $state => $attributes) {
            foreach (['submit', 'approve', 'approve_all', 'restore', 'withdraw_changes', 'withdraw_case', 'to_draft', 'break_glass', 'content_appeal'] as $action) {
                yield $state.' / '.$action => [$attributes, $action];
            }
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('closedPublicationTransitions')]
    public function test_closed_records_cannot_be_republished_by_moderation(array $attributes, string $action): void
    {
        [$property, $agent, $rop, $director, $service] = $this->reopeningFixture();
        Schema::create('property_statuses', function (Blueprint $table): void { $table->id(); $table->string('slug'); });
        DB::table('property_statuses')->insert([['id' => 2, 'slug' => 'sold'], ['id' => 3, 'slug' => 'rented']]);
        $property->forceFill(array_merge(['sold_at' => null, 'deal_status' => 'available',
            'publication_status' => 'published', 'moderation_status' => 'approved', 'status_id' => null], $attributes))->save();
        $case = PropertyModerationCase::create(['property_id' => $property->id, 'type' => 'content_review',
            'status' => 'open', 'blocking' => true, 'submitted_by' => $agent->id, 'submitted_at' => now(), 'version' => 1]);
        if ($action === 'content_appeal') {
            $case->update(['status' => 'rejected', 'decided_by' => $rop->id]);
            $case = PropertyModerationCase::create(['property_id' => $property->id, 'parent_case_id' => $case->id,
                'type' => 'appeal', 'status' => 'open', 'blocking' => true, 'submitted_by' => $agent->id,
                'submitted_at' => now(), 'version' => 1]);
        }
        $before = $property->fresh()->getAttributes();
        $beforeCase = $case->fresh()->getAttributes();
        $eventCount = DB::table('property_moderation_events')->count();
        $version = (int) $property->moderation_version;
        $adminRole = Role::firstOrCreate(['slug' => 'superadmin'], ['name' => 'Admin']);
        $director->forceFill(['role_id' => $adminRole->id])->save();

        try {
            match ($action) {
                'submit' => $service->submit($property, $agent, [], $version),
                'approve' => $service->approveCase($case, $rop, 'Проверено', 1),
                'approve_all' => $service->approveAllCases($property, $rop, $version),
                'restore' => $service->rejectCase($case, $rop, 'Вернуть прежнюю версию', 1, 'restore_and_publish'),
                'withdraw_changes' => $service->withdrawChanges($property, $agent, $version),
                'withdraw_case' => $service->withdrawCase($case, $agent, 1),
                'to_draft' => $service->withdrawListing($property, $agent, 'draft', $version),
                'break_glass' => $service->breakGlassApprove($case, $director->fresh(), 'Проверка исключения', 1),
                'content_appeal' => $service->approveCase($case, $director->fresh(), 'Проверка апелляции', 1),
            };
            $this->fail('Closed listing must require an explicit return.');
        } catch (HttpResponseException $e) {
            $this->assertSame(409, $e->getResponse()->getStatusCode());
            $this->assertSame('PROPERTY_REOPEN_REQUIRED', json_decode($e->getResponse()->getContent(), true)['code']);
        }
        $this->assertSame($before, $property->fresh()->getAttributes());
        $this->assertSame($beforeCase, $case->fresh()->getAttributes());
        $this->assertSame($eventCount, DB::table('property_moderation_events')->count());
        $capabilities = app(PropertyModerationAccess::class)->capabilities($rop, $property->fresh());
        $this->assertFalse($capabilities['can_submit']);
        $this->assertFalse($capabilities['can_approve']);
        $this->assertFalse($capabilities['can_approve_all']);
        $this->assertFalse($capabilities['can_withdraw_changes']);
        $this->assertTrue($capabilities['can_reopen_listing']);
    }

    public function test_closed_submit_http_conflict_and_stale_version_preserve_sale(): void
    {
        [$property, $agent] = $this->reopeningFixture();
        $this->actingAs($agent);
        $url = '/api/properties/'.$property->id.'/moderation/submit';
        $route = app('router')->getRoutes()->match(Request::create($url, 'POST'));
        $this->withoutMiddleware(array_values(array_filter(app('router')->gatherRouteMiddleware($route),
            fn ($middleware) => $middleware !== \Illuminate\Routing\Middleware\SubstituteBindings::class)));
        $before = $property->getAttributes();
        $this->postJson($url, ['version' => $property->moderation_version])->assertConflict()->assertJsonPath('code', 'PROPERTY_REOPEN_REQUIRED');
        $this->postJson($url, ['version' => $property->moderation_version + 1])->assertConflict()->assertJsonPath('code', 'MODERATION_VERSION_CONFLICT');
        $this->assertSame($before, $property->fresh()->getAttributes());
    }

    public function test_editing_closed_content_and_media_preserves_lifecycle_until_explicit_return(): void
    {
        [$property, $agent, , , $service] = $this->reopeningFixture();
        $before = $property->only(['publication_status', 'moderation_status', 'deal_status', 'sold_at', 'actual_sale_price', 'buyer_full_name']);
        $property->fill(['description' => 'Уточнение описания после сделки', 'price' => 120000]);
        $outcome = $service->evaluateUpdate($property, $agent);
        $property->save();
        $service->recordUpdateOutcome($property, $agent, $outcome);
        $service->handleMediaMutation($property, $agent, ['action' => 'photo_added']);
        $this->assertSame($before, $property->fresh()->only(array_keys($before)));
        $this->assertSame(0, $property->moderationCases()->open()->count());
        $this->assertSame('Уточнение описания после сделки', $property->fresh()->description);
    }

    public function test_regular_drafts_and_rejections_remain_submittable(): void
    {
        [$agent, $rop] = $this->users();
        $service = $this->moderation();
        foreach (['draft', 'rejected'] as $state) {
            $property = Property::forceCreate($this->propertyPayload($agent, ['publication_status' => $state, 'moderation_status' => $state]));
            $this->assertTrue(app(PropertyModerationAccess::class)->capabilities($agent, $property)['can_submit']);
            $result = $service->submit($property, $agent, [], (int) $property->moderation_version);
            $this->assertSame('published', $result->publication_status);
            $this->assertTrue($service->isPublic($result));
        }
    }

    public static function snapshotRestorationActions(): array
    {
        return [['restore'], ['withdraw_changes'], ['withdraw_case']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('snapshotRestorationActions')]
    public function test_restoring_a_legacy_closed_snapshot_rolls_back_the_whole_transition(string $action): void
    {
        [$property, $agent, $rop, , $service] = $this->reopeningFixture();
        Schema::create('property_statuses', function (Blueprint $table): void { $table->id(); $table->string('slug'); });
        DB::table('property_statuses')->insert(['id' => 2, 'slug' => 'sold']);
        $property->forceFill(['sold_at' => null, 'deal_status' => 'available', 'publication_status' => 'pending',
            'moderation_status' => 'pending', 'status_id' => null,
            'approved_content_snapshot' => [...$property->approved_content_snapshot, 'status_id' => 2]])->save();
        $case = PropertyModerationCase::create(['property_id' => $property->id, 'type' => 'content_review',
            'status' => 'open', 'blocking' => true, 'submitted_by' => $agent->id, 'submitted_at' => now(), 'version' => 1]);
        $before = $property->fresh()->getAttributes();
        $beforeCase = $case->fresh()->getAttributes();
        try {
            match ($action) {
                'restore' => $service->rejectCase($case, $rop, 'Восстановить прежнюю версию', 1, 'restore_and_publish'),
                'withdraw_changes' => $service->withdrawChanges($property, $agent, (int) $property->moderation_version),
                'withdraw_case' => $service->withdrawCase($case, $agent, 1),
            };
            $this->fail('A closed snapshot must not be published.');
        } catch (HttpResponseException $e) {
            $this->assertSame(409, $e->getResponse()->getStatusCode());
            $this->assertSame('PROPERTY_REOPEN_REQUIRED', json_decode($e->getResponse()->getContent(), true)['code']);
        }
        $this->assertSame($before, $property->fresh()->getAttributes());
        $this->assertSame($beforeCase, $case->fresh()->getAttributes());
    }

    public function test_submit_checks_locked_current_state_instead_of_the_previously_loaded_model(): void
    {
        [$property, $agent, , , $service] = $this->reopeningFixture();
        $property->forceFill(['sold_at' => null, 'deal_status' => 'available', 'publication_status' => 'draft', 'moderation_status' => 'draft'])->save();
        Property::whereKey($property->id)->update(['deal_status' => 'rented']);
        $this->assertFalse($property->requiresExplicitReopening());
        $before = $property->fresh()->getAttributes();
        try {
            $service->submit($property, $agent, [], (int) $property->moderation_version);
            $this->fail('Submission must check the locked current deal status.');
        } catch (HttpResponseException $e) {
            $this->assertSame('PROPERTY_REOPEN_REQUIRED', json_decode($e->getResponse()->getContent(), true)['code']);
        }
        $this->assertSame($before, $property->fresh()->getAttributes());
    }

    public function test_duplicate_appeal_cannot_republish_a_closed_deal(): void
    {
        [$property, $agent, $rop, $director, $service] = $this->reopeningFixture();
        $director = $this->duplicateAdmin();
        $original = Property::create($this->propertyPayload($agent));
        $property->forceFill(['duplicate_of_property_id' => $original->id])->save();
        $parent = PropertyModerationCase::create(['property_id' => $property->id, 'type' => 'duplicate_review',
            'status' => 'merged', 'blocking' => true, 'submitted_by' => $agent->id, 'submitted_at' => now(), 'decided_by' => $rop->id, 'version' => 1]);
        $appeal = PropertyModerationCase::create(['property_id' => $property->id, 'parent_case_id' => $parent->id,
            'type' => 'appeal', 'status' => 'open', 'blocking' => true, 'submitted_by' => $agent->id, 'submitted_at' => now(), 'version' => 1]);
        $before = $property->fresh()->getAttributes();
        $this->assertFalse(app(PropertyModerationAccess::class)->capabilities($director, $property)['can_approve']);
        try {
            $service->approveCase($appeal, $director, 'Проверена апелляция', 1);
            $this->fail('A duplicate appeal must not clear a closed deal.');
        } catch (HttpResponseException $e) {
            $this->assertSame('PROPERTY_REOPEN_REQUIRED', json_decode($e->getResponse()->getContent(), true)['code']);
        }
        $this->assertSame($before, $property->fresh()->getAttributes());
        $this->assertSame('open', $appeal->fresh()->status);
        $this->assertTrue($parent->fresh()->blocking);
    }

    private function reopeningFixture(): array
    {
        Schema::table('properties', function (Blueprint $table): void {
            $table->timestamp('sold_at')->nullable();
            $table->timestamp('listing_updated_at')->nullable();
            $table->string('buyer_full_name')->nullable();
            $table->decimal('actual_sale_price', 15, 2)->nullable();
            $table->string('actual_sale_currency')->default('TJS');
        });
        Schema::create('property_logs', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('property_id'); $table->unsignedBigInteger('user_id')->nullable();
            $table->string('action'); $table->text('comment')->nullable(); $table->json('changes'); $table->timestamps();
        });
        Schema::create('property_agent_sales', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('property_id'); $table->unsignedBigInteger('agent_id');
            $table->string('role'); $table->decimal('agent_commission_amount', 15, 2)->nullable();
            $table->string('agent_commission_currency')->default('TJS'); $table->timestamp('agent_paid_at')->nullable(); $table->timestamps();
        });
        [$agent, $rop, $director] = $this->users();
        $service = app(PropertyModerationService::class);
        $property = Property::forceCreate($this->propertyPayload($agent, ['publication_status' => 'published', 'moderation_status' => 'approved']));
        $service->recordCreation($property, $agent, collect());
        $property = $property->fresh();
        $property->forceFill(['sold_at' => '2026-05-20 11:34:46', 'deal_status' => 'sold', 'publication_status' => 'archived',
            'moderation_status' => 'sold', 'actual_sale_price' => 90000, 'actual_sale_currency' => 'USD', 'buyer_full_name' => 'Прежний клиент'])->save();
        return [$property, $agent, $rop, $director, $service];
    }
    private function enableAutomaticDuplicates(string $mode = 'enforce'): void
    {
        (require database_path('migrations/2026_12_16_120000_create_property_duplicate_checks.php'))->up();
        config(['property-duplicates.mode' => $mode, 'property-duplicates.enabled' => true, 'property-duplicates.ai.enabled' => false]);
        \Illuminate\Support\Facades\Queue::fake();
    }

    private function runCheck(int $id): void
    {
        app()->call([new \App\Jobs\CheckPropertyDuplicates($id), 'handle']);
    }

    public function test_reverse_dismissal_excludes_only_the_reviewed_pair_from_both_searches(): void
    {
        [$agent, $rop] = $this->users();
        $data = ['address' => 'Рудаки 10 кв 22', 'rooms' => 2, 'total_area' => 94,
            'floor' => 8, 'total_floors' => 14, 'type_id' => 1, 'owner_phone' => '999333888'];
        $a = $this->publishedProperty($agent, $data);
        $b = $this->publishedProperty($agent, $data);
        $this->enableAutomaticDuplicates();
        $case = PropertyModerationCase::create(['property_id' => $b->id, 'type' => 'duplicate_review',
            'status' => 'approved', 'blocking' => false, 'submitted_at' => now(), 'submitted_by' => $agent->id, 'version' => 1]);
        $candidate = $case->duplicateCandidates()->create(['candidate_property_id' => $a->id,
            'decision' => 'not_duplicate', 'score' => 100, 'signals' => [], 'candidate_snapshot' => []]);
        $legacy = fn ($p) => app(PropertyDuplicateService::class)->find($p->getAttributes(), $p->id)->pluck('id');
        $finder = app(\App\Services\PropertyDuplicate\CandidateFinder::class);
        $this->assertTrue($legacy($a)->contains($b->id));
        $candidate->update(['decided_by' => $rop->id]);
        foreach ([[$a, $b], [$b, $a]] as [$source, $target]) {
            $this->assertFalse($legacy($source)->contains($target->id));
            $this->assertFalse($finder->find($source, [$target->id])->has($target->id));
        }
    }

    public function test_responsible_publication_requires_scoped_consent_for_current_review(): void
    {
        [$agent, $rop, $director] = $this->users();
        $original = $this->publishedProperty($agent);
        $this->enableAutomaticDuplicates();
        foreach ([$rop, $director, $this->duplicateAdmin(), $this->duplicateAdmin('superadmin')] as $actor) {
            $p = $this->publishedProperty($agent);
            $row = DB::table('property_duplicate_checks')->where('property_id', $p->id)->sole();
            $access = app(\App\Services\PropertyModeration\PropertyModerationAccess::class);
            $this->assertNull($access->capabilities($actor, $p->fresh())['responsibility_snapshot']);
            $pair = ['id'=>$original->id, 'decision'=>'clarify', 'signals'=>[], 'score'=>80,
                'input_hash'=>\App\Services\PropertyDuplicate\DuplicatePublicationGuard::input($original)];
            app(\App\Jobs\FinalizePropertyDuplicateCheck::class)->handle($row, 'clarify', [$pair]);
            $p->refresh();
            $snapshot = $access->capabilities($actor, $p)['responsibility_snapshot'];
            $this->assertNotNull($snapshot);
            if ($actor === $rop || $actor === $director) {
                $this->actingAs($actor)->getJson('/api/property-moderation-cases?include_responsibility=1')
                    ->assertOk()->assertJsonPath('data.0.responsibility_snapshot', $snapshot)
                    ->assertJsonMissingPath('data.0.duplicate_candidates')->assertJsonMissingPath('data.0.property');
            }
            $this->assertNull($access->capabilities($agent, $p)['responsibility_snapshot']);
            $url = "/api/properties/{$p->id}/moderation/approve-all";
            $post = fn ($user, $body) => $this->actingAs($user)->postJson($url, $body,
                ['Idempotency-Key' => (string) \Illuminate\Support\Str::uuid()]);
            if ($actor === $rop || $actor === $director) {
                $hold = $p->moderationCases()->create([
                    'type'=>'content_review', 'blocking'=>true, 'status'=>'open', 'version'=>1,
                    'reason_codes'=>['changed:listing_media_or_relations_changed'], 'escalated_at'=>now(),
                    'submitted_at'=>now(), 'decision_comment'=>'Manual escalation',
                ]);
                $this->assertNull($access->capabilities($actor, $p->fresh())['responsibility_snapshot']);
                $hold->update(['decision_comment'=>\App\Jobs\ReviewListingChanges::INCOMPLETE]);
                $this->assertFalse($access->canDecideCase($actor, $hold));
                $snapshot = $access->capabilities($actor, $p->fresh())['responsibility_snapshot'];
                $this->assertNotNull($snapshot);
            }
            $body = ['version'=>$p->moderation_version, 'responsibility_snapshot'=>$snapshot, 'accept_responsibility'=>true];
            $post($agent, $body)->assertForbidden();
            if ($actor === $rop) {
                $rop->supervisedGroups()->detach();
                $post($rop, $body)->assertNotFound();
                $rop->supervisedGroups()->attach(1);
            } elseif ($actor === $director) {
                $director->forceFill(['branch_id'=>2])->save();
                $post($director, $body)->assertForbidden();
                $director->forceFill(['branch_id'=>1])->save();
            }
            $post($actor, array_diff_key($body, ['accept_responsibility'=>true]))->assertUnprocessable();
            $post($actor, ['accept_responsibility'=>false]+$body)->assertUnprocessable();
            $post($actor, ['responsibility_snapshot'=>str_repeat('a',64)]+$body)->assertConflict();
            $this->assertSame('pending', $p->fresh()->publication_status);
            $post($actor, $body)->assertOk()->assertJsonPath('data.publication_status', 'published');
            $this->assertTrue(Property::publicSearchable()->whereKey($p->id)->exists());
            $case = $p->moderationCases()->where('type','duplicate_review')->sole();
            $this->assertEquals($actor->id, $case->decided_by);
            $this->assertStringContainsString('ответственность', $case->decision_comment);
            $event = \App\Models\PropertyModerationEvent::where('moderation_case_id', $case->id)
                ->where('event_type', 'moderation_case_approved')->sole();
            $this->assertEquals($actor->id, $event->actor_id);
            $this->assertTrue($event->payload['responsibility_accepted']);
            $this->assertSame('not_duplicate', $case->duplicateCandidates()->sole()->decision);
            $post($actor, $body)->assertConflict();
        }
    }

    public function test_supervisors_can_clarify_only_inside_their_scope(): void
    {
        [$agent, $rop, $director] = $this->users();
        $original = $this->publishedProperty($agent);
        $this->enableAutomaticDuplicates();
        (require database_path('migrations/2026_12_25_080000_create_property_unit_answers.php'))->up();
        foreach (['unit', 'section', 'block', 'position', 'same'] as $index => $kind) {
            $p = $this->publishedProperty($agent);
            $row = DB::table('property_duplicate_checks')->where('property_id',$p->id)->sole();
            $pair = ['id'=>$original->id, 'decision'=>'clarify', 'signals'=>[], 'score'=>80,
                'input_hash'=>\App\Services\PropertyDuplicate\DuplicatePublicationGuard::input($original)];
            app(\App\Jobs\FinalizePropertyDuplicateCheck::class)->handle($row, 'clarify', [$pair]);
            $url = "/api/properties/{$p->id}";
            $actor = $index % 2 ? $rop : $director;
            $check = $this->actingAs($actor)->getJson("$url/duplicate-status")->assertOk()
                ->assertJsonPath('duplicate_check.matches.0.can_clarify', true)
                ->assertJsonPath('duplicate_check.matches.0.supervisor_clarification', true)->json('duplicate_check');
            $post = ['kind'=>$kind, 'version'=>$check['version'], 'check_id'=>$row->id, 'candidate_id'=>$original->id];
            if ($kind !== 'same') $post += ['current'=>'12','other'=>'13'];
            if (!$index) {
                $rop->supervisedGroups()->detach();
                $this->actingAs($rop)->postJson("$url/unit-clarification", $post)->assertNotFound();
                $rop->supervisedGroups()->attach(1);
                $director->forceFill(['branch_id'=>2])->save();
                $this->actingAs($director)->postJson("$url/unit-clarification", $post)->assertForbidden();
                $director->forceFill(['branch_id'=>1])->save();
            }
            $this->actingAs($actor)->postJson("$url/unit-clarification", $post)->assertNoContent();
            $this->assertDatabaseHas('property_unit_answers', ['actor_id'=>$actor->id, 'check_id'=>$row->id]);
            $this->assertSame('pending', $p->fresh()->publication_status);
            if ($kind === 'same') $this->assertNotNull($p->moderationCases()->open()->sole()->escalated_at);
        }
    }

    public function test_shell_shared_interiors_require_private_versioned_agent_clarification(): void
    {
        [$agent, $rop] = $this->users();
        $data = ['repair_type_id'=>7, 'address'=>'Рудаки 10', 'rooms'=>2, 'floor'=>5, 'total_area'=>60];
        $original = $this->publishedProperty($agent, $data);
        $this->enableAutomaticDuplicates();
        (require database_path('migrations/2026_12_25_080000_create_property_unit_answers.php'))->up();
        $source = $this->publishedProperty($agent, $data);
        $pair = ['id'=>$original->id, 'decision'=>'duplicate', 'signals'=>[], 'score'=>95,
            'input_hash'=>\App\Services\PropertyDuplicate\DuplicatePublicationGuard::input($original)];
        $finish = app(\App\Jobs\FinalizePropertyDuplicateCheck::class);
        $finish->handle(DB::table('property_duplicate_checks')->sole(), 'duplicate', [$pair]);
        $this->assertSame('pending', $source->fresh()->publication_status);
        $url = "/api/properties/{$source->id}";
        $check = $this->actingAs($agent)->getJson("$url/duplicate-status")->assertOk()
            ->assertJsonPath('duplicate_check.matches.0.can_clarify', true)->json('duplicate_check');
        $post = ['check_id'=>$check['check_id'], 'version'=>$check['version'], 'candidate_id'=>$original->id,
            'kind'=>'position','current'=>'справа от лифта','other'=>'слева'];
        $this->actingAs($rop)->getJson("$url/duplicate-status")
            ->assertJsonPath('duplicate_check.matches.0.supervisor_clarification', true);
        $this->actingAs($agent)->postJson("$url/unit-clarification", ['candidate_id'=>999]+$post)->assertStatus(409);
        $this->postJson("$url/unit-clarification", $post)->assertNoContent();
        $this->postJson("$url/unit-clarification", $post)->assertStatus(409);
        $this->assertStringNotContainsString($post['current'], DB::table('property_unit_answers')->sole()->answer);
        $finish->handle(DB::table('property_duplicate_checks')->latest('id')->first(), 'duplicate', [$pair]);
        $this->getJson("$url/duplicate-status")->assertJsonPath('duplicate_check.matches.0.answer.current', $post['current']);
        $this->assertSame('pending', $source->fresh()->publication_status);
        $this->assertSame('published', $original->fresh()->publication_status);
    }

    public function test_commercial_shared_interiors_require_private_versioned_agent_clarification(): void
    {
        [$agent, $rop] = $this->users();
        $data = ['type_id'=>5,'repair_type_id'=>8, 'address'=>'Рудаки 10', 'rooms'=>2, 'floor'=>5, 'total_area'=>60];
        $original = $this->publishedProperty($agent, $data);
        $this->enableAutomaticDuplicates();
        (require database_path('migrations/2026_12_25_080000_create_property_unit_answers.php'))->up();
        $source = $this->publishedProperty($agent, $data);
        $pair = ['id'=>$original->id, 'decision'=>'clarify', 'signals'=>[], 'score'=>95,
            'input_hash'=>\App\Services\PropertyDuplicate\DuplicatePublicationGuard::input($original)];
        $finish = app(\App\Jobs\FinalizePropertyDuplicateCheck::class);
        $finish->handle(DB::table('property_duplicate_checks')->sole(), 'clarify', [$pair]);
        $this->assertSame('pending', $source->fresh()->publication_status);
        $url = "/api/properties/{$source->id}";
        $check = $this->actingAs($agent)->getJson("$url/duplicate-status")->assertOk()
            ->assertJsonPath('duplicate_check.matches.0.can_clarify', true)->json('duplicate_check');
        $post = ['check_id'=>$check['check_id'], 'version'=>$check['version'], 'candidate_id'=>$original->id,
            'kind'=>'common','current'=>'справа от лифта','other'=>'слева'];
        $this->actingAs($rop)->postJson("$url/unit-clarification", $post)->assertStatus(409);
        $this->actingAs($agent)->postJson("$url/unit-clarification", ['candidate_id'=>999]+$post)->assertStatus(409);
        $this->postJson("$url/unit-clarification", $post)->assertNoContent();
        $this->postJson("$url/unit-clarification", $post)->assertStatus(409);
        $this->assertStringNotContainsString($post['current'], DB::table('property_unit_answers')->sole()->answer);
        $pair['decision'] = 'duplicate';
        $finish->handle(DB::table('property_duplicate_checks')->latest('id')->first(), 'duplicate', [$pair]);
        $this->getJson("$url/duplicate-status")->assertJsonPath('duplicate_check.matches.0.answer.current', $post['current']);
        $this->assertSame('pending', $source->fresh()->publication_status);
        $this->assertSame('published', $original->fresh()->publication_status);
    }

    public function test_unit_confirmation_keeps_original_and_requires_admin_while_verified_numbers_allow_recheck(): void
    {
        [$agent] = $this->users();
        $data = ['repair_type_id'=>7,'rooms'=>2,'floor'=>5,'total_area'=>60];
        $original = $this->publishedProperty($agent, $data+['address'=>'Рудаки 10 кв 21']);
        $this->enableAutomaticDuplicates();
        (require database_path('migrations/2026_12_25_080000_create_property_unit_answers.php'))->up();
        $finish = app(\App\Jobs\FinalizePropertyDuplicateCheck::class);
        foreach (['same','unit'] as $kind) {
            $source = $this->publishedProperty($agent, $data+['address'=>'Рудаки 10 кв 22']);
            $pair = ['id'=>$original->id, 'decision'=>'clarify','conflicts'=>['unit'], 'signals'=>[], 'score'=>95,
                'input_hash'=>\App\Services\PropertyDuplicate\DuplicatePublicationGuard::input($original)];
            $finish->handle(DB::table('property_duplicate_checks')->latest('id')->first(), 'clarify', [$pair]);
            $url = "/api/properties/{$source->id}";
            $check = $this->actingAs($agent)->getJson("$url/duplicate-status")->json('duplicate_check');
            $this->postJson("$url/unit-clarification", ['check_id'=>$check['check_id'], 'version'=>$check['version'],
                'candidate_id'=>$original->id, 'kind'=>$kind,'current'=>'22','other'=>'21'])->assertNoContent();
            $this->assertSame('pending', $source->fresh()->publication_status);
            if ($kind === 'same') {
                $this->assertNotNull($source->moderationCases()->open()->sole()->escalated_at);
            } else {
                $finish->handle(DB::table('property_duplicate_checks')->latest('id')->first(), 'clarify', [$pair]);
                $this->assertSame('published', $source->fresh()->publication_status);
            }
            $this->assertSame('published', $original->fresh()->publication_status);
        }
    }

    public function test_second_batch_floor_rule_preserves_contact_and_photo_guards(): void
    {
        [$agent] = $this->users();
        $p = $this->publishedProperty($agent, ['floor'=>19,'total_floors'=>21,'owner_phone'=>'900111222']);
        $other = $this->publishedProperty($agent, ['floor'=>18,'total_floors'=>21,'owner_phone'=>'900333444']);
        $engine = app(\App\Services\PropertyDuplicate\DuplicateDecisionEngine::class);
        $pair = ['identity'=>false,'owner'=>false,'legacy'=>false,'shared_photos'=>false,'conflicts'=>['floor'],
            'signals'=>['house'=>20,'total_floors'=>5]];
        $ai = ['decision'=>'different_property','confidence'=>.77,'source'=>'automatic_interiors','contradictions'=>['windows','ceiling']];
        $this->assertSame('different',$engine->separateFloors($p,$other,$pair,['similar'=>0],$ai,'clarify'));
        $this->assertSame('clarify',$engine->separateFloors($p,$other,$pair,['similar'=>1],$ai,'clarify'));
        $this->assertSame('clarify',$engine->separateFloors($p,$other,['owner'=>true]+$pair,['similar'=>0],$ai,'clarify'));
        $this->assertSame('clarify',$engine->separateFloors($p,$other,$pair,['similar'=>0],['confidence'=>.74]+$ai,'clarify'));
    }

    public function test_high_confidence_reused_interiors_stay_pending_without_archiving_or_agent_override(): void
    {
        [$agent, $rop] = $this->users();
        $original = $this->publishedProperty($agent);
        $this->enableAutomaticDuplicates();
        (require database_path('migrations/2026_12_25_080000_create_property_unit_answers.php'))->up();
        $source = $this->publishedProperty($agent);
        $pair = ['id'=>$original->id, 'decision'=>'duplicate', 'signals'=>[], 'score'=>95, 'photos'=>['exact'=>10,'similar'=>10],
            'ai'=>['decision'=>'same_property','source'=>'automatic_interiors','confidence'=>.99,'matched_rooms'=>['kitchen','bedroom']],
            'input_hash'=>\App\Services\PropertyDuplicate\DuplicatePublicationGuard::input($original)];
        app(\App\Jobs\FinalizePropertyDuplicateCheck::class)->handle(DB::table('property_duplicate_checks')->sole(), 'duplicate', [$pair], true);
        $this->assertSame('pending', $source->fresh()->publication_status);
        $this->assertNull($source->fresh()->duplicate_of_property_id);
        $this->actingAs($agent)->getJson("/api/properties/{$source->id}/duplicate-status")
            ->assertJsonPath('duplicate_check.matches.0.probable_duplicate',true)
            ->assertJsonPath('duplicate_check.matches.0.can_clarify',false);
        $url = "/api/properties/{$source->id}";
        $check = $this->actingAs($rop)->getJson("$url/duplicate-status")
            ->assertJsonPath('duplicate_check.matches.0.can_clarify', true)->json('duplicate_check');
        $this->postJson("$url/unit-clarification", [
            'kind'=>'position','current'=>'слева','other'=>'справа','candidate_id'=>$original->id,
            'version'=>$check['version'],'check_id'=>$check['check_id'],
        ])->assertNoContent();
        $this->assertNotNull($source->moderationCases()->open()->sole()->escalated_at);
        $this->assertSame('pending', $source->fresh()->publication_status);
        $this->assertSame(1, DB::table('property_duplicate_checks')->count());
    }

    public function test_listing_change_cache_uses_facts_instead_of_job_id(): void
    {
        [$agent] = $this->users();
        $p = $this->publishedProperty($agent);
        $this->enableAutomaticDuplicates();
        config(['property-duplicates.ai.enabled'=>true,'services.openai.base_url'=>'https://relay.invalid','services.openai.relay_shared_key'=>'fake']);
        $http = \Illuminate\Support\Facades\Http::class;
        $answer = ['decision'=>'approve','confidence'=>0.99,'reason'=>'consistent'];
        $http::fake(['relay.invalid/*'=>$http::response(['status'=>'completed','output'=>[['content'=>[['type'=>'output_text','text'=>json_encode($answer)]]]]])]);
        $ai = app(\App\Services\PropertyDuplicate\PropertyDuplicateAIService::class);
        $a = $ai->reviewChanges($p,['after'=>['floor'=>1]],false,1);
        $this->assertNotNull($a);
        $this->assertEquals($a,$ai->reviewChanges($p,['after'=>['floor'=>1]],false,2));
        $http::assertSentCount(1);
        $ai->reviewChanges($p,['after'=>['floor'=>2]],false,3);
        $http::assertSentCount(2);
    }

    public function test_repeat_submission_requires_the_same_author_contact_terms_and_recent_matching_files(): void
    {
        [$agent] = $this->users();
        $disk = \Illuminate\Support\Facades\Storage::fake('public');
        $original = $this->publishedProperty($agent);
        $this->enableAutomaticDuplicates();
        $copy = $this->publishedProperty($agent);
        foreach ([$original, $copy] as $p) {
            foreach ([1,2,3] as $idx) {
                $path = "{$p->id}-$idx.png";
                $image = imagecreatetruecolor(96,96);
                imagefilledrectangle($image,0,0,48,48,$idx*10000);
                imagepng($image,$disk->path($path));
                $p->photos()->create(['file_path'=>$path,'position'=>$idx]);
            }
            app(\App\Services\PropertyDuplicate\PhotoFingerprintService::class)->forProperty($p);
            $p->forceFill(['owner_client_id'=>1,'owner_phone'=>'900111222','branch_id'=>1,'agent_id'=>$agent->id,
                'location_id'=>1,'address'=>'Садбарг','landmark'=>'Магазин','description'=>str_repeat('квартира ',6),
                'rooms'=>2,'total_area'=>60,'floor'=>5,'total_floors'=>10,'type_id'=>2]);
        }
        $pair=['ai'=>['source'=>'anonymous_statistics','decision'=>'same_property','confidence'=>.98],
            'signals'=>['phone'=>20,'geo'=>5,'owner'=>25],'physical'=>true];
        $rule=\App\Services\PropertyDuplicate\RepeatSubmission::class;
        $this->assertTrue($rule::matches($copy,$original,$pair));
        $copy->repair_type_id=7;
        $this->assertFalse($rule::matches($copy,$original,$pair));
        $copy->repair_type_id=null;
        $this->assertFalse($rule::matches($copy,$original,['conflicts'=>['unit']]+$pair));
        $copy->price++;
        $this->assertFalse($rule::matches($copy,$original,$pair));
        $copy->price=$original->price;
        $copy->created_at=$original->created_at->addMinutes(6);
        $this->assertFalse($rule::matches($copy,$original,$pair));
    }

    public function test_late_visual_confirmation_archives_only_the_newer_unchanged_listing_once(): void
    {
        [$agent] = $this->users();
        $disk = \Illuminate\Support\Facades\Storage::fake('public');
        $common = ['address' => 'Мехнат 40', 'rooms' => 2, 'floor' => 14, 'total_floors' => 16, 'total_area' => 61, 'type_id' => 1];
        $original = $this->publishedProperty($agent, $common);
        $copy = $this->publishedProperty($agent, $common);
        $this->enableAutomaticDuplicates();
        config(['property-duplicates.ai.enabled' => true, 'property-duplicates.ai.auto_redact' => true]);
        $hashes = $inputs = [];
        foreach ([$original, $copy] as $property) {
            foreach ([1, 2] as $idx) {
                $name = "{$property->id}-$idx.png";
                $image = imagecreatetruecolor(96, 96);
                imagefilledrectangle($image, 0, 0, 48, 48, $property->id * 1000 + $idx);
                imagepng($image, $disk->path($name));
                $property->photos()->create(['file_path' => $name, 'position' => $idx]);
            }
            $rows = app(\App\Services\PropertyDuplicate\PhotoFingerprintService::class)->forProperty($property);
            $hashes += array_column($rows, 'sha256', 'property_photo_id');
            $inputs[$property->id] = \App\Services\PropertyDuplicate\DuplicatePublicationGuard::input($property);
        }
        $this->assertCount(4, $hashes);
        $ai = ['source' => 'automatic_interiors', 'decision' => 'same_property', 'confidence' => 0.97,
            'matched_rooms' => ['kitchen', 'hall'], 'evidence' => ['windows', 'ceiling'], 'contradictions' => []];
        $review = DB::table('property_duplicate_ai_reviews')->insertGetId([
            'property_id' => $original->id, 'candidate_property_id' => $copy->id, 'status' => 'completed',
            'photo_ids' => json_encode(array_keys($hashes)), 'result' => json_encode($ai),
            'pair_key' => str_repeat('a', 64), 'model' => 'gpt-5.4-mini', 'reserved_cents' => 5,
        ]);
        $run = fn ($values, $files) => app()->call([new \App\Jobs\ApplyPublishedDuplicateReview($review, $values, $files), 'handle']);
        config(['property-duplicates.mode' => 'shadow']);
        $run($inputs, $hashes);
        config(['property-duplicates.mode' => 'enforce']);
        $run([$original->id => 'stale'] + $inputs, $hashes);
        $run($inputs, [array_key_first($hashes) => 'changed'] + $hashes);
        $table = DB::table('property_duplicate_ai_reviews')->where('id', $review);
        foreach ([['confidence' => 0.96], ['source' => 'anonymous_statistics'], ['contradictions' => ['windows']]] as $invalid) {
            $table->update(['result' => json_encode($invalid + $ai)]);
            $run($inputs, $hashes);
        }
        $this->assertDatabaseCount('property_duplicate_checks', 0);
        $table->update(['result' => json_encode($ai)]);
        $run($inputs, $hashes);
        $run($inputs, $hashes);
        $this->assertSame('archived', $copy->fresh()->publication_status);
        $this->assertSame($original->id, $copy->fresh()->duplicate_of_property_id);
        $this->assertTrue($this->moderation()->isPublic($original->fresh()));
        $this->assertDatabaseCount('property_duplicate_checks', 1);
        $this->assertDatabaseCount('employee_trust_events', 0);

        $this->actingAs($agent)->getJson("/api/properties/{$copy->id}/duplicate-status")
            ->assertOk()->assertJsonPath('duplicate_check.matches.0.rooms', ['kitchen', 'hall'])
            ->assertJsonMissingPath('duplicate_check.matches.0.owner_phone');

        $case = $copy->moderationCases()->sole();
        $appeal = $this->moderation()->appeal($case, $agent, 'Другая квартира', $case->version);
        $this->moderation()->approveCase($appeal, $this->duplicateAdmin(), 'Проверено', 1);
        $run($inputs, $hashes);
        $this->assertSame('published', $copy->fresh()->publication_status);
        $this->assertDatabaseCount('property_duplicate_checks', 1);
    }

    public function test_inconclusive_visual_check_queues_a_second_batch_before_publication(): void
    {
        [$agent] = $this->users();
        $original = $this->publishedProperty($agent);
        $this->enableAutomaticDuplicates();
        $copy = $this->publishedProperty($agent);
        $row = DB::table('property_duplicate_checks')->sole();
        $pair = ['id' => $original->id, 'decision' => 'clarify', 'score' => 70, 'signals' => ['house' => 20],
            'input_hash' => \App\Services\PropertyDuplicate\DuplicatePublicationGuard::input($original),
            'ai' => ['source' => 'automatic_interiors', 'decision' => 'same_property', 'confidence' => 0.84]];
        $finalizer = app(\App\Jobs\FinalizePropertyDuplicateCheck::class);
        $finalizer->handle($row, 'clarify', [$pair]);
        $finalizer->handle($row, 'clarify', [$pair]);
        $this->assertFalse($this->moderation()->isPublic($copy->fresh()));
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\ReviewAdditionalInteriors::class, 1);
        $url = "/api/properties/{$copy->id}/duplicate-status";
        $this->actingAs($agent)->getJson($url)->assertJsonPath('duplicate_check.stage', 'additional')
            ->assertJsonPath('duplicate_check.status', 'checking');
        $this->assertDatabaseMissing('notifications', ['title' => 'Есть похожие объявления']);
        app()->call([new \App\Jobs\ReviewAdditionalInteriors($row->id), 'handle']);
        $this->getJson($url)->assertJsonPath('duplicate_check.status', 'clarify');
        $notice = DB::table('notifications')->where('user_id', $agent->id)->where('title', 'Есть похожие объявления')->sole();
        $this->assertSame('workflow', $notice->category);
        $this->assertSame('/apartment/'.$copy->id, $notice->action_url);
        $this->assertStringContainsString('Отправить на проверку', $notice->body);
        $migration = require database_path('migrations/2026_12_25_170000_route_duplicate_clarifications_to_workflow.php');
        DB::table('notifications')->where('id', $notice->id)->update(['read_at'=>now()]);
        $migration->down();
        $this->assertDatabaseHas('notifications', ['id'=>$notice->id,'category'=>'property']);
        $migration->up();
        $migration->up();
        $updated = DB::table('notifications')->find($notice->id);
        $this->assertNotNull($updated->read_at);
        $this->assertSame($notice->body, $updated->body);
        $this->assertSame('workflow', $updated->category);
    }

    public function test_live_duplicate_phase_is_private_and_failure_stops_the_spinner(): void
    {
        [$agent, $rop] = $this->users();
        $this->enableAutomaticDuplicates();
        $source = $this->publishedProperty($agent);
        $check = DB::table('property_duplicate_checks')->sole();
        $url = "/api/properties/{$source->id}/duplicate-status";
        $this->actingAs($rop)->getJson($url)->assertOk()->assertJsonPath('duplicate_check.stage', 'queued');
        DB::table('property_duplicate_checks')->where('id', $check->id)->update(['status' => 'processing']);
        foreach (['details', 'photos', 'redaction', 'ai_photos', 'ai_metrics'] as $phase) {
            \App\Services\PropertyDuplicate\DuplicateProgress::stage($check->id, $phase);
            $this->actingAs($agent)->getJson($url)->assertJsonPath('duplicate_check.stage', $phase)
                ->assertJsonPath('duplicate_check.status', 'checking');
        }
        $this->actingAs($rop)->getJson($url, ['X-Aura-Client-Presentation' => '1'])->assertForbidden();
        app(\App\Jobs\FinalizePropertyDuplicateCheck::class)->handle($check, 'failed', []);
        $this->actingAs($rop)->getJson($url)->assertJsonPath('duplicate_check.status', 'failed')
            ->assertJsonPath('duplicate_check.stage', null);
        $this->assertFalse($this->moderation()->isPublic($source->fresh()));
    }

    public function test_duplicate_check_holds_then_releases_only_clean_submissions(): void
    {
        [$agent, $rop] = $this->users();
        $this->enableAutomaticDuplicates();
        $source = $this->publishedProperty($agent, ['total_area' => 70]);
        $this->assertFalse($this->moderation()->isPublic($source));
        $this->actingAs($agent)->getJson("/api/properties/{$source->id}/duplicate-status")
            ->assertOk()->assertJsonPath('duplicate_check.status', 'checking');
        $case = $source->moderationCases()->sole();
        $this->actingAs($rop)->postJson("/api/property-moderation-cases/{$case->id}/approve", ['version' => 1])->assertForbidden();
        $this->actingAs($this->duplicateAdmin())->postJson("/api/property-moderation-cases/{$case->id}/approve", ['version' => 1])->assertForbidden();
        $this->actingAs($agent)->getJson("/api/properties/{$source->id}/duplicate-status",['X-Aura-Client-Presentation'=>'1'])->assertForbidden();
        $this->runCheck(1);
        $this->assertTrue($this->moderation()->isPublic($source->fresh()));
        $version = $source->fresh()->moderation_version;
        $this->runCheck(1);
        $this->assertSame($version, $source->fresh()->moderation_version);
        $this->assertDatabaseHas('property_duplicate_checks', ['status' => 'completed', 'decision' => 'unique']);
        $this->assertDatabaseHas('property_moderation_events', ['actor_id' => null, 'event_type' => 'duplicate_check_passed']);
        foreach ([$agent, $rop] as $recipient) {
            $this->actingAs($recipient)->getJson("/api/properties/{$source->id}/duplicate-status")->assertOk()
                ->assertJsonPath('duplicate_check.status', 'passed')->assertJsonPath('duplicate_check.advisory', false)
                ->assertJsonPath('duplicate_check.published', true)->assertJsonPath('duplicate_check.stage', null);
            $this->assertDatabaseHas('notifications', ['user_id' => $recipient->id, 'title' => 'Дублей не найдено',
                'action_url' => '/apartment/'.$source->id]);
        }
    }

    public function test_similar_apartment_without_owner_or_unit_requests_clarification_and_rechecks_edits(): void
    {
        [$agent, $rop] = $this->users();
        $common = ['rooms' => 3, 'total_area' => 78, 'floor' => 8, 'total_floors' => 15, 'type_id' => 2];
        $this->publishedProperty($agent, $common + ['address' => 'Убайда Зокони, 2', 'owner_phone' => '900111222']);
        $this->enableAutomaticDuplicates();
        $other = $this->publishedProperty($agent, $common + ['address' => 'ул. Убайди Зоконӣ д. 2', 'owner_phone' => '900555666']);
        $this->runCheck(1);
        $this->assertDatabaseHas('property_duplicate_checks', ['decision' => 'clarify']);
        $this->assertSame('pending', $other->fresh()->publication_status);
        $this->assertFalse(Property::publicSearchable()->whereKey($other->id)->exists());
        $this->actingAs($rop)->getJson("/api/properties/{$other->id}/duplicate-status")->assertOk()
            ->assertJsonPath('duplicate_check.status','clarify')->assertJsonPath('duplicate_check.advisory', false)->assertJsonCount(1,'duplicate_check.matches')->assertJsonMissingPath('duplicate_check.owner_phone');
        $this->saveChanges($this->moderation(), $other, $agent, ['address' => 'Рудаки 22']);
        $this->runCheck(2);
        $this->assertDatabaseHas('property_duplicate_checks', ['id' => 2, 'decision' => 'unique']);
        // This listing had no previously published version before the correction.
        $this->assertSame('published', $other->fresh()->publication_status);
        $this->assertFalse($other->moderationCases()->open()->exists());
    }

    public function test_clean_check_applies_staged_price_once_without_hiding_listing(): void
    {
        [$agent] = $this->users();
        $property = $this->publishedProperty($agent, ['price' => 100000]);
        $this->enableAutomaticDuplicates();
        $this->saveChanges($this->moderation(), $property, $agent, ['price' => 115000]);
        $this->assertEquals(100000, $property->fresh()->price);
        $this->assertTrue(Property::publicSearchable()->whereKey($property->id)->exists());
        $this->runCheck(1);
        $this->runCheck(1);
        $this->assertEquals(115000, $property->fresh()->approved_effective_price);
        $this->assertEquals(115000, $property->fresh()->price);
        $this->assertSame('approved', $property->moderationCases()->sole()->status);
        $this->assertDatabaseCount('property_duplicate_checks', 1);
        $this->assertSame(1, DB::table('property_moderation_events')->where('event_type', 'moderation_case_approved')->count());
    }

    public function test_clean_duplicate_result_does_not_approve_material_content_changes(): void
    {
        [$agent] = $this->users();
        $p = $this->publishedProperty($agent);
        $this->enableAutomaticDuplicates();
        $this->saveChanges($this->moderation(), $p, $agent, ['price' => 115000, 'rooms' => 3]);
        $this->runCheck(1);
        $this->assertSame('pending', $p->fresh()->publication_status);
        $this->assertTrue($p->moderationCases()->open()->where('type', 'content_review')->exists());
        $this->assertTrue($p->moderationCases()->open()->where('type', 'price_increase')->exists());
    }

    public function test_confirmed_price_violation_requires_a_human_even_on_unique_result(): void
    {
        [$agent, $rop] = $this->users();
        $p = $this->publishedProperty($agent);
        $this->saveChanges($this->moderation(), $p, $agent, ['price' => 130000]);
        $old = $p->moderationCases()->sole();
        $this->moderation()->rejectCase($old, $rop, 'Confirmed violation', confirmedViolation: true);
        $this->enableAutomaticDuplicates();
        $this->saveChanges($this->moderation(), $p, $agent, ['price' => 125000]);
        $this->runCheck(1);
        $this->assertTrue($old->fresh()->blocking);
        $this->assertSame('pending', $p->fresh()->publication_status);
        $this->assertSame('price_increase', $p->moderationCases()->open()->sole()->type);
    }

    public function test_same_rejected_staged_price_is_not_approved_by_resubmission(): void
    {
        [$agent, $rop] = $this->users();
        $p = $this->publishedProperty($agent);
        $this->enableAutomaticDuplicates();
        $this->saveChanges($this->moderation(), $p, $agent, ['price' => 130000]);
        $this->moderation()->rejectCase($p->moderationCases()->open()->sole(), $rop, 'Wrong price');
        $this->saveChanges($this->moderation(), $p, $agent, ['price' => 130000]);
        $this->runCheck(1);
        $this->runCheck(2);
        $this->assertEquals(100000, $p->fresh()->price);
        $this->assertSame('price_increase', $p->moderationCases()->open()->sole()->type);
        $this->assertTrue(Property::publicSearchable()->whereKey($p->id)->exists());
    }

    public function test_withdrawn_staged_price_cannot_be_restored_by_a_late_check(): void
    {
        [$agent] = $this->users();
        $p = $this->publishedProperty($agent);
        $this->enableAutomaticDuplicates();
        $this->saveChanges($this->moderation(), $p, $agent, ['price' => 130000]);
        $this->saveChanges($this->moderation(), $p, $agent, ['price' => 95000]);
        $this->runCheck(1);
        $this->assertSame('superseded', DB::table('property_duplicate_checks')->find(1)->status);
        $this->assertEquals(100000, $p->fresh()->price);
        $this->runCheck(2);
        $this->assertEquals(95000, $p->fresh()->price);
        $this->assertSame(0, $p->moderationCases()->open()->count());
    }

    public function test_unique_retry_retires_only_the_previous_rejected_price_block(): void
    {
        [$agent, $rop] = $this->users();
        $p = $this->publishedProperty($agent, ['price' => 1111200, 'description' => 'Updated.']);
        $this->saveChanges($this->moderation(), $p, $agent, ['price' => 11334441]);
        $old = $p->moderationCases()->sole();
        $this->moderation()->rejectCase($old, $rop, 'Incorrect price');
        $this->assertTrue($old->fresh()->blocking);
        $this->enableAutomaticDuplicates();
        $this->saveChanges($this->moderation(), $p, $agent, ['price' => 1150000, 'description' => 'Updated']);
        $this->runCheck(1);
        $this->assertSame('rejected', $old->fresh()->status);
        $this->assertFalse($old->fresh()->blocking);
        $this->assertSame(0, $p->moderationCases()->open()->count());
        $this->assertEquals(1150000, $p->fresh()->approved_price);
        $this->assertTrue(Property::publicSearchable()->whereKey($p->id)->exists());
    }

    public function test_uncertain_failed_duplicate_and_superseded_checks_never_apply_another_price(): void
    {
        [$agent, $rop] = $this->users();
        $p = $this->publishedProperty($agent, ['price' => 100000]);
        $this->enableAutomaticDuplicates();
        $worker = app(\App\Jobs\FinalizePropertyDuplicateCheck::class);
        $this->saveChanges($this->moderation(), $p, $agent, ['price' => 102000]);
        foreach (['clarify', 'duplicate', 'failed'] as $n => $decision) {
            $this->saveChanges($this->moderation(), $p, $agent, ['price' => 110000 + $n]);
            $worker->handle(DB::table('property_duplicate_checks')->latest('id')->first(), $decision, []);
            $this->assertEquals(100000, $p->fresh()->price);
        }
        $worker->handle(DB::table('property_duplicate_checks')->find(1), 'unique', []);
        $this->assertEquals(100000, $p->fresh()->price);
        $this->assertSame('superseded', DB::table('property_duplicate_checks')->find(1)->status);
        $this->moderation()->approveCase($p->moderationCases()->open()->sole(), $rop);
        $this->assertEquals(110002, $p->fresh()->price);
    }

    public function test_human_approval_of_corrected_price_removes_old_price_block(): void
    {
        [$agent, $rop] = $this->users();
        $p = $this->publishedProperty($agent, ['price' => 100000]);
        $this->saveChanges($this->moderation(), $p, $agent, ['price' => 130000]);
        $old = $p->moderationCases()->sole();
        $this->moderation()->rejectCase($old, $rop, 'Wrong price');
        $this->saveChanges($this->moderation(), $p, $agent, ['price' => 105000]);
        $this->moderation()->approveCase($p->moderationCases()->open()->sole(), $rop);
        $this->assertFalse($old->fresh()->blocking);
        $this->assertTrue(Property::publicSearchable()->whereKey($p->id)->exists());
    }

    public function test_price_cut_with_a_possible_duplicate_waits_for_admin(): void
    {
        [$agent, $rop] = $this->users();
        $other = $this->publishedProperty($agent);
        $p = $this->publishedProperty($agent);
        $this->enableAutomaticDuplicates();
        $this->saveChanges($this->moderation(), $p, $agent, ['price'=>90000]);
        $pair = ['id'=>$other->id, 'decision'=>'clarify','signals'=>[], 'score'=>80,
            'input_hash'=>\App\Services\PropertyDuplicate\DuplicatePublicationGuard::input($other)];
        app(\App\Jobs\FinalizePropertyDuplicateCheck::class)->handle(DB::table('property_duplicate_checks')->sole(), 'clarify', [$pair]);
        $this->assertEquals(100000, $p->fresh()->price);
        $review = $p->moderationCases()->open()->where('type','duplicate_review')->sole();
        $this->assertSame('pending',$review->duplicateCandidates()->sole()->decision);
        $this->assertFalse(app(PropertyModerationAccess::class)->canDecideCase($rop,$review));
        $this->assertTrue(app(PropertyModerationAccess::class)->canDecideCase($this->duplicateAdmin(),$review));
    }

    public function test_regular_publication_does_not_activate_requested_promotion(): void
    {
        [$agent] = $this->users();
        $this->enableAutomaticDuplicates();
        $service = $this->moderation();
        $p = Property::create($service->creationState($this->propertyPayload($agent),collect(),[],true));
        $service->recordCreation($p,$agent,collect(),[],true);
        $request = app(PropertyPromotionService::class)->request($p,$agent,'vip','Запрос продвижения',7,$p->fresh()->moderation_version);
        $this->runCheck(1);
        $this->assertSame('requested',$request->fresh()->status);
        $this->assertSame('regular',$p->fresh()->listing_type);
        $this->assertSame('published',$p->fresh()->publication_status);
    }

    public function test_verified_international_phone_and_oversized_price_change_are_independent(): void
    {
        [$agent] = $this->users();
        $this->enableAutomaticDuplicates();
        $service=$this->moderation();
        $warnings=[['code'=>'suspicious_owner_phone']];
        $p=Property::create($service->creationState($this->propertyPayload($agent,['owner_phone'=>'+14155552671']),collect(),$warnings));
        $service->recordCreation($p,$agent,collect(),$warnings);
        $this->runCheck(1);
        $this->assertSame('published',$p->fresh()->publication_status);
        $this->saveChanges($service,$p,$agent,['price'=>1000000]);
        $this->runCheck(2);
        $this->assertEquals(100000,$p->fresh()->price);
        $this->assertTrue($p->moderationCases()->open()->where('type','price_increase')->exists());
    }

    public function test_recheck_preserves_human_hold_and_does_not_duplicate_pending_work(): void
    {
        [$agent]=$this->users();
        $this->enableAutomaticDuplicates();
        $p=$this->publishedProperty($agent);
        $this->assertFalse($this->moderation()->recheckPending($p));
        app(\App\Jobs\FinalizePropertyDuplicateCheck::class)->handle(DB::table('property_duplicate_checks')->sole(),'failed',[]);
        $this->assertTrue($this->moderation()->recheckPending($p));
        $this->assertDatabaseCount('property_duplicate_checks',2);
        $p->moderationCases()->open()->update(['escalated_at'=>now()]);
        app(\App\Jobs\FinalizePropertyDuplicateCheck::class)->handle(DB::table('property_duplicate_checks')->find(2),'failed',[]);
        $this->assertFalse($this->moderation()->recheckPending($p));
    }

    public function test_declined_client_leaves_pending_queue_without_publication(): void
    {
        [$agent]=$this->users();
        $p=Property::create($this->propertyPayload($agent,['publication_status'=>'pending','moderation_status'=>'denied','deal_status'=>'client_denied']));
        $case=$p->moderationCases()->create(['type'=>'initial_review','status'=>'open','blocking'=>true,'submitted_by'=>$agent->id,'submitted_at'=>now(),'version'=>1]);
        $this->assertTrue($this->moderation()->recheckPending($p));
        $this->assertSame('archived',$p->fresh()->publication_status);
        $this->assertSame('client_denied',$p->fresh()->deal_status);
        $this->assertSame('withdrawn',$case->fresh()->status);
    }

    public function test_ai_can_clear_an_area_correction_only_after_a_unique_result(): void
    {
        [$agent] = $this->users();
        $p = $this->publishedProperty($agent, ['total_area'=>70]);
        $this->enableAutomaticDuplicates();
        config(['property-duplicates.ai.enabled'=>true,'services.openai.base_url'=>'https://relay.invalid','services.openai.relay_shared_key'=>'fake']);
        $http = \Illuminate\Support\Facades\Http::class;
        $answer = ['decision'=>'approve','confidence'=>0.99,'reason'=>'consistent'];
        $http::fake(['relay.invalid/*'=>$http::response(['status'=>'completed','output'=>[['content'=>[['type'=>'output_text','text'=>json_encode($answer)]]]]])]);
        $this->saveChanges($this->moderation(), $p, $agent, ['total_area'=>71]);
        $this->runCheck(1);
        $this->assertSame('pending',$p->fresh()->publication_status);
        $case=$p->moderationCases()->open()->sole();
        app()->call([new \App\Jobs\ReviewListingChanges(1,$case->id,$case->version),'handle']);
        $this->assertSame('published',$p->fresh()->publication_status);
        $this->assertSame('approved',$case->fresh()->status);
    }

    public function test_copy_and_price_edits_keep_approved_listing_visible_until_decision(): void
    {
        [$agent, $rop] = $this->users();
        $property = $this->publishedProperty($agent, ['price' => 100000, 'description' => 'First version']);
        $this->enableAutomaticDuplicates();
        $this->saveChanges($this->moderation(), $property, $agent, ['price' => 90000, 'description' => 'First version!']);
        $this->assertEquals(100000, $property->fresh()->price);
        $this->runCheck(1);
        $this->assertEquals(90000, $property->fresh()->price);
        $this->saveChanges($this->moderation(), $property, $agent, ['price' => 110000, 'description' => 'Totally new long and different listing copy']);
        $this->assertTrue(Property::publicSearchable()->whereKey($property->id)->exists());
        $this->assertEquals(90000, $property->fresh()->price);
        $this->assertEquals('First version!', $property->fresh()->description);
        $this->assertDatabaseCount('property_duplicate_checks', 1);
        $this->moderation()->approveAllCases($property, $rop, $property->fresh()->moderation_version);
        $this->assertEquals(110000, $property->fresh()->price);
        $this->assertEquals('Totally new long and different listing copy', $property->fresh()->description);
    }

    public function test_shadow_check_does_not_modify_cases_or_publication(): void
    {
        [$agent] = $this->users();
        $this->enableAutomaticDuplicates('shadow');
        $property = $this->publishedProperty($agent);
        $this->runCheck(1);
        $this->assertSame($property->getAttributes(), $property->fresh()->getAttributes());
        $this->assertDatabaseCount('property_moderation_cases', 0);
        $this->assertDatabaseHas('property_duplicate_checks', ['mode' => 'shadow', 'decision' => 'unique']);
    }

    public function test_stale_duplicate_worker_cannot_publish_draft_or_clear_other_moderation(): void
    {
        [$agent] = $this->users();
        $this->enableAutomaticDuplicates();
        $property = $this->publishedProperty($agent);
        $this->saveChanges($this->moderation(), $property, $agent, ['address' => 'Рудаки 5']);
        $this->runCheck(1);
        $this->assertDatabaseHas('property_duplicate_checks', ['id' => 1, 'status' => 'superseded']);
        $property->moderationCases()->create(['type'=>'initial_review','status'=>'open','blocking'=>true,'submitted_at'=>now(),'version'=>1,'submitted_by'=>$agent->id]);
        $this->runCheck(2);
        $this->assertSame('pending', $property->fresh()->publication_status);
        $this->assertFalse($this->moderation()->isPublic($property->fresh()));
    }

    public function test_automatic_duplicate_is_reversible_and_never_merges_or_penalizes_an_agent(): void
    {
        [$agent, $rop] = $this->users();
        \Illuminate\Support\Facades\Storage::fake('public');
        $common = ['address'=>'Рудаки 10 кв 22','type_id'=>1,'floor'=>4,'rooms'=>3,'total_area'=>78,'owner_phone'=>'999333888'];
        $original = $this->publishedProperty($agent, $common);
        $this->enableAutomaticDuplicates();
        $other = Property::create($this->moderation()->creationState($this->propertyPayload($agent, $common),collect()));
        foreach ([1,2] as $idx) {
            $im=imagecreatetruecolor(96,96);
            for ($a=0;$a<96;$a++) for ($b=0;$b<96;$b++) {
                $v=($a*$idx*7+$b*5)%255;
                imagesetpixel($im,$a,$b,$v*65793);
            }
            imagepng($im,\Illuminate\Support\Facades\Storage::disk('public')->path("$idx.png"));
            foreach ([$original,$other] as $property) $property->photos()->create(['file_path'=>"$idx.png",'position'=>$idx]);
        }
        foreach ([$original, $other] as $property) {
            app(\App\Services\PropertyDuplicate\PhotoFingerprintService::class)->forProperty($property);
        }
        DB::table('property_photo_fingerprints')->whereIn('property_id', [$other->id, $original->id])->update(['image_type' => 'interior']);
        $this->moderation()->recordCreation($other,$agent,collect());
        $this->runCheck(1);
        $this->assertDatabaseHas('property_duplicate_checks',['decision'=>'duplicate']);
        $this->assertSame('published',$original->fresh()->publication_status);
        $this->assertSame('archived',$other->fresh()->publication_status);
        foreach ([$agent, $rop] as $recipient) {
            $this->actingAs($recipient)->getJson("/api/properties/{$other->id}/duplicate-status")->assertOk()
                ->assertJsonPath('duplicate_check.status', 'blocked')->assertJsonPath('duplicate_check.published', false)
                ->assertJsonPath('duplicate_check.matches.0.id', $original->id);
            $this->assertDatabaseHas('notifications', ['user_id' => $recipient->id, 'title' => 'Дубль подтверждён',
                'action_url' => '/apartment/'.$other->id]);
        }
        $this->assertSame($agent->id,$other->fresh()->agent_id);
        $this->assertDatabaseCount('employee_trust_events',0);
        $case=$other->moderationCases()->sole();
        $appeal=$this->moderation()->appeal($case,$agent,'Это другая квартира',$case->version);
        $this->assertFalse(app(PropertyModerationAccess::class)->canDecideCase($rop,$appeal));
        $this->moderation()->approveCase($appeal,$this->duplicateAdmin(),'Проверено',1);
        $this->assertSame('published',$other->fresh()->publication_status);
        $this->assertNull($other->fresh()->duplicate_of_property_id);
    }


    public function test_anonymous_comparison_uses_only_whitelisted_metrics_and_never_proves_identity(): void
    {
        [$agent] = $this->users();
        $a = $this->publishedProperty($agent, ['address' => 'Secret street 123', 'owner_phone' => '900555666']);
        $b = $this->publishedProperty($agent);
        $this->enableAutomaticDuplicates();
        config(['property-duplicates.ai.enabled'=>true, 'services.openai.base_url'=>'https://relay.invalid',
            'services.openai.relay_shared_key'=>'fake']);
        $answer = ['decision'=>'same_property','confidence'=>1,'matched_rooms'=>['kitchen','bathroom'],
            'evidence'=>['plumbing','windows'],'contradictions'=>[]];
        $http = \Illuminate\Support\Facades\Http::class;
        $http::fake(['relay.invalid/*'=>$http::response(['status'=>'completed',
            'output'=>[['content'=>[['type'=>'output_text','text'=>json_encode($answer)]]]]])]);
        $rows = [['phash'=>'1234567890abcdef','dhash'=>'1234567890abcdef','sha256'=>'private_sha',
            'property_photo_id'=>12,'image_type'=>'unknown','is_common_image'=>false,
            'external_review_allowed_at'=>null,'verified_by'=>null]];
        $calls = 0;
        $result = app(\App\Jobs\ReviewPropertyDuplicateWithAI::class)->handle($a,$b,$rows,$rows,$calls);
        $this->assertSame('anonymous_statistics', $result['source']);
        $this->assertSame([], $result['matched_rooms']);
        $this->assertSame(1, $calls);
        $http::assertSent(function ($request) {
            $body = $request->body();
            return str_contains($body, 'identical_files') && ! str_contains($body, 'private_sha')
                && ! str_contains($body, 'Secret street') && ! str_contains($body, '900555666')
                && ! str_contains($body, '1234567890abcdef');
        });
    }

    public function test_automatic_redaction_rejects_echoes_and_malformed_batches(): void
    {
        $redactor = app(\App\Services\PropertyDuplicate\AutomaticPhotoRedaction::class);
        $image = imagecreatetruecolor(192, 192);
        ob_start();
        imagejpeg($image);
        $raw = base64_encode(ob_get_clean());
        imagefilledrectangle($image, 0, 0, 191, 32, 0x999999);
        ob_start();
        imagejpeg($image);
        $safe = base64_encode(ob_get_clean());
        $sets = [[[1, $raw], [2, $raw]], [[3, $raw], [4, $raw]]];
        $this->assertSame([[], []], $redactor->validate($sets, [$safe]));
        $this->assertSame([[], []], $redactor->validate($sets, [$raw, null, 'invalid', $raw]));
        $result = $redactor->validate($sets, [$safe, null, $safe, $raw]);
        $this->assertSame([1], array_column($result[0], 'id'));
        $this->assertSame([3], array_column($result[1], 'id'));
    }

    public function test_visual_audit_requires_reviewed_copies_and_never_blocks_from_shared_photos(): void
    {
        [$agent] = $this->users();
        $a = $this->publishedProperty($agent);
        $b = $this->publishedProperty($agent);
        $this->enableAutomaticDuplicates();
        $disk = \Illuminate\Support\Facades\Storage::fake('public');
        $reviewed = \Illuminate\Support\Facades\Storage::fake('reviewed');
        $dir = realpath($reviewed->path(''));
        config(['property-duplicates.ai.enabled'=>true, 'services.openai.base_url'=>'https://relay.invalid',
            'services.openai.relay_shared_key'=>'fake', 'property-duplicates.ai.reviewed_dir'=>$dir]);
        $answer = ['private_a'=>[1,1], 'private_b'=>[1,2], 'decision'=>'same_property','confidence'=>1,'matched_rooms'=>['kitchen','bathroom'],
            'evidence'=>['plumbing','windows'],'contradictions'=>[]];
        $http = \Illuminate\Support\Facades\Http::class;
        $http::fake(['relay.invalid/*'=>$http::response(['status'=>'completed',
            'output'=>[['content'=>[['type'=>'output_text','text'=>json_encode($answer)]]]]])]);
        $service = app(\App\Services\PropertyDuplicate\PropertyDuplicateAIService::class);
        $calls = 0;
        $index = app(\App\Services\PropertyDuplicate\PhotoFingerprintService::class);
        foreach ([$a,$b] as $property) {
            foreach ([1,2] as $i) {
                $path = $property->id."-$i.jpg";
                $im = imagecreatetruecolor(96,96);
                for ($x=0; $x<96; $x++) for ($y=0; $y<96; $y++) {
                    imagesetpixel($im,$x,$y,(($x*$i*7+$y*5+$property->id)%255)*65793);
                }
                imagejpeg($im,$disk->path($path));
                $file = $property->photos()->create(['file_path'=>$path,'position'=>$i]);
                $name = "$property->id-$file->id-".hash_file('sha256',$disk->path($path)).'.jpg';
                imagefilledrectangle($im,0,0,95,20,0);
                imagejpeg($im,$reviewed->path($name));
            }
            $index->forProperty($property);
        }
        DB::table('property_photo_fingerprints')->update(['is_common_image'=>true]);
        $this->assertNull($service->review($a,$b,[],[],$calls));
        $http::assertNothingSent();
        $visual = $service->review($a,$b,[],[],$calls,false,true);
        $this->assertSame('shared_interiors', $visual['source']);
        $this->assertSame('uncertain', $visual['decision']);
        $this->assertSame([], $visual['matched_rooms']);
        $this->assertSame('clarify', app(\App\Services\PropertyDuplicate\DuplicateDecisionEngine::class)->decide([],[],$visual));
        $http::assertSent(function ($request) {
            $images = collect($request['input'][0]['content'])->where('type','input_image');
            return $images->count() === 4 && $images->every(fn ($item) => str_starts_with($item['image_url'], 'data:image/jpeg;base64,'));
        });
        $disk->put($path, 'changed');
        $this->assertNull($service->review($a,$b,[],[],$calls,false,true));
        $http::assertSentCount(1);
    }

    public function test_ai_requires_explicit_safe_interiors_limits_spend_and_caches_both_directions(): void
    {
        [$agent] = $this->users();
        $a = $this->publishedProperty($agent);
        $b = $this->publishedProperty($agent);
        $this->enableAutomaticDuplicates();
        $disk = \Illuminate\Support\Facades\Storage::fake('public');
        config(['services.openai.api_key'=>'fake-direct', 'services.openai.relay_shared_key'=>'fake-relay',
            'services.openai.base_url'=>'https://relay.invalid:8081/', 'property-duplicates.ai.enabled'=>true,
            'property-duplicates.ai.daily_limit'=>2, 'property-duplicates.ai.budget_cents'=>10,
            'property-duplicates.ai.reserve_cents'=>10, 'property-duplicates.ai.input_per_million'=>1,
            'property-duplicates.ai.output_per_million'=>1]);
        $http = \Illuminate\Support\Facades\Http::class;
        $ai = app(\App\Services\PropertyDuplicate\PropertyDuplicateAIService::class);
        $expected = ['decision'=>'same_property','confidence'=>0.99,'matched_rooms'=>['kitchen','bathroom'],
            'evidence'=>['plumbing','windows'],'contradictions'=>[]];
        $http::fake(['relay-failure.invalid/*' => $http::response([], 503), 'relay.invalid:8081/*'=>$http::response(['status'=>'completed','usage'=>['input_tokens'=>200,'output_tokens'=>50],
            'output'=>[['content'=>[['type'=>'output_text','text'=>json_encode($expected)]]]]])]);
        $index = app(\App\Services\PropertyDuplicate\PhotoFingerprintService::class);
        $images = [];
        foreach ([$a,$b] as $property) {
            foreach ([1,2,3] as $n) {
                $name = $property->id."-".$n.".png";
                $image = imagecreatetruecolor(96,96);
                for ($x=0; $x<96; $x++) for ($y=0; $y<96; $y++) {
                    imagesetpixel($image,$x,$y,(($x*$n*7+$y*5+$property->id)%255)*65793);
                }
                imagepng($image,$disk->path($name));
                $property->photos()->create(['file_path'=>$name,'position'=>$n]);
            }
            $images[] = $index->forProperty($property);
        }
        $calls = 0;
        [$left,$right] = $images;
        $this->assertNull($ai->review($a,$b,$left,$right,$calls));
        $http::assertNothingSent();
        DB::table('property_photo_fingerprints')->update(['image_type'=>'interior','verified_by'=>1,'external_review_allowed_at'=>now()]);
        $left = $index->forProperty($a);
        $right = $index->forProperty($b);
        config(['services.openai.relay_shared_key' => null]);
        $this->assertNull($ai->review($a,$b,$left,$right,$calls));
        config(['services.openai.relay_shared_key' => 'fake-relay']);
        foreach (['', 'http://relay.invalid:8081', 'https://api.openai.com/', 'https://user@relay.invalid', 'https://relay.invalid?key=123'] as $base) {
            config(['services.openai.base_url' => $base]);
            $this->assertNull($ai->review($a,$b,$left,$right,$calls));
        }
        $http::assertNothingSent();
        $this->assertDatabaseCount('property_duplicate_ai_reviews', 0);
        $this->assertSame(0, $calls);
        config(['services.openai.base_url' => 'https://relay.invalid:8081/']);
        config(['property-duplicates.ai.auto_redact' => true]);
        $this->assertNull($ai->review($a,$b,[],[],$calls));
        $http::assertNothingSent();
        config(['property-duplicates.ai.auto_redact' => false]);
        $this->assertEquals($expected,$ai->review($a,$b,$left,$right,$calls));
        $this->assertEquals($expected,$ai->review($b,$a,$right,$left,$calls));
        $this->assertNull($ai->review($a,$b,array_slice($left,0,2),$right,$calls));
        $http::assertSentCount(1);
        $http::assertSent(fn($request)=>$request['store']===false && $request->url()==='https://relay.invalid:8081/v1/responses'
            && $request->hasHeader('X-Relay-Key', 'fake-relay') && ! $request->hasHeader('Authorization')
            && !str_contains($request->body(), 'fake-direct')
            && !str_contains($request->body(),'owner_phone') && !str_contains($request->body(),'file_path'));
        $this->assertSame(1,$calls);
        $this->assertDatabaseHas('property_duplicate_ai_reviews',['status'=>'completed','reserved_cents'=>10]);

        // Relay failure must not trigger a direct retry.
        config(['services.openai.base_url' => 'https://relay-failure.invalid', 'services.openai.api_key' => null,
            'property-duplicates.ai.budget_cents' => 20]);
        $this->assertNull($ai->review($a,$b,array_slice($left,0,2),$right,$calls));
        $http::assertSentCount(2);
        $http::assertSent(fn($request) => $request->url() === 'https://relay-failure.invalid/v1/responses'
            && $request->hasHeader('X-Relay-Key', 'fake-relay') && ! $request->hasHeader('Authorization'));
        $this->assertDatabaseHas('property_duplicate_ai_reviews', ['status'=>'failed','error_code'=>'http_503']);
    }

    public function test_truncated_duplicate_reviews_never_decide_and_legacy_failures_retry_once_within_budget(): void
    {
        [$agent] = $this->users();
        $a = $this->publishedProperty($agent);
        $b = $this->publishedProperty($agent);
        $this->enableAutomaticDuplicates();
        config(['property-duplicates.ai.enabled' => true, 'property-duplicates.ai.daily_limit' => 1,
            'services.openai.base_url' => 'https://relay.invalid', 'services.openai.relay_shared_key' => 'fake']);
        $http = \Illuminate\Support\Facades\Http::class;
        $answer = ['decision' => 'different_property', 'confidence' => 1, 'matched_rooms' => [], 'evidence' => [], 'contradictions' => []];
        $output = [['content' => [['type' => 'output_text', 'text' => json_encode($answer)]]]];
        $http::fake(['relay.invalid/*' => $http::sequence()
            ->push(['status' => 'incomplete', 'incomplete_details' => ['reason' => 'max_output_tokens'],
                'usage' => ['input_tokens' => 200, 'output_tokens' => 450], 'output' => $output])
            ->push(['status' => 'completed', 'usage' => ['input_tokens' => 200, 'output_tokens' => 809], 'output' => $output])]);
        $ai = app(\App\Services\PropertyDuplicate\PropertyDuplicateAIService::class);
        $calls = 0;
        $this->assertNull($ai->review($a, $b, [], [], $calls, anonymous: true));
        $table = DB::table('property_duplicate_ai_reviews');
        $this->assertSame('max_output_tokens', $table->sole()->error_code);
        $this->assertNull($table->sole()->result);
        $this->assertGreaterThan(0, $table->sole()->cost_usd);

        $table->update(['error_code' => 'invalid_response']);
        $this->assertNull($ai->review($a, $b, [], [], $calls, anonymous: true));
        $http::assertSentCount(1);
        config(['property-duplicates.ai.daily_limit' => 2]);
        $result = $ai->review($a, $b, [], [], $calls, anonymous: true);
        $this->assertSame('different_property', $result['decision']);
        config(['property-duplicates.ai.daily_limit' => 3]);
        $this->assertEquals($result, $ai->review($a, $b, [], [], $calls, anonymous: true));
        $http::assertSentCount(2);
        $http::assertSent(fn ($request) => $request['max_output_tokens'] === 1600);
        $this->assertDatabaseHas('property_duplicate_ai_reviews', ['status' => 'failed', 'error_code' => 'invalid_response']);
        $this->assertDatabaseCount('property_duplicate_ai_reviews', 2);
    }

    public function test_pending_audit_runs_anonymously_when_images_are_missing_without_resolving_the_case(): void
    {
        [$agent] = $this->users();
        $a = $this->publishedProperty($agent);
        $this->enableAutomaticDuplicates();
        $b = $this->publishedProperty($agent);
        $case = $b->moderationCases()->sole();
        $candidate = $case->duplicateCandidates()->create(['candidate_property_id' => $a->id, 'decision' => 'pending',
            'score' => 99, 'signals' => [], 'candidate_snapshot' => []]);
        config(['property-duplicates.ai.enabled' => true, 'property-duplicates.ai.auto_redact' => true,
            'services.openai.base_url' => 'https://relay.invalid', 'services.openai.relay_shared_key' => 'fake']);
        $http = \Illuminate\Support\Facades\Http::class;
        $answer = ['decision' => 'same_property', 'confidence' => 1, 'matched_rooms' => [], 'evidence' => [], 'contradictions' => []];
        $http::fake(['relay.invalid/*' => $http::response(['status' => 'completed',
            'output' => [['content' => [['type' => 'output_text', 'text' => json_encode($answer)]]]]])]);
        $this->artisan('properties:duplicate-audit pending')->assertSuccessful();
        $http::assertSentCount(1);
        $this->assertSame('pending', $candidate->fresh()->decision);
        $this->assertSame('open', $case->fresh()->status);
        $this->assertSame('pending', $b->fresh()->publication_status);
        \Illuminate\Support\Facades\Queue::assertNotPushed(\App\Jobs\ApplyPublishedDuplicateReview::class);
    }

    public function test_duplicate_batch_is_read_only_by_default_and_recovers_only_stalled_jobs(): void
    {
        [$agent] = $this->users();
        $this->enableAutomaticDuplicates();
        $source = $this->publishedProperty($agent);
        $this->artisan('properties:duplicate-audit')->assertSuccessful();
        $this->artisan('properties:duplicate-audit recover')->assertSuccessful();
        $this->assertDatabaseCount('property_duplicate_checks',1);
        DB::table('property_duplicate_checks')->update(['updated_at'=>now()->subHour()]);
        $this->artisan('properties:duplicate-audit recover')->assertSuccessful();
        $this->assertDatabaseCount('property_duplicate_checks',2);
        $this->runCheck(1);
        $this->assertSame('pending',$source->fresh()->publication_status);
        $this->runCheck(2);
        $this->assertSame('published',$source->fresh()->publication_status);
        $this->artisan('properties:duplicate-audit index')->assertSuccessful();
        \Illuminate\Support\Facades\Queue::assertPushedOn('property-duplicates-backfill',\App\Jobs\GeneratePropertyPhotoFingerprints::class);
    }
}
