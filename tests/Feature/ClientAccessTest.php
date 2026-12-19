<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\BranchGroup;
use App\Models\Client;
use App\Models\ClientType;
use App\Models\Property;
use App\Models\PropertyStatus;
use App\Models\PropertyType;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Support\ClientAccess;
use App\Support\ClientPhone;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ClientAccessTest extends TestCase
{
    private int $phoneCounter = 930000000;

    protected function setUp(): void
    {
        parent::setUp();
        // Baseline CRM permission tests; contact-only mode has explicit coverage below.
        config(['crm.administrators_only' => false]);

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

        Schema::create('branch_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('contact_visibility_mode', 32)->default(BranchGroup::CONTACT_VISIBILITY_GROUP_ONLY);
            $table->timestamps();
            $table->unique(['branch_id', 'name']);
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->nullable()->unique();
            $table->string('phone')->unique();
            $table->string('password')->nullable();
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('branch_group_id')->nullable()->constrained('branch_groups')->nullOnDelete();
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->enum('auth_method', ['password', 'sms'])->default('password');
            $table->rememberToken()->nullable();
            $table->timestamps();
        });

        // ClientNeed serialization includes repair_type_ids in the current schema.
        Schema::create('repair_types', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->timestamps();
        });
        Schema::create('client_need_repair_type', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('client_need_id');
            $table->unsignedBigInteger('repair_type_id');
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
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('client_need_statuses', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->boolean('is_closed')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('clients', function (Blueprint $table) {
            $table->id();
            $table->string('full_name');
            $table->string('phone')->nullable();
            $table->string('phone_normalized')->nullable();
            $table->string('email')->nullable();
            $table->string('email_normalized')->nullable();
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
            $table->unique(['created_by', 'phone_normalized'], 'clients_unique_phone_per_creator');
            $table->unique(['created_by', 'email_normalized'], 'clients_unique_email_per_creator');
        });

        // Exercise current client writes against the real source columns and FK.
        foreach (['2026_04_28_120000_create_client_sources_table.php', '2026_04_28_120100_add_source_to_clients_table.php'] as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }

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
            $table->unsignedBigInteger('status_id');
            $table->decimal('budget_from', 15, 2)->nullable();
            $table->decimal('budget_to', 15, 2)->nullable();
            $table->string('currency', 3)->default('TJS');
            $table->unsignedBigInteger('location_id')->nullable();
            $table->string('district')->nullable();
            $table->unsignedBigInteger('property_type_id')->nullable();
            $table->unsignedInteger('rooms_from')->nullable();
            $table->unsignedInteger('rooms_to')->nullable();
            $table->decimal('area_from', 10, 2)->nullable();
            $table->decimal('area_to', 10, 2)->nullable();
            $table->text('comment')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('responsible_agent_id')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->json('meta')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('bookings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('crm_client_id')->nullable();
            $table->timestamps();
        });

        Schema::create('leads', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('client_id')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('property_types', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->timestamps();
        });

        Schema::create('client_need_property_type', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('client_need_id');
            $table->unsignedBigInteger('property_type_id');
            $table->timestamps();
            $table->unique(['client_need_id', 'property_type_id']);
        });

        Schema::create('property_statuses', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->timestamps();
        });

        Schema::create('properties', function (Blueprint $table) {
            $table->id();
            $table->string('title')->nullable();
            $table->text('description')->nullable();
            $table->unsignedBigInteger('type_id');
            $table->unsignedBigInteger('status_id');
            $table->unsignedBigInteger('location_id')->nullable();
            $table->unsignedBigInteger('repair_type_id')->nullable();
            $table->decimal('price', 15, 2);
            $table->decimal('discount_price', 15, 2)->nullable();
            $table->string('currency')->default('TJS');
            $table->string('offer_type')->default('sale');
            $table->tinyInteger('rooms')->nullable();
            $table->string('youtube_link')->nullable();
            $table->float('total_area')->nullable();
            $table->decimal('land_size', 10, 2)->nullable();
            $table->float('living_area')->nullable();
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
            $table->decimal('latitude', 10, 8)->nullable();
            $table->decimal('longitude', 11, 8)->nullable();
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('agent_id')->nullable();
            $table->unsignedBigInteger('branch_group_id')->nullable();
            $table->string('district')->nullable();
            $table->string('address')->nullable();
            $table->string('owner_phone')->nullable();
            $table->string('listing_type')->default('regular');
            $table->unsignedBigInteger('contract_type_id')->nullable();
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
            $table->decimal('actual_sale_price', 15, 2)->nullable();
            $table->string('actual_sale_currency')->nullable();
            $table->decimal('company_commission_amount', 15, 2)->nullable();
            $table->string('company_commission_currency')->nullable();
            $table->string('money_holder')->nullable();
            $table->timestamp('money_received_at')->nullable();
            $table->timestamp('contract_signed_at')->nullable();
            $table->decimal('deposit_amount', 15, 2)->nullable();
            $table->string('deposit_currency')->nullable();
            $table->timestamp('deposit_received_at')->nullable();
            $table->timestamp('deposit_taken_at')->nullable();
            $table->string('buyer_full_name')->nullable();
            $table->string('buyer_phone')->nullable();
            $table->unsignedBigInteger('buyer_client_id')->nullable();
            $table->decimal('company_expected_income', 15, 2)->nullable();
            $table->string('company_expected_income_currency')->nullable();
            $table->timestamp('planned_contract_signed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('property_photos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('property_id');
            $table->string('file_path');
            $table->unsignedInteger('position')->default(0);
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
            'id' => 1,
            'name' => 'Покупка',
            'slug' => 'buy',
            'sort_order' => 10,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('client_need_statuses')->insert([
            'id' => 1,
            'name' => 'Новая',
            'slug' => 'new',
            'is_closed' => false,
            'sort_order' => 10,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        (require database_path('migrations/2026_09_08_120000_create_rop_group_access.php'))->up();
    }

    public function test_agent_sees_all_clients_from_own_branch_in_all_branch_mode(): void
    {
        Setting::create([
            'key' => ClientAccess::VISIBILITY_SETTING_KEY,
            'value' => ClientAccess::VISIBILITY_ALL_BRANCH,
        ]);

        $branchA = Branch::create(['name' => 'Branch A']);
        $branchB = Branch::create(['name' => 'Branch B']);

        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);

        $agentA = $this->createUser($agentRole, $branchA, 'Agent A');
        $agentB = $this->createUser($agentRole, $branchA, 'Agent B');
        $foreignAgent = $this->createUser($agentRole, $branchB, 'Agent C');

        $clientA1 = $this->createClient($branchA, $agentA, $agentA, 'Client A1');
        $clientA2 = $this->createClient($branchA, $agentB, $agentB, 'Client A2');
        $this->createClient($branchB, $foreignAgent, $foreignAgent, 'Client B1');

        Sanctum::actingAs($agentA);

        $response = $this->getJson('/api/clients');

        $response->assertOk();
        $response->assertJsonCount(2, 'data');
        $response->assertJsonFragment(['id' => $clientA1->id]);
        $response->assertJsonFragment(['id' => $clientA2->id]);
        $response->assertJsonMissing(['full_name' => 'Client B1']);
    }

    public function test_clients_index_returns_normalized_needs_with_legacy_property_type_fallback(): void
    {
        Setting::create([
            'key' => ClientAccess::VISIBILITY_SETTING_KEY,
            'value' => ClientAccess::VISIBILITY_ALL_BRANCH,
        ]);

        $branch = Branch::create(['name' => 'Branch A']);
        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);
        $agent = $this->createUser($agentRole, $branch, 'Agent A');
        $client = $this->createClient($branch, $agent, $agent, 'Client With Need');

        $propertyTypeId = DB::table('property_types')->insertGetId([
            'name' => 'Apartment',
            'slug' => 'apartment',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('client_needs')->insert([
            'client_id' => $client->id,
            'type_id' => 1,
            'status_id' => 1,
            'property_type_id' => $propertyTypeId,
            'budget_from' => 100000,
            'budget_to' => 150000,
            'district' => 'Center',
            'comment' => 'Urgent need',
            'created_by' => $agent->id,
            'responsible_agent_id' => $agent->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($agent);

        $this->getJson('/api/clients')
            ->assertOk()
            ->assertJsonPath('data.0.id', $client->id)
            ->assertJsonCount(1, 'data.0.needs')
            ->assertJsonPath('data.0.needs.0.type_id', 1)
            ->assertJsonPath('data.0.needs.0.type.id', 1)
            ->assertJsonPath('data.0.needs.0.type.name', 'Покупка')
            ->assertJsonPath('data.0.needs.0.status.id', 1)
            ->assertJsonPath('data.0.needs.0.status.slug', 'new')
            ->assertJsonPath('data.0.needs.0.property_type_id', $propertyTypeId)
            ->assertJsonPath('data.0.needs.0.property_type_ids.0', $propertyTypeId)
            ->assertJsonPath('data.0.needs.0.property_types', [])
            ->assertJsonPath('data.0.needs.0.responsible_agent.id', $agent->id)
            ->assertJsonPath('data.0.needs.0.comment', 'Urgent need');
    }

    public function test_agent_in_own_only_mode_sees_only_own_clients_and_cannot_open_foreign_one(): void
    {
        Setting::create([
            'key' => ClientAccess::VISIBILITY_SETTING_KEY,
            'value' => ClientAccess::VISIBILITY_OWN_ONLY,
        ]);

        $branch = Branch::create(['name' => 'Branch A']);
        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);

        $agentA = $this->createUser($agentRole, $branch, 'Agent A');
        $agentB = $this->createUser($agentRole, $branch, 'Agent B');

        $ownClient = $this->createClient($branch, $agentA, $agentA, 'Own Client');
        $foreignClient = $this->createClient($branch, $agentB, $agentB, 'Foreign Client');

        Sanctum::actingAs($agentA);

        $response = $this->getJson('/api/clients');

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $ownClient->id);

        $this->getJson('/api/clients/'.$foreignClient->id)->assertForbidden();
    }

    public function test_branch_director_sees_all_clients_from_own_branch_even_in_own_only_mode(): void
    {
        Setting::create([
            'key' => ClientAccess::VISIBILITY_SETTING_KEY,
            'value' => ClientAccess::VISIBILITY_OWN_ONLY,
        ]);

        $branchA = Branch::create(['name' => 'Branch A']);
        $branchB = Branch::create(['name' => 'Branch B']);

        $directorRole = Role::create(['name' => 'Director', 'slug' => 'branch_director']);
        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);

        $director = $this->createUser($directorRole, $branchA, 'Director A');
        $agentA = $this->createUser($agentRole, $branchA, 'Agent A');
        $agentB = $this->createUser($agentRole, $branchB, 'Agent B');

        $clientA = $this->createClient($branchA, $agentA, $agentA, 'Client A');
        $clientB = $this->createClient($branchB, $agentB, $agentB, 'Client B');

        Sanctum::actingAs($director);

        $response = $this->getJson('/api/clients');

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $clientA->id);
        $response->assertJsonMissing(['full_name' => 'Client B']);
    }

    public function test_branch_director_can_update_agent_property_from_own_branch_but_not_foreign_branch(): void
    {
        $branchA = Branch::create(['name' => 'Branch A']);
        $branchB = Branch::create(['name' => 'Branch B']);

        $directorRole = Role::create(['name' => 'Director', 'slug' => 'branch_director']);
        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);

        $director = $this->createUser($directorRole, $branchA, 'Director A');
        $agentA = $this->createUser($agentRole, $branchA, 'Agent A');
        $agentB = $this->createUser($agentRole, $branchB, 'Agent B');

        $propertyType = PropertyType::create(['name' => 'Apartment']);
        $propertyStatus = PropertyStatus::create(['name' => 'Available']);

        $propertyA = $this->createProperty($propertyType, $propertyStatus, $agentA);
        $propertyB = $this->createProperty($propertyType, $propertyStatus, $agentB);

        Sanctum::actingAs($director);

        $this->putJson('/api/properties/'.$propertyA->id, [
            'title' => 'Director updated property',
            'type_id' => $propertyType->id,
            'status_id' => $propertyStatus->id,
            'price' => 270000,
            'currency' => 'TJS',
            'offer_type' => 'sale',
        ])->assertOk()
            ->assertJsonPath('title', 'Director updated property');

        $this->putJson('/api/properties/'.$propertyB->id, [
            'title' => 'Foreign property',
            'type_id' => $propertyType->id,
            'status_id' => $propertyStatus->id,
            'price' => 280000,
            'currency' => 'TJS',
            'offer_type' => 'sale',
        ])->assertForbidden();
    }

    public function test_rop_can_update_agent_property_from_assigned_group_but_not_foreign_branch(): void
    {
        $branchA = Branch::create(['name' => 'Branch A']);
        $branchB = Branch::create(['name' => 'Branch B']);

        $ropRole = Role::create(['name' => 'ROP', 'slug' => 'rop']);
        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);

        $rop = $this->createUser($ropRole, $branchA, 'ROP A');
        $agentA = $this->createUser($agentRole, $branchA, 'Agent A');
        $agentB = $this->createUser($agentRole, $branchB, 'Agent B');
        $group = $this->createBranchGroup($branchA, 'Assigned');
        $agentA->update(['branch_group_id' => $group->id]);
        $rop->supervisedGroups()->attach($group->id);

        $propertyType = PropertyType::create(['name' => 'Apartment']);
        $propertyStatus = PropertyStatus::create(['name' => 'Available']);

        $propertyA = $this->createProperty($propertyType, $propertyStatus, $agentA);
        $propertyB = $this->createProperty($propertyType, $propertyStatus, $agentB);

        Sanctum::actingAs($rop);

        $this->putJson('/api/properties/'.$propertyA->id, [
            'title' => 'ROP updated property',
            'type_id' => $propertyType->id,
            'status_id' => $propertyStatus->id,
            'price' => 270000,
            'currency' => 'TJS',
            'offer_type' => 'sale',
        ])->assertOk()
            ->assertJsonPath('title', 'ROP updated property');

        $this->putJson('/api/properties/'.$propertyB->id, [
            'title' => 'Foreign property',
            'type_id' => $propertyType->id,
            'status_id' => $propertyStatus->id,
            'price' => 280000,
            'currency' => 'TJS',
            'offer_type' => 'sale',
        ])->assertNotFound();
    }

    public function test_branch_director_can_update_client_from_own_branch_but_not_foreign_branch(): void
    {
        Setting::create([
            'key' => ClientAccess::VISIBILITY_SETTING_KEY,
            'value' => ClientAccess::VISIBILITY_OWN_ONLY,
        ]);

        $branchA = Branch::create(['name' => 'Branch A']);
        $branchB = Branch::create(['name' => 'Branch B']);

        $directorRole = Role::create(['name' => 'Director', 'slug' => 'branch_director']);
        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);

        $director = $this->createUser($directorRole, $branchA, 'Director A');
        $agentA = $this->createUser($agentRole, $branchA, 'Agent A');
        $agentB = $this->createUser($agentRole, $branchB, 'Agent B');

        $clientA = $this->createClient($branchA, $agentA, $agentA, 'Client A');
        $clientB = $this->createClient($branchB, $agentB, $agentB, 'Client B');

        Sanctum::actingAs($director);

        $this->putJson('/api/clients/'.$clientA->id, [
            'full_name' => 'Director updated client',
        ])->assertOk()
            ->assertJsonPath('full_name', 'Director updated client');

        $this->putJson('/api/clients/'.$clientB->id, [
            'full_name' => 'Foreign client',
        ])->assertForbidden();
    }

    public function test_rop_can_update_client_from_assigned_group_but_not_foreign_branch(): void
    {
        Setting::create([
            'key' => ClientAccess::VISIBILITY_SETTING_KEY,
            'value' => ClientAccess::VISIBILITY_OWN_ONLY,
        ]);

        $branchA = Branch::create(['name' => 'Branch A']);
        $branchB = Branch::create(['name' => 'Branch B']);

        $ropRole = Role::create(['name' => 'ROP', 'slug' => 'rop']);
        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);

        $rop = $this->createUser($ropRole, $branchA, 'ROP A');
        $agentA = $this->createUser($agentRole, $branchA, 'Agent A');
        $agentB = $this->createUser($agentRole, $branchB, 'Agent B');
        $group = $this->createBranchGroup($branchA, 'Assigned');
        $agentA->update(['branch_group_id' => $group->id]);
        $rop->supervisedGroups()->attach($group->id);

        $clientA = $this->createClient($branchA, $agentA, $agentA, 'Client A');
        $clientB = $this->createClient($branchB, $agentB, $agentB, 'Client B');

        Sanctum::actingAs($rop);

        $this->putJson('/api/clients/'.$clientA->id, [
            'full_name' => 'ROP updated client',
        ])->assertOk()
            ->assertJsonPath('full_name', 'ROP updated client');

        $this->putJson('/api/clients/'.$clientB->id, [
            'full_name' => 'Foreign client',
        ])->assertNotFound();
    }

    public function test_agent_sees_branch_buyers_but_only_own_sellers_in_all_branch_mode(): void
    {
        Setting::create([
            'key' => ClientAccess::VISIBILITY_SETTING_KEY,
            'value' => ClientAccess::VISIBILITY_ALL_BRANCH,
        ]);
        Setting::create([
            'key' => ClientAccess::AGENT_CAN_VIEW_SELLERS_SETTING_KEY,
            'value' => '1',
        ]);

        $branch = Branch::create(['name' => 'Branch A']);
        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);

        $agentA = $this->createUser($agentRole, $branch, 'Agent A');
        $agentB = $this->createUser($agentRole, $branch, 'Agent B');

        $buyerA = $this->createClient($branch, $agentA, $agentA, 'Buyer A', 1, Client::CONTACT_KIND_BUYER);
        $buyerB = $this->createClient($branch, $agentB, $agentB, 'Buyer B', 1, Client::CONTACT_KIND_BUYER);
        $sellerA = $this->createClient($branch, $agentA, $agentA, 'Seller A', 1, Client::CONTACT_KIND_SELLER);
        $sellerB = $this->createClient($branch, $agentB, $agentB, 'Seller B', 1, Client::CONTACT_KIND_SELLER);

        Sanctum::actingAs($agentA);

        $this->getJson('/api/clients')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonFragment(['id' => $buyerA->id])
            ->assertJsonFragment(['id' => $buyerB->id])
            ->assertJsonFragment(['id' => $sellerA->id])
            ->assertJsonMissing(['full_name' => $sellerB->full_name]);

        $this->getJson('/api/clients/'.$buyerB->id)->assertOk();
        $this->getJson('/api/clients/'.$sellerB->id)->assertForbidden();
    }

    public function test_agent_does_not_see_any_sellers_when_seller_visibility_setting_is_disabled(): void
    {
        Setting::create([
            'key' => ClientAccess::VISIBILITY_SETTING_KEY,
            'value' => ClientAccess::VISIBILITY_ALL_BRANCH,
        ]);
        Setting::create([
            'key' => ClientAccess::AGENT_CAN_VIEW_SELLERS_SETTING_KEY,
            'value' => '0',
        ]);

        $branch = Branch::create(['name' => 'Branch A']);
        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);

        $agentA = $this->createUser($agentRole, $branch, 'Agent A');
        $agentB = $this->createUser($agentRole, $branch, 'Agent B');

        $buyerA = $this->createClient($branch, $agentA, $agentA, 'Buyer A', 1, Client::CONTACT_KIND_BUYER);
        $buyerB = $this->createClient($branch, $agentB, $agentB, 'Buyer B', 1, Client::CONTACT_KIND_BUYER);
        $sellerA = $this->createClient($branch, $agentA, $agentA, 'Seller A', 1, Client::CONTACT_KIND_SELLER);
        $sellerB = $this->createClient($branch, $agentB, $agentB, 'Seller B', 1, Client::CONTACT_KIND_SELLER);

        Sanctum::actingAs($agentA);

        $this->getJson('/api/clients')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonFragment(['id' => $buyerA->id])
            ->assertJsonFragment(['id' => $buyerB->id])
            ->assertJsonMissing(['id' => $sellerA->id])
            ->assertJsonMissing(['id' => $sellerB->id]);

        $this->getJson('/api/clients/'.$buyerB->id)->assertOk();
        $this->getJson('/api/clients/'.$sellerA->id)->assertForbidden();
        $this->getJson('/api/clients/'.$sellerB->id)->assertForbidden();
    }

    public function test_agent_in_own_only_mode_does_not_see_own_seller_when_seller_visibility_setting_is_disabled(): void
    {
        Setting::create([
            'key' => ClientAccess::VISIBILITY_SETTING_KEY,
            'value' => ClientAccess::VISIBILITY_OWN_ONLY,
        ]);
        Setting::create([
            'key' => ClientAccess::AGENT_CAN_VIEW_SELLERS_SETTING_KEY,
            'value' => '0',
        ]);

        $branch = Branch::create(['name' => 'Branch A']);
        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);

        $agent = $this->createUser($agentRole, $branch, 'Agent A');

        $ownBuyer = $this->createClient($branch, $agent, $agent, 'Buyer A', 1, Client::CONTACT_KIND_BUYER);
        $ownSeller = $this->createClient($branch, $agent, $agent, 'Seller A', 1, Client::CONTACT_KIND_SELLER);

        Sanctum::actingAs($agent);

        $this->getJson('/api/clients')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $ownBuyer->id)
            ->assertJsonMissing(['id' => $ownSeller->id]);

        $this->getJson('/api/clients/'.$ownSeller->id)->assertForbidden();
    }

    public function test_branch_director_can_filter_sellers_and_see_entire_branch(): void
    {
        $branchA = Branch::create(['name' => 'Branch A']);
        $branchB = Branch::create(['name' => 'Branch B']);

        $directorRole = Role::create(['name' => 'Director', 'slug' => 'branch_director']);
        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);

        $director = $this->createUser($directorRole, $branchA, 'Director A');
        $agentA = $this->createUser($agentRole, $branchA, 'Agent A');
        $agentB = $this->createUser($agentRole, $branchB, 'Agent B');

        $sellerA = $this->createClient($branchA, $agentA, $agentA, 'Seller A', 1, Client::CONTACT_KIND_SELLER);
        $this->createClient($branchA, $agentA, $agentA, 'Buyer A', 1, Client::CONTACT_KIND_BUYER);
        $this->createClient($branchB, $agentB, $agentB, 'Seller B', 1, Client::CONTACT_KIND_SELLER);

        Sanctum::actingAs($director);

        $this->getJson('/api/clients?contact_kind=seller')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $sellerA->id)
            ->assertJsonMissing(['full_name' => 'Seller B']);
    }

    public function test_rop_can_filter_sellers_and_see_assigned_group_even_when_agent_seller_visibility_is_disabled(): void
    {
        Setting::create([
            'key' => ClientAccess::VISIBILITY_SETTING_KEY,
            'value' => ClientAccess::VISIBILITY_OWN_ONLY,
        ]);
        Setting::create([
            'key' => ClientAccess::AGENT_CAN_VIEW_SELLERS_SETTING_KEY,
            'value' => '0',
        ]);

        $branchA = Branch::create(['name' => 'Branch A']);
        $branchB = Branch::create(['name' => 'Branch B']);

        $ropRole = Role::create(['name' => 'ROP', 'slug' => 'rop']);
        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);

        $rop = $this->createUser($ropRole, $branchA, 'ROP A');
        $agentA = $this->createUser($agentRole, $branchA, 'Agent A');
        $agentB = $this->createUser($agentRole, $branchB, 'Agent B');
        $group = $this->createBranchGroup($branchA, 'Assigned');
        $agentA->update(['branch_group_id' => $group->id]);
        $rop->supervisedGroups()->attach($group->id);

        $sellerA = $this->createClient($branchA, $agentA, $agentA, 'Seller A', 1, Client::CONTACT_KIND_SELLER);
        $this->createClient($branchA, $agentA, $agentA, 'Buyer A', 1, Client::CONTACT_KIND_BUYER);
        $this->createClient($branchB, $agentB, $agentB, 'Seller B', 1, Client::CONTACT_KIND_SELLER);

        Sanctum::actingAs($rop);

        $this->getJson('/api/clients?contact_kind=seller')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $sellerA->id)
            ->assertJsonMissing(['full_name' => 'Seller B']);
    }

    public function test_agent_create_forces_branch_to_own_branch(): void
    {
        $branchA = Branch::create(['name' => 'Branch A']);
        $branchB = Branch::create(['name' => 'Branch B']);
        $groupA = $this->createBranchGroup($branchA, 'Group A');
        $groupB = $this->createBranchGroup($branchB, 'Group B');

        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);
        $agent = $this->createUser($agentRole, $branchA, 'Agent A', $groupA);

        Sanctum::actingAs($agent);

        $response = $this->postJson('/api/clients', [
            'full_name' => 'New Client',
            'phone' => '+992 90 000 0001',
            'branch_id' => $branchB->id,
            'branch_group_id' => $groupB->id,
        ]);

        $response->assertCreated();
        $response->assertJsonPath('branch_id', $branchA->id);
        $response->assertJsonPath('branch_group_id', $groupA->id);
        $response->assertJsonPath('branch_group.id', $groupA->id);
        $response->assertJsonPath('responsible_agent_id', $agent->id);
        $response->assertJsonPath('created_by', $agent->id);
        $response->assertJsonPath('contact_kind', Client::CONTACT_KIND_BUYER);
    }

    public function test_intern_sees_only_own_clients_even_when_agent_visibility_is_all_branch(): void
    {
        Setting::create([
            'key' => ClientAccess::VISIBILITY_SETTING_KEY,
            'value' => ClientAccess::VISIBILITY_ALL_BRANCH,
        ]);

        $branch = Branch::create(['name' => 'Branch A']);
        $group = $this->createBranchGroup($branch, 'Group A');

        $internRole = Role::create(['name' => 'Intern', 'slug' => 'intern']);
        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);

        $intern = $this->createUser($internRole, $branch, 'Intern A', $group);
        $agent = $this->createUser($agentRole, $branch, 'Agent A', $group);

        $ownClient = $this->createClient($branch, $intern, $intern, 'Intern Client', 1, Client::CONTACT_KIND_BUYER, $group);
        $this->createClient($branch, $agent, $agent, 'Agent Client', 1, Client::CONTACT_KIND_BUYER, $group);

        Sanctum::actingAs($intern);

        $this->getJson('/api/clients')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $ownClient->id)
            ->assertJsonMissing(['full_name' => 'Agent Client']);
    }

    public function test_intern_create_forces_client_ownership_to_self(): void
    {
        $branch = Branch::create(['name' => 'Branch A']);
        $group = $this->createBranchGroup($branch, 'Group A');

        $internRole = Role::create(['name' => 'Intern', 'slug' => 'intern']);
        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);

        $intern = $this->createUser($internRole, $branch, 'Intern A', $group);
        $agent = $this->createUser($agentRole, $branch, 'Agent A', $group);

        Sanctum::actingAs($intern);

        $response = $this->postJson('/api/clients', [
            'full_name' => 'Intern New Client',
            'phone' => '+992 90 000 0101',
            'branch_id' => $branch->id,
            'branch_group_id' => $group->id,
            'created_by' => $agent->id,
            'responsible_agent_id' => $agent->id,
        ]);

        $response->assertCreated();
        $response->assertJsonPath('branch_id', $branch->id);
        $response->assertJsonPath('branch_group_id', $group->id);
        $response->assertJsonPath('created_by', $intern->id);
        $response->assertJsonPath('responsible_agent_id', $intern->id);
    }

    public function test_rop_assignments_do_not_grant_global_settings_or_security_report_permissions(): void
    {
        $branch = Branch::create(['name' => 'Branch A']);
        $role = Role::create(['name' => 'ROP', 'slug' => 'rop']);
        $group = BranchGroup::create(['name' => 'Group A', 'branch_id' => $branch->id]);
        $rop = $this->createUser($role, $branch, 'ROP', $group);
        $access = app(ClientAccess::class);
        $access->updateSettings(['agent_visibility_mode' => ClientAccess::VISIBILITY_OWN_ONLY, 'agent_can_view_sellers' => false]);
        $before = $access->settings();
        Sanctum::actingAs($rop);

        foreach ([true, false] as $assigned) {
            $rop->supervisedGroups()->sync($assigned ? [$group->id] : []);
            $this->getJson('/api/clients/settings')->assertOk();
            foreach (['PUT', 'PATCH'] as $method) {
                $this->json($method, '/api/clients/settings', [
                    'agent_visibility_mode' => ClientAccess::VISIBILITY_ALL_BRANCH,
                    'agent_can_view_sellers' => true,
                ])->assertForbidden();
                $this->assertSame($before, $access->settings());
            }
            foreach (['/api/crm/property-control/report', '/api/crm/property-control/export', '/api/crm/property-control/meta'] as $url) {
                $this->getJson($url)->assertForbidden();
            }
        }
    }

    public function test_admin_can_update_client_settings_independently(): void
    {
        $branch = Branch::create(['name' => 'Branch A']);
        $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
        $admin = $this->createUser($adminRole, $branch, 'Admin');

        Sanctum::actingAs($admin);

        $this->putJson('/api/clients/settings', [
            'agent_visibility_mode' => ClientAccess::VISIBILITY_OWN_ONLY,
            'agent_can_view_sellers' => true,
        ])
            ->assertOk()
            ->assertJsonPath('agent_visibility_mode', ClientAccess::VISIBILITY_OWN_ONLY)
            ->assertJsonPath('agent_can_view_sellers', true);

        $this->patchJson('/api/clients/settings', [
            'agent_can_view_sellers' => false,
        ])
            ->assertOk()
            ->assertJsonPath('agent_visibility_mode', ClientAccess::VISIBILITY_OWN_ONLY)
            ->assertJsonPath('agent_can_view_sellers', false);

        $this->getJson('/api/clients/settings')
            ->assertOk()
            ->assertJsonPath('agent_visibility_mode', ClientAccess::VISIBILITY_OWN_ONLY)
            ->assertJsonPath('agent_can_view_sellers', false);
    }

    public function test_admin_can_create_business_client_with_client_type(): void
    {
        $branch = Branch::create(['name' => 'Branch A']);
        $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
        $admin = $this->createUser($adminRole, $branch, 'Admin');

        Sanctum::actingAs($admin);

        $response = $this->postJson('/api/clients', [
            'full_name' => 'Business Client',
            'phone' => '+992900000111',
            'branch_id' => $branch->id,
            'client_type_id' => 2,
        ]);

        $response->assertCreated();
        $response->assertJsonPath('client_type_id', 2);
        $response->assertJsonPath('type.slug', ClientType::SLUG_BUSINESS_OWNER);
        $response->assertJsonPath('is_business_client', true);
    }

    public function test_admin_can_filter_clients_by_business_and_type(): void
    {
        $branch = Branch::create(['name' => 'Branch A']);
        $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
        $admin = $this->createUser($adminRole, $branch, 'Admin');

        $businessClient = $this->createClient($branch, $admin, $admin, 'Business Client', 2);
        $this->createClient($branch, $admin, $admin, 'Regular Client', 1);

        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/clients?is_business=1&client_type_id=2');

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $businessClient->id);
        $response->assertJsonPath('data.0.is_business_client', true);
    }

    public function test_agent_from_group_only_sees_only_contacts_from_own_group(): void
    {
        Setting::create([
            'key' => ClientAccess::VISIBILITY_SETTING_KEY,
            'value' => ClientAccess::VISIBILITY_ALL_BRANCH,
        ]);

        $branch = Branch::create(['name' => 'Branch A']);
        $groupA = $this->createBranchGroup($branch, 'Group A', BranchGroup::CONTACT_VISIBILITY_GROUP_ONLY);
        $groupB = $this->createBranchGroup($branch, 'Group B', BranchGroup::CONTACT_VISIBILITY_GROUP_ONLY);
        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);

        $agentA = $this->createUser($agentRole, $branch, 'Agent A', $groupA);
        $agentB = $this->createUser($agentRole, $branch, 'Agent B', $groupB);

        $clientA = $this->createClient($branch, $agentA, $agentA, 'Client A', 1, Client::CONTACT_KIND_BUYER, $groupA);
        $clientB = $this->createClient($branch, $agentB, $agentB, 'Client B', 1, Client::CONTACT_KIND_BUYER, $groupB);

        Sanctum::actingAs($agentA);

        $this->getJson('/api/clients')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $clientA->id)
            ->assertJsonPath('data.0.branch_group.id', $groupA->id)
            ->assertJsonMissing(['id' => $clientB->id]);

        $this->getJson('/api/clients/'.$clientB->id)->assertForbidden();
    }

    public function test_agent_from_branch_visible_group_sees_contacts_from_entire_branch(): void
    {
        Setting::create([
            'key' => ClientAccess::VISIBILITY_SETTING_KEY,
            'value' => ClientAccess::VISIBILITY_ALL_BRANCH,
        ]);

        $branch = Branch::create(['name' => 'Branch A']);
        $groupA = $this->createBranchGroup($branch, 'Group A', BranchGroup::CONTACT_VISIBILITY_BRANCH);
        $groupB = $this->createBranchGroup($branch, 'Group B', BranchGroup::CONTACT_VISIBILITY_GROUP_ONLY);
        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);

        $agentA = $this->createUser($agentRole, $branch, 'Agent A', $groupA);
        $agentB = $this->createUser($agentRole, $branch, 'Agent B', $groupB);

        $clientA = $this->createClient($branch, $agentA, $agentA, 'Client A', 1, Client::CONTACT_KIND_BUYER, $groupA);
        $clientB = $this->createClient($branch, $agentB, $agentB, 'Client B', 1, Client::CONTACT_KIND_BUYER, $groupB);

        Sanctum::actingAs($agentA);

        $this->getJson('/api/clients')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonFragment(['id' => $clientA->id])
            ->assertJsonFragment(['id' => $clientB->id]);

        $this->getJson('/api/clients/'.$clientB->id)->assertOk();
    }

    public function test_own_only_setting_is_applied_after_group_scope(): void
    {
        Setting::create([
            'key' => ClientAccess::VISIBILITY_SETTING_KEY,
            'value' => ClientAccess::VISIBILITY_OWN_ONLY,
        ]);

        $branch = Branch::create(['name' => 'Branch A']);
        $groupA = $this->createBranchGroup($branch, 'Group A', BranchGroup::CONTACT_VISIBILITY_BRANCH);
        $groupB = $this->createBranchGroup($branch, 'Group B', BranchGroup::CONTACT_VISIBILITY_GROUP_ONLY);
        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);

        $agentA = $this->createUser($agentRole, $branch, 'Agent A', $groupA);
        $agentB = $this->createUser($agentRole, $branch, 'Agent B', $groupB);

        $ownClient = $this->createClient($branch, $agentA, $agentA, 'Own Client', 1, Client::CONTACT_KIND_BUYER, $groupA);
        $foreignClient = $this->createClient($branch, $agentB, $agentB, 'Foreign Client', 1, Client::CONTACT_KIND_BUYER, $groupB);

        Sanctum::actingAs($agentA);

        $this->getJson('/api/clients')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $ownClient->id)
            ->assertJsonMissing(['id' => $foreignClient->id]);
    }

    public function test_branch_director_sees_all_groups_in_own_branch(): void
    {
        Setting::create([
            'key' => ClientAccess::VISIBILITY_SETTING_KEY,
            'value' => ClientAccess::VISIBILITY_ALL_BRANCH,
        ]);

        $branchA = Branch::create(['name' => 'Branch A']);
        $branchB = Branch::create(['name' => 'Branch B']);
        $groupA1 = $this->createBranchGroup($branchA, 'Group A1', BranchGroup::CONTACT_VISIBILITY_GROUP_ONLY);
        $groupA2 = $this->createBranchGroup($branchA, 'Group A2', BranchGroup::CONTACT_VISIBILITY_BRANCH);
        $groupB1 = $this->createBranchGroup($branchB, 'Group B1', BranchGroup::CONTACT_VISIBILITY_GROUP_ONLY);

        $directorRole = Role::create(['name' => 'Director', 'slug' => 'branch_director']);
        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);

        $director = $this->createUser($directorRole, $branchA, 'Director A');
        $agentA = $this->createUser($agentRole, $branchA, 'Agent A', $groupA1);
        $agentB = $this->createUser($agentRole, $branchA, 'Agent B', $groupA2);
        $foreignAgent = $this->createUser($agentRole, $branchB, 'Agent C', $groupB1);

        $clientA1 = $this->createClient($branchA, $agentA, $agentA, 'Client A1', 1, Client::CONTACT_KIND_BUYER, $groupA1);
        $clientA2 = $this->createClient($branchA, $agentB, $agentB, 'Client A2', 1, Client::CONTACT_KIND_BUYER, $groupA2);
        $this->createClient($branchB, $foreignAgent, $foreignAgent, 'Client B1', 1, Client::CONTACT_KIND_BUYER, $groupB1);

        Sanctum::actingAs($director);

        $this->getJson('/api/clients')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonFragment(['id' => $clientA1->id])
            ->assertJsonFragment(['id' => $clientA2->id])
            ->assertJsonMissing(['full_name' => 'Client B1']);
    }

    public function test_admin_cannot_assign_client_to_group_from_another_branch(): void
    {
        $branchA = Branch::create(['name' => 'Branch A']);
        $branchB = Branch::create(['name' => 'Branch B']);
        $groupB = $this->createBranchGroup($branchB, 'Group B');
        $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
        $admin = $this->createUser($adminRole, $branchA, 'Admin');

        Sanctum::actingAs($admin);

        $this->postJson('/api/clients', [
            'full_name' => 'Wrong Group Client',
            'branch_id' => $branchA->id,
            'branch_group_id' => $groupB->id,
        ])->assertStatus(422);
    }

    public function test_admin_create_and_show_client_include_branch_group_relation(): void
    {
        $branch = Branch::create(['name' => 'Branch A']);
        $group = $this->createBranchGroup($branch, 'Group A');
        $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
        $admin = $this->createUser($adminRole, $branch, 'Admin');

        Sanctum::actingAs($admin);

        $response = $this->postJson('/api/clients', [
            'full_name' => 'Grouped Client',
            'phone' => '+992900000111',
            'branch_id' => $branch->id,
            'branch_group_id' => $group->id,
        ]);

        $clientId = $response->json('id');

        $response->assertCreated();
        $response->assertJsonPath('branch_group.id', $group->id);
        $response->assertJsonPath('branch_group_id', $group->id);

        $this->getJson('/api/clients/'.$clientId)
            ->assertOk()
            ->assertJsonPath('branch_group.id', $group->id);
    }

    public function test_agent_can_update_own_property_when_hidden_client_stays_unchanged(): void
    {
        Setting::create([
            'key' => ClientAccess::VISIBILITY_SETTING_KEY,
            'value' => ClientAccess::VISIBILITY_ALL_BRANCH,
        ]);
        Setting::create([
            'key' => ClientAccess::AGENT_CAN_VIEW_SELLERS_SETTING_KEY,
            'value' => '1',
        ]);

        $branch = Branch::create(['name' => 'Branch A']);
        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);

        $agentA = $this->createUser($agentRole, $branch, 'Agent A');
        $agentB = $this->createUser($agentRole, $branch, 'Agent B');
        $hiddenSeller = $this->createClient($branch, $agentB, $agentB, 'Hidden Seller', 1, Client::CONTACT_KIND_SELLER);

        $propertyType = PropertyType::create(['name' => 'Apartment']);
        $propertyStatus = PropertyStatus::create(['name' => 'Available']);
        $property = $this->createProperty($propertyType, $propertyStatus, $agentA, [
            'owner_client_id' => $hiddenSeller->id,
            'owner_name' => $hiddenSeller->full_name,
            'owner_phone' => $hiddenSeller->phone,
        ]);

        Sanctum::actingAs($agentA);

        $this->putJson('/api/properties/'.$property->id, [
            'title' => 'Updated title',
            'type_id' => $propertyType->id,
            'status_id' => $propertyStatus->id,
            'price' => 260000,
            'currency' => 'TJS',
            'offer_type' => 'sale',
            'owner_client_id' => $hiddenSeller->id,
        ])
            ->assertOk()
            ->assertJsonPath('title', 'Updated title')
            ->assertJsonPath('owner_client_id', $hiddenSeller->id);
    }

    public static function propertyContactFields(): array
    {
        return [
            'owner' => ['owner_client_id'],
            'buyer' => ['buyer_client_id'],
        ];
    }

    #[DataProvider('propertyContactFields')]
    public function test_agent_cannot_reassign_property_to_hidden_client(string $field): void
    {
        Setting::create([
            'key' => ClientAccess::VISIBILITY_SETTING_KEY,
            'value' => ClientAccess::VISIBILITY_ALL_BRANCH,
        ]);
        Setting::create([
            'key' => ClientAccess::AGENT_CAN_VIEW_SELLERS_SETTING_KEY,
            'value' => '1',
        ]);

        $branch = Branch::create(['name' => 'Branch A']);
        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);

        $agentA = $this->createUser($agentRole, $branch, 'Agent A');
        $agentB = $this->createUser($agentRole, $branch, 'Agent B');
        $visibleSeller = $this->createClient($branch, $agentA, $agentA, 'Visible Seller', 1, Client::CONTACT_KIND_SELLER);
        $hiddenSeller = $this->createClient($branch, $agentB, $agentB, 'Hidden Seller', 1, Client::CONTACT_KIND_SELLER);

        $propertyType = PropertyType::create(['name' => 'Apartment']);
        $propertyStatus = PropertyStatus::create(['name' => 'Available']);
        $property = $this->createProperty($propertyType, $propertyStatus, $agentA, [
            $field => $visibleSeller->id,
            'owner_name' => $visibleSeller->full_name,
            'owner_phone' => $visibleSeller->phone,
        ]);
        $before = $property->fresh()->getAttributes();

        Sanctum::actingAs($agentA);

        $this->putJson('/api/properties/'.$property->id, [
            'title' => 'Updated title',
            'type_id' => $propertyType->id,
            'status_id' => $propertyStatus->id,
            'price' => 260000,
            'currency' => 'TJS',
            'offer_type' => 'sale',
            $field => $hiddenSeller->id,
        ])->when(
            $field === 'buyer_client_id',
            fn ($response) => $response->assertUnprocessable()->assertJsonPath('code', 'PROTECTED_FIELD'),
            fn ($response) => $response->assertForbidden()->assertJsonPath('code', 'RBAC_SCOPE_VIOLATION'),
        );

        $this->assertSame($before, $property->fresh()->getAttributes());
        $this->assertDatabaseCount('client_collaborators', 0);
        $this->assertDatabaseCount('crm_audit_logs', 0);
    }

    public function test_agent_can_create_property_with_attachable_hidden_client(): void
    {
        Setting::create([
            'key' => ClientAccess::VISIBILITY_SETTING_KEY,
            'value' => ClientAccess::VISIBILITY_ALL_BRANCH,
        ]);
        Setting::create([
            'key' => ClientAccess::AGENT_CAN_VIEW_SELLERS_SETTING_KEY,
            'value' => '1',
        ]);

        $branch = Branch::create(['name' => 'Branch A']);
        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);

        $agentA = $this->createUser($agentRole, $branch, 'Agent A');
        $agentB = $this->createUser($agentRole, $branch, 'Agent B');
        $hiddenSeller = $this->createClient($branch, $agentB, $agentB, 'Hidden Seller', 1, Client::CONTACT_KIND_SELLER);

        $propertyType = PropertyType::create(['name' => 'Apartment']);
        $propertyStatus = PropertyStatus::create(['name' => 'Available']);

        Sanctum::actingAs($agentA);

        $response = $this->postJson('/api/properties', [
            'title' => 'New property with attached hidden seller',
            'type_id' => $propertyType->id,
            'status_id' => $propertyStatus->id,
            'price' => 260000,
            'currency' => 'TJS',
            'offer_type' => 'sale',
            'owner_client_id' => $hiddenSeller->id,
        ]);
        $this->assertSame(200, $response->status(), $response->getContent());
        $response
            ->assertJsonPath('owner_client_id', $hiddenSeller->id)
            ->assertJsonPath('owner_name', $hiddenSeller->full_name);

        $this->assertDatabaseHas('client_collaborators', [
            'client_id' => $hiddenSeller->id,
            'user_id' => $agentA->id,
            'role' => Client::COLLABORATOR_ROLE_VIEWER,
        ]);
    }

    public static function initialPropertyAttachments(): iterable
    {
        foreach (['create', 'update'] as $operation) {
            foreach (['owner_client_id', 'buyer_client_id'] as $field) {
                foreach ([true, false] as $sameBranch) {
                    yield $operation.' '.$field.' '.($sameBranch ? 'same branch' : 'foreign branch') => [
                        $operation, $field, $sameBranch,
                    ];
                }
            }
        }
    }

    #[DataProvider('initialPropertyAttachments')]
    public function test_initial_property_attachment_preserves_branch_scope(string $operation, string $field, bool $sameBranch): void
    {
        $branch = Branch::create(['name' => 'Branch A']);
        $clientBranch = $sameBranch ? $branch : Branch::create(['name' => 'Branch B']);
        $role = Role::create(['name' => 'Agent', 'slug' => 'agent']);
        $agent = $this->createUser($role, $branch, 'Agent A');
        $colleague = $this->createUser($role, $clientBranch, 'Agent B');
        $client = $this->createClient($clientBranch, $colleague, $colleague, 'Existing seller', 1, Client::CONTACT_KIND_SELLER);
        $type = PropertyType::create(['name' => 'Apartment']);
        $status = PropertyStatus::create(['name' => 'Available']);
        $property = $operation === 'update' ? $this->createProperty($type, $status, $agent) : null;
        $before = $property?->fresh()->getAttributes();
        $clientBefore = $client->fresh()->getAttributes();

        Sanctum::actingAs($agent);
        $this->getJson('/api/clients/'.$client->id)->assertForbidden();

        $payload = [
            'title' => 'Initial contact attachment',
            'type_id' => $type->id,
            'status_id' => $status->id,
            'price' => 260000,
            'currency' => 'TJS',
            'offer_type' => 'sale',
            $field => $client->id,
        ];
        $response = $property
            ? $this->putJson('/api/properties/'.$property->id, $payload)
            : $this->postJson('/api/properties', $payload);

        if ($field === 'buyer_client_id') {
            $response->assertUnprocessable()->assertJsonPath('code', 'PROTECTED_FIELD');
            $this->assertDatabaseCount('properties', $property ? 1 : 0);
            $this->assertSame($before, $property?->fresh()->getAttributes());
            $this->assertSame($clientBefore, $client->fresh()->getAttributes());
            $this->assertDatabaseCount('client_collaborators', 0);
            $this->assertDatabaseCount('crm_audit_logs', 0);

            return;
        }

        if (! $sameBranch) {
            $response->assertForbidden()->assertJsonPath('code', 'RBAC_SCOPE_VIOLATION');
            $this->assertDatabaseCount('properties', $property ? 1 : 0);
            $this->assertSame($before, $property?->fresh()->getAttributes());
            $this->assertSame($clientBefore, $client->fresh()->getAttributes());
            $this->assertDatabaseCount('client_collaborators', 0);
            $this->assertDatabaseCount('crm_audit_logs', 0);
            $this->getJson('/api/clients/'.$client->id)->assertForbidden();

            return;
        }

        $response->assertOk()->assertJsonPath($field, $client->id);
        $nameField = $field === 'owner_client_id' ? 'owner_name' : 'buyer_full_name';
        $phoneField = $field === 'owner_client_id' ? 'owner_phone' : 'buyer_phone';
        $response->assertJsonPath($nameField, $client->full_name)->assertJsonPath($phoneField, $client->phone);
        $this->assertDatabaseCount('clients', 1);
        $this->assertDatabaseHas('client_collaborators', [
            'client_id' => $client->id,
            'user_id' => $agent->id,
            'role' => Client::COLLABORATOR_ROLE_VIEWER,
        ]);
        $this->assertDatabaseHas('crm_audit_logs', [
            'auditable_id' => $client->id,
            'actor_id' => $agent->id,
            'event' => 'attached_existing_client',
        ]);
        $this->assertSame($colleague->id, $client->fresh()->responsible_agent_id);
        $this->getJson('/api/clients/'.$client->id)->assertOk();
    }

    public function test_denied_second_contact_does_not_grant_access_to_first_contact(): void
    {
        $branch = Branch::create(['name' => 'Branch A']);
        $foreignBranch = Branch::create(['name' => 'Branch B']);
        $role = Role::create(['name' => 'Agent', 'slug' => 'agent']);
        $agent = $this->createUser($role, $branch, 'Agent A');
        $colleague = $this->createUser($role, $branch, 'Agent B');
        $foreignAgent = $this->createUser($role, $foreignBranch, 'Agent C');
        $owner = $this->createClient($branch, $colleague, $colleague, 'Hidden owner', 1, Client::CONTACT_KIND_SELLER);
        $buyer = $this->createClient($foreignBranch, $foreignAgent, $foreignAgent, 'Foreign buyer');
        $type = PropertyType::create(['name' => 'Apartment']);
        $status = PropertyStatus::create(['name' => 'Available']);
        $ownerBefore = $owner->fresh()->getAttributes();
        $buyerBefore = $buyer->fresh()->getAttributes();

        Sanctum::actingAs($agent);
        $this->postJson('/api/properties', [
            'title' => 'Rejected attachment',
            'type_id' => $type->id,
            'status_id' => $status->id,
            'price' => 260000,
            'currency' => 'TJS',
            'offer_type' => 'sale',
            'owner_client_id' => $owner->id,
            'buyer_client_id' => $buyer->id,
        ])->assertUnprocessable()->assertJsonPath('code', 'PROTECTED_FIELD');

        $this->assertDatabaseCount('properties', 0);
        $this->assertDatabaseCount('client_collaborators', 0);
        $this->assertDatabaseCount('crm_audit_logs', 0);
        $this->assertSame($ownerBefore, $owner->fresh()->getAttributes());
        $this->assertSame($buyerBefore, $buyer->fresh()->getAttributes());
        $this->getJson('/api/clients/'.$owner->id)->assertForbidden();
        $this->getJson('/api/clients/'.$buyer->id)->assertForbidden();
    }

    public function test_mop_can_create_property_in_own_branch_group(): void
    {
        $branch = Branch::create(['name' => 'Branch A']);
        $groupA = $this->createBranchGroup($branch, 'Group A');

        $mopRole = Role::create(['name' => 'MOP', 'slug' => 'mop']);
        $mop = $this->createUser($mopRole, $branch, 'MOP A', $groupA);

        $propertyType = PropertyType::create(['name' => 'Apartment']);
        $propertyStatus = PropertyStatus::create(['name' => 'Available']);

        Sanctum::actingAs($mop);

        $response = $this->postJson('/api/properties', [
            'title' => 'MOP create',
            'type_id' => $propertyType->id,
            'status_id' => $propertyStatus->id,
            'price' => 260000,
            'currency' => 'TJS',
            'offer_type' => 'sale',
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('created_by', $mop->id)
            ->assertJsonPath('branch_group_id', $groupA->id);
    }

    public function test_mop_cannot_create_property_with_foreign_branch_group_in_payload(): void
    {
        $branch = Branch::create(['name' => 'Branch A']);
        $groupA = $this->createBranchGroup($branch, 'Group A');
        $groupB = $this->createBranchGroup($branch, 'Group B');

        $mopRole = Role::create(['name' => 'MOP', 'slug' => 'mop']);
        $mop = $this->createUser($mopRole, $branch, 'MOP A', $groupA);

        $propertyType = PropertyType::create(['name' => 'Apartment']);
        $propertyStatus = PropertyStatus::create(['name' => 'Available']);

        Sanctum::actingAs($mop);

        $this->postJson('/api/properties', [
            'title' => 'MOP create denied by foreign group',
            'type_id' => $propertyType->id,
            'status_id' => $propertyStatus->id,
            'price' => 260000,
            'currency' => 'TJS',
            'offer_type' => 'sale',
            'branch_group_id' => $groupB->id,
        ])
            ->assertForbidden()
            ->assertJsonPath('message', 'Доступ запрещён');
    }

    public function test_mop_cannot_create_property_without_branch_group(): void
    {
        $branch = Branch::create(['name' => 'Branch A']);

        $mopRole = Role::create(['name' => 'MOP', 'slug' => 'mop']);
        $mop = $this->createUser($mopRole, $branch, 'MOP without group');

        $propertyType = PropertyType::create(['name' => 'Apartment']);
        $propertyStatus = PropertyStatus::create(['name' => 'Available']);

        Sanctum::actingAs($mop);

        $this->postJson('/api/properties', [
            'title' => 'MOP create denied',
            'type_id' => $propertyType->id,
            'status_id' => $propertyStatus->id,
            'price' => 260000,
            'currency' => 'TJS',
            'offer_type' => 'sale',
        ])
            ->assertForbidden()
            ->assertJsonPath('message', 'Доступ запрещён');
    }

    public function test_client_cannot_create_property_due_to_non_client_middleware(): void
    {
        $branch = Branch::create(['name' => 'Branch A']);
        $clientRole = Role::create(['name' => 'Client', 'slug' => 'client']);
        $client = $this->createUser($clientRole, $branch, 'Client User');

        $propertyType = PropertyType::create(['name' => 'Apartment']);
        $propertyStatus = PropertyStatus::create(['name' => 'Available']);

        Sanctum::actingAs($client);

        $this->postJson('/api/properties', [
            'title' => 'Client create denied',
            'type_id' => $propertyType->id,
            'status_id' => $propertyStatus->id,
            'price' => 260000,
            'currency' => 'TJS',
            'offer_type' => 'sale',
        ])
            ->assertForbidden()
            ->assertJsonPath('message', 'Forbidden');
    }

    public function test_mop_can_manage_only_properties_from_own_branch_group(): void
    {
        $branchA = Branch::create(['name' => 'Branch A']);
        $branchB = Branch::create(['name' => 'Branch B']);
        $groupA = $this->createBranchGroup($branchA, 'Group A');
        $groupB = $this->createBranchGroup($branchB, 'Group B');

        $mopRole = Role::create(['name' => 'MOP', 'slug' => 'mop']);
        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);

        $mop = $this->createUser($mopRole, $branchA, 'MOP A', $groupA);
        $agentA = $this->createUser($agentRole, $branchA, 'Agent A', $groupA);
        $agentB = $this->createUser($agentRole, $branchB, 'Agent B', $groupB);

        $propertyType = PropertyType::create(['name' => 'Apartment']);
        $propertyStatus = PropertyStatus::create(['name' => 'Available']);
        $propertyA = $this->createProperty($propertyType, $propertyStatus, $agentA, [
            'branch_group_id' => $groupA->id,
        ]);
        $propertyB = $this->createProperty($propertyType, $propertyStatus, $agentB, [
            'branch_group_id' => $groupB->id,
        ]);

        Sanctum::actingAs($mop);

        $this->putJson('/api/properties/'.$propertyA->id, [
            'title' => 'MOP updated',
            'type_id' => $propertyType->id,
            'status_id' => $propertyStatus->id,
            'price' => 260000,
            'currency' => 'TJS',
            'offer_type' => 'sale',
        ])
            ->assertOk()
            ->assertJsonPath('title', 'MOP updated');

        $this->putJson('/api/properties/'.$propertyB->id, [
            'title' => 'Forbidden update',
            'type_id' => $propertyType->id,
            'status_id' => $propertyStatus->id,
            'price' => 260000,
            'currency' => 'TJS',
            'offer_type' => 'sale',
        ])->assertForbidden();

        $photoAId = DB::table('property_photos')->insertGetId([
            'property_id' => $propertyA->id,
            'file_path' => 'properties/a.jpg',
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $photoBId = DB::table('property_photos')->insertGetId([
            'property_id' => $propertyB->id,
            'file_path' => 'properties/b.jpg',
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->putJson('/api/properties/'.$propertyA->id.'/photos/reorder', [
            'photo_order' => [$photoAId],
        ])->assertOk();

        $this->putJson('/api/properties/'.$propertyB->id.'/photos/reorder', [
            'photo_order' => [$photoBId],
        ])->assertForbidden();
    }

    public function test_mop_without_branch_group_cannot_manage_property(): void
    {
        $branch = Branch::create(['name' => 'Branch A']);
        $group = $this->createBranchGroup($branch, 'Group A');

        $mopRole = Role::create(['name' => 'MOP', 'slug' => 'mop']);
        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);

        $mop = $this->createUser($mopRole, $branch, 'MOP without group');
        $agent = $this->createUser($agentRole, $branch, 'Agent A', $group);

        $propertyType = PropertyType::create(['name' => 'Apartment']);
        $propertyStatus = PropertyStatus::create(['name' => 'Available']);
        $property = $this->createProperty($propertyType, $propertyStatus, $agent, [
            'branch_group_id' => $group->id,
        ]);

        Sanctum::actingAs($mop);

        $this->deleteJson('/api/properties/'.$property->id)->assertForbidden();

        $photoId = DB::table('property_photos')->insertGetId([
            'property_id' => $property->id,
            'file_path' => 'properties/no-group.jpg',
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->putJson('/api/properties/'.$property->id.'/photos/reorder', [
            'photo_order' => [$photoId],
        ])
            ->assertForbidden()
            ->assertJsonPath('message', 'Доступ запрещён');
    }

    public function test_intern_cannot_reorder_property_photos(): void
    {
        $branch = Branch::create(['name' => 'Branch A']);
        $group = $this->createBranchGroup($branch, 'Group A');

        $internRole = Role::create(['name' => 'Intern', 'slug' => 'intern']);
        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);

        $intern = $this->createUser($internRole, $branch, 'Intern A', $group);
        $agent = $this->createUser($agentRole, $branch, 'Agent A', $group);

        $propertyType = PropertyType::create(['name' => 'Apartment']);
        $propertyStatus = PropertyStatus::create(['name' => 'Available']);
        $property = $this->createProperty($propertyType, $propertyStatus, $agent, [
            'branch_group_id' => $group->id,
        ]);

        $photoId = DB::table('property_photos')->insertGetId([
            'property_id' => $property->id,
            'file_path' => 'properties/intern.jpg',
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($intern);

        $this->putJson('/api/properties/'.$property->id.'/photos/reorder', [
            'photo_order' => [$photoId],
        ])
            ->assertForbidden()
            ->assertJsonPath('message', 'Доступ запрещён');
    }

    public function test_properties_branch_group_filter_uses_property_group_and_user_fallback(): void
    {
        $branchA = Branch::create(['name' => 'Branch A']);
        $branchB = Branch::create(['name' => 'Branch B']);
        $groupA = $this->createBranchGroup($branchA, 'Group A');
        $groupB = $this->createBranchGroup($branchB, 'Group B');

        $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);

        $admin = $this->createUser($adminRole, $branchA, 'Admin');
        $agentA = $this->createUser($agentRole, $branchA, 'Agent A', $groupA);
        $agentB = $this->createUser($agentRole, $branchB, 'Agent B', $groupB);

        $propertyType = PropertyType::create(['name' => 'Apartment']);
        $propertyStatus = PropertyStatus::create(['name' => 'Available']);
        $ownGroupProperty = $this->createProperty($propertyType, $propertyStatus, $agentB, [
            'title' => 'Own group wins',
            'branch_group_id' => $groupA->id,
        ]);
        $fallbackProperty = $this->createProperty($propertyType, $propertyStatus, $agentA, [
            'title' => 'Fallback group',
            'branch_group_id' => null,
        ]);
        $otherProperty = $this->createProperty($propertyType, $propertyStatus, $agentB, [
            'title' => 'Other group',
            'branch_group_id' => $groupB->id,
        ]);

        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/properties?branch_group_id='.$groupA->id);

        $response->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->all();

        $this->assertContains($ownGroupProperty->id, $ids);
        $this->assertContains($fallbackProperty->id, $ids);
        $this->assertNotContains($otherProperty->id, $ids);
    }

    public function test_mop_sees_only_own_branch_group_clients_and_filter_params_do_not_expand_scope(): void
    {
        Setting::create([
            'key' => ClientAccess::VISIBILITY_SETTING_KEY,
            'value' => ClientAccess::VISIBILITY_ALL_BRANCH,
        ]);

        $branchA = Branch::create(['name' => 'Branch A']);
        $branchB = Branch::create(['name' => 'Branch B']);
        $groupA = $this->createBranchGroup($branchA, 'Group A');
        $groupB = $this->createBranchGroup($branchA, 'Group B');
        $groupC = $this->createBranchGroup($branchB, 'Group C');

        $mopRole = Role::create(['name' => 'MOP', 'slug' => 'mop']);
        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);

        $mop = $this->createUser($mopRole, $branchA, 'MOP A', $groupA);
        $agentA = $this->createUser($agentRole, $branchA, 'Agent A', $groupA);
        $agentB = $this->createUser($agentRole, $branchA, 'Agent B', $groupB);
        $agentC = $this->createUser($agentRole, $branchB, 'Agent C', $groupC);

        $allowed = $this->createClient($branchA, $agentA, $agentA, 'Allowed', 1, Client::CONTACT_KIND_BUYER, $groupA);
        $otherGroup = $this->createClient($branchA, $agentB, $agentB, 'Other group', 1, Client::CONTACT_KIND_BUYER, $groupB);
        $otherBranch = $this->createClient($branchB, $agentC, $agentC, 'Other branch', 1, Client::CONTACT_KIND_BUYER, $groupC);

        Sanctum::actingAs($mop);

        $response = $this->getJson('/api/clients')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $allowed->id)
            ->assertJsonPath('total', 1);

        $ids = collect($response->json('data'))->pluck('id')->all();
        $this->assertNotContains($otherGroup->id, $ids);
        $this->assertNotContains($otherBranch->id, $ids);

        $this->getJson('/api/clients?branch_group_id='.$groupB->id.'&responsible_agent_id='.$agentB->id)
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('total', 0);
    }

    public function test_mop_cannot_open_client_from_other_branch_group(): void
    {
        $branch = Branch::create(['name' => 'Branch A']);
        $groupA = $this->createBranchGroup($branch, 'Group A');
        $groupB = $this->createBranchGroup($branch, 'Group B');

        $mopRole = Role::create(['name' => 'MOP', 'slug' => 'mop']);
        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);

        $mop = $this->createUser($mopRole, $branch, 'MOP A', $groupA);
        $agentB = $this->createUser($agentRole, $branch, 'Agent B', $groupB);
        $foreignClient = $this->createClient($branch, $agentB, $agentB, 'Foreign', 1, Client::CONTACT_KIND_BUYER, $groupB);

        Sanctum::actingAs($mop);

        $this->getJson('/api/clients/'.$foreignClient->id)
            ->assertForbidden()
            ->assertJsonPath('code', 'RBAC_SCOPE_VIOLATION')
            ->assertJsonStructure(['trace_id']);
    }

    public function test_mop_can_create_and_view_seller_client_in_own_branch_group_and_get_consistent_duplicate_behavior(): void
    {
        $branch = Branch::create(['name' => 'Branch A']);
        $groupA = $this->createBranchGroup($branch, 'Group A');

        $mopRole = Role::create(['name' => 'MOP', 'slug' => 'mop']);
        $mop = $this->createUser($mopRole, $branch, 'MOP A', $groupA);

        Sanctum::actingAs($mop);

        $phone = '+992 90 444 5500';

        $create = $this->postJson('/api/clients', [
            'full_name' => 'Seller by MOP',
            'phone' => $phone,
            'contact_kind' => Client::CONTACT_KIND_SELLER,
        ]);

        $create
            ->assertCreated()
            ->assertJsonPath('contact_kind', Client::CONTACT_KIND_SELLER)
            ->assertJsonPath('branch_group_id', $groupA->id)
            ->assertJsonPath('created_by', $mop->id);

        $clientId = (int) $create->json('id');
        $this->assertGreaterThan(0, $clientId);

        $this->getJson('/api/clients?contact_kind=seller')
            ->assertOk()
            ->assertJsonFragment(['id' => $clientId]);

        $this->postJson('/api/clients/duplicate-check', [
            'phone' => $phone,
        ])
            ->assertOk()
            ->assertJsonPath('has_duplicates', true)
            ->assertJsonPath('visible_matches_count', 1)
            ->assertJsonPath('hidden_matches_count', 0);

        $duplicateCreate = $this->postJson('/api/clients', [
            'full_name' => 'Seller by MOP duplicate',
            'phone' => $phone,
            'contact_kind' => Client::CONTACT_KIND_SELLER,
        ]);

        $duplicateCreate
            ->assertStatus(409)
            ->assertJsonPath('duplicate_summary.has_duplicates', true)
            ->assertJsonPath('duplicate_summary.message', 'Клиент с таким контактом уже добавлен вами.')
            ->assertJsonPath('message', 'Клиент с таким контактом уже добавлен вами.');
    }

    public function test_deleted_contact_requires_confirmation_and_keeps_original_kpi_and_history(): void
    {
        $branch = Branch::create(['name' => 'Branch A']);
        $group = $this->createBranchGroup($branch, 'Group A');
        $role = Role::create(['name' => 'Agent', 'slug' => 'agent']);
        $agent = $this->createUser($role, $branch, 'Agent A', $group);
        $other = $this->createUser($role, $branch, 'Agent B', $group);
        Sanctum::actingAs($agent);
        $this->freezeTime();
        $original = now()->subDays(35);
        $id = $this->postJson('/api/clients', [
            'full_name' => 'Original', 'phone' => '918555581', 'email' => 'old@example.org', 'note' => 'History',
        ])->assertCreated()->json('id');
        DB::table('clients')->where('id', $id)->update(['created_at' => $original, 'responsible_agent_id' => $other->id]);
        $this->deleteJson("/api/clients/$id")->assertOk();
        $form = ['phone' => '+992918555581', 'full_name' => 'New'];
        $token = $this->postJson('/api/clients', $form)->assertConflict()
            ->assertJsonPath('code', 'CLIENT_DELETED')->assertJsonPath('restore.assigned_elsewhere', true)
            ->assertJsonPath('restore.full_name', 'Original')->json('restore.token');
        $this->postJson('/api/clients', ['email' => 'OLD@example.org', 'full_name' => 'New'])
            ->assertConflict()->assertJsonPath('code', 'CLIENT_DELETED');
        $this->assertSoftDeleted('clients', ['id' => $id]);
        Sanctum::actingAs($other);
        $this->postJson('/api/clients/restore', compact('token'))->assertForbidden();
        Sanctum::actingAs($agent);
        $this->postJson('/api/clients/restore', compact('token') + $form)->assertOk()
            ->assertJsonPath('id', $id)->assertJsonPath('full_name', 'Original');
        $this->postJson('/api/clients/restore', compact('token'))->assertConflict();
        $this->postJson('/api/clients', $form)->assertConflict()->assertJsonMissingPath('restore');
        $this->assertDatabaseCount('clients', 1);
        $this->assertDatabaseHas('clients', ['id' => $id, 'created_by' => $agent->id, 'created_at' => $original,
            'responsible_agent_id' => $other->id, 'note' => 'History', 'deleted_at' => null]);
        foreach (['deleted', 'restored'] as $event) {
            $this->assertDatabaseHas('crm_audit_logs', ['auditable_id' => $id, 'event' => $event]);
        }
        $report = app(\App\Services\DailyReportService::class);
        $count = new \ReflectionMethod($report, 'countNewClients');
        $this->assertSame(1, $count->invoke($report, $agent, $original->copy()->startOfDay(), $original->copy()->endOfDay()));
        $this->assertSame(0, $count->invoke($report, $agent, now()->startOfDay(), now()->endOfDay()));
        $this->deleteJson("/api/clients/$id")->assertOk();
        $this->postJson('/api/clients/restore', compact('token'))->assertConflict();
        $token = $this->postJson('/api/clients', $form)->assertConflict()->json('restore.token');
        $this->travel(16)->minutes();
        $this->postJson('/api/clients/restore', compact('token'))->assertConflict();
        $this->postJson('/api/clients/restore', ['token' => 'invalid'])->assertConflict();
        $this->assertSoftDeleted('clients', ['id' => $id]);
    }

    public function test_duplicate_policy_is_scoped_per_creator_user_and_normalized_contacts(): void
    {
        $branch = Branch::create(['name' => 'Branch A']);
        $group = $this->createBranchGroup($branch, 'Group A');
        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);

        $agentA = $this->createUser($agentRole, $branch, 'Agent A', $group);
        $agentB = $this->createUser($agentRole, $branch, 'Agent B', $group);
        $agentC = $this->createUser($agentRole, $branch, 'Agent C', $group);
        $agentD = $this->createUser($agentRole, $branch, 'Agent D', $group);
        $agentE = $this->createUser($agentRole, $branch, 'Agent E', $group);
        $agentF = $this->createUser($agentRole, $branch, 'Agent F', $group);
        $agentG = $this->createUser($agentRole, $branch, 'Agent G', $group);
        $agentH = $this->createUser($agentRole, $branch, 'Agent H', $group);
        $agentI = $this->createUser($agentRole, $branch, 'Agent I', $group);
        $agentJ = $this->createUser($agentRole, $branch, 'Agent J', $group);

        $rawPhone = '918555581';
        $normalizedPhone = ClientPhone::normalize($rawPhone);
        $this->assertNotNull($normalizedPhone);

        Sanctum::actingAs($agentA);
        $this->postJson('/api/clients', [
            'full_name' => 'A1',
            'phone' => $rawPhone,
        ])->assertCreated();

        $this->postJson('/api/clients', [
            'full_name' => 'A2 duplicate',
            'phone' => $rawPhone,
        ])->assertStatus(409)
            ->assertJsonPath('duplicate_summary.has_duplicates', true)
            ->assertJsonPath('message', 'Клиент с таким контактом уже добавлен вами.');

        Sanctum::actingAs($agentB);
        $this->postJson('/api/clients', [
            'full_name' => 'B1',
            'phone' => $rawPhone,
        ])->assertCreated();

        foreach ([$agentC, $agentD, $agentE, $agentF, $agentG, $agentH, $agentI, $agentJ] as $index => $user) {
            Sanctum::actingAs($user);
            $this->postJson('/api/clients', [
                'full_name' => 'User '.($index + 3),
                'phone' => $rawPhone,
            ])->assertCreated();
        }

        Sanctum::actingAs($agentA);
        $this->postJson('/api/clients', [
            'full_name' => 'A normalized 1',
            'phone' => '+992 91 855 55 81',
        ])->assertStatus(409);
        $this->postJson('/api/clients', [
            'full_name' => 'A normalized 2',
            'phone' => '992918555581',
        ])->assertStatus(409);
        $this->postJson('/api/clients', [
            'full_name' => 'A normalized 3',
            'phone' => '0918555581',
        ])->assertStatus(409);

        $this->postJson('/api/clients', [
            'full_name' => 'A with same phone and other email',
            'phone' => $rawPhone,
            'email' => 'another@example.com',
        ])->assertStatus(409);

        $this->postJson('/api/clients', [
            'full_name' => 'A unique phone with email',
            'phone' => '918555582',
            'email' => 'a@example.com',
        ])->assertCreated();

        $this->postJson('/api/clients', [
            'full_name' => 'A duplicate by same email',
            'phone' => '918555583',
            'email' => 'A@EXAMPLE.COM',
        ])->assertStatus(409)
            ->assertJsonPath('duplicate_summary.has_duplicates', true);

        $this->assertSame(
            10,
            Client::query()->where('phone_normalized', $normalizedPhone)->count()
        );
    }

    public function test_store_with_property_context_attaches_existing_client_and_merges_contact_kind_for_owner(): void
    {
        $branch = Branch::create(['name' => 'Branch A']);
        $group = $this->createBranchGroup($branch, 'Group A');
        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);
        $agent = $this->createUser($agentRole, $branch, 'Agent A', $group);

        $propertyType = PropertyType::create(['name' => 'Apartment', 'slug' => 'apartment']);
        $propertyStatus = PropertyStatus::create(['name' => 'Available', 'slug' => 'available']);
        $property = $this->createProperty($propertyType, $propertyStatus, $agent);

        $existingClient = Client::create([
            'full_name' => 'Existing Buyer',
            'phone' => '+992 90 777 1111',
            'phone_normalized' => ClientPhone::normalize('+992 90 777 1111'),
            'branch_id' => $branch->id,
            'branch_group_id' => $group->id,
            'created_by' => $agent->id,
            'responsible_agent_id' => $agent->id,
            'client_type_id' => 1,
            'contact_kind' => Client::CONTACT_KIND_BUYER,
            'status' => 'active',
        ]);

        Sanctum::actingAs($agent);

        $response = $this->postJson('/api/clients', [
            'full_name' => 'Seller With Same Phone',
            'phone' => '+992 90 777 1111',
            'contact_kind' => Client::CONTACT_KIND_SELLER,
            'context_type' => 'property',
            'context_id' => $property->id,
            'property_relation' => 'owner',
        ]);

        $response->assertOk()
            ->assertJsonPath('attached_existing', true)
            ->assertJsonPath('client.id', $existingClient->id);

        $property->refresh();
        $existingClient->refresh();

        $this->assertSame($existingClient->id, $property->owner_client_id);
        $this->assertSame('Existing Buyer', $property->owner_name);
        $this->assertSame('+992 90 777 1111', $property->owner_phone);
        $this->assertSame(Client::CONTACT_KIND_BOTH, $existingClient->contact_kind);
    }

    public function test_rop_collaborators_hide_foreign_profiles_and_reject_cross_group_assignment_atomically(): void
    {
        if (!Schema::hasColumn('users', 'deleted_at')) Schema::table('users', fn (Blueprint $table) => $table->timestamp('deleted_at')->nullable());
        $branch = Branch::create(['name' => 'Branch']);
        $a = $this->createBranchGroup($branch, 'A');
        $b = $this->createBranchGroup($branch, 'B');
        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);
        $ropRole = Role::create(['name' => 'ROP', 'slug' => 'rop']);
        $owner = $this->createUser($agentRole, $branch, 'Owner', $a);
        $colleague = $this->createUser($agentRole, $branch, 'Same group', $a);
        $foreign = $this->createUser($agentRole, $branch, 'Historical collaborator', $b);
        $rop = $this->createUser($ropRole, $branch, 'ROP');
        $rop->supervisedGroups()->attach($a->id);
        $client = $this->createClient($branch, $owner, $owner, 'Client', 1, Client::CONTACT_KIND_BUYER, $a);
        $client->collaborators()->attach($foreign->id, ['role' => Client::COLLABORATOR_ROLE_VIEWER]);
        Sanctum::actingAs($rop);
        $url = '/api/clients/'.$client->id.'/collaborators';
        $data = $this->getJson($url)->assertOk()->json();
        $row = collect($data)->firstWhere('user_id', $foreign->id);
        $this->assertSame('Historical collaborator', $row['name']);
        $this->assertArrayNotHasKey('phone', $row);
        $this->assertArrayNotHasKey('role_slug', $row);
        $this->assertSame($owner->phone, collect($data)->firstWhere('user_id', $owner->id)['phone']);
        // Even supervising both groups must not assign B to a client in A.
        $rop->supervisedGroups()->attach($b->id);
        $before = DB::table('client_collaborators')->get()->toArray();
        $this->postJson($url, ['user_id' => $foreign->id])->assertForbidden();
        $this->assertEquals($before, DB::table('client_collaborators')->get()->toArray());
        $this->postJson($url, ['user_id' => $colleague->id])->assertOk();
        $this->assertDatabaseHas('client_collaborators', ['client_id' => $client->id, 'user_id' => $colleague->id]);
    }

    public function test_contact_operations_work_while_crm_is_admin_only(): void
    {
        config(['crm.administrators_only' => true]);
        app(ClientAccess::class)->setAgentCanViewSellers(true);
        $branch = Branch::create(['name' => 'Contact branch']);
        $group = $this->createBranchGroup($branch, 'Contact group');
        foreach (['agent', 'mop', 'intern'] as $index => $slug) {
            $role = Role::create(['name' => $slug, 'slug' => $slug]);
            $actor = $this->createUser($role, $branch, 'Contact '.$slug, $group);
            Sanctum::actingAs($actor);
            $this->getJson('/api/clients/settings')->assertOk();
            foreach (['seller', 'buyer', 'both'] as $kindIndex => $kind) {
                $phone = '+99290011'.$index.$kindIndex.'00';
                $payload = ['full_name' => 'Contact '.$slug.' '.$kind, 'phone' => $phone, 'contact_kind' => $kind];
                $this->postJson('/api/clients/duplicate-check', ['phone' => $phone])->assertOk()->assertJsonPath('has_duplicates', false);
                $response = $this->postJson('/api/clients', $payload)->assertCreated()->assertJsonPath('created_by', $actor->id);
                $id = $response->json('id');
                $this->getJson('/api/clients?search='.urlencode($payload['full_name']))->assertOk()->assertJsonFragment(['id' => $id]);
                $this->getJson('/api/clients/'.$id)->assertOk();
                $this->postJson('/api/clients', $payload)->assertStatus(409);
                $this->getJson('/api/clients/'.$id.'?include=activities')->assertForbidden();
                $this->putJson('/api/clients/'.$id, ['full_name' => 'CRM edit'])->assertForbidden();
                $this->deleteJson('/api/clients/'.$id)->assertForbidden();
            }
            $this->getJson('/api/clients')->assertForbidden();
            $this->getJson('/api/crm/tasks')->assertForbidden();
            $this->getJson('/api/deals')->assertForbidden();
            $this->patchJson('/api/clients/settings', ['agent_can_view_sellers' => true])->assertForbidden();
            $this->postJson('/api/clients/attach-existing', ['context_type' => 'deal', 'client_id' => $id])->assertForbidden();
        }
    }

    public function test_property_duplicate_attachment_works_in_admin_only_mode(): void
    {
        config(['crm.administrators_only' => true]);
        $this->test_store_with_property_context_attaches_existing_client_and_merges_contact_kind_for_owner();
    }

    public function test_contact_lookup_keeps_branch_and_group_scope_in_admin_only_mode(): void
    {
        config(['crm.administrators_only' => true]);
        $branch = Branch::create(['name' => 'Branch A']);
        $other = Branch::create(['name' => 'Branch B']);
        $group = $this->createBranchGroup($branch, 'Group A');
        $foreignGroup = $this->createBranchGroup($other, 'Group B');
        $role = Role::create(['name' => 'MOP', 'slug' => 'mop']);
        $actor = $this->createUser($role, $branch, 'Actor', $group);
        $foreign = $this->createUser($role, $other, 'Foreign', $foreignGroup);
        $contact = $this->createClient($other, $foreign, $foreign, 'Hidden contact', 1, Client::CONTACT_KIND_BUYER, $foreignGroup);
        Sanctum::actingAs($actor);
        $this->getJson('/api/clients?search=Hidden&branch_id='.$other->id)->assertOk()->assertJsonMissing(['id' => $contact->id]);
        $this->getJson('/api/clients/'.$contact->id)->assertForbidden();
        $this->postJson('/api/clients/attach-existing', ['client_id' => $contact->id])->assertForbidden();
    }

    private function createUser(Role $role, Branch $branch, string $name, ?BranchGroup $branchGroup = null): User
    {
        return User::create([
            'name' => $name,
            'phone' => (string) ++$this->phoneCounter,
            'password' => bcrypt('password'),
            'role_id' => $role->id,
            'branch_id' => $branch->id,
            'branch_group_id' => $branchGroup?->id,
            'status' => 'active',
        ]);
    }

    private function createBranchGroup(
        Branch $branch,
        string $name,
        string $contactVisibilityMode = BranchGroup::CONTACT_VISIBILITY_GROUP_ONLY
    ): BranchGroup {
        return BranchGroup::create([
            'branch_id' => $branch->id,
            'name' => $name,
            'contact_visibility_mode' => $contactVisibilityMode,
        ]);
    }

    private function createClient(
        Branch $branch,
        User $creator,
        User $responsibleAgent,
        string $fullName,
        int $clientTypeId = 1,
        string $contactKind = Client::CONTACT_KIND_BUYER,
        ?BranchGroup $branchGroup = null
    ): Client {
        return Client::create([
            'full_name' => $fullName,
            'phone' => '+992900000'.random_int(100, 999),
            'phone_normalized' => '992900000'.random_int(100, 999),
            'branch_id' => $branch->id,
            'branch_group_id' => $branchGroup?->id,
            'created_by' => $creator->id,
            'responsible_agent_id' => $responsibleAgent->id,
            'client_type_id' => $clientTypeId,
            'contact_kind' => $contactKind,
            'status' => 'active',
        ]);
    }

    private function createProperty(
        PropertyType $propertyType,
        PropertyStatus $propertyStatus,
        User $creator,
        array $overrides = []
    ): Property {
        return Property::create(array_merge([
            'title' => 'Test property',
            'type_id' => $propertyType->id,
            'status_id' => $propertyStatus->id,
            'price' => 250000,
            'currency' => 'TJS',
            'offer_type' => 'sale',
            'moderation_status' => 'approved',
            'created_by' => $creator->id,
            'agent_id' => $creator->id,
        ], $overrides));
    }
}
