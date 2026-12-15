<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\PropertyOwnerCall;
use App\Models\Role;
use App\Models\User;
use App\Services\Crm\OwnerCallAccess;
use App\Services\Crm\OwnerCallService;
use App\Services\Crm\OwnerCallTransferService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class OwnerCallControlTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Exercise the underlying workflow for when employee CRM access is restored.
        config(['crm.administrators_only' => false]);
        Property::unsetEventDispatcher();
        Schema::dropAllTables();
        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('slug');
            $t->json('permissions')->nullable();
            $t->timestamps();
        });
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->unsignedBigInteger('role_id');
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('branch_group_id')->nullable();
            $t->string('status')->default('active');
            $t->timestamp('deleted_at')->nullable();
            $t->timestamp('deletion_requested_at')->nullable();
            $t->timestamps();
        });
        Schema::create('branch_groups', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('branch_id');
            $t->boolean('is_archived')->default(false);
        });
        Schema::create('rop_branch_groups', function (Blueprint $t) {
            $t->unsignedBigInteger('rop_id');
            $t->unsignedBigInteger('branch_group_id');
        });
        Schema::create('properties', function (Blueprint $t) {
            $t->id();
            $t->string('title')->nullable();
            $t->unsignedBigInteger('agent_id')->nullable();
            $t->unsignedBigInteger('created_by');
            $t->unsignedBigInteger('co_owner_user_id')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('branch_group_id')->nullable();
            $t->string('moderation_status')->default('approved');
            $t->string('publication_status')->nullable()->default('published');
            $t->unsignedBigInteger('status_id')->nullable();
            $t->string('deal_status')->nullable()->default('available');
            $t->timestamp('sold_at')->nullable();
            $t->integer('moderation_version')->default(0);
            $t->timestamps();
        });
        Schema::create('property_statuses', function (Blueprint $t) {
            $t->id();
            $t->string('slug');
        });
        Schema::create('property_moderation_cases', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('property_id');
            $t->string('status');
            $t->boolean('blocking');
        });
        Schema::create('property_duplicate_candidates', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('moderation_case_id');
            $t->string('decision');
            $t->timestamp('reversed_at')->nullable();
        });
        DB::table('branch_groups')->insert([['id' => 1, 'branch_id' => 1], ['id' => 2, 'branch_id' => 2]]);
        (require database_path('migrations/2026_12_02_140000_create_property_owner_calls.php'))->up();
        (require database_path('migrations/2026_12_03_140000_shorten_received_owner_call_deadlines.php'))->up();
        $this->travelTo(now()->startOfDay());
    }

    private function agent(string $role = 'agent', int $group = 1): User
    {
        $permissions = ['properties.list.internal'];
        if ($role === 'rop') {
            $permissions[] = 'data.scope.assigned_groups';
        }
        $r = Role::forceCreate(['name' => $role, 'slug' => $role, 'permissions' => $permissions]);

        return User::forceCreate(['name' => 'Agent', 'role_id' => $r->id, 'branch_id' => $group, 'branch_group_id' => $group]);
    }

    private function property(User $agent): Property
    {
        $p = Property::forceCreate(['title' => 'Test', 'agent_id' => $agent->id, 'created_by' => $agent->id,
            'branch_id' => $agent->branch_id, 'branch_group_id' => $agent->branch_group_id, 'moderation_status' => 'approved']);
        app(OwnerCallService::class)->sync($p->refresh());

        return $p;
    }

    private function recordCall(Property $p, User $a, string $outcome = 'connected', ?string $id = null): PropertyOwnerCall
    {
        return app(OwnerCallService::class)->record($a, $p, ['request_id' => $id ?? (string) Str::uuid(),
            'responsible_agent_id' => $p->agent_id, 'outcome' => $outcome, 'note' => 'Владелец подтвердил актуальность']);
    }

    public function test_only_published_available_listings_transfer_even_with_stale_controls(): void
    {
        $owner = $this->agent();
        $this->agent();
        foreach (['available', 'sold', 'rented', 'reserved'] as $slug) {
            DB::table('property_statuses')->insert(['slug' => $slug]);
        }
        $transfer = app(OwnerCallTransferService::class);
        foreach ([
            ['status_id' => 2], ['status_id' => 3], ['status_id' => 4], ['status_id' => 999],
            ['publication_status' => 'archived'], ['publication_status' => 'pending'],
            ['publication_status' => null], ['moderation_status' => 'deposit'],
            ['deal_status' => 'sold_by_owner'], ['deal_status' => 'client_denied'],
            ['deal_status' => 'rented'], ['sold_at' => now()],
        ] as $change) {
            $property = $this->property($owner);
            $this->travel(13)->days();
            Property::whereKey($property->id)->update($change);
            $this->assertFalse($transfer->transfer($property->id), json_encode($change));
            $this->assertDatabaseHas('property_call_controls', ['property_id' => $property->id, 'active' => false]);
            $this->assertSame($owner->id, $property->fresh()->agent_id);
        }
        $this->assertDatabaseCount('property_call_transfers', 0);
        $this->assertDatabaseCount('property_call_violations', 0);
        $available = $this->property($owner);
        Property::whereKey($available->id)->update(['status_id' => 1]);
        $this->travel(13)->days();
        $this->assertTrue($transfer->transfer($available->id));
    }

    public function test_scheduler_drops_legacy_sold_listing_without_penalty_and_restarts_after_reopening(): void
    {
        $owner = $this->agent();
        $this->agent();
        $property = $this->property($owner);
        $sold = DB::table('property_statuses')->insertGetId(['slug' => 'sold']);
        Property::whereKey($property->id)->update(['status_id' => $sold]);
        $this->travel(14)->days();
        $this->artisan('properties:process-owner-calls')->assertSuccessful();
        $this->assertDatabaseHas('property_call_controls', ['property_id' => $property->id, 'active' => false]);
        $this->assertDatabaseCount('property_call_transfers', 0);
        $this->assertDatabaseCount('property_call_violations', 0);
        $this->assertDatabaseCount('property_call_notices', 0);

        Property::whereKey($property->id)->update(['status_id' => null]);
        $this->artisan('properties:process-owner-calls')->assertSuccessful();
        $this->assertDatabaseHas('property_call_controls', [
            'property_id' => $property->id, 'active' => true, 'due_at' => now()->addDays(10),
        ]);
        $this->assertSame($owner->id, $property->fresh()->agent_id);
    }

    public function test_blocking_review_prevents_an_overdue_transfer(): void
    {
        $property = $this->property($this->agent());
        $this->agent();
        $this->travel(13)->days();
        DB::table('property_moderation_cases')->insert([
            'property_id' => $property->id, 'status' => 'open', 'blocking' => true,
        ]);
        $this->assertFalse(app(OwnerCallTransferService::class)->transfer($property->id));
        $this->assertDatabaseCount('property_call_transfers', 0);
    }

    public function test_turns_red_at_ten_days_and_transfers_only_after_three_more_days(): void
    {
        $a = $this->agent();
        $b = $this->agent();
        $p = $this->property($a);
        $this->travel(10)->days();
        $this->assertSame('overdue', app(OwnerCallService::class)->present($p, $a)['status']);
        $this->assertFalse(app(OwnerCallTransferService::class)->transfer($p->id));
        $this->travel(3)->days();
        $this->assertTrue(app(OwnerCallTransferService::class)->transfer($p->id));
        $p->refresh();
        $this->assertSame($b->id, $p->agent_id);
        $this->assertSame('new_assignment', app(OwnerCallService::class)->present($p, $b)['status']);
        $this->assertFalse(app(OwnerCallService::class)->present($p, $a)['can_record']);
        $this->assertFalse(app(OwnerCallTransferService::class)->transfer($p->id));
        $this->assertDatabaseCount('property_call_transfers', 1);
        $this->assertDatabaseCount('property_call_notices', 2);
    }

    public function test_only_connected_call_resets_interval_and_retries_are_idempotent(): void
    {
        $a = $this->agent();
        $p = $this->property($a);
        $this->travel(11)->days();
        $this->recordCall($p, $a, 'no_answer');
        $this->assertSame('overdue', app(OwnerCallService::class)->present($p, $a)['status']);
        $id = (string) Str::uuid();
        $one = $this->recordCall($p, $a, 'connected', $id);
        $two = $this->recordCall($p, $a, 'connected', $id);
        $this->assertSame($one->id, $two->id);
        $this->assertSame('current', app(OwnerCallService::class)->present($p, $a)['status']);
        $this->assertDatabaseCount('property_owner_calls', 2);
        $this->assertDatabaseCount('property_call_violations', 1);
        $this->travel(9)->days();
        $this->assertFalse(app(OwnerCallTransferService::class)->transfer($p->id));
    }

    public function test_no_overdue_candidate_is_accepted_even_with_fewer_violations(): void
    {
        $a = $this->agent();
        $b = $this->agent();
        $c = $this->agent();
        $p = $this->property($a);
        $pb = $this->property($b);
        $pc = $this->property($c);
        $this->travel(13)->days();
        foreach ([$p, $pb, $pc] as $item) {
            app(OwnerCallService::class)->recordViolation($item);
        }
        DB::table('property_call_violations')->insert(['property_id' => $pb->id, 'agent_id' => $b->id,
            'branch_id' => 1, 'branch_group_id' => 1, 'due_at' => now()->subDays(20)]);
        $this->assertFalse(app(OwnerCallTransferService::class)->transfer($p->id));
        $this->assertSame($a->id, $p->fresh()->agent_id);
    }

    public function test_cross_branch_recipient_is_used_when_local_recipients_are_unavailable(): void
    {
        $a = $this->agent();
        $b = $this->agent('agent', 2);
        $p = $this->property($a);
        $this->travel(13)->days();
        $this->assertTrue(app(OwnerCallTransferService::class)->transfer($p->id));
        $this->assertSame($b->id, $p->fresh()->agent_id);
        $this->assertSame(2, $p->fresh()->branch_id);
        $this->assertSame(2, $p->fresh()->branch_group_id);
        $director = $this->agent('branch_director', 2);
        $this->actingAs($director)->getJson('/api/crm/owner-calls/statistics')->assertOk()
            ->assertJsonPath('data.0.agent_id', $b->id)->assertJsonPath('data.0.received', 1)->assertJsonPath('data.0.lost', 0);
        $this->assertTrue(app(OwnerCallAccess::class)->allows($director, $p->fresh()));
    }

    public function test_visibility_is_limited_to_responsible_and_scoped_management(): void
    {
        $a = $this->agent();
        $other = $this->agent();
        $p = $this->property($a);
        $rop = $this->agent('rop');
        $this->assertFalse(app(OwnerCallAccess::class)->allows($rop, $p));
        DB::table('rop_branch_groups')->insert(['rop_id' => $rop->id, 'branch_group_id' => 1]);
        $this->assertTrue(app(OwnerCallAccess::class)->allows($rop, $p));
        $this->assertFalse(app(OwnerCallAccess::class)->allows($other, $p));
        $director = $this->agent('branch_director', 2);
        $this->assertFalse(app(OwnerCallAccess::class)->allows($director, $p));
        $this->assertNull(app(OwnerCallService::class)->present($p, null));
    }

    public function test_closing_and_reopening_resets_control_without_old_penalty(): void
    {
        $a = $this->agent();
        $p = $this->property($a);
        $this->travel(20)->days();
        $p->moderation_status = 'sold';
        $p->save();
        app(OwnerCallService::class)->sync($p);
        $this->assertFalse(app(OwnerCallTransferService::class)->transfer($p->id));
        $p->moderation_status = 'approved';
        $p->save();
        app(OwnerCallService::class)->sync($p);
        $this->assertSame('current', app(OwnerCallService::class)->present($p, $a)['status']);
    }

    public function test_scheduler_warns_once_then_transfers_once_and_persists_delivery_work(): void
    {
        $a = $this->agent();
        $b = $this->agent();
        $p = $this->property($a);
        $notifier = \Mockery::mock(\App\Services\NotificationService::class);
        $notifier->shouldReceive('notifyOwnerCallControl')->once()->withArgs(fn ($user, $property, $event) => $user->id === $a->id && $event === 'overdue');
        $notifier->shouldReceive('notifyOwnerCallControl')->once()->withArgs(fn ($user, $property, $event) => $user->id === $a->id && $event === 'transferred_out');
        $notifier->shouldReceive('notifyOwnerCallControl')->once()->withArgs(fn ($user, $property, $event) => $user->id === $b->id && $event === 'transferred_in');
        $this->app->instance(\App\Services\NotificationService::class, $notifier);
        $this->travel(10)->days();
        $this->artisan('properties:process-owner-calls')->assertSuccessful();
        $this->artisan('properties:process-owner-calls')->assertSuccessful();
        $this->assertDatabaseCount('property_call_violations', 1);
        $this->assertSame($a->id, $p->fresh()->agent_id);
        $this->travel(3)->days();
        $this->artisan('properties:process-owner-calls')->assertSuccessful();
        $this->artisan('properties:process-owner-calls')->assertSuccessful();
        $this->assertSame($b->id, $p->fresh()->agent_id);
        $this->assertDatabaseCount('property_call_transfers', 1);
        $this->assertSame(0, DB::table('property_call_notices')->whereNull('delivered_at')->count());
    }

    public function test_new_assignment_stays_red_after_unanswered_attempt_and_clears_after_conversation(): void
    {
        $a = $this->agent();
        $b = $this->agent();
        $p = $this->property($a);
        $this->travel(13)->days();
        app(OwnerCallTransferService::class)->transfer($p->id);
        $p->refresh();
        $this->recordCall($p, $b, 'no_answer');
        $this->assertSame('new_assignment', app(OwnerCallService::class)->present($p, $b)['status']);
        $this->recordCall($p, $b);
        $this->assertSame('current', app(OwnerCallService::class)->present($p, $b)['status']);
    }

    public function test_colleague_cannot_record_call_and_stale_responsibility_cannot_be_overwritten(): void
    {
        $a = $this->agent();
        $b = $this->agent();
        $p = $this->property($a);
        try {
            $this->recordCall($p, $b);
            $this->fail('Colleague must be rejected');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertDatabaseCount('property_owner_calls', 0);
        $this->travel(13)->days();
        app(OwnerCallTransferService::class)->transfer($p->id);
        try {
            $this->recordCall($p, $a);
            $this->fail('Stale ownership must be rejected');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertContains($e->getStatusCode(), [403, 409]);
        }
        $this->assertDatabaseCount('property_owner_calls', 0);
    }

    public function test_http_api_enforces_scope_validates_input_and_reports_receipts(): void
    {
        $a = $this->agent();
        $b = $this->agent();
        $p = $this->property($a);
        $this->actingAs($a)->getJson('/api/crm/owner-calls')->assertOk()->assertJsonPath('data.0.id', $p->id)
            ->assertJsonPath('data.0.property.id', $p->id)
            ->assertJsonPath('data.0.property.responsible_agent.name', $a->name)
            ->assertJsonPath('data.0.property.owner_call_control.status', 'current')
            ->assertJsonMissingPath('data.0.property.owner_phone');
        $this->actingAs($b)->getJson('/api/crm/owner-calls')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/crm/owner-calls/'.$p->id.'/history')->assertForbidden();
        $payload = ['request_id' => (string) Str::uuid(), 'responsible_agent_id' => $a->id,
            'outcome' => 'connected', 'note' => 'Объявление актуально'];
        $this->postJson('/api/crm/owner-calls/'.$p->id, $payload)->assertForbidden();
        $this->actingAs($a)->postJson('/api/crm/owner-calls/'.$p->id, [...$payload, 'note' => '   '])->assertUnprocessable();
        $this->postJson('/api/crm/owner-calls/'.$p->id, $payload)->assertCreated();
        $this->postJson('/api/crm/owner-calls/'.$p->id, $payload)->assertCreated();
        $this->assertDatabaseCount('property_owner_calls', 1);
        $this->getJson('/api/crm/owner-calls/'.$p->id.'/history')->assertOk()->assertJsonCount(1, 'data');
        $this->withHeader('X-Aura-Client-Presentation', '1')->getJson('/api/crm/owner-calls')->assertForbidden();
        $this->flushHeaders();
        $this->travel(13)->days();
        app(OwnerCallService::class)->recordViolation($p);
        app(OwnerCallTransferService::class)->transfer($p->id);
        $this->actingAs($b)->getJson('/api/crm/owner-calls/statistics')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.agent_id', $b->id)->assertJsonPath('data.0.received', 1);
        $this->actingAs($a)->getJson('/api/crm/owner-calls/statistics')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.lost', 1)->assertJsonPath('data.0.violations', 1);
    }

    public function test_historical_losses_do_not_ban_an_agent_without_current_overdue_work(): void
    {
        $a = $this->agent();
        $b = $this->agent();
        $c = $this->agent();
        $clean = $this->agent();
        $p = $this->property($a);
        $this->property($b);
        DB::table('property_call_transfers')->insert(['property_id' => null, 'from_agent_id' => $c->id,
            'to_agent_id' => $b->id, 'branch_id' => 1, 'branch_group_id' => 1, 'created_at' => now()]);
        $this->travel(13)->days();
        $this->assertTrue(app(OwnerCallTransferService::class)->transfer($p->id));
        $this->assertSame($c->id, $p->fresh()->agent_id);
    }

    public function test_failed_notification_is_retried_without_repeating_transfer(): void
    {
        $a = $this->agent();
        $b = $this->agent();
        $p = $this->property($a);
        $this->travel(13)->days();
        $notifier = \Mockery::mock(\App\Services\NotificationService::class);
        $notifier->shouldReceive('notifyOwnerCallControl')->andThrow(new \RuntimeException('Queue unavailable'));
        $this->app->instance(\App\Services\NotificationService::class, $notifier);
        $this->artisan('properties:process-owner-calls')->assertSuccessful();
        $this->assertDatabaseCount('property_call_transfers', 1);
        $this->assertSame(2, DB::table('property_call_notices')->whereNull('delivered_at')->count());
        $retry = \Mockery::mock(\App\Services\NotificationService::class);
        $retry->shouldReceive('notifyOwnerCallControl')->twice();
        $this->app->instance(\App\Services\NotificationService::class, $retry);
        $this->artisan('properties:process-owner-calls')->assertSuccessful();
        $this->assertDatabaseCount('property_call_transfers', 1);
        $this->assertSame(0, DB::table('property_call_notices')->whereNull('delivered_at')->count());
    }

    public function test_exact_color_boundaries_and_employee_only_metadata(): void
    {
        $a = $this->agent();
        $other = $this->agent();
        $client = $this->agent('client');
        $p = $this->property($a);
        $calls = app(OwnerCallService::class);
        $start = now();
        $this->travelTo($start->copy()->addDays(5)->subSecond());
        $this->assertSame('current', $calls->present($p, $a)['status']);
        $this->travel(1)->seconds();
        $this->assertSame('warning', $calls->present($p, $a)['status']);
        $this->assertSame('warning', $calls->forProperties(Property::all(), $other)[$p->id]['status']);
        $this->assertFalse($calls->present($p, $other)['can_record']);
        $this->assertNull($calls->present($p, $client));
        $this->assertSame([], $calls->forProperties(Property::all(), null));
        $this->actingAs($a)->getJson('/api/crm/owner-calls?status=warning')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($a)->getJson('/api/crm/owner-calls?status=current')->assertOk()->assertJsonCount(0, 'data');
        $this->travelTo($start->copy()->addDays(10));
        $this->assertSame('overdue', $calls->present($p, $a)['status']);
    }

    public function test_received_object_moves_after_exactly_three_days_and_never_bounces_back(): void
    {
        $a = $this->agent();
        $b = $this->agent();
        $c = $this->agent();
        $p = $this->property($a);
        $this->travel(13)->days();
        $transfer = app(OwnerCallTransferService::class);
        $this->assertTrue($transfer->transfer($p->id));
        $p->refresh();
        $control = app(OwnerCallService::class)->present($p, $b);
        $this->assertSame($control['due_at'], $control['transfer_at']);
        $this->actingAs($b)->getJson('/api/crm/owner-calls?status=overdue')->assertOk()->assertJsonCount(1, 'data');
        $this->travelTo(now()->addDays(3)->subSecond());
        $this->assertFalse($transfer->transfer($p->id));
        $this->travel(1)->seconds();
        $this->assertTrue($transfer->transfer($p->id));
        $this->assertSame($c->id, $p->fresh()->agent_id);
        $this->travel(3)->days();
        $this->assertFalse($transfer->transfer($p->id));
        $this->assertSame($c->id, $p->fresh()->agent_id);
    }

    public function test_group_then_branch_then_other_branch_priority(): void
    {
        $a = $this->agent();
        $external = $this->agent('agent', 2);
        DB::table('branch_groups')->insert(['id' => 3, 'branch_id' => 1]);
        $branch = $this->agent();
        $branch->update(['branch_group_id' => 3]);
        $group = $this->agent();
        $p = $this->property($a);
        $this->travel(13)->days();
        $transfer = app(OwnerCallTransferService::class);
        $this->assertTrue($transfer->transfer($p->id));
        $this->assertSame($group->id, $p->fresh()->agent_id);
        $this->travel(3)->days();
        $this->assertTrue($transfer->transfer($p->id));
        $this->assertSame($branch->id, $p->fresh()->agent_id);
        $this->travel(3)->days();
        $this->assertTrue($transfer->transfer($p->id));
        $this->assertSame($external->id, $p->fresh()->agent_id);
    }

    public function test_migration_preserves_received_age_and_ordinary_deadlines(): void
    {
        $a = $this->agent();
        $received = $this->property($a);
        $ordinary = $this->property($a);
        (require database_path('migrations/2026_12_03_140000_shorten_received_owner_call_deadlines.php'))->down();
        $started = now()->subDays(2);
        DB::table('property_call_controls')->where('property_id', $received->id)->update([
            'new_assignment' => true, 'started_at' => $started, 'due_at' => $started->copy()->addDays(10),
        ]);
        (require database_path('migrations/2026_12_03_140000_shorten_received_owner_call_deadlines.php'))->up();
        $this->assertEquals($started->copy()->addDays(3)->toDateTimeString(), DB::table('property_call_controls')->where('property_id', $received->id)->value('due_at'));
        $this->assertEquals(now()->addDays(10)->toDateTimeString(), DB::table('property_call_controls')->where('property_id', $ordinary->id)->value('due_at'));
    }
}
