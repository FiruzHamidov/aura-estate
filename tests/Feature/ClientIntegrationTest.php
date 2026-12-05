<?php

namespace Tests\Feature;

use App\Models\BranchGroup;

use App\Models\Branch;
use App\Models\Client;
use App\Models\ClientType;
use App\Models\Property;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ClientIntegrationTest extends TestCase
{
    private int $phoneCounter = 940000000;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropAllTables();

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('description')->nullable();
            $table->timestamps();
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->nullable()->unique();
            $table->string('phone')->unique();
            $table->string('password')->nullable();
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->enum('auth_method', ['password', 'sms'])->default('password');
            $table->rememberToken()->nullable();
            $table->timestamps();
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->text('value')->nullable();
            $table->timestamps();
        });

        Schema::create('client_types', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->boolean('is_business')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('client_need_types', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->timestamps();
        });

        Schema::create('clients', function (Blueprint $table) {
            $table->id();
            $table->string('full_name');
            $table->string('phone')->nullable();
            $table->string('phone_normalized')->nullable();
            $table->string('email')->nullable();
            $table->text('note')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('branch_group_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('responsible_agent_id')->nullable();
            $table->unsignedBigInteger('client_type_id')->nullable();
            $table->string('contact_kind', 16)->default(Client::CONTACT_KIND_BUYER);
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->unsignedBigInteger('bitrix_contact_id')->nullable();
            $table->json('meta')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('client_collaborators', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('client_id');
            $table->unsignedBigInteger('user_id');
            $table->string('role', 32)->default(Client::COLLABORATOR_ROLE_COLLABORATOR);
            $table->unsignedBigInteger('granted_by')->nullable();
            $table->timestamps();
            $table->unique(['client_id', 'user_id']);
        });

        Schema::create('client_needs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('client_id');
            $table->unsignedBigInteger('type_id');
            $table->softDeletes();
            $table->timestamps();
        });

        (require database_path('migrations/2026_03_07_120000_create_leads_table.php'))->up();

        Schema::create('property_types', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('property_statuses', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('properties', function (Blueprint $table) {
            $table->id();
            $table->string('title')->nullable();
            $table->text('description')->nullable();
            $table->unsignedBigInteger('type_id')->nullable();
            $table->unsignedBigInteger('status_id')->nullable();
            $table->unsignedBigInteger('location_id')->nullable();
            $table->unsignedBigInteger('repair_type_id')->nullable();
            $table->decimal('price', 15, 2)->nullable();
            $table->decimal('discount_price', 15, 2)->nullable();
            $table->string('currency', 3)->nullable();
            $table->string('offer_type')->nullable();
            $table->integer('rooms')->nullable();
            $table->string('youtube_link')->nullable();
            $table->decimal('total_area', 10, 2)->nullable();
            $table->decimal('land_size', 10, 2)->nullable();
            $table->decimal('living_area', 10, 2)->nullable();
            $table->integer('floor')->nullable();
            $table->integer('total_floors')->nullable();
            $table->integer('year_built')->nullable();
            $table->string('condition')->nullable();
            $table->string('construction_status')->nullable();
            $table->string('renovation_permission_status')->nullable();
            $table->string('apartment_type')->nullable();
            $table->boolean('has_garden')->default(false);
            $table->boolean('has_parking')->default(false);
            $table->boolean('is_mortgage_available')->default(false);
            $table->boolean('is_from_developer')->default(false);
            $table->string('moderation_status')->default('approved');
            $table->string('landmark')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('agent_id')->nullable();
            $table->string('district')->nullable();
            $table->string('address')->nullable();
            $table->string('owner_phone')->nullable();
            $table->string('listing_type')->nullable();
            $table->unsignedBigInteger('contract_type_id')->nullable();
            $table->unsignedInteger('views_count')->default(0);
            $table->string('owner_name')->nullable();
            $table->unsignedBigInteger('owner_client_id')->nullable();
            $table->string('object_key')->nullable();
            $table->boolean('is_business_owner')->default(false);
            $table->unsignedBigInteger('developer_id')->nullable();
            $table->boolean('is_full_apartment')->default(false);
            $table->boolean('is_for_aura')->default(false);
            $table->unsignedBigInteger('parking_type_id')->nullable();
            $table->unsignedBigInteger('heating_type_id')->nullable();
            $table->text('rejection_comment')->nullable();
            $table->text('status_comment')->nullable();
            $table->timestamp('sold_at')->nullable();
            $table->unsignedBigInteger('sale_user_id')->nullable();
            $table->decimal('actual_sale_price', 15, 2)->nullable();
            $table->string('actual_sale_currency', 3)->nullable();
            $table->decimal('company_commission_amount', 15, 2)->nullable();
            $table->string('company_commission_currency', 3)->nullable();
            $table->string('money_holder')->nullable();
            $table->timestamp('money_received_at')->nullable();
            $table->timestamp('contract_signed_at')->nullable();
            $table->decimal('deposit_amount', 15, 2)->nullable();
            $table->string('deposit_currency', 3)->nullable();
            $table->timestamp('deposit_received_at')->nullable();
            $table->timestamp('deposit_taken_at')->nullable();
            $table->string('buyer_full_name')->nullable();
            $table->string('buyer_phone')->nullable();
            $table->unsignedBigInteger('buyer_client_id')->nullable();
            $table->decimal('company_expected_income', 15, 2)->nullable();
            $table->string('company_expected_income_currency', 3)->nullable();
            $table->timestamp('planned_contract_signed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('property_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('property_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('action');
            $table->json('changes')->nullable();
            $table->text('comment')->nullable();
            $table->timestamps();
        });

        Schema::create('property_photos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('property_id');
            $table->string('file_path');
            $table->integer('position')->default(0);
            $table->timestamps();
        });

        Schema::create('bookings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('property_id');
            $table->unsignedBigInteger('agent_id');
            $table->unsignedBigInteger('client_id')->nullable();
            $table->unsignedBigInteger('crm_client_id')->nullable();
            $table->dateTime('start_time');
            $table->dateTime('end_time');
            $table->text('note')->nullable();
            $table->string('status')->default('pending');
            $table->string('client_name')->nullable();
            $table->string('client_phone')->nullable();
            $table->timestamps();
        });

        (require database_path('migrations/2026_03_07_121000_create_crm_deal_pipelines_table.php'))->up();

        Schema::create('crm_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->string('auditable_type');
            $table->unsignedBigInteger('auditable_id');
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('event');
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->json('context')->nullable();
            $table->text('message')->nullable();
            $table->timestamps();
        });

        // Observers remain enabled: fixtures need the same internal CRM structure as real writes.
        foreach (['2026_03_10_120000_extend_crm_for_operator_manager.php', '2026_05_11_120000_add_deposit_user_id_and_sale_user_id_to_properties_table.php'] as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }

        Schema::create('property_agent_sales', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('property_id');
            $table->unsignedBigInteger('agent_id');
            $table->string('role')->nullable();
            $table->decimal('agent_commission_amount', 15, 2)->nullable();
            $table->string('agent_commission_currency', 3)->nullable();
            $table->timestamp('agent_paid_at')->nullable();
            $table->timestamps();
        });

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

        DB::table('client_types')->insert([
            [
                'id' => 1,
                'name' => 'Физлицо',
                'slug' => ClientType::SLUG_INDIVIDUAL,
                'is_business' => false,
                'sort_order' => 10,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 2,
                'name' => 'Бизнесмен',
                'slug' => ClientType::SLUG_BUSINESS_OWNER,
                'is_business' => true,
                'sort_order' => 20,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('client_need_types')->insert([
            ['id' => 1, 'name' => 'Покупка', 'slug' => 'buy', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'Аренда', 'slug' => 'rent', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 3, 'name' => 'Продажа', 'slug' => 'sell', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 4, 'name' => 'Инвестиция', 'slug' => 'invest', 'created_at' => now(), 'updated_at' => now()],
        ]);
        (require database_path('migrations/2026_03_09_120000_create_branch_groups_table.php'))->up();
        Schema::table('users', fn (Blueprint $table) => $table->unsignedBigInteger('branch_group_id')->nullable());
        Schema::table('properties', fn (Blueprint $table) => $table->unsignedBigInteger('branch_group_id')->nullable());
        (require database_path('migrations/2026_09_08_120000_create_rop_group_access.php'))->up();

    }

    public function test_booking_store_uses_new_client_entity_and_fills_snapshot_fields(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-03-01T00:00:00Z'));
        [$agent, $client, $property] = $this->seedClientContext();

        (require database_path('migrations/2026_10_15_180000_add_created_by_to_bookings.php'))->up();

        Sanctum::actingAs($agent);

        $response = $this->postJson('/api/bookings', [
            'property_id' => $property->id,
            'agent_id' => $agent->id,
            'client_id' => $client->id,
            'start_time' => '2026-03-07T10:00:00+05:00',
            'end_time' => '2026-03-07T11:00:00+05:00',
        ]);

        $response->assertCreated()->assertJsonPath('booking.created_by', $agent->id);
        $response->assertJsonPath('booking.crm_client_id', $client->id);
        $response->assertJsonPath('booking.client_name', $client->full_name);
        $response->assertJsonPath('booking.client_phone', $client->phone);

        $client->refresh();
        $this->assertSame(Client::CONTACT_KIND_BUYER, $client->contact_kind);
    }

    public function test_agent_can_create_a_buyer_then_save_a_showing_with_crm_notifications_muted(): void
    {
        $this->assertFalse(config('crm.administrators_only'));
        $this->assertTrue(config('crm.notifications_administrators_only'));
        $this->travelTo(Carbon::parse('2026-03-01T00:00:00Z'));
        [$agent, , $property] = $this->seedClientContext();
        Sanctum::actingAs($agent);
        $client = $this->postJson('/api/clients', [
            'full_name' => 'New showing buyer', 'phone' => '+992900123456', 'contact_kind' => 'buyer',
        ])->assertCreated()->json();
        $this->postJson('/api/bookings', [
            'property_id' => $property->id, 'agent_id' => $agent->id, 'client_id' => $client['id'],
            'start_time' => '2026-03-07T10:00:00+05:00', 'end_time' => '2026-03-07T11:00:00+05:00',
        ])->assertCreated()->assertJsonPath('booking.crm_client_id', $client['id']);
    }

    private function coAgentBookingContext(): array
    {
        $this->travelTo(Carbon::parse('2026-11-18T00:00:00Z'));
        [$agent, $client, $property] = $this->seedClientContext();
        Schema::table('users', fn (Blueprint $table) => $table->timestamp('deleted_at')->nullable());
        (require database_path('migrations/2026_11_18_120000_add_co_agent_to_bookings.php'))->up();
        (require database_path('migrations/2026_10_15_180000_add_created_by_to_bookings.php'))->up();
        $coAgent = User::create(['name' => 'Соучастник', 'phone' => (string) ++$this->phoneCounter,
            'role_id' => $agent->role_id, 'branch_id' => $agent->branch_id, 'status' => 'active']);
        Sanctum::actingAs($agent);
        $payload = ['property_id' => $property->id, 'agent_id' => $agent->id, 'client_id' => $client->id,
            'start_time' => '2026-11-19T10:00:00+05:00', 'end_time' => '2026-11-19T11:00:00+05:00'];

        return [$agent, $coAgent, $payload];
    }

    public function test_booking_co_agent_is_optional_and_visible_in_the_participants_calendar(): void
    {
        [$agent, $coAgent, $payload] = $this->coAgentBookingContext();
        $this->postJson('/api/bookings', $payload)->assertCreated()->assertJsonPath('booking.co_agent', null);
        $this->postJson('/api/bookings', $payload + ['co_agent_id' => null])->assertCreated();
        $id = $this->postJson('/api/bookings', $payload + ['co_agent_id' => $coAgent->id])->assertCreated()
            ->assertJsonPath('booking.co_agent.id', $coAgent->id)
            ->assertJsonPath('booking.created_by', $agent->id)->json('booking.id');
        $booking = \App\Models\Booking::with('coAgent:id,name')->findOrFail($id);
        $this->assertEqualsCanonicalizing([$agent->id, $coAgent->id],
            app(\App\Services\NotificationRecipientResolver::class)->bookingAgent($booking)->pluck('id')->all());

        Sanctum::actingAs($coAgent);
        $this->getJson('/api/bookings?agent_id='.$coAgent->id)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.co_agent.name', 'Соучастник');
        $this->getJson('/api/bookings/'.$id)->assertOk()->assertJsonPath('co_agent_id', $coAgent->id);
        $this->patchJson('/api/bookings/'.$id, ['note' => 'Not the responsible agent'])->assertForbidden();
        // Participation must not duplicate the creator's report count.
        $this->getJson('/api/bookings?attribution=author&agent_id='.$coAgent->id)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_booking_co_agent_can_be_replaced_cleared_and_preserved_when_omitted(): void
    {
        [$agent, $coAgent, $payload] = $this->coAgentBookingContext();
        $id = $this->postJson('/api/bookings', $payload)->assertCreated()->json('booking.id');
        $this->patchJson('/api/bookings/'.$id, ['co_agent_id' => $coAgent->id])->assertOk()->assertJsonPath('co_agent_id', $coAgent->id);
        $this->patchJson('/api/bookings/'.$id, ['note' => 'Keep participant'])->assertOk()->assertJsonPath('co_agent_id', $coAgent->id);
        $replacement = User::create(['name' => 'Replacement', 'phone' => (string) ++$this->phoneCounter,
            'role_id' => $agent->role_id, 'branch_id' => $agent->branch_id, 'status' => 'active']);
        $this->patchJson('/api/bookings/'.$id, ['co_agent_id' => $replacement->id])->assertOk()->assertJsonPath('co_agent_id', $replacement->id);
        Sanctum::actingAs($coAgent);
        $this->getJson('/api/bookings/'.$id)->assertForbidden();
        Sanctum::actingAs($agent);
        $this->patchJson('/api/bookings/'.$id, ['co_agent_id' => null])->assertOk()->assertJsonPath('co_agent', null);
        $this->assertDatabaseHas('bookings', ['id' => $id, 'co_agent_id' => null]);
    }

    public function test_booking_co_agent_rejects_duplicate_inactive_non_employee_and_foreign_branch(): void
    {
        [$agent, $coAgent, $payload] = $this->coAgentBookingContext();
        $id = $this->postJson('/api/bookings', $payload)->assertCreated()->json('booking.id');
        $reject = function (int $coAgentId) use ($payload, $id) {
            $this->postJson('/api/bookings', $payload + ['co_agent_id' => $coAgentId])->assertUnprocessable()->assertJsonValidationErrors('co_agent_id', 'details.errors');
            $this->patchJson('/api/bookings/'.$id, ['co_agent_id' => $coAgentId])->assertUnprocessable()->assertJsonValidationErrors('co_agent_id', 'details.errors');
        };
        $reject($agent->id);
        $reject(999999);
        $coAgent->update(['status' => 'inactive']);
        $reject($coAgent->id);
        $coAgent->update(['status' => 'active', 'role_id' => Role::create(['name' => 'Client', 'slug' => 'client'])->id]);
        $reject($coAgent->id);
        $coAgent->update(['role_id' => $agent->role_id, 'branch_id' => Branch::create(['name' => 'Other branch'])->id]);
        $reject($coAgent->id);
        $this->assertDatabaseCount('bookings', 1);
    }

    public function test_booking_co_agent_with_group_scope_can_read_their_shared_booking(): void
    {
        [$agent, $coAgent, $payload] = $this->coAgentBookingContext();
        $group = BranchGroup::create(['name' => 'Agent group', 'branch_id' => $agent->branch_id]);
        $otherGroup = BranchGroup::create(['name' => 'Co-agent group', 'branch_id' => $agent->branch_id]);
        $agent->update(['branch_group_id' => $group->id]);
        $coAgent->update(['role_id' => Role::create(['name' => 'MOP', 'slug' => 'mop'])->id, 'branch_group_id' => $otherGroup->id]);
        $id = $this->postJson('/api/bookings', $payload + ['co_agent_id' => $coAgent->id])->assertCreated()->json('booking.id');
        Sanctum::actingAs($coAgent->fresh());
        $this->getJson('/api/bookings?branch_group_id='.$otherGroup->id.'&branch_id='.$agent->branch_id)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
        $this->getJson('/api/bookings/'.$id)->assertOk();
    }

    public function test_booking_transfer_to_co_agent_removes_the_duplicate_participant(): void
    {
        [$agent, $coAgent, $payload] = $this->coAgentBookingContext();
        $id = $this->postJson('/api/bookings', $payload + ['co_agent_id' => $coAgent->id])->assertCreated()->json('booking.id');
        $group = BranchGroup::create(['name' => 'Destination', 'branch_id' => $agent->branch_id]);
        $coAgent->update(['branch_group_id' => $group->id]);
        $admin = User::create(['name' => 'Admin', 'phone' => (string) ++$this->phoneCounter,
            'role_id' => Role::create(['name' => 'Admin', 'slug' => 'admin'])->id, 'status' => 'active']);
        Sanctum::actingAs($admin);
        $url = '/api/group-transfers/bookings/'.$id;
        $revision = $this->getJson($url)->assertOk()->json('revision');
        $this->postJson($url, ['branch_group_id' => $group->id, 'responsible_user_id' => $coAgent->id,
            'revision' => $revision, 'reason' => 'Assign showing to participant'])->assertOk();
        $this->assertDatabaseHas('bookings', ['id' => $id, 'agent_id' => $coAgent->id, 'co_agent_id' => null, 'created_by' => $agent->id]);
    }

    public function test_booking_co_agent_obeys_the_rop_selected_group(): void
    {
        [$agent, $coAgent, $payload] = $this->coAgentBookingContext();
        $group = BranchGroup::create(['name' => 'Assigned', 'branch_id' => $agent->branch_id]);
        $otherGroup = BranchGroup::create(['name' => 'Other', 'branch_id' => $agent->branch_id]);
        $agent->update(['branch_group_id' => $group->id]);
        $coAgent->update(['branch_group_id' => $otherGroup->id]);
        $rop = User::create(['name' => 'ROP', 'phone' => (string) ++$this->phoneCounter,
            'role_id' => Role::create(['name' => 'ROP', 'slug' => 'rop'])->id, 'branch_id' => $agent->branch_id, 'status' => 'active']);
        DB::table('rop_branch_groups')->insert(['rop_id' => $rop->id, 'branch_group_id' => $group->id]);
        DB::table('clients')->where('id', $payload['client_id'])->update(['branch_group_id' => $group->id]);
        DB::table('properties')->where('id', $payload['property_id'])->update(['branch_id' => $agent->branch_id, 'branch_group_id' => $group->id]);
        Sanctum::actingAs($rop);
        $payload += ['branch_group_id' => $group->id, 'co_agent_id' => $coAgent->id];
        $this->postJson('/api/bookings', $payload)->assertUnprocessable()->assertJsonValidationErrors('co_agent_id', 'details.errors');
        DB::table('users')->where('id', $coAgent->id)->update(['branch_group_id' => $group->id]);
        $this->postJson('/api/bookings', $payload)->assertCreated()->assertJsonPath('booking.co_agent.id', $coAgent->id);
    }

    private function bookingResultContext(bool $elapsed = true): array
    {
        [$agent, $coAgent, $payload] = $this->coAgentBookingContext();
        (require database_path('migrations/2026_05_01_220000_create_crm_task_types_and_tasks_tables.php'))->up();
        Schema::table('crm_tasks', fn (Blueprint $table) => $table->unsignedBigInteger('branch_group_id')->nullable());
        (require database_path('migrations/2026_11_18_150000_add_booking_results.php'))->up();
        $group = BranchGroup::create(['name' => 'Showing team', 'branch_id' => $agent->branch_id]);
        $agent->update(['branch_group_id' => $group->id]);
        $coAgent->update(['branch_group_id' => $group->id]);
        Sanctum::actingAs($agent->fresh());
        $id = $this->postJson('/api/bookings', $payload + ['co_agent_id' => $coAgent->id])->assertCreated()->json('booking.id');
        if ($elapsed) $this->travelTo(Carbon::parse('2026-11-19T06:01:00Z'));
        return [$agent, $coAgent, $id];
    }

    public function test_booking_result_fields_are_optional_and_all_statuses_still_count(): void
    {
        [$agent, $coAgent, $id] = $this->bookingResultContext();
        $url = '/api/bookings/'.$id.'/result';
        $this->patchJson($url, ['version' => 0])->assertOk()->assertJsonPath('status', 'pending')->assertJsonPath('result_version', 0);
        $this->patchJson($url, ['version' => 0, 'status' => null, 'outcome' => null, 'result_note' => null])->assertOk()->assertJsonPath('result_version', 0);
        foreach (['confirmed', 'completed', 'not_held', 'cancelled', 'pending'] as $version => $status) {
            $this->patchJson($url, ['version' => $version, 'status' => $status])->assertOk()
                ->assertJsonPath('status', $status)->assertJsonPath('outcome', null)->assertJsonPath('result_version', $version + 1);
            $this->getJson('/api/bookings/agents-report')->assertOk()->assertJsonPath('0.shows_count', 1);
            $this->getJson('/api/bookings?attribution=author&agent_id='.$agent->id)->assertOk()->assertJsonCount(1, 'data');
        }
        $this->assertDatabaseCount('crm_tasks', 0);
        $this->assertDatabaseCount('bookings', 1);
        Sanctum::actingAs($coAgent);
        $this->getJson('/api/bookings?attribution=author&agent_id='.$coAgent->id)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_booking_result_is_shared_audited_and_protected_from_stale_saves(): void
    {
        [$agent, $coAgent, $id] = $this->bookingResultContext();
        Sanctum::actingAs($coAgent);
        $this->getJson('/api/bookings/'.$id)->assertOk()->assertJsonPath('can_record_result', true);
        $this->patchJson('/api/bookings/'.$id.'/result', ['version' => 0, 'outcome' => 'thinking', 'result_note' => 'Позвонить после обсуждения'])
            ->assertOk()->assertJsonPath('status', 'completed')->assertJsonPath('result_recorded_by', $coAgent->id);
        Sanctum::actingAs($agent);
        $this->patchJson('/api/bookings/'.$id.'/result', ['version' => 0, 'result_note' => 'stale'])->assertConflict();
        $this->getJson('/api/bookings/'.$id.'/history')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.actor.id', $coAgent->id)->assertJsonPath('data.0.new_values.outcome', 'thinking');
        $this->patchJson('/api/bookings/'.$id.'/result', ['version' => 1, 'status' => 'not_held'])->assertOk()->assertJsonPath('outcome', null);
        // Removing a participant revokes write and history access immediately.
        $this->patchJson('/api/bookings/'.$id, ['co_agent_id' => null])->assertOk();
        Sanctum::actingAs($coAgent);
        $this->patchJson('/api/bookings/'.$id.'/result', ['version' => 2, 'result_note' => 'forbidden'])->assertForbidden();
        $this->getJson('/api/bookings/'.$id.'/history')->assertForbidden();
        $this->patchJson('/api/bookings/'.$id.'/reschedule', ['version' => 2])->assertForbidden();
    }

    public function test_booking_result_next_contact_is_explicit_optional_and_has_one_active_task(): void
    {
        [$agent, $coAgent, $id] = $this->bookingResultContext();
        Sanctum::actingAs($coAgent);
        $url = '/api/bookings/'.$id.'/result';
        $this->getJson('/api/bookings/'.$id)->assertOk()->assertJsonPath('can_schedule_follow_up', true);
        $first = $this->patchJson($url, ['version' => 0, 'status' => 'completed', 'next_contact_at' => '2026-11-20T10:00:00+05:00'])
            ->assertOk()->assertJsonPath('follow_up.assignee_id', $agent->id)->json('follow_up.id');
        $this->assertDatabaseHas('crm_tasks', ['id' => $first, 'due_at' => '2026-11-20 10:00:00', 'related_entity_type' => 'showing', 'related_entity_id' => $id]);
        $this->patchJson($url, ['version' => 1, 'result_note' => 'Дополнение'])->assertOk();
        $this->patchJson($url, ['version' => 2, 'next_contact_at' => '2026-11-21T09:00:00+05:00'])->assertOk()->assertJsonPath('follow_up.id', $first);
        $this->patchJson($url, ['version' => 3, 'next_contact_at' => '2026-11-21T09:00:00+05:00'])->assertOk()->assertJsonPath('result_version', 3);
        $this->assertDatabaseCount('crm_tasks', 1);
        $this->patchJson($url, ['version' => 2, 'next_contact_at' => '2026-11-22T09:00:00+05:00'])->assertConflict();
        $this->patchJson($url, ['version' => 3, 'next_contact_at' => null])->assertOk()->assertJsonPath('follow_up_task_id', null);
        $this->assertDatabaseHas('crm_tasks', ['id' => $first, 'status' => 'canceled']);
        $this->patchJson($url, ['version' => 4, 'next_contact_at' => '2026-11-22T09:00:00+05:00'])->assertOk();
        $this->assertSame(1, DB::table('crm_tasks')->where('status', 'new')->count());
    }

    public function test_booking_result_invalid_contact_rolls_back_and_can_be_omitted(): void
    {
        [$agent, $coAgent, $id] = $this->bookingResultContext();
        $url = '/api/bookings/'.$id.'/result';
        $this->patchJson($url, ['version' => 0, 'status' => 'completed', 'next_contact_at' => '2026-11-17T10:00:00+05:00'])
            ->assertUnprocessable()->assertJsonValidationErrors('next_contact_at', 'details.errors');
        $this->assertDatabaseHas('bookings', ['id' => $id, 'status' => 'pending', 'result_version' => 0]);
        $this->assertDatabaseCount('crm_tasks', 0);
        $this->patchJson($url, ['version' => 0, 'result_note' => 'Только заметка'])->assertOk()->assertJsonPath('status', 'pending');
        DB::table('bookings')->where('id', $id)->update(['branch_group_id' => null]);
        $this->getJson('/api/bookings/'.$id)->assertOk()->assertJsonPath('can_schedule_follow_up', false);
        $this->patchJson($url, ['version' => 1, 'status' => 'completed'])->assertOk();
    }

    public function test_top50_counts_booking_once_through_result_changes_and_future_rescheduling(): void
    {
        [$agent, $coAgent, $id] = $this->bookingResultContext();
        (require database_path('migrations/2026_09_04_100000_add_property_moderation_workflow.php'))->up();
        (require database_path('migrations/2026_10_10_090000_create_property_analytics_daily.php'))->up();
        $propertyId = DB::table('bookings')->where('id', $id)->value('property_id');
        DB::table('properties')->where('id', $propertyId)->update(['publication_status' => 'published', 'deal_status' => 'available', 'moderation_status' => 'approved',
            'branch_id' => $agent->branch_id, 'branch_group_id' => $agent->branch_group_id]);
        $top = '/api/properties/top-50?tab=shown&period=month';
        $result = '/api/bookings/'.$id.'/result';
        $this->getJson($top)->assertOk()->assertJsonPath('data.0.metric_count', 1);
        Sanctum::actingAs($coAgent);
        $this->patchJson($result, ['version' => 0, 'status' => 'completed'])->assertOk();
        // A co-agent's result counts once; the property catalog keeps its own visibility scope.
        Sanctum::actingAs($agent);
        $this->getJson($top)->assertOk()->assertJsonPath('data.0.property.id', $propertyId)->assertJsonPath('data.0.metric_count', 1);
        $this->patchJson($result, ['version' => 1, 'status' => 'completed'])->assertOk()->assertJsonPath('result_version', 1);
        $this->getJson($top)->assertOk()->assertJsonPath('data.0.metric_count', 1);
        $this->patchJson($result, ['version' => 1, 'status' => 'not_held'])->assertOk();
        $this->getJson($top)->assertOk()->assertJsonPath('data.0.metric_count', 1);
        $this->patchJson($result, ['version' => 2, 'status' => 'cancelled'])->assertOk();
        $this->getJson($top)->assertOk()->assertJsonPath('data.0.metric_count', 1);
        $this->patchJson($result, ['version' => 3, 'status' => 'completed'])->assertOk();
        $this->patchJson('/api/bookings/'.$id.'/reschedule', ['version' => 4,
            'start_time' => '2026-11-21T10:00:00+05:00', 'end_time' => '2026-11-21T11:00:00+05:00'])->assertOk();
        $this->getJson($top)->assertOk()->assertJsonPath('data.0.metric_count', 1);
        $this->getJson('/api/properties/top-50?period=today')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/properties/top-50?period=custom&date_from=2026-11-21&date_to=2026-11-21')
            ->assertOk()->assertJsonPath('data.0.metric_count', 1);
        $this->assertDatabaseCount('bookings', 1);
    }

    public function test_booking_completion_requires_the_meeting_to_have_started_and_keeps_notes_pending(): void
    {
        [$agent, $coAgent, $id] = $this->bookingResultContext(false);
        $url = '/api/bookings/'.$id.'/result';
        $this->getJson('/api/bookings/'.$id)->assertOk()->assertJsonPath('can_complete_result', false);
        foreach ([['status' => 'completed'], ['outcome' => 'interested']] as $result) {
            $this->patchJson($url, ['version' => 0] + $result)->assertUnprocessable()->assertJsonValidationErrors('status', 'details.errors');
        }
        $this->assertDatabaseHas('bookings', ['id' => $id, 'status' => 'pending', 'result_version' => 0]);
        $this->assertDatabaseCount('crm_tasks', 0);
        $this->patchJson($url, ['version' => 0, 'result_note' => 'Предварительная заметка'])->assertOk()->assertJsonPath('status', 'pending');
        $this->travelTo(Carbon::parse('2026-11-19T06:01:00Z'));
        $this->getJson('/api/bookings/'.$id)->assertOk()->assertJsonPath('can_complete_result', true);
        $this->patchJson($url, ['version' => 1, 'status' => 'completed'])->assertOk()
            ->assertJsonPath('status', 'completed')->assertJsonPath('result_recorded_by', $agent->id)->assertJsonPath('result_version', 2);
        $this->patchJson($url, ['version' => 2, 'status' => 'completed'])->assertOk()->assertJsonPath('result_version', 2);
        $this->getJson('/api/bookings/'.$id.'/history')->assertOk()->assertJsonCount(2, 'data');
        $this->assertDatabaseCount('bookings', 1);
    }

    public function test_booking_result_overdue_filter_does_not_change_status_or_report_count(): void
    {
        [$agent, $coAgent, $id] = $this->bookingResultContext(false);
        $this->getJson('/api/bookings?needs_result=1')->assertOk()->assertJsonCount(0, 'data');
        $this->travelTo(Carbon::parse('2026-11-19T06:01:00Z'));
        $this->getJson('/api/bookings?needs_result=1')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.needs_result', true)->assertJsonPath('data.0.status', 'pending');
        $this->patchJson('/api/bookings/'.$id.'/result', ['version' => 0, 'status' => 'completed'])->assertOk()->assertJsonPath('needs_result', false);
        $this->getJson('/api/bookings?needs_result=1')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/bookings/agents-report')->assertOk()->assertJsonPath('0.shows_count', 1);
    }

    public function test_booking_result_reschedule_keeps_id_count_and_history_and_checks_revision(): void
    {
        [$agent, $coAgent, $id] = $this->bookingResultContext();
        $this->patchJson('/api/bookings/'.$id.'/result', ['version' => 0, 'outcome' => 'not_suitable', 'result_reason' => 'price'])->assertOk();
        Sanctum::actingAs($coAgent);
        $url = '/api/bookings/'.$id.'/reschedule';
        $this->patchJson($url, ['version' => 1])->assertOk()->assertJsonPath('status', 'completed');
        $this->patchJson($url, ['version' => 1, 'start_time' => '2026-11-17T10:00:00+05:00', 'end_time' => '2026-11-17T11:00:00+05:00'])->assertUnprocessable();
        $this->patchJson($url, ['version' => 1, 'start_time' => '2026-11-21T10:00:00+05:00', 'end_time' => '2026-11-21T11:00:00+05:00'])
            ->assertOk()->assertJsonPath('id', $id)->assertJsonPath('status', 'pending')->assertJsonPath('outcome', null)->assertJsonPath('result_reason', null)->assertJsonPath('result_version', 2);
        $this->patchJson($url, ['version' => 1])->assertConflict();
        $this->getJson('/api/bookings/'.$id.'/history')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.event', 'booking_rescheduled')->assertJsonPath('data.0.old_values.outcome', 'not_suitable');
        $this->assertDatabaseCount('bookings', 1);
        Sanctum::actingAs($agent);
        $this->getJson('/api/bookings/agents-report')->assertOk()->assertJsonPath('0.shows_count', 1);
        $this->travelTo(Carbon::parse('2026-11-21T06:01:00Z'));
        $this->patchJson('/api/bookings/'.$id.'/result', ['version' => 2, 'status' => 'completed'])->assertOk();
        $this->patchJson('/api/bookings/'.$id, ['start_time' => '2026-11-22T10:00:00+05:00', 'end_time' => '2026-11-22T11:00:00+05:00'])
            ->assertOk()->assertJsonPath('status', 'pending')->assertJsonPath('result_version', 4);
    }

    public function test_booking_result_validates_values_and_preserves_foreign_group_boundaries(): void
    {
        [$agent, $coAgent, $id] = $this->bookingResultContext();
        $this->patchJson('/api/bookings/'.$id.'/result', ['version' => 0, 'status' => 'success', 'outcome' => 'sold', 'result_reason' => 'unknown'])
            ->assertUnprocessable()->assertJsonValidationErrors(['status', 'outcome', 'result_reason'], 'details.errors');
        $rop = User::create(['name' => 'ROP', 'phone' => (string) ++$this->phoneCounter,
            'role_id' => Role::create(['name' => 'ROP', 'slug' => 'rop'])->id, 'branch_id' => $agent->branch_id, 'status' => 'active']);
        DB::table('rop_branch_groups')->insert(['rop_id' => $rop->id, 'branch_group_id' => $agent->branch_group_id]);
        Sanctum::actingAs($rop);
        $this->getJson('/api/bookings/'.$id)->assertOk()->assertJsonPath('can_record_result', false);
        $this->patchJson('/api/bookings/'.$id.'/result', ['version' => 0, 'status' => 'completed'])->assertForbidden();
        $other = BranchGroup::create(['name' => 'Other team', 'branch_id' => $agent->branch_id]);
        DB::table('bookings')->where('id', $id)->update(['branch_group_id' => $other->id]);
        $this->getJson('/api/bookings/'.$id)->assertNotFound();
        $this->getJson('/api/bookings/'.$id.'/history')->assertNotFound();
        $this->patchJson('/api/bookings/'.$id.'/reschedule', ['version' => 0])->assertNotFound();
        $this->assertDatabaseHas('bookings', ['id' => $id, 'status' => 'pending', 'result_version' => 0]);
    }

    public function test_booking_result_migration_keeps_legacy_status_and_rolls_back(): void
    {
        [$agent, $coAgent, $payload] = $this->coAgentBookingContext();
        (require database_path('migrations/2026_05_01_220000_create_crm_task_types_and_tasks_tables.php'))->up();
        $id = $this->postJson('/api/bookings', $payload)->assertCreated()->json('booking.id');
        DB::table('bookings')->where('id', $id)->update(['status' => 'confirmed', 'end_time' => '2026-11-16 06:00:00']);
        $migration = require database_path('migrations/2026_11_18_150000_add_booking_results.php');
        $migration->up();
        $this->assertDatabaseHas('bookings', ['id' => $id, 'status' => 'confirmed', 'outcome' => null, 'result_version' => 0]);
        DB::table('bookings')->where('id', $id)->update(['status' => 'completed']);
        $migration->down();
        $this->assertFalse(Schema::hasColumn('bookings', 'result_version'));
        $this->assertDatabaseHas('bookings', ['id' => $id, 'status' => 'confirmed']);
    }

    public function test_booking_save_uses_server_clock_and_normalizes_timezones(): void
    {
        config(['app.timezone' => 'Asia/Dushanbe']);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-09-21T10:00:00Z'));
        [$agent, $client, $property] = $this->seedClientContext();
        Sanctum::actingAs($agent);
        $payload = [
            'property_id' => $property->id, 'agent_id' => $agent->id, 'client_id' => $client->id,
            'end_time' => '2026-09-21T17:00:00+05:00',
            'current_time' => '2020-01-01T00:00:00Z',
        ];
        foreach (['2026-09-21T14:59:59+05:00', '2026-09-21T09:59:59Z', '2026-09-21T14:59:59'] as $start) {
            $this->postJson('/api/bookings', $payload + ['start_time' => $start])
                ->assertUnprocessable()->assertJsonValidationErrors('start_time', 'details.errors')
                ->assertJsonPath('details.errors.start_time.0', 'Нельзя назначить показ задним числом. Выберите время начала позже текущего времени сервера.');
        }
        $this->assertDatabaseCount('bookings', 0);
        $this->assertDatabaseMissing('crm_audit_logs', ['event' => 'booking_created']);
        $future = $payload + ['start_time' => '2026-09-21T15:01:00+05:00'];
        $this->postJson('/api/bookings', $future)->assertCreated();
        $this->assertDatabaseHas('bookings', ['start_time' => '2026-09-21 10:01:00']);
        // The same form is no longer valid when saved after the selected time.
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-09-21T10:01:01Z'));
        $this->postJson('/api/bookings', $future)->assertUnprocessable()->assertJsonValidationErrors('start_time', 'details.errors');
        $this->assertDatabaseCount('bookings', 1);
    }

    public function test_booking_reschedule_rejects_past_but_preserves_historical_note_edits(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-09-21T10:00:00Z'));
        [$agent, $client, $property] = $this->seedClientContext();
        Sanctum::actingAs($agent);
        $id = $this->postJson('/api/bookings', [
            'property_id' => $property->id, 'agent_id' => $agent->id, 'client_id' => $client->id,
            'start_time' => '2026-09-21T11:00:00Z', 'end_time' => '2026-09-21T12:00:00Z',
        ])->assertCreated()->json('booking.id');
        $this->patchJson('/api/bookings/'.$id, ['start_time' => '2026-09-21T09:59:59Z', 'note' => 'must roll back'])
            ->assertUnprocessable()->assertJsonValidationErrors('start_time', 'details.errors');
        $this->assertDatabaseHas('bookings', ['id' => $id, 'start_time' => '2026-09-21 11:00:00', 'note' => null]);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-09-21T13:00:00Z'));
        $this->patchJson('/api/bookings/'.$id, [
            'start_time' => '2026-09-21T16:00:00+05:00', 'end_time' => '2026-09-21T17:00:00+05:00',
            'note' => 'Historical note',
        ])->assertOk()->assertJsonPath('note', 'Historical note');
        $this->patchJson('/api/bookings/'.$id, ['end_time' => '2026-09-21T14:00:00Z'])
            ->assertUnprocessable()->assertJsonValidationErrors('start_time', 'details.errors');
        $this->patchJson('/api/bookings/'.$id, [
            'start_time' => '2026-09-22T10:00:00Z', 'end_time' => '2026-09-22T11:00:00Z',
        ])->assertOk();
    }

    public static function ownerContactKinds(): array
    {
        return [
            'buyer also becomes seller' => [Client::CONTACT_KIND_BUYER, Client::CONTACT_KIND_BOTH],
            'seller remains seller' => [Client::CONTACT_KIND_SELLER, Client::CONTACT_KIND_SELLER],
            'both remains both' => [Client::CONTACT_KIND_BOTH, Client::CONTACT_KIND_BOTH],
        ];
    }

    #[DataProvider('ownerContactKinds')]
    public function test_property_store_links_owner_client_and_snapshots(string $initialKind, string $expectedKind): void
    {
        [$agent, $client] = $this->seedClientContext(withProperty: false);
        $client->update(['contact_kind' => $initialKind]);
        $typeId = DB::table('property_types')->insertGetId([
            'name' => 'Apartment',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $statusId = DB::table('property_statuses')->insertGetId([
            'name' => 'New',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($agent);

        $response = $this->postJson('/api/properties', [
            'title' => 'Client Owner Property',
            'type_id' => $typeId,
            'status_id' => $statusId,
            'price' => 120000,
            'currency' => 'USD',
            'offer_type' => 'sale',
            'owner_client_id' => $client->id,
        ]);

        $response->assertOk();
        $response->assertJsonPath('owner_client_id', $client->id);
        $response->assertJsonPath('owner_name', $client->full_name);
        $response->assertJsonPath('owner_phone', $client->phone);

        $client->refresh();
        $this->assertSame($expectedKind, $client->contact_kind);
        $this->assertDatabaseCount('clients', 1);
        $this->assertDatabaseHas('properties', [
            'id' => $response->json('id'),
            'owner_client_id' => $client->id,
            'owner_name' => $client->full_name,
            'owner_phone' => $client->phone,
        ]);
    }

    public function test_owner_additional_phone_is_current_in_authorized_property_details_and_hidden_publicly(): void
    {
        // This test exercises CRM editing/deletion when the module is enabled.
        config(['crm.administrators_only' => false]);
        (require database_path('migrations/2026_11_26_120000_add_additional_contact_phones.php'))->up();
        Schema::create('building_types', function (Blueprint $table) { $table->id(); $table->string('name')->nullable(); });
        foreach (['2026_04_28_120000_create_client_sources_table.php', '2026_04_28_120100_add_source_to_clients_table.php'] as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }
        [$agent, $client, $property] = $this->seedClientContext();
        $client->update(['additional_phone' => '+79123456789']);
        $property->update(['owner_client_id' => $client->id, 'owner_phone' => $client->phone]);
        $this->getJson('/api/properties/'.$property->id)->assertOk()
            ->assertJsonMissing(['additional_phone' => '+79123456789'])->assertJsonMissingPath('owner_client');
        Sanctum::actingAs($agent);
        $this->getJson('/api/properties/'.$property->id)->assertOk()
            ->assertJsonPath('owner_client.additional_phone', '+79123456789');
        $this->patchJson('/api/clients/'.$client->id, ['additional_phone' => '+77011234567'])->assertOk();
        $this->getJson('/api/properties/'.$property->id)->assertOk()
            ->assertJsonPath('owner_client.additional_phone', '+77011234567');
    }

    public function test_save_deal_links_buyer_client_and_snapshots(): void
    {
        [$agent, $client, $property] = $this->seedClientContext();

        Sanctum::actingAs($agent);

        $response = $this->postJson('/api/properties/'.$property->id.'/deal', [
            'deal_status' => 'sold',
            'version' => 0,
            'buyer_client_id' => $client->id,
            'actual_sale_price' => 150000,
            'actual_sale_currency' => 'USD',
            'company_commission_amount' => 5000,
            'company_commission_currency' => 'USD',
            'agents' => [],
        ]);

        $response->assertOk();

        $property->refresh();

        $this->assertSame($client->id, $property->buyer_client_id);
        $this->assertSame($client->full_name, $property->buyer_full_name);
        $this->assertSame($client->phone, $property->buyer_phone);
        $this->assertSame('sold', $property->moderation_status);
    }

    public function test_deleting_a_deposit_buyer_is_blocked_until_the_last_deposit_is_resolved(): void
    {
        // This test exercises CRM editing/deletion when the module is enabled.
        config(['crm.administrators_only' => false]);
        [$agent, $client, $property] = $this->seedClientContext();
        Sanctum::actingAs($agent);
        Schema::table('properties', fn (Blueprint $table) => $table->string('deal_status')->nullable());
        $property->update(['buyer_client_id' => $client->id, 'deal_status' => 'deposit']);
        $legacy = $property->replicate();
        $legacy->deal_status = null;
        $legacy->moderation_status = 'deposit';
        $legacy->save();
        $url = '/api/clients/'.$client->id;
        $this->deleteJson($url)->assertConflict();
        $property->update(['deal_status' => 'sold']);
        $this->deleteJson($url)->assertConflict();
        $legacy->update(['deal_status' => 'available']);
        $this->deleteJson($url)->assertConflict();
        $this->assertNotSoftDeleted($client);
        $legacy->update(['buyer_client_id' => null]);
        $this->deleteJson($url)->assertOk();
        $this->assertSoftDeleted($client);
        $this->assertDatabaseHas('crm_audit_logs', ['auditable_id' => $client->id, 'event' => 'deleted', 'actor_id' => $agent->id]);
    }

    public function test_stale_buyer_requires_reselection_or_complete_manual_details_before_closing(): void
    {
        [$agent, $client, $property] = $this->seedClientContext();
        Sanctum::actingAs($agent);
        $property->update(['buyer_client_id' => $client->id, 'moderation_status' => 'deposit', 'deposit_amount' => 9260]);
        $client->delete(); // Reproduce a dangling historical link, before the deletion guard existed.
        $url = '/api/properties/'.$property->id.'/deal';
        $sale = ['deal_status' => 'sold', 'version' => 0, 'actual_sale_price' => 700000,
            'actual_sale_currency' => 'TJS', 'company_commission_amount' => 15000, 'company_commission_currency' => 'TJS'];
        $this->postJson($url, $sale + ['buyer_client_id' => $client->id])->assertUnprocessable()
            ->assertJsonPath('code', 'DEAL_BUYER_CONFIRMATION_REQUIRED')
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'Карточка покупателя недоступна'))
            ->assertJsonValidationErrors('buyer_client_id', 'details.errors');
        $this->postJson($url, $sale)->assertUnprocessable()->assertJsonValidationErrors('buyer_client_id', 'details.errors');
        $this->postJson($url, $sale + ['buyer_client_id' => null, 'buyer_full_name' => 'Manual Buyer'])
            ->assertUnprocessable()->assertJsonValidationErrors('buyer_client_id', 'details.errors');
        $this->assertDatabaseHas('properties', ['id' => $property->id, 'moderation_status' => 'deposit', 'sold_at' => null]);
        $this->postJson($url, $sale + ['buyer_full_name' => 'Manual Buyer', 'buyer_phone' => '+992905550002'])->assertOk();
        $this->assertDatabaseHas('properties', ['id' => $property->id, 'moderation_status' => 'sold', 'buyer_client_id' => null,
            'buyer_full_name' => 'Manual Buyer', 'buyer_phone' => '+992905550002', 'deposit_amount' => 9260]);
    }

    public function test_save_deal_allows_deposit_with_buyer_client_only(): void
    {
        [$agent, $client, $property] = $this->seedClientContext();

        Sanctum::actingAs($agent);

        $response = $this->postJson('/api/properties/'.$property->id.'/deal', [
            'deal_status' => 'deposit',
            'version' => 0,
            'buyer_client_id' => $client->id,
            'deposit_amount' => 10000,
            'deposit_currency' => 'TJS',
            'deposit_received_at' => '2026-03-17',
            'deposit_taken_at' => null,
            'planned_contract_signed_at' => '2026-03-17',
            'company_expected_income' => 1231231,
            'company_expected_income_currency' => 'TJS',
            'money_holder' => 'company',
        ]);

        $response->assertOk();

        $property->refresh();

        $this->assertSame('deposit', $property->moderation_status);
        $this->assertSame($client->id, $property->buyer_client_id);
        $this->assertSame($client->full_name, $property->buyer_full_name);
        $this->assertSame($client->phone, $property->buyer_phone);
    }

    public function test_same_contact_becomes_both_when_used_as_owner_and_buyer(): void
    {
        [$agent, $client] = $this->seedClientContext(withProperty: false);
        $typeId = DB::table('property_types')->insertGetId([
            'name' => 'Apartment',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $statusId = DB::table('property_statuses')->insertGetId([
            'name' => 'New',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($agent);

        $propertyId = $this->postJson('/api/properties', [
            'title' => 'Dual Role Client Property',
            'type_id' => $typeId,
            'status_id' => $statusId,
            'price' => 120000,
            'currency' => 'USD',
            'offer_type' => 'sale',
            'owner_client_id' => $client->id,
        ])->assertOk()->json('id');

        $response = $this->postJson('/api/properties/'.$propertyId.'/deal', [
            'deal_status' => 'sold',
            'version' => 0,
            'buyer_client_id' => $client->id,
            'actual_sale_price' => 140000,
            'actual_sale_currency' => 'USD',
            'company_commission_amount' => 4000,
            'company_commission_currency' => 'USD',
            'agents' => [],
        ]);
        $this->assertSame(200, $response->status(), $response->getContent());

        $client->refresh();
        $this->assertSame(Client::CONTACT_KIND_BOTH, $client->contact_kind);
    }

    public function test_agent_clients_stats_use_linked_client_type_with_legacy_fallback(): void
    {
        [$agent] = $this->seedClientContext(withProperty: false);

        $businessClient = Client::create([
            'full_name' => 'Business Buyer',
            'phone' => '+992 90 555 1001',
            'phone_normalized' => '992905551001',
            'branch_id' => $agent->branch_id,
            'created_by' => $agent->id,
            'responsible_agent_id' => $agent->id,
            'client_type_id' => 2,
            'contact_kind' => Client::CONTACT_KIND_BUYER,
            'status' => 'active',
        ]);

        Property::create([
            'title' => 'Property with linked business client',
            'type_id' => 1,
            'status_id' => 1,
            'price' => 100000,
            'currency' => 'USD',
            'offer_type' => 'sale',
            'created_by' => $agent->id,
            'agent_id' => $agent->id,
            'buyer_client_id' => $businessClient->id,
            'buyer_full_name' => $businessClient->full_name,
            'buyer_phone' => $businessClient->phone,
            'listing_type' => 'regular',
            'moderation_status' => 'sold',
        ]);

        Property::create([
            'title' => 'Legacy business property',
            'type_id' => 1,
            'status_id' => 1,
            'price' => 120000,
            'currency' => 'USD',
            'offer_type' => 'sale',
            'created_by' => $agent->id,
            'agent_id' => $agent->id,
            'buyer_full_name' => 'Legacy Buyer',
            'buyer_phone' => '+992 90 555 2002',
            'is_business_owner' => true,
            'listing_type' => 'regular',
            'moderation_status' => 'sold',
        ]);

        Sanctum::actingAs($agent);

        $response = $this->getJson('/api/reports/agent/clients?agent_id='.$agent->id);

        $response->assertOk();
        $response->assertJsonPath('unique_clients', 2);
        $response->assertJsonPath('business_clients', 2);
    }

    public function test_rop_buyer_aggregates_exclude_foreign_linked_clients_and_their_copied_fields(): void
    {
        [$agent, $client, $property] = $this->seedClientContext();
        $group = BranchGroup::create(['name' => 'Own', 'branch_id' => $agent->branch_id]);
        $foreignGroup = BranchGroup::create(['name' => 'Foreign', 'branch_id' => $agent->branch_id]);
        $ropRole = Role::create(['name' => 'ROP', 'slug' => 'rop']);
        $rop = User::create(['name' => 'ROP', 'phone' => (string) ++$this->phoneCounter,
            'password' => bcrypt('password'), 'role_id' => $ropRole->id, 'branch_id' => $agent->branch_id, 'status' => 'active']);
        $rop->supervisedGroups()->attach($group->id);
        $client->forceFill(['branch_group_id' => $foreignGroup->id, 'client_type_id' => 2])->saveQuietly();
        $property->forceFill(['branch_group_id' => $group->id, 'branch_id' => $agent->branch_id,
            'buyer_client_id' => $client->id, 'buyer_full_name' => 'Copied foreign buyer',
            'buyer_phone' => '+992905550001', 'is_business_owner' => true])->saveQuietly();

        Sanctum::actingAs($rop);
        $this->getJson('/api/reports/agent/clients')->assertOk()
            ->assertJsonPath('unique_clients', 0)->assertJsonPath('business_clients', 0);

        $client->forceFill(['branch_group_id' => $group->id])->saveQuietly();
        $this->getJson('/api/reports/agent/clients')->assertOk()
            ->assertJsonPath('unique_clients', 1)->assertJsonPath('business_clients', 1);
        $this->getJson('/api/reports/agent/clients?date_from=2000-01-01&date_to=2037-12-31')->assertOk()
            ->assertJsonPath('unique_clients', 1)->assertJsonPath('business_clients', 1);
        $this->getJson('/api/reports/agent/clients?date_from=2099-01-01')->assertOk()
            ->assertJsonPath('unique_clients', 0)->assertJsonPath('business_clients', 0);

        $rop->supervisedGroups()->detach();
        $this->getJson('/api/reports/agent/clients')->assertOk()
            ->assertJsonPath('unique_clients', 0)->assertJsonPath('business_clients', 0);

        Sanctum::actingAs($agent);
        $this->getJson('/api/reports/agent/clients')->assertOk()
            ->assertJsonPath('unique_clients', 1)->assertJsonPath('business_clients', 1);
    }

    public function test_rop_can_load_bookings_from_assigned_groups_with_hidden_property(): void
    {
        $ctx = $this->seedReportBranchScopeContext();
        $own = $ctx['users']['agentA'];
        $foreign = $ctx['users']['agentB'];
        $property = Property::where('agent_id', $foreign->id)->firstOrFail();
        DB::table('bookings')->where('agent_id', $own->id)->update(['property_id' => $property->id]);
        Sanctum::actingAs($ctx['users']['rop']);
        $this->getJson('/api/bookings?per_page=100')->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.agent_id', $own->id)->assertJsonPath('data.0.property', null);
        $property->forceFill(['moderation_status' => 'approved'])->saveQuietly();
        $response = $this->getJson('/api/bookings?per_page=100')->assertOk()
            ->assertJsonPath('data.0.property', null)
            ->assertJsonPath('data.0.public_property.id', $property->id)
            ->assertJsonPath('data.0.public_property.title', $property->title);
        $this->assertEqualsCanonicalizing(['id', 'title'], array_keys($response->json('data.0.public_property')));
        $property->forceFill(['moderation_status' => 'pending'])->saveQuietly();
        $this->getJson('/api/bookings')->assertOk()->assertJsonPath('data.0.public_property', null);
        $this->getJson('/api/bookings?branch_group_id='.$own->branch_group_id)->assertOk()->assertJsonPath('total', 1);
        $ctx['users']['rop']->supervisedGroups()->detach();
        $this->getJson('/api/bookings')->assertOk()->assertJsonPath('total', 0);
    }

    public function test_rop_show_count_uses_booking_group_and_does_not_filter_on_hidden_property_details(): void
    {
        $ctx = $this->seedReportBranchScopeContext();
        $ownAgent = $ctx['users']['agentA'];
        $foreignAgent = $ctx['users']['agentB'];
        $ownProperty = Property::where('agent_id', $ownAgent->id)->firstOrFail();
        $foreignProperty = Property::where('agent_id', $foreignAgent->id)->firstOrFail();
        DB::table('bookings')->delete();
        // Opposite roots: the property must neither grant nor remove booking access.
        DB::table('bookings')->insert([
            ['property_id' => $foreignProperty->id, 'agent_id' => $ownAgent->id, 'branch_group_id' => $ownAgent->branch_group_id,
                'start_time' => now(), 'end_time' => now(), 'created_at' => now(), 'updated_at' => now()],
            ['property_id' => $ownProperty->id, 'agent_id' => $foreignAgent->id, 'branch_group_id' => $foreignAgent->branch_group_id,
                'start_time' => now(), 'end_time' => now(), 'created_at' => now(), 'updated_at' => now()],
        ]);
        Sanctum::actingAs($ctx['users']['rop']);
        $this->getJson('/api/reports/agent/shows')->assertOk()->assertJsonPath('shows_count', 1);
        $this->getJson('/api/reports/agent/shows?agent_id='.$ownAgent->id)->assertOk()->assertJsonPath('shows_count', 1);
        $this->getJson('/api/reports/agent/shows?priceFrom=0')->assertOk()->assertJsonPath('shows_count', 0);
        $ctx['users']['rop']->supervisedGroups()->detach();
        $this->getJson('/api/reports/agent/shows')->assertOk()->assertJsonPath('shows_count', 0);
    }

    public function test_rop_property_reports_do_not_count_foreign_bookings_of_visible_properties(): void
    {
        $ctx = $this->seedReportBranchScopeContext();
        $agent = $ctx['users']['agentA'];
        $property = Property::where('agent_id', $agent->id)->firstOrFail();
        DB::table('bookings')->where('agent_id', $ctx['users']['agentB']->id)->update([
            'property_id' => $property->id, 'start_time' => '2020-01-01 10:00:00',
        ]);
        $ownDate = DB::table('bookings')->where('agent_id', $agent->id)->value('start_time');
        Sanctum::actingAs($ctx['users']['rop']);
        $this->getJson('/api/reports/agents/'.$agent->id.'/properties')->assertOk()
            ->assertJsonPath('summary.total_shows', 1)
            ->assertJsonPath('properties.0.shows_count', 1)
            ->assertJsonPath('properties.0.first_show', $ownDate)
            ->assertJsonPath('properties.0.last_show', $ownDate);
        $this->getJson('/api/reports/agents/properties')->assertOk()
            ->assertJsonPath('0.summary.total_shows', 1);

        Sanctum::actingAs($ctx['users']['admin']);
        $this->getJson('/api/reports/agents/'.$agent->id.'/properties')->assertOk()
            ->assertJsonPath('summary.total_shows', 1)
            ->assertJsonPath('properties.0.first_show', $ownDate);
    }

    public function test_missing_phone_report_keeps_foreign_author_signature_without_email(): void
    {
        $ctx = $this->seedReportBranchScopeContext();
        $ownAgent = $ctx['users']['agentA'];
        $foreignAgent = $ctx['users']['agentB'];
        $foreignAgent->forceFill(['email' => 'foreign-report@example.test'])->saveQuietly();
        $property = Property::where('agent_id', $ownAgent->id)->firstOrFail();
        $property->forceFill(['created_by' => $foreignAgent->id, 'owner_phone' => null])->saveQuietly();
        Sanctum::actingAs($ctx['users']['rop']);
        $response = $this->getJson('/api/reports/missing-phone/agents-by-status');
        $response->assertOk()->assertJsonCount(1)->assertJsonPath('0.agent_id', $foreignAgent->id)
            ->assertJsonPath('0.agent_name', $foreignAgent->name)->assertJsonPath('0.agent_email', null);
        $this->assertStringNotContainsString('foreign-report@example.test', $response->getContent());

        $ownAgent->forceFill(['email' => 'own-report@example.test'])->saveQuietly();
        $property->forceFill(['created_by' => $ownAgent->id])->saveQuietly();
        $this->getJson('/api/reports/missing-phone/agents-by-status')->assertOk()
            ->assertJsonPath('0.agent_email', 'own-report@example.test');
    }

    public function test_missing_phone_reports_do_not_classify_foreign_owner_contact_snapshots(): void
    {
        [$agent, $client, $property] = $this->seedClientContext();
        $own = BranchGroup::create(['name' => 'Own', 'branch_id' => $agent->branch_id]);
        $foreign = BranchGroup::create(['name' => 'Foreign', 'branch_id' => $agent->branch_id]);
        $role = Role::create(['name' => 'ROP', 'slug' => 'rop']);
        $rop = User::create(['name' => 'ROP', 'phone' => (string) ++$this->phoneCounter, 'password' => bcrypt('password'),
            'role_id' => $role->id, 'branch_id' => $agent->branch_id, 'status' => 'active']);
        $rop->supervisedGroups()->attach($own->id);
        $property->forceFill(['branch_group_id' => $own->id, 'branch_id' => $agent->branch_id,
            'owner_client_id' => $client->id, 'owner_name' => null, 'owner_phone' => null])->saveQuietly();
        Sanctum::actingAs($rop);
        foreach ([$foreign->id => 0, $own->id => 1] as $groupId => $count) {
            $client->forceFill(['branch_group_id' => $groupId])->saveQuietly();
            $this->getJson('/api/reports/missing-phone/list')->assertOk()->assertJsonPath('total', $count)->assertJsonCount($count, 'data');
            $this->getJson('/api/reports/missing-phone/agents-by-status')->assertOk()->assertJsonCount($count);
        }
    }

    public function test_booking_report_counts_only_visible_related_cards_without_losing_the_show(): void
    {
        $ctx = $this->seedReportBranchScopeContext();
        $agent = $ctx['users']['agentA'];
        $foreignAgent = $ctx['users']['agentB'];
        $property = Property::where('agent_id', $foreignAgent->id)->firstOrFail();
        $client = Client::create(['full_name' => 'Foreign buyer', 'phone' => '+992900009991',
            'phone_normalized' => '992900009991', 'branch_id' => $foreignAgent->branch_id,
            'branch_group_id' => $foreignAgent->branch_group_id, 'created_by' => $foreignAgent->id,
            'responsible_agent_id' => $foreignAgent->id, 'status' => 'active']);
        DB::table('bookings')->delete();
        DB::table('bookings')->insert(['property_id' => $property->id, 'agent_id' => $agent->id,
            'branch_group_id' => $agent->branch_group_id, 'crm_client_id' => $client->id, 'client_id' => $agent->id,
            'start_time' => now(), 'end_time' => now()->addHour(), 'created_at' => now(), 'updated_at' => now()]);
        Sanctum::actingAs($ctx['users']['rop']);
        $this->getJson('/api/bookings/agents-report')->assertOk()->assertJsonPath('0.shows_count', 1)
            ->assertJsonPath('0.unique_clients', 0)->assertJsonPath('0.unique_properties', 0);
        $client->forceFill(['branch_group_id' => $agent->branch_group_id, 'branch_id' => $agent->branch_id])->saveQuietly();
        $property->forceFill(['branch_group_id' => $agent->branch_group_id, 'branch_id' => $agent->branch_id])->saveQuietly();
        $this->getJson('/api/bookings/agents-report')->assertOk()->assertJsonPath('0.shows_count', 1)
            ->assertJsonPath('0.unique_clients', 1)->assertJsonPath('0.unique_properties', 1);
    }

    public static function clientReportPeriods(): array
    {
        return [
            'March clients counted once despite multiple links' => ['2026-03-01', '2026-03-31', 4],
            'February client' => ['2026-02-01', '2026-02-28', 1],
            'empty April' => ['2026-04-01', '2026-04-30', 0],
            'single creation day' => ['2026-03-10', '2026-03-10', 1],
            'inclusive range' => ['2026-03-11', '2026-03-13', 2],
            'show without a new client' => ['2026-03-14', '2026-03-14', 0],
        ];
    }

    #[DataProvider('clientReportPeriods')]
    public function test_manager_efficiency_returns_unique_clients_count_with_filters(string $from, string $to, int $expected): void
    {
        [$agent, $assignedClient] = $this->seedClientContext(withProperty: false);
        $assignedClient->forceFill([
            'created_at' => '2026-03-10 09:00:00',
            'updated_at' => '2026-03-10 09:00:00',
        ])->save();

        // Historical fixture timestamps are guarded by the real models; do not
        // silently replace them with today's date through mass assignment.
        $property = Property::forceCreate([
            'title' => 'March property',
            'type_id' => 1,
            'status_id' => 1,
            'price' => 150000,
            'currency' => 'USD',
            'offer_type' => 'sale',
            'created_by' => $agent->id,
            'agent_id' => $agent->id,
            'owner_client_id' => $assignedClient->id,
            'buyer_full_name' => 'Legacy Buyer',
            'buyer_phone' => '+992 90 555 3001',
            'listing_type' => 'regular',
            'moderation_status' => 'approved',
            'created_at' => '2026-03-10 09:00:00',
            'updated_at' => '2026-03-10 09:00:00',
        ]);

        $soldClient = Client::forceCreate([
            'full_name' => 'Sold Client',
            'phone' => '+992 90 555 3002',
            'phone_normalized' => '992905553002',
            'branch_id' => $agent->branch_id,
            'created_by' => $agent->id,
            'responsible_agent_id' => $agent->id,
            'client_type_id' => 1,
            'contact_kind' => Client::CONTACT_KIND_BUYER,
            'status' => 'active',
            'created_at' => '2026-03-11 09:00:00',
            'updated_at' => '2026-03-11 09:00:00',
        ]);

        Property::forceCreate([
            'title' => 'Sold in March',
            'type_id' => 1,
            'status_id' => 1,
            'price' => 175000,
            'currency' => 'USD',
            'offer_type' => 'sale',
            'created_by' => $agent->id,
            'agent_id' => $agent->id,
            'buyer_client_id' => $soldClient->id,
            'listing_type' => 'regular',
            'moderation_status' => 'sold',
            'created_at' => '2026-02-15 09:00:00',
            'updated_at' => '2026-03-12 09:00:00',
            'sold_at' => '2026-03-12 10:00:00',
        ]);

        $showClient = Client::forceCreate([
            'full_name' => 'Show Client',
            'phone' => '+992 90 555 3003',
            'phone_normalized' => '992905553003',
            'branch_id' => $agent->branch_id,
            'created_by' => $agent->id,
            'responsible_agent_id' => null,
            'client_type_id' => 1,
            'contact_kind' => Client::CONTACT_KIND_BUYER,
            'status' => 'active',
            'created_at' => '2026-03-13 09:00:00',
            'updated_at' => '2026-03-13 09:00:00',
        ]);

        DB::table('bookings')->insert([
            'property_id' => $property->id,
            'agent_id' => $agent->id,
            'client_id' => null,
            'crm_client_id' => $showClient->id,
            'start_time' => '2026-03-13 10:00:00',
            'end_time' => '2026-03-13 11:00:00',
            'status' => 'confirmed',
            'client_name' => $showClient->full_name,
            'client_phone' => $showClient->phone,
            'created_at' => '2026-03-13 09:00:00',
            'updated_at' => '2026-03-13 09:00:00',
        ]);

        DB::table('bookings')->insert([
            'property_id' => $property->id,
            'agent_id' => $agent->id,
            'client_id' => null,
            'crm_client_id' => $showClient->id,
            'start_time' => '2026-03-14 10:00:00',
            'end_time' => '2026-03-14 11:00:00',
            'status' => 'confirmed',
            'client_name' => $showClient->full_name,
            'client_phone' => $showClient->phone,
            'created_at' => '2026-03-14 09:00:00',
            'updated_at' => '2026-03-14 09:00:00',
        ]);

        $dealClient = Client::forceCreate([
            'full_name' => 'Deal Client',
            'phone' => '+992 90 555 3004',
            'phone_normalized' => '992905553004',
            'branch_id' => $agent->branch_id,
            'created_by' => $agent->id,
            'responsible_agent_id' => null,
            'client_type_id' => 1,
            'contact_kind' => Client::CONTACT_KIND_BUYER,
            'status' => 'active',
            'created_at' => '2026-03-15 09:00:00',
            'updated_at' => '2026-03-15 09:00:00',
        ]);

        DB::table('crm_deals')->insert([
            'pipeline_id' => DB::table('crm_deal_pipelines')->where('slug', 'default_sales')->value('id'),
            'stage_id' => DB::table('crm_deal_stages')->where('slug', 'new')->where('is_default', true)->value('id'),
            'client_id' => $dealClient->id,
            'responsible_agent_id' => $agent->id,
            'primary_property_id' => $property->id,
            'created_at' => '2026-03-15 09:00:00',
            'updated_at' => '2026-03-15 09:00:00',
        ]);

        $outsideClient = Client::forceCreate([
            'full_name' => 'Outside Period Client',
            'phone' => '+992 90 555 3999',
            'phone_normalized' => '992905553999',
            'branch_id' => $agent->branch_id,
            'created_by' => $agent->id,
            'responsible_agent_id' => $agent->id,
            'client_type_id' => 1,
            'contact_kind' => Client::CONTACT_KIND_BUYER,
            'status' => 'active',
            'created_at' => '2026-02-10 09:00:00',
            'updated_at' => '2026-02-10 09:00:00',
        ]);

        Property::forceCreate([
            'title' => 'Outside property',
            'type_id' => 1,
            'status_id' => 1,
            'price' => 90000,
            'currency' => 'USD',
            'offer_type' => 'sale',
            'created_by' => $agent->id,
            'agent_id' => $agent->id,
            'buyer_client_id' => $outsideClient->id,
            'listing_type' => 'regular',
            'moderation_status' => 'approved',
            'created_at' => '2026-02-10 09:00:00',
            'updated_at' => '2026-02-10 09:00:00',
        ]);

        Sanctum::actingAs($agent);

        $response = $this->getJson('/api/reports/properties/manager-efficiency?agent_id='.$agent->id.'&date_from='.$from.'&date_to='.$to.'&branch_id='.$agent->branch_id);

        $response->assertOk();
        if ($expected === 0) {
            $response->assertJsonCount(0);
        } else {
            $response->assertJsonCount(1);
            $response->assertJsonPath('0.agent_id', $agent->id);
            $response->assertJsonPath('0.unique_clients_count', $expected);
        }
        $this->assertDatabaseCount('clients', 5);
    }

    public static function explicitPrimarySellers(): array
    {
        return ['explicit seller' => [true], 'legacy agent fallback' => [false]];
    }

    #[DataProvider('explicitPrimarySellers')]
    public function test_manager_efficiency_uses_primary_seller_not_participant_membership(bool $explicitSeller): void
    {
        [$creator] = $this->seedClientContext(withProperty: false);

        $seller = User::create([
            'name' => 'Seller Agent',
            'phone' => (string) ++$this->phoneCounter,
            'password' => bcrypt('password'),
            'role_id' => $creator->role_id,
            'branch_id' => $creator->branch_id,
            'status' => 'active',
        ]);

        $property = Property::forceCreate([
            'title' => 'Sold by another agent',
            'type_id' => 1,
            'status_id' => 1,
            'price' => 180000,
            'currency' => 'USD',
            'offer_type' => 'sale',
            'created_by' => $creator->id,
            'agent_id' => $creator->id,
            'sale_user_id' => $explicitSeller ? $seller->id : null,
            'listing_type' => 'regular',
            'moderation_status' => 'sold',
            'created_at' => '2026-03-01 09:00:00',
            'updated_at' => '2026-03-20 09:00:00',
            'sold_at' => '2026-03-20 09:00:00',
        ]);

        DB::table('property_agent_sales')->insert([
            'property_id' => $property->id,
            'agent_id' => $seller->id,
            'created_at' => '2026-03-20 09:05:00',
            'updated_at' => '2026-03-20 09:05:00',
        ]);

        Sanctum::actingAs($creator);

        $response = $this->getJson('/api/reports/properties/manager-efficiency?date_from=2026-03-01&date_to=2026-03-31&branch_id='.$creator->branch_id);
        $response->assertOk();

        $rowsById = collect($response->json())->keyBy('agent_id');

        $this->assertSame($explicitSeller ? 1.0 : 0.0, (float) ($rowsById[$seller->id]['sold'] ?? 0));
        $this->assertSame($explicitSeller ? 0.0 : 1.0, (float) ($rowsById[$creator->id]['sold'] ?? 0));
        $this->assertSame(1.0, (float) $rowsById->sum('sold'));
        $this->assertDatabaseHas('property_agent_sales', ['property_id' => $property->id, 'agent_id' => $seller->id]);
    }

    public function test_manager_efficiency_credits_only_primary_seller_despite_partner(): void
    {
        [$seller] = $this->seedClientContext(withProperty: false);

        $partner = User::create([
            'name' => 'Partner Agent',
            'phone' => (string) ++$this->phoneCounter,
            'password' => bcrypt('password'),
            'role_id' => $seller->role_id,
            'branch_id' => $seller->branch_id,
            'status' => 'active',
        ]);

        $property = Property::forceCreate([
            'title' => 'Partner participates in shared sale credit',
            'type_id' => 1,
            'status_id' => 1,
            'price' => 180000,
            'currency' => 'USD',
            'offer_type' => 'sale',
            'created_by' => $seller->id,
            'agent_id' => null,
            'sale_user_id' => $seller->id,
            'listing_type' => 'regular',
            'moderation_status' => 'sold',
            'created_at' => '2026-03-01 09:00:00',
            'updated_at' => '2026-03-20 09:00:00',
            'sold_at' => '2026-03-20 09:00:00',
        ]);

        DB::table('property_agent_sales')->insert([
            [
                'property_id' => $property->id,
                'agent_id' => $seller->id,
                'role' => 'main',
                'created_at' => '2026-03-20 09:05:00',
                'updated_at' => '2026-03-20 09:05:00',
            ],
            [
                'property_id' => $property->id,
                'agent_id' => $partner->id,
                'role' => 'partner',
                'created_at' => '2026-03-20 09:05:00',
                'updated_at' => '2026-03-20 09:05:00',
            ],
        ]);

        Sanctum::actingAs($seller);

        $response = $this->getJson('/api/reports/properties/manager-efficiency?date_from=2026-03-01&date_to=2026-03-31&branch_id='.$seller->branch_id);
        $response->assertOk();

        $rowsById = collect($response->json())->keyBy('agent_id');

        $this->assertSame(1.0, (float) ($rowsById[$seller->id]['sold'] ?? 0));
        $this->assertSame(0.0, (float) ($rowsById[$partner->id]['sold'] ?? 0));
        $this->assertSame(1.0, (float) $rowsById->sum('sold'));
        $this->assertDatabaseCount('property_agent_sales', 2);
    }

    public function test_manager_efficiency_credits_rental_once_despite_three_participants(): void
    {
        [$seller] = $this->seedClientContext(withProperty: false);

        $assistantA = User::create([
            'name' => 'Assistant A',
            'phone' => (string) ++$this->phoneCounter,
            'password' => bcrypt('password'),
            'role_id' => $seller->role_id,
            'branch_id' => $seller->branch_id,
            'status' => 'active',
        ]);

        $assistantB = User::create([
            'name' => 'Assistant B',
            'phone' => (string) ++$this->phoneCounter,
            'password' => bcrypt('password'),
            'role_id' => $seller->role_id,
            'branch_id' => $seller->branch_id,
            'status' => 'active',
        ]);

        $property = Property::forceCreate([
            'title' => 'Rented shared deal',
            'type_id' => 1,
            'status_id' => 1,
            'price' => 120000,
            'currency' => 'USD',
            'offer_type' => 'rent',
            'created_by' => $seller->id,
            'agent_id' => null,
            'sale_user_id' => $seller->id,
            'listing_type' => 'regular',
            'moderation_status' => 'rented',
            'created_at' => '2026-03-01 09:00:00',
            'updated_at' => '2026-03-20 09:00:00',
            'sold_at' => '2026-03-20 09:00:00',
        ]);

        DB::table('property_agent_sales')->insert([
            [
                'property_id' => $property->id,
                'agent_id' => $seller->id,
                'role' => 'main',
                'created_at' => '2026-03-20 09:05:00',
                'updated_at' => '2026-03-20 09:05:00',
            ],
            [
                'property_id' => $property->id,
                'agent_id' => $assistantA->id,
                'role' => 'assistant',
                'created_at' => '2026-03-20 09:05:00',
                'updated_at' => '2026-03-20 09:05:00',
            ],
            [
                'property_id' => $property->id,
                'agent_id' => $assistantB->id,
                'role' => 'partner',
                'created_at' => '2026-03-20 09:05:00',
                'updated_at' => '2026-03-20 09:05:00',
            ],
        ]);

        Sanctum::actingAs($seller);

        $response = $this->getJson('/api/reports/properties/manager-efficiency?date_from=2026-03-01&date_to=2026-03-31&branch_id='.$seller->branch_id);
        $response->assertOk();

        $rowsById = collect($response->json())->keyBy('agent_id');
        $this->assertSame(1.0, (float) ($rowsById[$seller->id]['rented'] ?? 0));
        $this->assertSame(0.0, (float) ($rowsById[$assistantA->id]['rented'] ?? 0));
        $this->assertSame(0.0, (float) ($rowsById[$assistantB->id]['rented'] ?? 0));
        $this->assertSame(1.0, (float) $rowsById->sum('rented'));
        $this->assertDatabaseCount('property_agent_sales', 3);
    }

    public function test_manager_efficiency_unique_clients_count_uses_date_from_date_to_even_if_from_to_conflict(): void
    {
        [$agent] = $this->seedClientContext(withProperty: false);

        Property::forceCreate([
            'title' => 'May property',
            'type_id' => 1,
            'status_id' => 1,
            'price' => 100000,
            'currency' => 'USD',
            'offer_type' => 'sale',
            'created_by' => $agent->id,
            'agent_id' => $agent->id,
            'listing_type' => 'regular',
            'moderation_status' => 'approved',
            'created_at' => '2026-05-10 09:00:00',
            'updated_at' => '2026-05-10 09:00:00',
        ]);

        Client::forceCreate([
            'full_name' => 'May Client 1',
            'phone' => '+992 90 555 3111',
            'phone_normalized' => '992905553111',
            'branch_id' => $agent->branch_id,
            'created_by' => $agent->id,
            'responsible_agent_id' => $agent->id,
            'client_type_id' => 1,
            'contact_kind' => Client::CONTACT_KIND_BUYER,
            'status' => 'active',
            'created_at' => '2026-05-12 09:00:00',
            'updated_at' => '2026-05-12 09:00:00',
        ]);

        Client::forceCreate([
            'full_name' => 'May Client 2',
            'phone' => '+992 90 555 3222',
            'phone_normalized' => '992905553222',
            'branch_id' => $agent->branch_id,
            'created_by' => $agent->id,
            'responsible_agent_id' => $agent->id,
            'client_type_id' => 1,
            'contact_kind' => Client::CONTACT_KIND_BUYER,
            'status' => 'active',
            'created_at' => '2026-05-18 09:00:00',
            'updated_at' => '2026-05-18 09:00:00',
        ]);

        $this->assertDatabaseHas('properties', ['title' => 'May property', 'created_at' => '2026-05-10 09:00:00']);
        $this->assertDatabaseHas('clients', ['full_name' => 'May Client 1', 'created_at' => '2026-05-12 09:00:00']);
        $this->assertDatabaseHas('clients', ['full_name' => 'May Client 2', 'created_at' => '2026-05-18 09:00:00']);
        Sanctum::actingAs($agent);

        $response = $this->getJson(
            '/api/reports/properties/manager-efficiency?agent_id='.$agent->id
            .'&date_from=2026-05-01&date_to=2026-05-22'
            .'&from=2026-05-22T05:49:34.000000Z&to=2026-05-01T05:49:34.000000Z'
            .'&branch_id='.$agent->branch_id
        );

        $response->assertOk();
        $response->assertJsonPath('0.agent_id', $agent->id);
        $response->assertJsonPath('0.unique_clients_count', 2);
    }

    public function test_agent_earnings_report_filters_by_agent_id_not_creator(): void
    {
        [$agent] = $this->seedClientContext(withProperty: false);

        $creator = User::create([
            'name' => 'Different Creator',
            'phone' => (string) ++$this->phoneCounter,
            'password' => bcrypt('password'),
            'role_id' => $agent->role_id,
            'branch_id' => $agent->branch_id,
            'status' => 'active',
        ]);

        Property::create([
            'title' => 'Agent owned deal',
            'type_id' => 1,
            'status_id' => 1,
            'price' => 100000,
            'currency' => 'USD',
            'offer_type' => 'sale',
            'created_by' => $creator->id,
            'agent_id' => $agent->id,
            'listing_type' => 'regular',
            'moderation_status' => 'sold',
            'created_at' => '2026-02-20 09:00:00',
            'updated_at' => '2026-03-10 09:00:00',
            'sold_at' => '2026-03-10 09:00:00',
        ]);

        Property::create([
            'title' => 'Creator owned deal',
            'type_id' => 1,
            'status_id' => 1,
            'price' => 999999,
            'currency' => 'USD',
            'offer_type' => 'sale',
            'created_by' => $agent->id,
            'agent_id' => $creator->id,
            'listing_type' => 'regular',
            'moderation_status' => 'sold',
            'created_at' => '2026-02-20 09:00:00',
            'updated_at' => '2026-03-11 09:00:00',
            'sold_at' => '2026-03-11 09:00:00',
        ]);

        Sanctum::actingAs($agent);

        $response = $this->getJson('/api/reports/agent/earnings?agent_id='.$agent->id.'&date_from=2026-03-01&date_to=2026-03-31&branch_id='.$agent->branch_id);

        $response->assertOk();
        $response->assertJsonPath('sum_price', 100000);
        $response->assertJsonPath('total_amount', 100000);
        $response->assertJsonPath('closed_count', 1);
        $response->assertJsonPath('deals_count', 1);
        $response->assertJsonPath('earnings', 3000);
        $response->assertJsonPath('sold_count', 1);
        $response->assertJsonPath('rented_count', 0);
        $response->assertJsonPath('sold_by_owner_count', 0);
    }

    public function test_agent_earnings_report_counts_primary_sale_once_without_partner_credit(): void
    {
        [$seller] = $this->seedClientContext(withProperty: false);

        $partner = User::create([
            'name' => 'Partner Shared',
            'phone' => (string) ++$this->phoneCounter,
            'password' => bcrypt('password'),
            'role_id' => $seller->role_id,
            'branch_id' => $seller->branch_id,
            'status' => 'active',
        ]);

        $property = Property::forceCreate([
            'title' => 'Shared earnings deal',
            'type_id' => 1,
            'status_id' => 1,
            'price' => 200000,
            'currency' => 'USD',
            'offer_type' => 'sale',
            'created_by' => $seller->id,
            'agent_id' => null,
            'sale_user_id' => $seller->id,
            'listing_type' => 'regular',
            'moderation_status' => 'sold',
            'created_at' => '2026-02-20 09:00:00',
            'updated_at' => '2026-03-10 09:00:00',
            'sold_at' => '2026-03-10 09:00:00',
        ]);

        DB::table('property_agent_sales')->insert([
            [
                'property_id' => $property->id,
                'agent_id' => $seller->id,
                'role' => 'main',
                'created_at' => '2026-03-10 09:05:00',
                'updated_at' => '2026-03-10 09:05:00',
            ],
            [
                'property_id' => $property->id,
                'agent_id' => $partner->id,
                'role' => 'partner',
                'created_at' => '2026-03-10 09:05:00',
                'updated_at' => '2026-03-10 09:05:00',
            ],
        ]);

        Sanctum::actingAs($seller);

        $response = $this->getJson('/api/reports/agent/earnings?agent_id='.$seller->id.'&date_from=2026-03-01&date_to=2026-03-31&branch_id='.$seller->branch_id);
        $response->assertOk();

        $response->assertJsonPath('sum_price', 200000);
        $response->assertJsonPath('total_amount', 200000);
        $response->assertJsonPath('closed_count', 1);
        $response->assertJsonPath('deals_count', 1);
        $response->assertJsonPath('sold_count', 1);
        $response->assertJsonPath('rented_count', 0);

        Sanctum::actingAs($partner);
        $partnerResponse = $this->getJson('/api/reports/agent/earnings?agent_id='.$partner->id.'&date_from=2026-03-01&date_to=2026-03-31&branch_id='.$partner->branch_id);
        $partnerResponse->assertOk()
            ->assertJsonPath('sum_price', 0)
            ->assertJsonPath('total_amount', 0)
            ->assertJsonPath('closed_count', 0)
            ->assertJsonPath('deals_count', 0)
            ->assertJsonPath('sold_count', 0)
            ->assertJsonPath('earnings', 0);
        $this->assertSame(200000.0, (float) $response->json('sum_price') + (float) $partnerResponse->json('sum_price'));
        $this->assertDatabaseCount('property_agent_sales', 2);
    }

    public function test_agent_properties_report_returns_contracts_object_and_period_aware_statuses(): void
    {
        [$agent] = $this->seedClientContext(withProperty: false);

        Property::forceCreate([
            'title' => 'Approved March',
            'type_id' => 1,
            'status_id' => 1,
            'price' => 110000,
            'currency' => 'USD',
            'offer_type' => 'sale',
            'created_by' => $agent->id,
            'agent_id' => $agent->id,
            'contract_type_id' => 2,
            'listing_type' => 'regular',
            'moderation_status' => 'approved',
            'created_at' => '2026-03-05 09:00:00',
            'updated_at' => '2026-03-05 09:00:00',
        ]);

        Property::forceCreate([
            'title' => 'Sold by sold_at in March',
            'type_id' => 1,
            'status_id' => 1,
            'price' => 120000,
            'currency' => 'USD',
            'offer_type' => 'sale',
            'created_by' => $agent->id,
            'agent_id' => $agent->id,
            'contract_type_id' => 3,
            'listing_type' => 'regular',
            'moderation_status' => 'sold',
            'created_at' => '2026-02-05 09:00:00',
            'updated_at' => '2026-03-20 09:00:00',
            'sold_at' => '2026-03-20 09:00:00',
        ]);

        Property::forceCreate([
            'title' => 'Deleted March',
            'type_id' => 1,
            'status_id' => 1,
            'price' => 130000,
            'currency' => 'USD',
            'offer_type' => 'sale',
            'created_by' => $agent->id,
            'agent_id' => $agent->id,
            'contract_type_id' => 1,
            'listing_type' => 'regular',
            'moderation_status' => 'deleted',
            'created_at' => '2026-03-08 09:00:00',
            'updated_at' => '2026-03-08 09:00:00',
        ]);

        Property::forceCreate([
            'title' => 'Sold outside sold_at period',
            'type_id' => 1,
            'status_id' => 1,
            'price' => 140000,
            'currency' => 'USD',
            'offer_type' => 'sale',
            'created_by' => $agent->id,
            'agent_id' => $agent->id,
            'contract_type_id' => 1,
            'listing_type' => 'regular',
            'moderation_status' => 'sold',
            'created_at' => '2026-03-09 09:00:00',
            'updated_at' => '2026-04-02 09:00:00',
            'sold_at' => '2026-04-02 09:00:00',
        ]);

        Sanctum::actingAs($agent);

        $single = $this->getJson('/api/reports/agents/'.$agent->id.'/properties?from=2026-03-01&to=2026-03-31');
        $single->assertOk();
        $single->assertJsonPath('summary.by_status.approved', 1);
        $single->assertJsonPath('summary.by_status.sold', 1);
        $single->assertJsonMissingPath('summary.by_status.deleted');
        $single->assertJsonPath('summary.contracts.exclusive', 1);
        $single->assertJsonPath('summary.contracts.none', 1);

        $list = $this->getJson('/api/reports/agents/properties?from=2026-03-01&to=2026-03-31&agent_id='.$agent->id);
        $list->assertOk();
        $list->assertJsonPath('0.summary.by_status.approved', 1);
        $list->assertJsonPath('0.summary.by_status.sold', 1);
        $list->assertJsonMissingPath('0.summary.by_status.deleted');
        $list->assertJsonPath('0.summary.contracts.exclusive', 1);
        $list->assertJsonPath('0.summary.contracts.none', 1);
    }

    public function test_report_blocks_use_the_same_event_aware_period(): void
    {
        [$agent] = $this->seedClientContext(withProperty: false);
        $otherCreator = User::create([
            'name' => 'Other report creator',
            'phone' => (string) ++$this->phoneCounter,
            'password' => bcrypt('password'),
            'role_id' => $agent->role_id,
            'branch_id' => $agent->branch_id,
            'status' => 'active',
        ]);

        $base = [
            'type_id' => 1,
            'status_id' => 1,
            'price' => 100000,
            'currency' => 'USD',
            'offer_type' => 'sale',
            'created_by' => $agent->id,
            'agent_id' => $agent->id,
            'listing_type' => 'regular',
            'rooms' => 2,
        ];

        $openProperty = Property::forceCreate(array_merge($base, [
            'title' => 'Open in period',
            'moderation_status' => 'approved',
            'created_at' => '2026-03-05 09:00:00',
            'updated_at' => '2026-03-05 09:00:00',
        ]));

        DB::table('bookings')->insert([
            'property_id' => $openProperty->id,
            'agent_id' => $agent->id,
            'start_time' => '2026-03-31 18:00:00',
            'end_time' => '2026-03-31 19:00:00',
            'status' => 'completed',
            'created_at' => '2026-03-31 18:00:00',
            'updated_at' => '2026-03-31 19:00:00',
        ]);

        Property::forceCreate(array_merge($base, [
            'title' => 'Sold in period',
            'moderation_status' => 'sold',
            'created_by' => $otherCreator->id,
            'agent_id' => $otherCreator->id,
            'sale_user_id' => $agent->id,
            'created_at' => '2026-02-05 09:00:00',
            'updated_at' => '2026-03-15 09:00:00',
            'sold_at' => '2026-03-15 09:00:00',
        ]));

        Property::forceCreate(array_merge($base, [
            'title' => 'Deposit in period',
            'moderation_status' => 'deposit',
            'created_at' => '2026-02-06 09:00:00',
            'updated_at' => '2026-03-16 09:00:00',
            'deposit_received_at' => '2026-03-16 09:00:00',
        ]));

        Property::forceCreate(array_merge($base, [
            'title' => 'Created in period but sold later',
            'moderation_status' => 'sold',
            'sale_user_id' => $agent->id,
            'created_at' => '2026-03-07 09:00:00',
            'updated_at' => '2026-04-02 09:00:00',
            'sold_at' => '2026-04-02 09:00:00',
        ]));

        Sanctum::actingAs($agent);
        $query = '?date_from=2026-03-01&date_to=2026-03-31&branch_id='.$agent->branch_id;

        $summary = $this->getJson('/api/reports/properties/summary'.$query);
        $summary->assertOk()
            ->assertJsonPath('total', 3)
            ->assertJsonPath('published_sale', 1)
            ->assertJsonPath('by_status.0.moderation_status', 'deposit')
            ->assertJsonPath('by_status.0.cnt', 1)
            ->assertJsonPath('sold_status.0.moderation_status', 'sold')
            ->assertJsonPath('sold_status.0.cnt', 1);

        $sellerSummary = $this->getJson('/api/reports/properties/summary'.$query.'&agent_id='.$agent->id);
        $sellerSummary->assertOk()->assertJsonPath('total', 3)->assertJsonPath('sold_status.0.cnt', 1);

        $soldOnly = $this->getJson('/api/reports/properties/summary'.$query.'&moderation_status=sold');
        $soldOnly->assertOk()->assertJsonPath('total', 1)->assertJsonPath('sold_status.0.cnt', 1);

        $rentOnly = $this->getJson('/api/reports/properties/summary'.$query.'&offer_type=rent');
        $rentOnly->assertOk()->assertJsonPath('total', 0);

        $rooms = $this->getJson('/api/reports/properties/rooms-hist'.$query);
        $rooms->assertOk()->assertJsonPath('0.rooms', 2)->assertJsonPath('0.cnt', 3);

        $manager = $this->getJson('/api/reports/properties/manager-efficiency'.$query);
        $manager->assertOk()
            ->assertJsonPath('0.agent_id', $agent->id)
            ->assertJsonPath('0.total', 3)
            ->assertJsonPath('0.approved', 1)
            ->assertJsonPath('0.sold', 1);

        $soldManager = $this->getJson('/api/reports/properties/manager-efficiency'.$query.'&moderation_status=sold');
        $soldManager->assertOk()
            ->assertJsonPath('0.agent_id', $agent->id)
            ->assertJsonPath('0.total', 1)
            ->assertJsonPath('0.sold', 1);

        $agentReport = $this->getJson('/api/reports/agents/'.$agent->id.'/properties'.$query);
        $agentReport->assertOk()
            ->assertJsonPath('summary.total_properties', 3)
            ->assertJsonPath('summary.total_shows', 1);

        $soldAgentReport = $this->getJson('/api/reports/agents/'.$agent->id.'/properties'.$query.'&moderation_status=sold');
        $soldAgentReport->assertOk()
            ->assertJsonPath('summary.total_properties', 1)
            ->assertJsonPath('summary.by_status.sold', 1);
    }

    public function test_marketing_cannot_access_agent_reports(): void
    {
        [$agent] = $this->seedClientContext();

        $marketingRole = Role::create(['name' => 'Marketing', 'slug' => 'marketing']);
        $marketing = User::create([
            'name' => 'Marketing A',
            'phone' => (string) ++$this->phoneCounter,
            'password' => bcrypt('password'),
            'role_id' => $marketingRole->id,
            'branch_id' => $agent->branch_id,
            'status' => 'active',
        ]);

        Sanctum::actingAs($marketing);

        $this->getJson('/api/reports/agent/clients?agent_id=' . $agent->id)->assertForbidden();
        $this->getJson('/api/bookings/agents-report?agent_id=' . $agent->id)->assertForbidden();
    }

    public function test_agents_report_enforces_and_applies_branch_filter_for_rop_and_admin_roles(): void
    {
        $ctx = $this->seedReportBranchScopeContext();

        Sanctum::actingAs($ctx['users']['rop']);

        $valid = $this->getJson('/api/bookings/agents-report?branch_id=' . $ctx['branches']['a']->id);
        $valid->assertOk();
        $validRows = collect($valid->json());
        $this->assertSame(1, $validRows->count());
        $this->assertSame($ctx['users']['agentA']->id, (int) $validRows->first()['agent_id']);

        $this->getJson('/api/bookings/agents-report?branch_id=' . $ctx['branches']['b']->id)
            ->assertStatus(403)
            ->assertJsonPath('code', 'RBAC_GROUP_SCOPE_VIOLATION');

        $fallback = $this->getJson('/api/bookings/agents-report');
        $fallback->assertOk();
        $fallbackRows = collect($fallback->json());
        $this->assertSame(1, $fallbackRows->count());
        $this->assertSame($ctx['users']['agentA']->id, (int) $fallbackRows->first()['agent_id']);

        Sanctum::actingAs($ctx['users']['admin']);
        $admin = $this->getJson('/api/bookings/agents-report?branch_id=' . $ctx['branches']['b']->id);
        $admin->assertOk();
        $adminRows = collect($admin->json());
        $this->assertSame(1, $adminRows->count());
        $this->assertSame($ctx['users']['agentB']->id, (int) $adminRows->first()['agent_id']);

        Sanctum::actingAs($ctx['users']['superadmin']);
        $superadmin = $this->getJson('/api/bookings/agents-report?branch_id=' . $ctx['branches']['b']->id);
        $superadmin->assertOk();
        $superadminRows = collect($superadmin->json());
        $this->assertSame(1, $superadminRows->count());
        $this->assertSame($ctx['users']['agentB']->id, (int) $superadminRows->first()['agent_id']);
    }

    public static function bookingDurationCases(): array
    {
        return [
            'zero' => ['2026-03-10 10:00:00', '2026-03-10 10:00:00', 0],
            'partial minute' => ['2026-03-10 10:00:00', '2026-03-10 10:00:59', 0],
            'exact minute' => ['2026-03-10 10:00:00', '2026-03-10 10:01:00', 1],
            'truncate partial minute' => ['2026-03-10 10:00:00', '2026-03-10 10:01:59', 1],
            'different seconds' => ['2026-03-10 10:00:59', '2026-03-10 10:01:58', 0],
            'cross midnight' => ['2026-03-10 23:50:00', '2026-03-11 00:20:59', 30],
            'more than a day' => ['2026-03-10 10:00:00', '2026-03-11 11:01:00', 1501],
        ];
    }

    #[DataProvider('bookingDurationCases')]
    public function test_agents_report_sums_whole_minutes_per_booking(string $start, string $end, int $minutes): void
    {
        [$agent, $client, $property] = $this->seedClientContext();
        Sanctum::actingAs($agent);
        // Two rows distinguish truncating each duration from rounding their sum.
        foreach (range(1, 2) as $_) {
            DB::table('bookings')->insert([
                'property_id' => $property->id, 'agent_id' => $agent->id, 'crm_client_id' => $client->id,
                'start_time' => $start, 'end_time' => $end, 'status' => 'confirmed',
            ]);
        }
        $this->getJson('/api/bookings/agents-report')->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.agent_id', $agent->id)
            ->assertJsonPath('0.shows_count', 2)
            ->assertJsonPath('0.total_minutes', $minutes * 2)
            ->assertJsonPath('0.unique_clients', 1)
            ->assertJsonPath('0.unique_properties', 1);
    }

    public function test_manager_efficiency_preserves_group_history_after_employee_transfer_without_profile_leak(): void
    {
        $ctx = $this->seedReportBranchScopeContext();
        $agent = $ctx['users']['agentA'];
        Sanctum::actingAs($ctx['users']['rop']);
        $url = '/api/reports/properties/manager-efficiency?date_from=2026-03-01&date_to=2026-03-31';
        $before = collect($this->getJson($url)->assertOk()->json())->firstWhere('agent_id', $agent->id);
        $this->assertNotNull($before);
        DB::table('users')->where('id', $agent->id)->update(['branch_id' => $ctx['branches']['b']->id, 'branch_group_id' => $ctx['users']['agentB']->branch_group_id, 'role_id' => $ctx['users']['admin']->role_id, 'email' => 'private-moved@example.test']);
        $response = $this->getJson($url)->assertOk()->assertDontSee('private-moved@example.test');
        $after = collect($response->json())->firstWhere('agent_id', $agent->id);
        $this->assertNotNull($after);
        $this->assertSame($before['total'], $after['total']);
        $this->assertSame($before['sold'], $after['sold']);
        $this->assertSame($before['name'], $after['name']);
        $this->assertNull($after['email']);
    }

    public function test_manager_efficiency_enforces_branch_filter_for_branch_director_and_rop_with_fallback(): void
    {
        $ctx = $this->seedReportBranchScopeContext();

        Sanctum::actingAs($ctx['users']['director']);

        $valid = $this->getJson('/api/reports/properties/manager-efficiency?date_from=2026-03-01&date_to=2026-03-31&branch_id=' . $ctx['branches']['a']->id);
        $valid->assertOk();
        $validRows = collect($valid->json());
        $this->assertTrue($validRows->contains(fn (array $row) => (int) ($row['agent_id'] ?? 0) === $ctx['users']['agentA']->id));
        $this->assertFalse($validRows->contains(fn (array $row) => (int) ($row['agent_id'] ?? 0) === $ctx['users']['agentB']->id));

        $this->getJson('/api/reports/properties/manager-efficiency?date_from=2026-03-01&date_to=2026-03-31&branch_id=' . $ctx['branches']['b']->id)
            ->assertStatus(403)
            ->assertJsonPath('code', 'RBAC_BRANCH_SCOPE_VIOLATION');

        $directorFallback = $this->getJson('/api/reports/properties/manager-efficiency?date_from=2026-03-01&date_to=2026-03-31');
        $directorFallback->assertOk();
        $directorFallbackRows = collect($directorFallback->json());
        $this->assertTrue($directorFallbackRows->contains(fn (array $row) => (int) ($row['agent_id'] ?? 0) === $ctx['users']['agentA']->id));
        $this->assertFalse($directorFallbackRows->contains(fn (array $row) => (int) ($row['agent_id'] ?? 0) === $ctx['users']['agentB']->id));

        Sanctum::actingAs($ctx['users']['rop']);
        $this->getJson('/api/reports/properties/manager-efficiency?date_from=2026-03-01&date_to=2026-03-31&branch_id=' . $ctx['branches']['b']->id)
            ->assertStatus(403)
            ->assertJsonPath('code', 'RBAC_GROUP_SCOPE_VIOLATION');

        $fallback = $this->getJson('/api/reports/properties/manager-efficiency?date_from=2026-03-01&date_to=2026-03-31');
        $fallback->assertOk();
        $fallbackRows = collect($fallback->json());
        $this->assertTrue($fallbackRows->contains(fn (array $row) => (int) ($row['agent_id'] ?? 0) === $ctx['users']['agentA']->id));
        $this->assertFalse($fallbackRows->contains(fn (array $row) => (int) ($row['agent_id'] ?? 0) === $ctx['users']['agentB']->id));

        Sanctum::actingAs($ctx['users']['admin']);
        $admin = $this->getJson('/api/reports/properties/manager-efficiency?date_from=2026-03-01&date_to=2026-03-31&branch_id=' . $ctx['branches']['b']->id);
        $admin->assertOk();
        $adminRows = collect($admin->json());
        $this->assertTrue($adminRows->contains(fn (array $row) => (int) ($row['agent_id'] ?? 0) === $ctx['users']['agentB']->id));

        Sanctum::actingAs($ctx['users']['superadmin']);
        $superadmin = $this->getJson('/api/reports/properties/manager-efficiency?date_from=2026-03-01&date_to=2026-03-31&branch_id=' . $ctx['branches']['b']->id);
        $superadmin->assertOk();
        $superadminRows = collect($superadmin->json());
        $this->assertTrue($superadminRows->contains(fn (array $row) => (int) ($row['agent_id'] ?? 0) === $ctx['users']['agentB']->id));
    }

    public function test_reports_count_booking_authors_even_without_properties_in_period(): void
    {
        $ctx = $this->seedReportBranchScopeContext();
        $a = $ctx['users']['agentA'];
        $b = $ctx['users']['agentB'];
        (require database_path('migrations/2026_10_15_180000_add_created_by_to_bookings.php'))->up();
        // A created a show on B's old listing, assigned to B. B created another on A's listing.
        DB::table('properties')->update(['created_at' => '2026-02-01 10:00:00']);
        DB::table('bookings')->where('agent_id', $a->id)->update([
            'created_by' => $b->id, 'start_time' => '2026-03-12 10:00:00',
        ]);
        DB::table('bookings')->where('agent_id', $b->id)->update([
            'created_by' => $a->id, 'start_time' => '2026-02-28 19:00:00',
        ]);
        Sanctum::actingAs($ctx['users']['admin']);
        $period = '?date_from=2026-03-01&date_to=2026-03-31';
        $this->getJson('/api/reports/agents/'.$a->id.'/properties'.$period)->assertOk()
            ->assertJsonPath('summary.total_properties', 0)->assertJsonPath('summary.total_shows', 1);
        $list = $this->getJson('/api/reports/agents/properties'.$period)->assertOk()->json();
        $this->assertSame(1, collect($list)->firstWhere('agent_id', $a->id)['summary']['total_shows']);
        $this->assertSame(1, collect($list)->firstWhere('agent_id', $b->id)['summary']['total_shows']);
        $this->getJson('/api/reports/agent/shows'.$period.'&agent_id='.$a->id)->assertOk()
            ->assertJsonPath('shows_count', 1);
        $this->getJson('/api/bookings'.$period.'&attribution=author&agent_id='.$a->id)->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.created_by', $a->id);
        $report = $this->getJson('/api/bookings/agents-report'.$period.'&agent_id='.$a->id)->assertOk()->json();
        $this->assertSame(1, $report[0]['shows_count']);
        $this->assertSame($a->id, $report[0]['agent_id']);
    }

    public function test_legacy_reports_share_the_inventory_inactive_filter_and_booking_author(): void
    {
        $ctx = $this->seedReportBranchScopeContext();
        $active = $ctx['users']['agentA'];
        $former = $ctx['users']['agentB'];
        $former->update(['status' => 'inactive']);
        (require database_path('migrations/2026_10_15_180000_add_created_by_to_bookings.php'))->up();
        DB::table('bookings')->where('agent_id', $former->id)->update(['created_by' => $active->id]);
        DB::table('bookings')->where('agent_id', $active->id)->update(['created_by' => $former->id]);
        $period = '?date_from=2026-03-01&date_to=2026-03-31';

        foreach (['admin', 'superadmin'] as $role) {
            Sanctum::actingAs($ctx['users'][$role]);
            foreach (['' => 1, '&include_inactive=0' => 1, '&include_inactive=1' => 2] as $filter => $expected) {
                $rows = $this->getJson('/api/reports/agents/properties'.$period.$filter)->assertOk()->json();
                $this->assertSame($expected, (int) collect($rows)->sum('summary.total_properties'));
                $this->assertSame($expected, (int) collect($rows)->sum('summary.total_shows'));
                $this->getJson('/api/reports/properties/summary'.$period.$filter)->assertOk()->assertJsonPath('total', $expected);
                $this->getJson('/api/reports/agent/shows'.$period.$filter)->assertOk()->assertJsonPath('shows_count', $expected);
                $this->getJson('/api/reports/agents/'.$former->id.'/properties'.$period.$filter)->assertOk()
                    ->assertJsonPath('summary.total_properties', $expected - 1)->assertJsonPath('summary.total_shows', $expected - 1);
            }
        }

        // A former author's closed property belongs to its active primary seller.
        DB::table('properties')->where('created_by', $former->id)->update([
            'moderation_status' => 'sold', 'sale_user_id' => $active->id, 'sold_at' => '2026-03-15 10:00:00',
        ]);
        $rows = $this->getJson('/api/reports/agents/properties'.$period)->assertOk()->json();
        $this->assertSame(2, (int) collect($rows)->sum('summary.total_properties'));
        $this->getJson('/api/reports/properties/summary'.$period)->assertOk()->assertJsonPath('total', 2);
    }

    public function test_legacy_report_inactive_filter_preserves_validation_and_permission_errors(): void
    {
        $ctx = $this->seedReportBranchScopeContext();
        Sanctum::actingAs($ctx['users']['superadmin']);
        foreach (['/api/reports/agents/properties', '/api/reports/agent/shows'] as $url) {
            $this->getJson($url.'?include_inactive=invalid')->assertUnprocessable()->assertJsonStructure(['details' => ['errors' => ['include_inactive']]]);
        }
        Schema::table('roles', fn (Blueprint $table) => $table->json('permissions')->nullable());
        $role = $ctx['users']['rop']->role;
        $role->forceFill(['permissions' => ['property_reports.view', 'property_reports.scope.all']])->save();
        Sanctum::actingAs($ctx['users']['rop']->fresh());
        foreach (['/api/reports/agents/properties', '/api/reports/agent/shows'] as $url) {
            $this->getJson($url.'?include_inactive=1')->assertForbidden();
        }
    }

    public function test_booking_author_migration_restores_audited_creator_and_keeps_legacy_agent(): void
    {
        $ctx = $this->seedReportBranchScopeContext();
        $a = $ctx['users']['agentA'];
        $b = $ctx['users']['agentB'];
        $bookingId = DB::table('bookings')->where('agent_id', $a->id)->value('id');
        DB::table('crm_audit_logs')->insert([
            'auditable_type' => 'App\\Models\\Client', 'auditable_id' => 1,
            'actor_id' => $b->id, 'event' => 'booking_created',
            'context' => json_encode(['booking_id' => $bookingId]),
        ]);
        (require database_path('migrations/2026_10_15_180000_add_created_by_to_bookings.php'))->up();
        $this->assertDatabaseHas('bookings', ['id' => $bookingId, 'created_by' => $b->id]);
        $this->assertDatabaseHas('bookings', ['agent_id' => $b->id, 'created_by' => $b->id]);
    }

    public function test_booking_author_is_authenticated_creator_and_survives_reassignment(): void
    {
        $ctx = $this->seedReportBranchScopeContext();
        (require database_path('migrations/2026_10_15_180000_add_created_by_to_bookings.php'))->up();
        $a = $ctx['users']['agentA'];
        $b = $ctx['users']['agentB'];
        $b->update(['branch_id' => $a->branch_id, 'branch_group_id' => $a->branch_group_id]);
        Sanctum::actingAs($a);
        $booking = \App\Models\Booking::create([
            'property_id' => Property::firstOrFail()->id, 'agent_id' => $b->id,
            'created_by' => $b->id, 'start_time' => '2026-03-12 10:00:00', 'end_time' => '2026-03-12 11:00:00',
        ]);
        $this->assertSame($a->id, (int) $booking->fresh()->created_by);
        Sanctum::actingAs($ctx['users']['admin']);
        $booking->update(['agent_id' => $a->id, 'created_by' => $b->id]);
        $this->assertSame($a->id, (int) $booking->fresh()->created_by);
    }

    public static function reportSellerFallbackCases(): array
    {
        return [
            'new seller overrides legacy seller' => [true, 'seller', 'creator', 'creator'],
            'null new seller falls back to legacy seller' => [true, null, 'seller', 'creator'],
            'zero new seller falls back to legacy seller' => [true, 0, 'seller', 'creator'],
            'legacy seller falls back to assigned agent' => [false, null, null, 'seller'],
            'zero legacy seller falls back to assigned agent' => [false, null, 0, 'seller'],
            'missing sellers fall back to author' => [false, null, null, null],
        ];
    }

    #[DataProvider('reportSellerFallbackCases')]
    public function test_property_reports_use_the_same_primary_seller_for_filters_totals_and_details(
        bool $newSellerColumn, string|int|null $saleAgent, string|int|null $saleUser, ?string $assignedAgent
    ): void {
        [$creator] = $this->seedClientContext(withProperty: false);
        $seller = User::create(['name' => 'Primary seller', 'phone' => (string) ++$this->phoneCounter,
            'role_id' => $creator->role_id, 'branch_id' => $creator->branch_id, 'status' => 'active']);
        if ($newSellerColumn) {
            Schema::table('properties', fn (Blueprint $table) => $table->unsignedBigInteger('sale_agent_id')->nullable());
        }
        $resolve = fn ($value) => match ($value) {
            'creator' => $creator->id, 'seller' => $seller->id, default => $value,
        };
        $expected = $assignedAgent === null && $saleUser === null && $saleAgent === null ? $creator : $seller;
        $propertyId = DB::table('properties')->insertGetId([
            'title' => 'Primary seller regression', 'created_by' => $creator->id,
            'agent_id' => $resolve($assignedAgent), 'sale_user_id' => $resolve($saleUser),
            ...$newSellerColumn ? ['sale_agent_id' => $resolve($saleAgent)] : [],
            'moderation_status' => 'sold', 'price' => 100, 'offer_type' => 'sale',
            'created_at' => '2026-02-10 10:00:00', 'sold_at' => '2026-03-10 10:00:00',
            'updated_at' => '2026-03-10 10:00:00',
        ]);
        Sanctum::actingAs($creator);
        $period = '?date_from=2026-03-01&date_to=2026-03-31';
        $filter = '&agent_id='.$expected->id;
        $manager = $this->getJson('/api/reports/properties/manager-efficiency'.$period.$filter)->assertOk()->json();
        $this->assertSame(1, collect($manager)->firstWhere('agent_id', $expected->id)['sold']);
        $this->getJson('/api/reports/properties/monthly-comparison?month=2026-03'.$filter)->assertOk()
            ->assertJsonPath('current_month.kpi.sold_by_agent_total', 1)
            ->assertJsonPath('current_month.leaders.by_sold_agent.0.agent_id', $expected->id);
        $this->getJson('/api/reports/agents/'.$expected->id.'/properties'.$period)->assertOk()
            ->assertJsonPath('summary.total_properties', 1)->assertJsonPath('properties.0.id', $propertyId);
        $aggregate = $this->getJson('/api/reports/agents/properties'.$period)->assertOk()->json();
        $this->assertSame(1, collect($aggregate)->firstWhere('agent_id', $expected->id)['summary']['total_properties']);
        $this->getJson('/api/reports/properties/agents-leaderboard'.$period.$filter)->assertOk()
            ->assertJsonPath('0.sales_user_id', $expected->id)->assertJsonPath('0.sold_count', 1);
        $this->getJson('/api/reports/agent/earnings'.$period.$filter)->assertOk()
            ->assertJsonPath('sold_count', 1)->assertJsonPath('earnings', 3);
    }

    public function test_owner_sales_are_visible_in_monthly_reports_but_do_not_earn_agency_commission(): void
    {
        [$agent] = $this->seedClientContext(withProperty: false);
        DB::table('properties')->insert([
            'title' => 'Owner sold independently', 'created_by' => $agent->id, 'agent_id' => $agent->id,
            'sale_user_id' => $agent->id, 'moderation_status' => 'sold_by_owner', 'offer_type' => 'sale',
            'price' => 100, 'created_at' => '2026-02-10 10:00:00', 'sold_at' => '2026-03-10 10:00:00',
            'updated_at' => '2026-03-10 10:00:00',
        ]);
        Sanctum::actingAs($agent);
        $this->getJson('/api/reports/properties/monthly-comparison?month=2026-03')->assertOk()
            ->assertJsonPath('current_month.kpi.sold_by_owner_total', 1)
            ->assertJsonPath('current_month.kpi.closed_total', 1)
            ->assertJsonPath('current_month.kpi.sold_by_agent_total', 0);
        $this->getJson('/api/reports/agent/earnings?date_from=2026-03-01&date_to=2026-03-31')->assertOk()
            ->assertJsonPath('closed_count', 0)->assertJsonPath('sold_by_owner_count', 0)
            ->assertJsonPath('sum_price', 0)->assertJsonPath('earnings', 0);
    }

    public function test_report_client_registration_counts_author_once_with_legacy_responsible_fallback(): void
    {
        [$author, $client] = $this->seedClientContext(withProperty: false);
        $responsible = User::create(['name' => 'Responsible agent', 'phone' => (string) ++$this->phoneCounter,
            'role_id' => $author->role_id, 'branch_id' => $author->branch_id, 'status' => 'active']);
        DB::table('clients')->where('id', $client->id)->update([
            'responsible_agent_id' => $responsible->id, 'created_at' => '2026-03-10 10:00:00',
        ]);
        DB::table('clients')->insert([
            'full_name' => 'Legacy registration', 'created_by' => null, 'responsible_agent_id' => $responsible->id,
            'branch_id' => $author->branch_id, 'created_at' => '2026-03-10 10:00:00',
        ]);
        Sanctum::actingAs($author);
        $period = '?date_from=2026-03-01&date_to=2026-03-31';
        $rows = collect($this->getJson('/api/reports/properties/manager-efficiency'.$period)->assertOk()->json());
        $this->assertSame(2, $rows->sum('unique_clients_count'));
        $this->assertSame(1, $rows->firstWhere('agent_id', $author->id)['unique_clients_count']);
        $this->assertSame(1, $rows->firstWhere('agent_id', $responsible->id)['unique_clients_count']);
        $this->getJson('/api/reports/properties/manager-efficiency'.$period.'&agent_id='.$responsible->id)->assertOk()
            ->assertJsonCount(1)->assertJsonPath('0.unique_clients_count', 1);
    }

    public function test_undated_sales_are_identified_in_all_time_report_without_inventing_a_period(): void
    {
        [$agent] = $this->seedClientContext(withProperty: false);
        DB::table('properties')->insert([
            'title' => 'Undated legacy sale', 'created_by' => $agent->id, 'agent_id' => $agent->id,
            'sale_user_id' => $agent->id, 'moderation_status' => 'sold', 'price' => 100,
            'created_at' => '2026-03-10 10:00:00', 'sold_at' => null,
        ]);
        Sanctum::actingAs($agent);
        $this->getJson('/api/reports/properties/manager-efficiency?agent_id='.$agent->id)->assertOk()
            ->assertJsonPath('0.sold', 1)->assertJsonPath('0.undated_sales_count', 1);
        $rows = $this->getJson('/api/reports/properties/manager-efficiency?agent_id='.$agent->id
            .'&date_from=2026-03-01&date_to=2026-03-31')->assertOk()->json();
        $this->assertSame(0, collect($rows)->sum('sold'));
        $this->assertDatabaseHas('properties', ['title' => 'Undated legacy sale', 'sold_at' => null]);
    }

    public function test_explicit_sales_branch_filter_uses_seller_without_widening_branch_access(): void
    {
        [$creator] = $this->seedClientContext(withProperty: false);
        $sellerBranch = Branch::create(['name' => 'Seller branch']);
        $seller = User::create(['name' => 'Other branch seller', 'phone' => (string) ++$this->phoneCounter,
            'role_id' => $creator->role_id, 'branch_id' => $sellerBranch->id, 'status' => 'active']);
        $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
        $directorRole = Role::create(['name' => 'Director', 'slug' => 'branch_director']);
        $admin = User::create(['name' => 'Admin', 'phone' => (string) ++$this->phoneCounter,
            'role_id' => $adminRole->id, 'branch_id' => $creator->branch_id, 'status' => 'active']);
        $director = User::create(['name' => 'Director', 'phone' => (string) ++$this->phoneCounter,
            'role_id' => $directorRole->id, 'branch_id' => $sellerBranch->id, 'status' => 'active']);
        DB::table('properties')->insert([
            'title' => 'Cross branch sale', 'created_by' => $creator->id, 'agent_id' => $creator->id,
            'branch_id' => $creator->branch_id, 'sale_user_id' => $seller->id, 'moderation_status' => 'sold',
            'price' => 100, 'created_at' => '2026-02-10 10:00:00', 'sold_at' => '2026-03-10 10:00:00',
        ]);
        $query = '?date_from=2026-03-01&date_to=2026-03-31&branch_id='.$sellerBranch->id;
        Sanctum::actingAs($admin);
        $this->getJson('/api/reports/properties/manager-efficiency'.$query)->assertOk()
            ->assertJsonCount(1)->assertJsonPath('0.agent_id', $seller->id)->assertJsonPath('0.sold', 1);
        $this->getJson('/api/reports/properties/monthly-comparison?month=2026-03&branch_id='.$sellerBranch->id)->assertOk()
            ->assertJsonPath('current_month.kpi.sold_by_agent_total', 1);
        Sanctum::actingAs($director);
        $rows = $this->getJson('/api/reports/properties/manager-efficiency'.$query)->assertOk()->json();
        $this->assertSame(0, collect($rows)->sum('sold'));
    }

    public function test_legacy_objects_without_author_use_assigned_agent_consistently(): void
    {
        [$agent] = $this->seedClientContext(withProperty: false);
        foreach ([null, 0] as $author) {
            DB::table('properties')->insert([
                'title' => 'Legacy object without author', 'created_by' => $author, 'agent_id' => $agent->id,
                'moderation_status' => 'approved', 'price' => 100, 'offer_type' => 'sale',
                'created_at' => '2026-03-10 10:00:00',
            ]);
        }
        Sanctum::actingAs($agent);
        $period = '?date_from=2026-03-01&date_to=2026-03-31';
        $this->getJson('/api/reports/properties/manager-efficiency'.$period.'&agent_id='.$agent->id)->assertOk()
            ->assertJsonCount(1)->assertJsonPath('0.total', 2)->assertJsonPath('0.approved', 2);
        $this->getJson('/api/reports/properties/monthly-comparison?month=2026-03&agent_id='.$agent->id)->assertOk()
            ->assertJsonPath('current_month.kpi.added_total', 2)
            ->assertJsonPath('current_month.leaders.by_added.0.agent_id', $agent->id);
        $this->getJson('/api/reports/agents/'.$agent->id.'/properties'.$period)->assertOk()
            ->assertJsonPath('summary.total_properties', 2);
        $this->getJson('/api/reports/agents/properties'.$period)->assertOk()
            ->assertJsonCount(1)->assertJsonPath('0.agent_id', $agent->id)->assertJsonPath('0.summary.total_properties', 2);
    }

    private function seedClientContext(bool $withProperty = true): array
    {
        $branch = Branch::create(['name' => 'Branch A']);
        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);
        $agent = User::create([
            'name' => 'Agent A',
            'phone' => (string) ++$this->phoneCounter,
            'password' => bcrypt('password'),
            'role_id' => $agentRole->id,
            'branch_id' => $branch->id,
            'status' => 'active',
        ]);

        $client = Client::create([
            'full_name' => 'Visible Client',
            'phone' => '+992 90 555 0001',
            'phone_normalized' => '992905550001',
            'branch_id' => $branch->id,
            'created_by' => $agent->id,
            'responsible_agent_id' => $agent->id,
            'client_type_id' => 1,
            'contact_kind' => Client::CONTACT_KIND_BUYER,
            'status' => 'active',
        ]);

        DB::table('property_types')->insert([
            'id' => 1,
            'name' => 'Apartment',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('property_statuses')->insert([
            'id' => 1,
            'name' => 'New',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $property = null;
        if ($withProperty) {
            $property = Property::create([
                'title' => 'Test Property',
                'type_id' => 1,
                'status_id' => 1,
                'price' => 100000,
                'currency' => 'USD',
                'offer_type' => 'sale',
                'created_by' => $agent->id,
                'agent_id' => $agent->id,
                'listing_type' => 'regular',
                'moderation_status' => 'approved',
            ]);
        }

        return [$agent, $client, $property];
    }

    private function seedReportBranchScopeContext(): array
    {
        $roles = [
            'agent' => Role::create(['name' => 'Agent', 'slug' => 'agent']),
            'rop' => Role::create(['name' => 'ROP', 'slug' => 'rop']),
            'branch_director' => Role::create(['name' => 'Branch Director', 'slug' => 'branch_director']),
            'admin' => Role::create(['name' => 'Admin', 'slug' => 'admin']),
            'superadmin' => Role::create(['name' => 'Superadmin', 'slug' => 'superadmin']),
        ];

        DB::table('property_types')->insert([
            'id' => 1,
            'name' => 'Apartment',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('property_statuses')->insert([
            'id' => 1,
            'name' => 'New',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $branchA = Branch::create(['name' => 'Branch A']);
        $branchB = Branch::create(['name' => 'Branch B']);

        $rop = User::create([
            'name' => 'ROP A',
            'phone' => (string) ++$this->phoneCounter,
            'password' => bcrypt('password'),
            'role_id' => $roles['rop']->id,
            'branch_id' => $branchA->id,
            'status' => 'active',
        ]);
        $director = User::create([
            'name' => 'Director A',
            'phone' => (string) ++$this->phoneCounter,
            'password' => bcrypt('password'),
            'role_id' => $roles['branch_director']->id,
            'branch_id' => $branchA->id,
            'status' => 'active',
        ]);
        $admin = User::create([
            'name' => 'Admin A',
            'phone' => (string) ++$this->phoneCounter,
            'password' => bcrypt('password'),
            'role_id' => $roles['admin']->id,
            'branch_id' => $branchA->id,
            'status' => 'active',
        ]);
        $superadmin = User::create([
            'name' => 'Superadmin A',
            'phone' => (string) ++$this->phoneCounter,
            'password' => bcrypt('password'),
            'role_id' => $roles['superadmin']->id,
            'branch_id' => $branchA->id,
            'status' => 'active',
        ]);

        $agentA = User::create([
            'name' => 'Agent A',
            'phone' => (string) ++$this->phoneCounter,
            'password' => bcrypt('password'),
            'role_id' => $roles['agent']->id,
            'branch_id' => $branchA->id,
            'status' => 'active',
        ]);
        $agentB = User::create([
            'name' => 'Agent B',
            'phone' => (string) ++$this->phoneCounter,
            'password' => bcrypt('password'),
            'role_id' => $roles['agent']->id,
            'branch_id' => $branchB->id,
            'status' => 'active',
        ]);

        $groupA = \App\Models\BranchGroup::create(['branch_id' => $branchA->id, 'name' => 'A']);
        $groupB = \App\Models\BranchGroup::create(['branch_id' => $branchB->id, 'name' => 'B']);
        $agentA->update(['branch_group_id' => $groupA->id]);
        $agentB->update(['branch_group_id' => $groupB->id]);
        $rop->supervisedGroups()->attach($groupA->id);

        $propertyA = Property::forceCreate([
            'title' => 'Branch A Property',
            'type_id' => 1,
            'status_id' => 1,
            'price' => 100000,
            'currency' => 'USD',
            'offer_type' => 'sale',
            'created_by' => $agentA->id,
            'agent_id' => $agentA->id,
            'listing_type' => 'regular',
            'moderation_status' => 'approved',
            'created_at' => '2026-03-10 10:00:00',
            'updated_at' => '2026-03-10 10:00:00',
        ]);
        $propertyB = Property::forceCreate([
            'title' => 'Branch B Property',
            'type_id' => 1,
            'status_id' => 1,
            'price' => 120000,
            'currency' => 'USD',
            'offer_type' => 'sale',
            'created_by' => $agentB->id,
            'agent_id' => $agentB->id,
            'listing_type' => 'regular',
            'moderation_status' => 'approved',
            'created_at' => '2026-03-11 10:00:00',
            'updated_at' => '2026-03-11 10:00:00',
        ]);

        $this->assertDatabaseHas('properties', ['id' => $propertyA->id, 'created_at' => '2026-03-10 10:00:00']);
        $this->assertDatabaseHas('properties', ['id' => $propertyB->id, 'created_at' => '2026-03-11 10:00:00']);

        DB::table('bookings')->insert([
            [
                'property_id' => $propertyA->id, 'branch_group_id' => $groupA->id,
                'agent_id' => $agentA->id,
                'client_id' => null,
                'crm_client_id' => null,
                'start_time' => '2026-03-12 10:00:00',
                'end_time' => '2026-03-12 11:00:00',
                'status' => 'confirmed',
                'client_name' => 'Client A',
                'client_phone' => '+992900000001',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'property_id' => $propertyB->id, 'branch_group_id' => $groupB->id,
                'agent_id' => $agentB->id,
                'client_id' => null,
                'crm_client_id' => null,
                'start_time' => '2026-03-12 12:00:00',
                'end_time' => '2026-03-12 13:00:00',
                'status' => 'confirmed',
                'client_name' => 'Client B',
                'client_phone' => '+992900000002',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        return [
            'branches' => ['a' => $branchA, 'b' => $branchB],
            'users' => [
                'rop' => $rop,
                'director' => $director,
                'admin' => $admin,
                'superadmin' => $superadmin,
                'agentA' => $agentA,
                'agentB' => $agentB,
            ],
        ];
    }
}
