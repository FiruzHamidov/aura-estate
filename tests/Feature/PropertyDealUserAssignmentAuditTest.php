<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

use App\Models\Branch;
use App\Models\Property;
use App\Models\PropertyStatus;
use App\Models\PropertyType;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PropertyDealUserAssignmentAuditTest extends TestCase
{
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
            $table->unsignedBigInteger('branch_group_id')->nullable();
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->enum('auth_method', ['password', 'sms'])->default('password');
            $table->rememberToken()->nullable();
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

        Schema::create('clients', function (Blueprint $table) {
            $table->id();
            $table->string('full_name');
            $table->string('phone')->nullable();
            $table->string('phone_normalized')->nullable();
            $table->unsignedBigInteger('client_type_id')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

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

        Schema::create('building_types', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->timestamps();
        });

        Schema::create('crm_deal_pipelines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->string('code')->nullable();
            $table->string('type')->nullable();
            $table->integer('sort_order')->default(0);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->text('meta')->nullable();
            $table->timestamps();
        });

        Schema::create('properties', function (Blueprint $table) {
            $table->id();
            $table->string('title')->nullable();
            $table->unsignedBigInteger('type_id')->nullable();
            $table->unsignedBigInteger('status_id')->nullable();
            $table->decimal('price', 15, 2)->nullable();
            $table->string('currency', 3)->nullable();
            $table->string('offer_type')->nullable();
            $table->string('moderation_status')->default('approved');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('agent_id')->nullable();
            $table->unsignedBigInteger('owner_client_id')->nullable();
            $table->unsignedBigInteger('buyer_client_id')->nullable();
            $table->string('owner_name')->nullable();
            $table->string('owner_phone')->nullable();
            $table->string('buyer_full_name')->nullable();
            $table->string('buyer_phone')->nullable();
            $table->decimal('deposit_amount', 15, 2)->nullable();
            $table->string('deposit_currency', 3)->nullable();
            $table->timestamp('deposit_received_at')->nullable();
            $table->timestamp('deposit_taken_at')->nullable();
            $table->unsignedBigInteger('deposit_user_id')->nullable();
            $table->decimal('company_expected_income', 15, 2)->nullable();
            $table->string('company_expected_income_currency', 3)->nullable();
            $table->timestamp('planned_contract_signed_at')->nullable();
            $table->decimal('actual_sale_price', 15, 2)->nullable();
            $table->string('actual_sale_currency', 3)->nullable();
            $table->decimal('company_commission_amount', 15, 2)->nullable();
            $table->string('company_commission_currency', 3)->nullable();
            $table->string('money_holder')->nullable();
            $table->timestamp('money_received_at')->nullable();
            $table->timestamp('contract_signed_at')->nullable();
            $table->unsignedBigInteger('sale_user_id')->nullable();
            $table->timestamp('sold_at')->nullable();
            $table->string('listing_type')->nullable();
            $table->text('status_comment')->nullable();
            $table->timestamps();
        });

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
    }

    public function test_audit_deposit_and_sale_user_assignment_endpoints(): void
    {
        $branchA = Branch::create(['name' => 'Branch A']);
        $branchB = Branch::create(['name' => 'Branch B']);

        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);
        $ropRole = Role::create(['name' => 'ROP', 'slug' => 'rop']);

        $owner = $this->makeUser($agentRole, $branchA->id, 'owner');
        $sameBranchAgent45 = $this->makeUser($agentRole, $branchA->id, 'agent45');
        $sameBranchAgent52 = $this->makeUser($agentRole, $branchA->id, 'agent52');
        $sameBranchRop = $this->makeUser($ropRole, $branchA->id, 'rop');
        $otherBranchAgent = $this->makeUser($agentRole, $branchB->id, 'other');

        $type = PropertyType::create(['name' => 'Apartment']);
        $status = PropertyStatus::create(['name' => 'New']);

        Property::unsetEventDispatcher();

        $property = Property::create([
            'title' => 'Audit Property',
            'type_id' => $type->id,
            'status_id' => $status->id,
            'price' => 100000,
            'currency' => 'USD',
            'offer_type' => 'sale',
            'moderation_status' => 'approved',
            'created_by' => $owner->id,
            'agent_id' => $owner->id,
        ]);

        $cases = [];

        Sanctum::actingAs($owner);

        $cases[] = $this->runCase('A1_post_deposit_explicit_deposit_user_id', 'postJson', "/api/properties/{$property->id}/deal", [
            'deal_status' => 'deposit',
            'version' => 0,
            'deposit_user_id' => $sameBranchAgent45->id,
            'buyer_full_name' => 'Buyer One',
            'buyer_phone' => '900000111',
            'deposit_amount' => 1000,
            'deposit_currency' => 'USD',
            'deposit_received_at' => '2026-05-01',
            'planned_contract_signed_at' => '2026-05-15',
            'company_expected_income' => 200,
            'company_expected_income_currency' => 'USD',
            'money_holder' => 'company',
        ], $property->id);

        $cases[] = $this->runCase('A2_post_deposit_without_deposit_user_id_autofill_current_user', 'postJson', "/api/properties/{$property->id}/deal", [
            'deal_status' => 'deposit',
            'version' => 0,
            'buyer_full_name' => 'Buyer Two',
            'buyer_phone' => '900000112',
            'deposit_amount' => 1100,
            'deposit_currency' => 'USD',
            'deposit_received_at' => '2026-05-02',
            'planned_contract_signed_at' => '2026-05-16',
            'company_expected_income' => 210,
            'company_expected_income_currency' => 'USD',
            'money_holder' => 'company',
        ], $property->id);

        $cases[] = $this->runCase('B1_post_sold_explicit_sale_user_id', 'postJson', "/api/properties/{$property->id}/deal", [
            'deal_status' => 'sold',
            'version' => 0,
            'sale_user_id' => $sameBranchAgent52->id,
            'actual_sale_price' => 120000,
            'actual_sale_currency' => 'USD',
            'company_commission_amount' => 3000,
            'company_commission_currency' => 'USD',
        ], $property->id);

        $cases[] = $this->runCase('B2_post_sold_without_sale_user_id_autofill_current_user', 'postJson', "/api/properties/{$property->id}/deal", [
            'deal_status' => 'sold',
            'version' => 0,
            'actual_sale_price' => 121000,
            'actual_sale_currency' => 'USD',
            'company_commission_amount' => 3050,
            'company_commission_currency' => 'USD',
        ], $property->id);

        Sanctum::actingAs($sameBranchRop);

        $cases[] = $this->runCase('C1_rop_post_deposit_can_assign_other_agent_same_branch', 'postJson', "/api/properties/{$property->id}/deal", [
            'deal_status' => 'deposit',
            'version' => 0,
            'deposit_user_id' => $sameBranchAgent45->id,
            'buyer_full_name' => 'Buyer Three',
            'buyer_phone' => '900000113',
            'deposit_amount' => 1300,
            'deposit_currency' => 'USD',
            'deposit_received_at' => '2026-05-03',
            'planned_contract_signed_at' => '2026-05-17',
            'company_expected_income' => 215,
            'company_expected_income_currency' => 'USD',
            'money_holder' => 'company',
        ], $property->id);

        $cases[] = $this->runCase('C2_rop_post_sold_can_assign_other_agent_same_branch', 'postJson', "/api/properties/{$property->id}/deal", [
            'deal_status' => 'sold',
            'version' => 0,
            'sale_user_id' => $sameBranchAgent52->id,
            'actual_sale_price' => 123000,
            'actual_sale_currency' => 'USD',
            'company_commission_amount' => 3100,
            'company_commission_currency' => 'USD',
        ], $property->id);

        $cases[] = $this->runCase('E1_post_deposit_nonexistent_deposit_user_id', 'postJson', "/api/properties/{$property->id}/deal", [
            'deal_status' => 'deposit',
            'version' => 0,
            'deposit_user_id' => 999999,
            'buyer_full_name' => 'Buyer Four',
            'buyer_phone' => '900000114',
            'deposit_amount' => 1500,
            'deposit_currency' => 'USD',
            'deposit_received_at' => '2026-05-04',
            'planned_contract_signed_at' => '2026-05-18',
            'company_expected_income' => 220,
            'company_expected_income_currency' => 'USD',
            'money_holder' => 'company',
        ], $property->id);

        $cases[] = $this->runCase('E2_post_sold_nonexistent_sale_user_id', 'postJson', "/api/properties/{$property->id}/deal", [
            'deal_status' => 'sold',
            'version' => 0,
            'sale_user_id' => 999998,
            'actual_sale_price' => 124000,
            'actual_sale_currency' => 'USD',
            'company_commission_amount' => 3150,
            'company_commission_currency' => 'USD',
        ], $property->id);

        $cases[] = $this->runCase('E3_rop_assign_out_of_scope_user_from_other_branch', 'postJson', "/api/properties/{$property->id}/deal", [
            'deal_status' => 'deposit',
            'version' => 0,
            'deposit_user_id' => $otherBranchAgent->id,
            'buyer_full_name' => 'Buyer Five',
            'buyer_phone' => '900000115',
            'deposit_amount' => 1550,
            'deposit_currency' => 'USD',
            'deposit_received_at' => '2026-05-05',
            'planned_contract_signed_at' => '2026-05-19',
            'company_expected_income' => 230,
            'company_expected_income_currency' => 'USD',
            'money_holder' => 'company',
        ], $property->id);

        $reportPath = storage_path('app/property_deal_user_assignment_audit.json');
        File::ensureDirectoryExists(dirname($reportPath));
        File::put($reportPath, json_encode([
            'property_id' => $property->id,
            'users' => [
                'owner' => $owner->id,
                'same_branch_agent_45' => $sameBranchAgent45->id,
                'same_branch_agent_52' => $sameBranchAgent52->id,
                'rop' => $sameBranchRop->id,
                'other_branch_agent' => $otherBranchAgent->id,
            ],
            'cases' => $cases,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        $this->assertTrue(true);
    }

    public function test_custom_role_deal_assignment_and_colleague_grants_are_independent(): void
    {
        $branch = Branch::create(['name' => 'Branch']);
        $role = Role::create(['name' => 'Custom deal worker', 'slug' => 'custom_deal_worker']);
        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);
        $actor = $this->makeUser($role, $branch->id, 'custom-deal-worker');
        $other = $this->makeUser($agentRole, $branch->id, 'other-agent');
        $type = PropertyType::create(['name' => 'Apartment']);
        $status = PropertyStatus::create(['name' => 'New']);
        Property::unsetEventDispatcher();
        $own = $this->makeProperty($actor, $type, $status);
        $colleague = $this->makeProperty($other, $type, $status);
        (require database_path('migrations/2026_10_10_000000_add_role_permissions.php'))->up();
        $access = app(\App\Services\PropertyModeration\PropertyModerationAccess::class);
        $base = ['properties.edit', 'properties.deal.manage'];
        $role->forceFill(['permissions' => $base])->save();
        Sanctum::actingAs($actor->fresh());
        $this->getJson('/api/properties/'.$own->id.'/deposit-agents')->assertForbidden();
        $this->assertFalse($access->capabilities($actor->fresh(), $own)['can_assign_deal_users']);
        $this->postJson('/api/properties/'.$own->id.'/deal', $this->depositPayload(['deposit_user_id' => $other->id]))->assertForbidden();
        $role->forceFill(['permissions' => [...$base, 'properties.deal.assign_users']])->save();
        Sanctum::actingAs($actor->fresh());
        $this->assertTrue($access->capabilities($actor->fresh(), $own)['can_assign_deal_users']);
        $this->postJson('/api/properties/'.$own->id.'/deal', $this->depositPayload(['deposit_user_id' => $other->id]))->assertOk();
        $role->forceFill(['permissions' => $base])->save();
        Sanctum::actingAs($actor->fresh());
        $this->getJson('/api/properties/'.$own->id.'/deposit-agents')->assertForbidden();
        $this->assertFalse($access->capabilities($actor->fresh(), $own)['can_assign_deal_users']);
        $this->postJson('/api/properties/'.$own->id.'/deal', $this->depositPayload(['deposit_user_id' => $other->id]))->assertOk();
        $this->assertSame($other->id, $own->fresh()->deposit_user_id);
        $this->postJson('/api/properties/'.$colleague->id.'/deal', $this->depositPayload())->assertForbidden();
        $role->forceFill(['permissions' => [...$base, 'properties.deal.assign_users', 'properties.deal.colleague']])->save();
        Sanctum::actingAs($actor->fresh());
        $this->postJson('/api/properties/'.$colleague->id.'/deal', $this->depositPayload())->assertOk();
        $this->postJson('/api/properties/'.$colleague->id.'/deal', $this->salePayload(['sale_user_id' => $other->id]))->assertForbidden();
        $this->postJson('/api/properties/'.$colleague->id.'/deal', $this->salePayload(['sale_user_id' => $actor->id]))->assertOk();
        $this->assertSame($actor->id, $colleague->fresh()->sale_user_id);
    }

    public function test_agent_can_find_and_save_a_deposit_recipient_from_another_branch(): void
    {
        $a = Branch::create(['name' => 'Branch A']);
        $b = Branch::create(['name' => 'Branch B']);
        $role = Role::create(['name' => 'Agent', 'slug' => 'agent']);
        $actor = $this->makeUser($role, $a->id, 'actor');
        $recipient = $this->makeUser($role, $b->id, 'recipient');
        $this->makeUser($role, $b->id, 'inactive')->forceFill(['status' => 'inactive'])->save();
        Property::unsetEventDispatcher();
        $property = $this->makeProperty($actor, PropertyType::create(['name' => 'Apartment']), PropertyStatus::create(['name' => 'New']));
        Sanctum::actingAs($actor);
        $this->getJson("/api/properties/{$property->id}/deposit-agents")->assertOk()->assertJsonCount(2)
            ->assertJsonFragment(['id' => $recipient->id, 'name' => $recipient->name, 'branch' => ['name' => 'Branch B']])
            ->assertJsonMissingPath('0.phone')->assertJsonMissingPath('1.phone');
        $this->postJson("/api/properties/{$property->id}/deal", $this->depositPayload([
            'deposit_user_id' => $recipient->id,
        ]))->assertOk();
        $this->assertSame($recipient->id, $property->fresh()->deposit_user_id);
    }

    public function test_agent_can_deposit_or_sell_another_agents_property_from_any_branch_but_can_only_assign_self_as_seller(): void
    {
        $branchA = Branch::create(['name' => 'Branch A']);
        $branchB = Branch::create(['name' => 'Branch B']);

        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);

        $agentA = $this->makeUser($agentRole, $branchA->id, 'agent-a');
        $agentB = $this->makeUser($agentRole, $branchA->id, 'agent-b');
        $agentC = $this->makeUser($agentRole, $branchB->id, 'agent-c');

        $type = PropertyType::create(['name' => 'Apartment']);
        $status = PropertyStatus::create(['name' => 'New']);

        Property::unsetEventDispatcher();

        $sameBranchProperty = $this->makeProperty($agentB, $type, $status);
        $otherBranchProperty = $this->makeProperty($agentC, $type, $status);

        Sanctum::actingAs($agentA);

        $this->postJson("/api/properties/{$sameBranchProperty->id}/deal", $this->depositPayload())
            ->assertOk();

        $sameBranchProperty->refresh();
        $this->assertSame('deposit', $sameBranchProperty->moderation_status);
        $this->assertSame($agentA->id, $sameBranchProperty->deposit_user_id);

        $this->postJson("/api/properties/{$sameBranchProperty->id}/deal", $this->salePayload())
            ->assertOk();

        $this->assertSame('sold', $sameBranchProperty->fresh()->moderation_status);
        $this->assertSame($agentA->id, $sameBranchProperty->fresh()->sale_user_id);
        $this->assertNotNull($sameBranchProperty->fresh()->sold_at);

        $this->postJson("/api/properties/{$sameBranchProperty->id}/deal", $this->salePayload([
            'sale_user_id' => $agentB->id,
        ]))->assertForbidden();

        $this->assertSame($agentA->id, $sameBranchProperty->fresh()->sale_user_id);

        $this->postJson("/api/properties/{$otherBranchProperty->id}/deal", $this->depositPayload())
            ->assertOk();

        $this->assertSame('deposit', $otherBranchProperty->fresh()->moderation_status);
        $this->assertSame($agentA->id, $otherBranchProperty->fresh()->deposit_user_id);

        $this->postJson("/api/properties/{$otherBranchProperty->id}/deal", $this->salePayload())
            ->assertOk();

        $this->assertSame('sold', $otherBranchProperty->fresh()->moderation_status);
        $this->assertSame($agentA->id, $otherBranchProperty->fresh()->sale_user_id);
    }

    public function test_colleague_can_save_a_deposit_with_the_displayed_version_and_cannot_overwrite_it(): void
    {
        [$owner, $property] = $this->workflowFixture();
        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);
        $colleague = $this->makeUser($agentRole, $owner->branch_id, 'colleague');
        $property->forceFill(['moderation_version' => 2])->saveQuietly();
        Sanctum::actingAs($colleague);

        $url = '/api/properties/'.$property->id;
        $version = $this->getJson($url)->assertOk()
            ->assertJsonPath('capabilities.can_manage_deal', true)
            ->assertJsonPath('capabilities.can_edit', false)
            ->assertJsonMissingPath('open_moderation_cases')
            ->assertJsonPath('moderation_version', 2)->json('moderation_version');

        $this->postJson($url.'/deal', $this->depositPayload(['version' => $version]))->assertOk();
        $this->postJson($url.'/deal', $this->depositPayload(['version' => $version, 'deposit_amount' => 2000]))
            ->assertConflict();
        $property->refresh();
        $this->assertSame(3, $property->moderation_version);
        $this->assertEquals(1000, $property->deposit_amount);
    }

    public function test_colleague_can_read_deposit_then_close_and_reopen_their_deal_without_listing_edit_access(): void
    {
        [$owner, $property] = $this->workflowFixture();
        $role = Role::create(['name' => 'Agent', 'slug' => 'agent']);
        $branch = Branch::create(['name' => 'Other branch']);
        $seller = $this->makeUser($role, $branch->id, 'seller');
        $stranger = $this->makeUser($role, $branch->id, 'stranger');
        Schema::table('clients', fn (Blueprint $table) => $table->string('contact_kind')->nullable());
        $buyer = \App\Models\Client::create(['full_name' => 'Deal buyer', 'phone' => '900000111', 'contact_kind' => 'buyer']);
        $property->forceFill(['buyer_client_id' => $buyer->id])->saveQuietly();
        Sanctum::actingAs($seller);
        $url = '/api/properties/'.$property->id;
        $this->getJson($url)->assertOk()->assertJsonPath('capabilities.can_edit', false)
            ->assertJsonPath('capabilities.can_manage_deal', true)->assertJsonPath('moderation_version', 1);
        $this->postJson($url.'/deal', $this->depositPayload(['version' => 1, 'buyer_client_id' => $buyer->id]))->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('moderation_version', 2)
            ->assertJsonPath('buyer_client.id', $buyer->id)->assertJsonPath('deposit_user_id', $seller->id)
            ->assertJsonPath('planned_contract_signed_at', '2026-05-15')
            ->assertJsonMissingPath('owner_phone')->assertJsonMissingPath('owner_client')
            ->assertJsonMissingPath('open_moderation_cases');
        $this->getJson($url.'/duplicate-candidates')->assertForbidden();
        $this->postJson($url.'/deal', $this->salePayload(['version' => 2, 'sale_user_id' => $owner->id]))->assertForbidden();
        $this->postJson($url.'/deal', $this->salePayload(['version' => 2, 'sale_user_id' => $seller->id]))->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('moderation_version', 3)
            ->assertJsonPath('deal_status', 'sold')->assertJsonPath('sale_user_id', $seller->id)
            ->assertJsonPath('capabilities.can_edit', false)->assertJsonPath('buyer_client.id', $buyer->id);
        $this->postJson($url.'/deal', $this->salePayload(['version' => 2]))->assertConflict();
        $this->postJson($url.'/deal', $this->salePayload(['version' => 3, 'sale_user_id' => $seller->id]))->assertOk();
        Sanctum::actingAs($stranger);
        $this->getJson($url)->assertNotFound();
        Sanctum::actingAs($owner);
        $this->getJson($url)->assertOk();
    }

    public function test_deal_participation_does_not_grant_access_to_drafts_or_override_revoked_permissions(): void
    {
        [$owner, $property] = $this->workflowFixture();
        $role = Role::create(['name' => 'Agent', 'slug' => 'agent']);
        $seller = $this->makeUser($role, $owner->branch_id, 'seller');
        $property->forceFill(['sale_user_id' => $seller->id, 'publication_status' => 'draft', 'deal_status' => 'available'])->saveQuietly();
        Sanctum::actingAs($seller);
        $this->getJson('/api/properties/'.$property->id)->assertNotFound();
        $property->forceFill(['publication_status' => 'archived', 'deal_status' => 'sold', 'moderation_status' => 'sold'])->saveQuietly();
        Schema::table('roles', fn (Blueprint $table) => $table->json('permissions')->nullable());
        $role->forceFill(['permissions' => []])->save();
        Sanctum::actingAs($seller->fresh());
        $this->getJson('/api/properties/'.$property->id)->assertNotFound();
    }

    public function test_agent_can_assign_deposit_sale_and_shared_agent_to_same_branch_user(): void
    {
        $branchA = Branch::create(['name' => 'Branch A']);

        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);

        $agentA = $this->makeUser($agentRole, $branchA->id, 'agent-a');
        $agentB = $this->makeUser($agentRole, $branchA->id, 'agent-b');

        $type = PropertyType::create(['name' => 'Apartment']);
        $status = PropertyStatus::create(['name' => 'New']);

        Property::unsetEventDispatcher();

        $property = $this->makeProperty($agentA, $type, $status);

        Sanctum::actingAs($agentA);

        $this->postJson("/api/properties/{$property->id}/deal", $this->depositPayload([
            'deposit_user_id' => $agentB->id,
        ]))->assertOk();

        $this->postJson("/api/properties/{$property->id}/deal", $this->salePayload([
            'sale_user_id' => $agentB->id,
        ]))->assertOk();

        $this->postJson("/api/properties/{$property->id}/deal", $this->salePayload([
            'sale_user_id' => $agentB->id,
            'agents' => [
                ['agent_id' => $agentB->id, 'role' => 'partner'],
            ],
        ]))->assertOk();

        $property->refresh();
        $this->assertSame('sold', $property->moderation_status);
        $this->assertSame($agentB->id, $property->deposit_user_id);
        $this->assertSame($agentB->id, $property->sale_user_id);
        $this->assertNotNull($property->sold_at);
        $this->assertTrue($property->saleAgents()->where('users.id', $agentB->id)->exists());
    }

    public function test_agent_can_assign_deposit_sale_and_shared_agent_to_other_branch_user(): void
    {
        $branchA = Branch::create(['name' => 'Branch A']);
        $branchB = Branch::create(['name' => 'Branch B']);

        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);

        $agentA = $this->makeUser($agentRole, $branchA->id, 'agent-a');
        $agentB = $this->makeUser($agentRole, $branchB->id, 'agent-b');

        $type = PropertyType::create(['name' => 'Apartment']);
        $status = PropertyStatus::create(['name' => 'New']);

        Property::unsetEventDispatcher();

        $property = $this->makeProperty($agentA, $type, $status);

        Sanctum::actingAs($agentA);

        $this->postJson("/api/properties/{$property->id}/deal", $this->depositPayload([
            'deposit_user_id' => $agentB->id,
        ]))->assertOk();

        $property->refresh();
        $this->assertSame('deposit', $property->moderation_status);
        $this->assertSame($agentB->id, $property->deposit_user_id);

        $this->postJson("/api/properties/{$property->id}/deal", $this->salePayload([
            'sale_user_id' => $agentB->id,
        ]))->assertOk();

        $property->refresh();
        $this->assertSame('sold', $property->moderation_status);
        $this->assertSame($agentB->id, $property->sale_user_id);
        $this->assertNotNull($property->sold_at);

        $this->postJson("/api/properties/{$property->id}/deal", $this->salePayload([
            'sale_user_id' => $agentA->id,
            'agents' => [
                ['agent_id' => $agentB->id, 'role' => 'partner'],
            ],
        ]))->assertOk();

        $property->refresh();
        $this->assertSame('sold', $property->moderation_status);
        $this->assertTrue($property->saleAgents()->where('users.id', $agentB->id)->exists());
    }

    public function test_agent_can_save_sale_with_existing_deposit_user_id(): void
    {
        $branchA = Branch::create(['name' => 'Branch A']);

        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);

        $agentA = $this->makeUser($agentRole, $branchA->id, 'agent-a');
        $agentB = $this->makeUser($agentRole, $branchA->id, 'agent-b');

        $type = PropertyType::create(['name' => 'Apartment']);
        $status = PropertyStatus::create(['name' => 'New']);

        Property::unsetEventDispatcher();

        $property = $this->makeProperty($agentA, $type, $status);
        $property->update([
            'moderation_status' => 'deposit',
            'deposit_user_id' => $agentB->id,
            'deposit_amount' => 1000,
            'deposit_currency' => 'USD',
            'deposit_received_at' => '2026-05-01',
        ]);

        Sanctum::actingAs($agentA);

        $this->postJson("/api/properties/{$property->id}/deal", $this->salePayload([
            'deposit_user_id' => $agentB->id,
            'sale_user_id' => $agentA->id,
        ]))->assertOk();

        $property->refresh();
        $this->assertSame('sold', $property->moderation_status);
        $this->assertSame($agentB->id, $property->deposit_user_id);
        $this->assertSame($agentA->id, $property->sale_user_id);
        $this->assertNotNull($property->sold_at);
    }

    public function test_advertising_receivers_are_scoped_and_cannot_manage_payments(): void
    {
        [$admin, $property] = $this->workflowFixture();
        Schema::table("users", fn (Blueprint $table) => $table->softDeletes());
        Schema::table('properties', fn (Blueprint $table) => $table->unsignedBigInteger('branch_group_id')->nullable());
        foreach (['2026_03_09_120000_create_branch_groups_table','2026_09_08_120000_create_rop_group_access',
            '2026_12_26_193000_create_advertising_payments','2026_12_26_200000_add_target_to_advertising_payments'] as $migration) {
            (require database_path("migrations/$migration.php"))->up();
        }
        $branch = $admin->branch_id;
        $group = DB::table('branch_groups')->insertGetId(['name'=>'Team','branch_id'=>$branch]);
        $agent = $this->makeUser(Role::create(['name'=>'Agent','slug'=>'agent']), $branch, 'agent');
        $agent->forceFill(['branch_group_id'=>$group])->save();
        $rop = $this->makeUser(Role::create(['name'=>'ROP','slug'=>'rop']), $branch, 'rop');
        $rop->supervisedGroups()->attach($group);
        $director = $this->makeUser(Role::create(['name'=>'Director','slug'=>'branch_director']), $branch, 'director');
        $outside = $this->makeUser($agent->role, Branch::create(['name'=>'Other'])->id, 'outside');
        $property->forceFill(['agent_id'=>$agent->id,'branch_id'=>$branch,'branch_group_id'=>$group])->saveQuietly();
        $url = "/api/properties/$property->id/advertising-payments";
        foreach ([$agent, $rop, $director] as $actor) {
            Sanctum::actingAs($actor);
            $this->getJson($url)->assertOk()->assertJsonPath('can_void',false)->assertJsonCount(0,'payments')
                ->assertJsonFragment(['id'=>$agent->id,'name'=>$agent->name])->assertJsonMissing(['name'=>$outside->name]);
            $data = ['request_id'=>(string) \Illuminate\Support\Str::uuid(), 'paid_on'=>now('Asia/Dushanbe')->toDateString(),
                'gross_minor'=>100000,'company_minor'=>60000,'target_minor'=>30000,
                'agents'=>[['agent_id'=>$agent->id,'amount_minor'=>10000]]];
            $this->postJson($url, ['agents'=>[['agent_id'=>$outside->id,'amount_minor'=>10000]]]+$data)->assertStatus($actor === $rop ? 403 : 422);
            $payment = $this->postJson($url, $data)->assertCreated()->json('id');
            $this->getJson($url)->assertJsonCount(1,'payments')->assertJsonPath('payments.0.received_by',$actor->id);
            $this->postJson("$url/$payment/void", ['reason'=>'Test'])->assertForbidden();
            $this->getJson('/api/reports/advertising')->assertForbidden();
        }
        Sanctum::actingAs($admin);
        $this->getJson($url)->assertJsonPath('can_void',true)->assertJsonCount(3,'payments');
        $rop->supervisedGroups()->detach();
        $director->forceFill(['branch_id'=>$outside->branch_id])->save();
        foreach ([$outside, $director, $rop] as $actor) {
            Sanctum::actingAs($actor);
            $this->getJson($url)->assertStatus($actor === $rop ? 404 : 403);
            $this->postJson($url, $data)->assertForbidden();
        }
        $property->forceFill(['moderation_status'=>'sold','publication_status'=>'archived'])->saveQuietly();
        Sanctum::actingAs($agent);
        $this->getJson($url)->assertForbidden();
    }

    public function test_advertising_payment_is_balanced_scoped_and_reversible(): void
    {
        [$admin, $property] = $this->workflowFixture();
        (require database_path('migrations/2026_12_26_193000_create_advertising_payments.php'))->up();
        (require database_path('migrations/2026_12_26_200000_add_target_to_advertising_payments.php'))->up();
        $role = Role::create(['name'=>'Agent', 'slug'=>'agent']);
        $first = $this->makeUser($role, $admin->branch_id, 'first');
        $second = $this->makeUser($role, $admin->branch_id, 'second');
        $url = '/api/properties/'.$property->id.'/advertising-payments';
        $data = ['request_id'=>(string) \Illuminate\Support\Str::uuid(), 'paid_on'=>now('Asia/Dushanbe')->toDateString(),
            'gross_minor'=>100001, 'company_minor'=>70000, 'agents'=>[
                ['agent_id'=>$first->id, 'amount_minor'=>20000], ['agent_id'=>$second->id, 'amount_minor'=>10001],
            ]];
        Sanctum::actingAs($first);
        $this->getJson($url)->assertForbidden();
        $this->postJson($url, $data)->assertForbidden();
        $cashier = $this->makeUser(Role::create(['name'=>'Accountant','slug'=>'accountant']), $admin->branch_id, 'cashier');
        $superadmin = $this->makeUser(Role::create(['name'=>'Superadmin','slug'=>'superadmin']), $admin->branch_id, 'chief');
        Sanctum::actingAs($cashier);
        $this->getJson($url)->assertOk()->assertJsonStructure(['agents', 'payments']);
        $this->postJson($url, ['company_minor'=>70001] + $data)->assertUnprocessable();
        $id = $this->postJson($url, $data)->assertCreated()->json('id');
        $this->postJson($url, $data)->assertOk()->assertJsonPath('id', $id);
        $this->postJson($url, ['gross_minor'=>100002, 'company_minor'=>70001] + $data)->assertConflict();
        $this->getJson($url)->assertJsonCount(1, 'payments')->assertJsonCount(2, 'payments.0.agents');
        $this->postJson($url, ['request_id'=>(string) \Illuminate\Support\Str::uuid(), 'agents'=>[], 'company_minor'=>100001] + $data)->assertCreated();
        $this->getJson($url)->assertJsonCount(2, 'payments')->assertJsonPath('payments.0.target_minor', 0);
        $this->postJson($url, ['target_minor'=>1] + $data)->assertUnprocessable();
        $this->postJson($url, ['target_minor'=>-1, 'company_minor'=>70001] + $data)->assertUnprocessable();
        $this->postJson($url, ['target_minor'=>20000, 'company_minor'=>50000] + $data)->assertConflict();
        Sanctum::actingAs($admin);
        $this->postJson("$url/$id/void", [])->assertUnprocessable();
        $this->postJson("$url/$id/void", ['reason'=>'Ошибка ввода'])->assertNoContent();
        $this->getJson($url)->assertJsonPath('payments.1.void_reason', 'Ошибка ввода');
        Sanctum::actingAs($cashier);
        $this->postJson($url, ['request_id'=>(string) \Illuminate\Support\Str::uuid(),
            'target_minor'=>20000, 'company_minor'=>50000] + $data)->assertCreated();
        $this->getJson($url)->assertJsonPath('payments.0.target_minor', 20000)->assertJsonPath('payments.0.company_minor', 50000);
        foreach (['deposit', 'sold', 'rented', 'denied', 'approved'] as $status) {
            $property->forceFill(['publication_status'=>'archived', 'moderation_status'=>$status])->saveQuietly();
            foreach ([$admin, $cashier, $superadmin] as $staff) {
                Sanctum::actingAs($staff);
                $this->getJson($url)->assertOk()->assertJsonStructure(['agents', 'payments']);
                $this->postJson($url, ['request_id'=>(string) \Illuminate\Support\Str::uuid()] + $data)->assertCreated();
                $this->assertSame($status, $property->refresh()->moderation_status);
            }
        }
    }

    private function workflowFixture(): array
    {
        (require database_path('migrations/2026_09_04_100000_add_property_moderation_workflow.php'))->up();
        Schema::table('property_statuses', fn (Blueprint $table) => $table->string('slug')->nullable());
        $role = Role::create(['name' => 'Admin', 'slug' => 'admin']);
        $branch = Branch::create(['name' => 'Workflow']);
        $actor = $this->makeUser($role, $branch->id, 'workflow');
        $property = $this->makeProperty($actor, PropertyType::create(['name' => 'Apartment']),
            PropertyStatus::create(['name' => 'Available', 'slug' => 'available']));
        $property->refresh()->forceFill(['publication_status' => 'published', 'deal_status' => 'available', 'moderation_version' => 1])->saveQuietly();
        Sanctum::actingAs($actor);

        return [$actor, $property];
    }

    public function test_multiple_participants_and_dual_side_employee_save_balanced_commissions(): void
    {
        [$actor, $property] = $this->workflowFixture();
        (require database_path('migrations/2026_12_02_150000_add_sale_commission_policy.php'))->up();
        $people = [$actor];
        for ($i = 1; $i < 7; $i++) $people[] = $this->makeUser($actor->role, $actor->branch_id, 'team-'.$i);
        $rows = [];
        foreach (['sale', 'listing'] as $side) {
            $ids = $side === 'sale' ? [0, 1, 2, 3] : [0, 4, 5, 6];
            foreach ($ids as $i) $rows[] = ['agent_id' => $people[$i]->id, 'team' => $side,
                'role' => $side === 'sale' ? 'assistant' : 'main', 'commission_amount' => 625, 'commission_currency' => 'TJS'];
        }
        $payload = $this->salePayload(['version' => 1, 'actual_sale_price' => 500000,
            'sale_user_id' => $actor->id, 'received_commission_amount' => 10000, 'received_commission_currency' => 'TJS', 'agents' => $rows]);
        $url = '/api/properties/'.$property->id.'/deal';
        $this->postJson($url, $payload)->assertOk();
        $this->assertDatabaseHas('property_agent_sales', ['property_id' => $property->id, 'agent_id' => $actor->id, 'agent_commission_amount' => 1250]);
        $this->assertEquals(7, \Illuminate\Support\Facades\DB::table('property_agent_sales')->where('property_id', $property->id)->count());
        $this->assertCount(8, json_decode($property->fresh()->sale_commission_participants, true));
        $payload['version'] = 2;
        $payload['agents'][0]['commission_amount'] = 700;
        $payload['agents'][1]['commission_amount'] = 550;
        $this->postJson($url, $payload)->assertOk();
        $payload['version'] = 3;
        $payload['agents'][0]['commission_amount'] += 100;
        $payload['agents'][4]['commission_amount'] -= 100;
        $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('agents', 'details.errors');
        $payload['agents'] = [...$rows, $rows[0]];
        $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('agents.8.agent_id', 'details.errors');
        $this->assertEquals(3, $property->fresh()->moderation_version);
    }

    public function test_advertising_permission_migration_is_audited_and_idempotent(): void
    {
        (require database_path('migrations/2026_10_10_000000_add_role_permissions.php'))->up();
        foreach (['admin', 'superadmin', 'accountant', 'agent'] as $slug) {
            Role::create(['name' => $slug, 'slug' => $slug])->forceFill(['permissions' => ['properties.list.internal']])->save();
        }
        $migration = require database_path('migrations/2026_12_26_193100_grant_advertising_payments.php');
        $migration->up();
        $migration->up();
        $this->assertDatabaseCount('role_permission_audits', 3);
        foreach (Role::all() as $role) {
            $this->assertSame($role->slug !== 'agent', $role->hasPermission('properties.advertising.manage'));
            $this->assertTrue($role->hasPermission('properties.list.internal'));
        }
    }

    public function test_sale_split_permission_migration_is_audited_and_idempotent(): void
    {
        (require database_path('migrations/2026_10_10_000000_add_role_permissions.php'))->up();
        foreach (['admin', 'superadmin', 'accountant', 'agent'] as $slug) {
            Role::create(['name' => $slug, 'slug' => $slug])->forceFill(['permissions' => ['properties.list.internal']])->save();
        }
        $migration = require database_path('migrations/2026_12_26_150500_grant_sale_split_adjustment.php');
        $migration->up();
        $migration->up();
        $this->assertDatabaseCount('role_permission_audits', 3);
        foreach (Role::all() as $role) {
            $this->assertSame($role->slug !== 'agent', $role->hasPermission('properties.sale.adjust_split'));
            $this->assertTrue($role->hasPermission('properties.list.internal'));
        }
    }

    public function test_disputed_automatic_sale_keeps_the_split_when_other_details_change(): void
    {
        [$actor, $property] = $this->workflowFixture();
        (require database_path('migrations/2026_12_02_150000_add_sale_commission_policy.php'))->up();
        $url = '/api/properties/'.$property->id;
        $payload = $this->salePayload(['version' => 1, 'sale_user_id' => $actor->id,
            'received_commission_amount' => 10000, 'received_commission_currency' => 'TJS']);
        $this->postJson($url.'/deal', $payload)->assertOk();
        $this->postJson($url.'/sale-split', ['version' => 2, 'reset' => false, 'company' => '0', 'participants' => '4200'])->assertNoContent();
        $this->postJson($url.'/deal', ['version' => 3, 'received_commission_amount' => 9000] + $payload)->assertUnprocessable();
        $this->postJson($url.'/deal', ['version' => 3, 'status_comment' => 'Исправление'] + $payload)->assertOk();
        $this->assertEquals(0, $property->refresh()->company_commission_amount);
        $this->assertEquals(4200, DB::table('property_agent_sales')->sum('agent_commission_amount'));
        $this->postJson($url.'/sale-split', ['version' => 4, 'reset' => false, 'company' => 0, 'participants' => 0,
            'payouts' => [['agent_id' => $actor->id, 'team' => 'sale', 'amount' => 0, 'reason' => 'Отказ от выплаты']]])->assertNoContent();
        $this->assertEquals(0, DB::table('property_agent_sales')->sum('agent_commission_amount'));
        $this->postJson($url.'/sale-split', ['version' => 5, 'reset' => true])->assertNoContent();
        $this->assertNull($property->refresh()->sale_commission_participants);
        $this->assertEquals(5000, DB::table('property_agent_sales')->sum('agent_commission_amount'));
    }

    public function test_individual_sale_reduction_requires_a_reason_and_preserves_the_other_side(): void
    {
        [$actor, $property] = $this->workflowFixture();
        (require database_path('migrations/2026_12_02_150000_add_sale_commission_policy.php'))->up();
        $url = '/api/properties/'.$property->id;
        $seller = $this->makeUser($actor->role, $actor->branch_id, 'seller');
        $this->postJson($url.'/deal', $this->salePayload(['version' => 1, 'sale_user_id' => $seller->id,
            'received_commission_amount' => 30438, 'received_commission_currency' => 'TJS',
            'agents' => [['agent_id' => $seller->id, 'role' => 'main', 'team' => 'sale', 'commission_amount' => 7609.5],
                ['agent_id' => $actor->id, 'role' => 'main', 'team' => 'listing', 'commission_amount' => 7609.5]]]))->assertOk();
        $accountant = $this->makeUser(Role::create(['name' => 'Accountant', 'slug' => 'accountant']), $actor->branch_id, 'accountant');
        Sanctum::actingAs($accountant);
        $this->getJson($url)->assertOk()->assertJsonPath('sale_split_rows.0.limit', 760950);
        $endpoint = $url.'/sale-split';
        $split = ['version' => 2, 'reset' => false, 'company' => 3340, 'participants' => '10609.50',
            'payouts' => [['agent_id' => $seller->id, 'team' => 'sale', 'amount' => '3000', 'reason' => '   '],
                ['agent_id' => $actor->id, 'team' => 'listing', 'amount' => '7609.50']]];
        $this->postJson($endpoint, $split)->assertUnprocessable()->assertJsonValidationErrors('payouts.0.reason', 'details.errors');
        $split['payouts'][0]['reason'] = 'Решение комиссии';
        $this->postJson($endpoint, ['participants' => 15219] + $split)->assertUnprocessable();
        $bad = $split;
        $bad['payouts'][0]['agent_id'] = $actor->id;
        $this->postJson($endpoint, $bad)->assertUnprocessable();
        $this->postJson($endpoint, $split)->assertNoContent();
        $this->assertEquals(3340, $property->refresh()->company_commission_amount);
        $this->assertEquals(1648850, json_decode($property->sale_commission_policy, true)['dispute']['remaining_cents']);
        $this->assertDatabaseHas('property_agent_sales', ['agent_id' => $seller->id, 'agent_commission_amount' => 3000]);
        $this->assertDatabaseHas('property_agent_sales', ['agent_id' => $actor->id, 'agent_commission_amount' => 7609.5]);
        $this->getJson($url)->assertOk()->assertJsonPath('sale_split_rows.0.reason', 'Решение комиссии')
            ->assertJsonPath('sale_split_rows.0.amount', 300000)->assertJsonPath('sale_split_rows.0.limit', 760950);
        $this->postJson($endpoint, ['version' => 3, 'reset' => true])->assertNoContent();
        $this->assertDatabaseHas('property_agent_sales', ['agent_id' => $seller->id, 'agent_commission_amount' => 7609.5]);
        $this->getJson($url)->assertJsonPath('sale_split_rows.0.reason', '');
    }

    public function test_full_penalty_is_scoped_to_one_role_and_requires_a_reason(): void
    {
        $this->checkPenaltyTransfer(true);
    }

    public function test_accountant_transfers_the_full_payout_between_two_employees(): void
    {
        $this->checkPenaltyTransfer(false);
    }

    private function checkPenaltyTransfer(bool $dualRole): void
    {
        [$actor, $property] = $this->workflowFixture();
        (require database_path('migrations/2026_12_02_150000_add_sale_commission_policy.php'))->up();
        $url = '/api/properties/'.$property->id;
        $seller = $dualRole ? $actor : $this->makeUser($actor->role, $actor->branch_id, 'seller');
        $rows = [];
        foreach (['sale', 'listing'] as $team) {
            $rows[] = ['agent_id' => $team === 'sale' ? $seller->id : $actor->id, 'team' => $team, 'role' => 'main', 'commission_amount' => 1250];
        }
        $this->postJson($url.'/deal', $this->salePayload(['version' => 1, 'sale_user_id' => $seller->id,
            'received_commission_amount' => 5000, 'received_commission_currency' => 'TJS', 'agents' => $rows]))->assertOk();
        $this->postJson($url.'/sale-split', ['version' => 2, 'reset' => false, 'company' => 3750, 'participants' => 1250])->assertNoContent();
        $accountant = $this->makeUser(Role::create(['name' => 'Accountant', 'slug' => 'accountant']), $actor->branch_id, 'accountant');
        Sanctum::actingAs($accountant);
        $this->getJson($url)->assertOk()->assertJsonPath('capabilities.can_adjust_sale_split', true)
            ->assertJsonPath('capabilities.can_manage_deal', false);
        foreach ([0, 1] as $index) {
            $data = ['version' => 3 + $index, 'reset' => false, 'company' => 3750, 'participants' => 625,
                'payouts' => array_map(fn ($row) => ['agent_id' => $row['agent_id'], 'team' => $row['team'], 'amount' => 625], $rows)];
            $data['payouts'][$index]['penalty'] = true;
            $this->postJson($url.'/sale-split', $data)->assertUnprocessable();
            $data['payouts'][$index]['amount'] = 0;
            $data['payouts'][$index]['reason'] = 'Штраф';
            $this->postJson($url.'/sale-split', $data)->assertUnprocessable();
            $data['participants'] = 1250;
            $data['payouts'][1 - $index]['amount'] = 1250;
            unset($data['payouts'][$index]['reason']);
            $this->postJson($url.'/sale-split', $data)->assertUnprocessable()->assertJsonValidationErrors("payouts.$index.reason", 'details.errors');
            $data['payouts'][$index]['reason'] = 'Нарушение регламента';
            $this->postJson($url.'/sale-split', $data)->assertNoContent();
            $this->getJson($url)->assertOk()->assertJsonPath("sale_split_rows.$index.penalty", true)
                ->assertJsonPath("sale_split_rows.$index.amount", 0)->assertJsonPath("sale_split_rows.$index.reason", 'Нарушение регламента')
                ->assertJsonPath('sale_split_rows.'.(1 - $index).'.amount', 125000)
                ->assertJsonPath('sale_split_rows.'.(1 - $index).'.limit', 62500);
            $this->assertEquals(3750, $property->refresh()->company_commission_amount);
            $payments = $property->saleAgents()->get()->keyBy('id');
            $this->assertEquals(1250, $payments[$rows[1 - $index]['agent_id']]->pivot->agent_commission_amount);
            if (! $dualRole) $this->assertEquals(0, $payments[$rows[$index]['agent_id']]->pivot->agent_commission_amount);
            $this->assertEquals(0, json_decode($property->sale_commission_policy, true)['dispute']['remaining_cents']);
        }
    }

    public function test_accounting_adjusts_disputed_sale_without_changing_gross_or_assignments(): void
    {
        [$actor, $property] = $this->workflowFixture();
        foreach (['2026_11_05_140000_create_kpi_result_goals_and_facts', '2026_11_07_150000_add_kpi_amount_bases',
            '2026_11_26_120000_add_sale_credits_to_kpi_result_facts', '2026_12_02_150000_add_sale_commission_policy'] as $migration) {
            (require database_path("migrations/$migration.php"))->up();
        }
        $seller = $this->makeUser($actor->role, $actor->branch_id, 'seller');
        $url = '/api/properties/'.$property->id;
        $payload = $this->salePayload(['version' => 1, 'actual_sale_price' => 1500000, 'sale_user_id' => $seller->id,
            'received_commission_amount' => 30438, 'received_commission_currency' => 'TJS',
            'agents' => [['agent_id' => $actor->id, 'role' => 'main', 'team' => 'listing', 'commission_amount' => 7609.5],
                ['agent_id' => $seller->id, 'role' => 'main', 'team' => 'sale', 'commission_amount' => 7609.5]]]);
        $this->postJson($url.'/deal', $payload)->assertOk();
        $split = ['version' => 2, 'reset' => false, 'company' => '3340', 'participants' => '15219'];
        $endpoint = $url.'/sale-split';
        Sanctum::actingAs($this->makeUser(Role::create(['name' => 'Agent', 'slug' => 'agent']), $actor->branch_id, 'agent'));
        $this->postJson($endpoint, $split)->assertForbidden();
        Sanctum::actingAs($this->makeUser(Role::create(['name' => 'Accountant', 'slug' => 'accountant']), $actor->branch_id, 'accountant'));
        $this->getJson($url)->assertOk()->assertJsonPath('moderation_version', 2)
            ->assertJsonPath('capabilities.can_adjust_sale_split', true)->assertJsonPath('capabilities.can_manage_deal', false)
            ->assertJsonStructure(['sale_commission_policy', 'received_commission_amount']);
        $this->postJson($endpoint, ['company' => 15219.01] + $split)->assertUnprocessable();
        $this->postJson($endpoint, $split)->assertNoContent();
        $this->postJson($endpoint, $split)->assertConflict();
        $this->assertEquals(30438, $property->refresh()->received_commission_amount);
        $this->assertEquals(3340, $property->company_commission_amount);
        $this->assertEquals(1187900, json_decode($property->sale_commission_policy, true)['dispute']['remaining_cents']);
        $facts = app(\App\Services\Kpi\ResultFactService::class);
        $this->assertEquals(18559, $facts->amount($facts->currentQuery()->sole(), 'TJS', null, 'company_and_agents'));
        Sanctum::actingAs($actor);
        $this->postJson($url.'/deal', ['version' => 3] + $payload)->assertUnprocessable();
        $this->postJson($endpoint, ['version' => 3, 'participants' => '0'] + $split)->assertNoContent();
        $this->assertEquals(0, DB::table('property_agent_sales')->sum('agent_commission_amount'));
        $this->postJson($endpoint, ['version' => 4, 'participants' => '500.01'] + $split)->assertNoContent();
        $this->assertEquals(500.01, DB::table('property_agent_sales')->sum('agent_commission_amount'));
        $this->postJson($endpoint, ['version' => 5, 'reset' => true])->assertNoContent();
        $this->assertEquals(15219, $property->refresh()->company_commission_amount);
        $this->assertEquals(15219, DB::table('property_agent_sales')->sum('agent_commission_amount'));
    }

    public function test_actual_received_fee_is_split_once_and_new_clients_can_correct_it(): void
    {
        [$actor, $property] = $this->workflowFixture();
        (require database_path('migrations/2026_11_05_140000_create_kpi_result_goals_and_facts.php'))->up();
        (require database_path('migrations/2026_11_07_150000_add_kpi_amount_bases.php'))->up();
        (require database_path('migrations/2026_11_26_120000_add_sale_credits_to_kpi_result_facts.php'))->up();
        (require database_path('migrations/2026_12_02_150000_add_sale_commission_policy.php'))->up();
        $seller = $this->makeUser($actor->role, $actor->branch_id, 'closing-agent');
        Property::setEventDispatcher(app('events'));
        $payload = $this->salePayload(['version' => 1, 'actual_sale_price' => 1100000,
            'actual_sale_currency' => 'TJS', 'sale_user_id' => $seller->id,
            'company_commission_amount' => 20000, 'company_commission_currency' => 'TJS']);
        $this->postJson('/api/properties/'.$property->id.'/deal', $payload)->assertOk();
        $property->refresh();
        $this->assertEquals(20000, $property->received_commission_amount);
        $this->assertEquals(10000, $property->company_commission_amount);
        foreach ([$actor, $seller] as $person) {
            $this->assertDatabaseHas('property_agent_sales', ['property_id' => $property->id,
                'agent_id' => $person->id, 'agent_commission_amount' => 5000]);
        }
        $facts = app(\App\Services\Kpi\ResultFactService::class);
        $this->assertEquals(20000, $facts->amount($facts->currentQuery()->sole(), 'TJS', null, 'company_and_agents'));
        // Old clients echo the net company share. It must not be split for a second time.
        $this->postJson('/api/properties/'.$property->id.'/deal', array_replace($payload, [
            'version' => 2, 'company_commission_amount' => 10000, 'status_comment' => 'Details corrected',
        ]))->assertOk();
        $this->assertEquals(20000, $property->fresh()->received_commission_amount);
        $this->assertEquals(10000, $property->fresh()->company_commission_amount);
        $corrected = array_replace($payload, ['version' => 3, 'received_commission_amount' => 18000,
            'received_commission_currency' => 'TJS']);
        unset($corrected['company_commission_amount'], $corrected['company_commission_currency']);
        $this->postJson('/api/properties/'.$property->id.'/deal', $corrected)->assertOk();
        $this->assertEquals(9000, $property->fresh()->company_commission_amount);
        $this->assertEquals(18000, $facts->amount($facts->currentQuery()->sole(), 'TJS', null, 'company_and_agents'));
        $this->assertSame(1, $facts->currentQuery()->count());
        $participants = [['agent_id' => $actor->id, 'role' => 'partner', 'commission_amount' => 3000],
            ['agent_id' => $seller->id, 'role' => 'main', 'commission_amount' => 6000]];
        $manual = array_replace($corrected, ['version' => 4, 'agents' => $participants]);
        $this->postJson('/api/properties/'.$property->id.'/deal', $manual)->assertOk();
        $this->assertDatabaseHas('property_agent_sales', ['property_id' => $property->id, 'agent_id' => $actor->id, 'agent_commission_amount' => 3000]);
        $participants[1]['commission_amount'] = 5999;
        $this->postJson('/api/properties/'.$property->id.'/deal', array_replace($manual, ['version' => 5, 'agents' => $participants]))
            ->assertUnprocessable()->assertJsonPath('details.errors.agents.0', 'Сумма вознаграждений участников должна составлять 9000.00 TJS.');
        $this->assertDatabaseHas('property_agent_sales', ['property_id' => $property->id, 'agent_id' => $seller->id, 'agent_commission_amount' => 6000]);
        // Omission preserves saved allocation; explicit empty or invalid allocations must roll back.
        $this->postJson('/api/properties/'.$property->id.'/deal', array_replace($corrected, ['version' => 5]))->assertOk();
        $this->assertDatabaseHas('property_agent_sales', ['property_id' => $property->id, 'agent_id' => $seller->id, 'agent_commission_amount' => 6000]);
        foreach ([
            [],
            [['agent_id' => $seller->id, 'role' => 'main', 'commission_amount' => null]],
            [['agent_id' => $actor->id, 'role' => 'partner', 'commission_amount' => 9000]],
            [['agent_id' => $seller->id, 'role' => 'invalid', 'commission_amount' => 9000]],
            [['agent_id' => $seller->id, 'role' => 'main', 'commission_amount' => -1]],
            [['agent_id' => $seller->id, 'role' => 'main', 'commission_amount' => 9000.001]],
            [['agent_id' => $seller->id, 'role' => 'main', 'commission_amount' => 10000]],
            [['agent_id' => $seller->id, 'role' => 'main', 'commission_amount' => 4500], ['agent_id' => $seller->id, 'role' => 'partner', 'commission_amount' => 4500]],
        ] as $invalid) {
            $this->postJson('/api/properties/'.$property->id.'/deal', array_replace($corrected, ['version' => 6, 'agents' => $invalid]))->assertUnprocessable();
            $this->assertDatabaseHas('property_agent_sales', ['property_id' => $property->id, 'agent_id' => $seller->id, 'agent_commission_amount' => 6000]);
            $this->assertEquals(6, $property->fresh()->moderation_version);
        }

    }

    public function test_closed_property_cannot_switch_offer_type(): void
    {
        [, $property] = $this->workflowFixture();
        $property->forceFill(['deal_status' => 'sold', 'moderation_status' => 'sold', 'sold_at' => now()])->saveQuietly();
        $this->putJson('/api/properties/'.$property->id, ['version' => 1, 'offer_type' => 'rent'])
            ->assertUnprocessable()->assertJsonValidationErrors('offer_type', 'details.errors');
        $this->assertSame('sale', $property->fresh()->offer_type);
    }

    public function test_deal_must_match_the_stored_offer_type(): void
    {
        [, $property] = $this->workflowFixture();
        foreach (['rented' => 'sale', 'sold' => 'rent', 'sold_by_owner' => 'rent'] as $status => $offer) {
            $property->forceFill(['offer_type' => $offer])->saveQuietly();
            $this->postJson('/api/properties/'.$property->id.'/deal', $this->salePayload([
                'version' => 1, 'deal_status' => $status,
            ]))->assertUnprocessable()->assertJsonValidationErrors('deal_status', 'details.errors');
            $this->assertEquals(1, $property->fresh()->moderation_version);
            $this->assertNull($property->fresh()->sold_at);
        }
    }

    public function test_editing_a_legacy_rental_does_not_treat_company_income_as_a_gross_fee(): void
    {
        [$actor, $property] = $this->workflowFixture();
        $property->forceFill(['offer_type' => 'rent'])->saveQuietly();
        (require database_path('migrations/2026_12_02_150000_add_sale_commission_policy.php'))->up();
        DB::table('properties')->where('id', $property->id)->update([
            'moderation_status' => 'rented', 'deal_status' => 'rented', 'sold_at' => now(),
            'sale_user_id' => $actor->id, 'company_commission_amount' => 400, 'company_commission_currency' => 'TJS',
        ]);
        $this->postJson('/api/properties/'.$property->id.'/deal', $this->salePayload([
            'version' => 1, 'deal_status' => 'rented', 'company_commission_amount' => 400, 'company_commission_currency' => 'TJS',
        ]))->assertOk();
        $property->refresh();
        $this->assertEquals(400, $property->company_commission_amount);
        $this->assertNull($property->received_commission_amount);
        $this->assertNull($property->sale_commission_policy);
        $this->assertDatabaseCount('property_agent_sales', 0);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['accountant'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['admin'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['superadmin'])]
    public function test_authorized_staff_complete_legacy_rental_preserving_actual_income(string $role): void
    {
        [$actor, $property] = $this->workflowFixture();
        (require database_path('migrations/2026_12_02_150000_add_sale_commission_policy.php'))->up();
        $property->forceFill(['offer_type' => 'rent', 'moderation_status' => 'rented', 'deal_status' => 'rented',
            'sold_at' => now(), 'sale_user_id' => $actor->id, 'company_commission_amount' => 800,
            'company_commission_currency' => 'TJS'])->saveQuietly();
        $url = '/api/properties/'.$property->id;
        $endpoint = $url.'/rental-commission';
        $data = ['version' => 1, 'received_commission_amount' => 1800, 'sale_user_id' => $actor->id,
            'agents' => [['agent_id' => $actor->id, 'commission_amount' => 1000]]];
        Sanctum::actingAs($this->makeUser(Role::create(['name' => 'Agent', 'slug' => 'agent']), $actor->branch_id, 'agent'));
        $this->postJson($endpoint, $data)->assertForbidden();
        $staff = $role === 'admin' ? $actor : $this->makeUser(
            Role::create(['name' => ucfirst($role), 'slug' => $role]), $actor->branch_id, $role
        );
        Sanctum::actingAs($staff);
        $this->getJson($url)->assertOk()->assertJsonPath('capabilities.can_complete_rental', true)
            ->assertJsonPath('moderation_version', 1)->assertJsonStructure(['rental_agents']);
        $this->postJson($endpoint, ['version' => 0] + $data)->assertConflict();
        $this->postJson($endpoint, ['received_commission_amount' => 799] + $data)->assertUnprocessable();
        $this->postJson($endpoint, ['received_commission_amount' => 1900] + $data)->assertUnprocessable();
        $this->postJson($endpoint, $data)->assertNoContent();
        $this->postJson($endpoint, $data)->assertForbidden();
        $property->refresh();
        $this->assertEquals(800, $property->company_commission_amount);
        $this->assertEquals(1800, $property->received_commission_amount);
        $this->assertEquals(1000, $property->saleAgents()->sole()->pivot->agent_commission_amount);
        app(\App\Services\SaleCommissionPolicy::class)->prepare($property);
        $this->assertEquals(800, $property->company_commission_amount);
        $this->postJson($url.'/sale-split', ['version' => 2, 'reset' => true])->assertNoContent();
        $this->assertEquals(720, $property->refresh()->company_commission_amount);
        $this->assertEquals(1080, $property->saleAgents()->sole()->pivot->agent_commission_amount);
    }

    public function test_rental_recalculates_income_and_allows_balanced_adjustments_and_reset(): void
    {
        [$actor, $property] = $this->workflowFixture();
        (require database_path('migrations/2026_12_02_150000_add_sale_commission_policy.php'))->up();
        $property->forceFill(['offer_type' => 'rent', 'moderation_status' => 'rented', 'deal_status' => 'rented',
            'sold_at' => now(), 'sale_user_id' => $actor->id, 'company_commission_amount' => 800,
            'company_commission_currency' => 'TJS'])->saveQuietly();
        Sanctum::actingAs($actor);
        $url = '/api/properties/'.$property->id;
        $data = ['version' => 1, 'automatic_split' => true, 'received_commission_amount' => 1600,
            'sale_user_id' => $actor->id, 'agents' => [['agent_id' => $actor->id, 'commission_amount' => 960]]];
        $row = ['agent_id' => $actor->id, 'team' => 'sale', 'amount' => 0, 'penalty' => true];
        $this->postJson($url.'/rental-commission', $data + ['payouts' => [$row]])->assertUnprocessable();
        $this->postJson($url.'/rental-commission', $data)->assertNoContent();
        $this->assertEquals(640, $property->refresh()->company_commission_amount);
        $this->assertEquals(960, $property->saleAgents()->sole()->pivot->agent_commission_amount);
        $this->getJson($url)->assertOk()->assertJsonPath('capabilities.can_adjust_sale_split', true)
            ->assertJsonPath('sale_split_rows.0.amount', 96000);
        $split = ['version' => 2, 'reset' => false, 'company' => 1600, 'participants' => 0,
            'payouts' => [$row + ['reason' => 'Нарушение']]];
        $this->postJson($url.'/sale-split', ['company' => 1599] + $split)->assertUnprocessable();
        $this->postJson($url.'/sale-split', $split)->assertNoContent();
        $this->assertEquals(1600, $property->refresh()->company_commission_amount);
        $this->assertEquals(0, $property->saleAgents()->sole()->pivot->agent_commission_amount);
        $this->getJson($url)->assertJsonPath('sale_split_rows.0.reason', 'Нарушение');
        $this->postJson($url.'/sale-split', ['version' => 3, 'reset' => false, 'company' => 500,
            'participants' => 1100, 'payouts' => [['amount' => 1100, 'penalty' => false] + $row]])->assertNoContent();
        $this->assertEquals(500, $property->refresh()->company_commission_amount);
        $this->postJson($url.'/sale-split', ['version' => 4, 'reset' => true])->assertNoContent();
        $this->assertEquals(640, $property->refresh()->company_commission_amount);
        $this->assertEquals(960, $property->saleAgents()->sole()->pivot->agent_commission_amount);
    }

    public function test_rental_penalty_can_be_transferred_to_another_agent_and_reversed(): void
    {
        [$actor, $property] = $this->workflowFixture();
        (require database_path('migrations/2026_12_02_150000_add_sale_commission_policy.php'))->up();
        $other = $this->makeUser($actor->role, $actor->branch_id, 'other');
        $property->forceFill(['offer_type' => 'rent', 'moderation_status' => 'rented', 'deal_status' => 'rented',
            'sold_at' => now(), 'sale_user_id' => $actor->id, 'agent_id' => $other->id,
            'company_commission_amount' => 800, 'company_commission_currency' => 'TJS'])->saveQuietly();
        Sanctum::actingAs($actor);
        $url = '/api/properties/'.$property->id;
        $this->postJson($url.'/rental-commission', ['version' => 1, 'automatic_split' => true,
            'received_commission_amount' => 1600, 'sale_user_id' => $actor->id,
            'agents' => [['agent_id' => $actor->id, 'commission_amount' => 480],
                ['agent_id' => $other->id, 'commission_amount' => 480]],
            'payouts' => [['agent_id' => $actor->id, 'team' => 'sale', 'amount' => 0, 'penalty' => true, 'reason' => 'Нарушение'],
                ['agent_id' => $other->id, 'team' => 'sale', 'amount' => 960]]])->assertNoContent();
        $this->assertEquals(640, $property->refresh()->company_commission_amount);
        $this->assertEquals(960, $property->saleAgents()->find($other->id)->pivot->agent_commission_amount);
        $this->getJson($url)->assertJsonPath('sale_split_rows.0.penalty', true);
        $this->postJson($url.'/sale-split', ['version' => 2, 'reset' => true])->assertNoContent();
        foreach ([$actor, $other] as $agent) {
            $this->assertEquals(480, $property->saleAgents()->find($agent->id)->pivot->agent_commission_amount);
        }
    }

    public function test_legacy_rental_without_income_requires_a_closer_and_balanced_payouts(): void
    {
        [$actor, $property] = $this->workflowFixture();
        (require database_path('migrations/2026_12_02_150000_add_sale_commission_policy.php'))->up();
        $property->forceFill(['offer_type' => 'rent', 'moderation_status' => 'rented', 'deal_status' => 'rented',
            'sold_at' => now(), 'company_commission_amount' => null, 'sale_user_id' => null])->saveQuietly();
        $url = '/api/properties/'.$property->id;
        $this->postJson($url.'/deal', $this->salePayload(['version' => 1, 'deal_status' => 'rented',
            'received_commission_amount' => 1000, 'received_commission_currency' => 'TJS']))->assertForbidden();
        $agent = $this->makeUser(Role::create(['name' => 'Agent', 'slug' => 'agent']), $actor->branch_id, 'agent');
        $data = ['version' => 1, 'received_commission_amount' => '1000.01', 'agents' => [
            ['agent_id' => $agent->id, 'commission_amount' => '500.01'],
            ['agent_id' => $actor->id, 'commission_amount' => '100.00'],
        ]];
        $this->postJson($url.'/rental-commission', $data)->assertUnprocessable();
        $this->postJson($url.'/rental-commission', ['sale_user_id' => $agent->id] + $data)->assertNoContent();
        $this->assertEquals(400, $property->refresh()->company_commission_amount);
        $this->assertEquals($agent->id, $property->sale_user_id);
        $this->assertEquals(600.01, $property->saleAgents()->sum('agent_commission_amount'));
    }

    public function test_rental_manual_split_is_validated_and_preserved(): void
    {
        [$actor, $property] = $this->workflowFixture();
        $property->forceFill(['offer_type' => 'rent'])->saveQuietly();
        (require database_path('migrations/2026_11_05_140000_create_kpi_result_goals_and_facts.php'))->up();
        (require database_path('migrations/2026_11_07_150000_add_kpi_amount_bases.php'))->up();
        (require database_path('migrations/2026_12_02_150000_add_sale_commission_policy.php'))->up();
        Property::setEventDispatcher(app('events'));
        $closer = $this->makeUser($actor->role, $actor->branch_id, 'closer');
        $url = '/api/properties/'.$property->id.'/deal';
        $payload = ['deal_status' => 'rented', 'version' => 1, 'actual_sale_price' => 6000,
            'actual_sale_currency' => 'TJS', 'sale_user_id' => $closer->id,
            'received_commission_amount' => 1000, 'received_commission_currency' => 'TJS'];
        $first = ['agent_id' => $closer->id, 'role' => 'main', 'commission_amount' => 400];
        $second = ['agent_id' => $actor->id, 'role' => 'assistant', 'commission_amount' => 200];
        foreach ([[], [$first], [$first, ['commission_amount' => 200] + $first], [$first, ['commission_currency' => 'USD'] + $second],
            [['commission_amount' => 600] + $second], [$first, ['commission_amount' => 201] + $second]] as $rows) {
            $this->postJson($url, $payload + ['agents' => $rows])->assertUnprocessable();
        }
        $this->postJson($url, $payload + ['agents' => [$first, $second]])->assertOk();
        $payload['version'] = 2;
        $this->postJson($url, ['received_commission_amount' => 900] + $payload)->assertUnprocessable();
        $this->postJson($url, $payload)->assertOk();
        $fact = app(\App\Services\Kpi\ResultFactService::class)->currentQuery()->sole();
        $this->assertEquals(400, $fact->company_commission_amount);
        $this->assertEquals([$closer->id => 400, $actor->id => 200],
            array_column(json_decode($fact->participant_commissions, true), 'amount', 'user_id'));
        foreach ([$first, $second] as $row) {
            $this->assertDatabaseHas('property_agent_sales', ['agent_id' => $row['agent_id'],
                'agent_commission_amount' => $row['commission_amount'], 'role' => $row['role']]);
        }
        $payload['version'] = 3;
        $this->postJson($url, $payload + ['agents' => [['commission_amount' => 600] + $first]])->assertOk();
        $payload['version'] = 4;
        $this->postJson($url, ['received_commission_amount' => 900] + $payload)->assertOk();
        $this->assertDatabaseCount('property_agent_sales', 1);
        $this->assertDatabaseHas('property_agent_sales', ['agent_id' => $closer->id, 'agent_commission_amount' => 540]);
    }

    public function test_rental_commission_is_paid_to_closer_only_and_never_split_twice(): void
    {
        [$actor, $property] = $this->workflowFixture();
        $property->forceFill(['offer_type' => 'rent'])->saveQuietly();
        (require database_path('migrations/2026_11_05_140000_create_kpi_result_goals_and_facts.php'))->up();
        (require database_path('migrations/2026_11_07_150000_add_kpi_amount_bases.php'))->up();
        (require database_path('migrations/2026_12_02_150000_add_sale_commission_policy.php'))->up();
        Property::setEventDispatcher(app('events'));
        $closer = $this->makeUser($actor->role, $actor->branch_id, 'closer');
        $url = '/api/properties/'.$property->id.'/deal';
        $payload = ['deal_status' => 'rented', 'version' => 1, 'actual_sale_price' => 6000,
            'actual_sale_currency' => 'TJS', 'sale_user_id' => $closer->id,
            'received_commission_amount' => 1000.01, 'received_commission_currency' => 'TJS'];
        $this->postJson($url, $payload)->assertOk();
        $facts = app(\App\Services\Kpi\ResultFactService::class);
        $fact = $facts->currentQuery()->sole();
        $this->assertEquals(400, $fact->company_commission_amount);
        $this->assertEquals([['user_id' => $closer->id, 'amount' => 600.01, 'currency' => 'TJS']],
            json_decode($fact->participant_commissions, true));
        $this->assertDatabaseCount('property_agent_sales', 1);
        $this->assertDatabaseHas('property_agent_sales', ['agent_id' => $closer->id, 'agent_commission_amount' => 600.01]);
        unset($payload['received_commission_amount'], $payload['received_commission_currency']);
        $payload['version'] = 2;
        $this->postJson($url, $payload + ['company_commission_amount' => 400, 'company_commission_currency' => 'TJS'])->assertOk();
        $this->assertEquals(1000.01, $property->fresh()->received_commission_amount);
        $this->assertEquals(400, $property->fresh()->company_commission_amount);
        $payload['version'] = 3;
        $this->postJson($url, $payload + ['received_commission_amount' => 100, 'received_commission_currency' => 'USD', 'deal_fx_rate' => 11])->assertOk();
        $this->assertEquals(440, $facts->currentQuery()->sole()->company_commission_amount);
        $this->assertDatabaseHas('property_agent_sales', ['agent_id' => $closer->id, 'agent_commission_amount' => 660]);
    }

    public function test_saving_rental_deal_records_kpi_fact_and_corrections_without_double_counting(): void
    {
        [$actor, $property] = $this->workflowFixture();
        $property->forceFill(['offer_type' => 'rent'])->saveQuietly();
        (require database_path('migrations/2026_11_05_140000_create_kpi_result_goals_and_facts.php'))->up();
        (require database_path('migrations/2026_11_07_150000_add_kpi_amount_bases.php'))->up();
        Property::setEventDispatcher(app('events'));
        $payload = $this->salePayload([
            'deal_status' => 'rented', 'version' => 1, 'actual_sale_price' => 6000,
            'actual_sale_currency' => 'TJS', 'rental_monthly_amount' => 6000,
            'rental_contract_amount' => 72000, 'deal_fx_rate' => 10.5,
        ]);
        $this->postJson('/api/properties/'.$property->id.'/deal', $payload)->assertOk();
        $facts = app(\App\Services\Kpi\ResultFactService::class);
        $fact = $facts->currentQuery()->sole();
        $this->assertSame($actor->id, (int) $fact->user_id);
        $this->assertSame('rental', $fact->kind);
        $this->assertSame(6000.0, (float) $fact->rental_monthly_amount);
        $this->assertSame(72000.0, (float) $fact->rental_contract_amount);
        $this->assertSame(10.5, (float) $fact->fx_rate);
        $this->assertSame(1, $facts->currentQuery()->count());
        $this->postJson('/api/properties/'.$property->id.'/deal', array_replace($payload, [
            'version' => 2, 'rental_contract_amount' => 66000, 'status_comment' => 'Срок договора уточнён',
        ]))->assertOk();
        $this->assertDatabaseCount('kpi_result_facts', 2);
        $this->assertSame(1, $facts->currentQuery()->count());
        $this->assertSame(66000.0, (float) $facts->currentQuery()->sole()->rental_contract_amount);
        $this->assertSame((int) $fact->id, (int) $facts->currentQuery()->sole()->supersedes_id);
    }

    public function test_deal_rejects_suspicious_exchange_rates_before_writing_financial_data(): void
    {
        [, $property] = $this->workflowFixture();
        (require database_path('migrations/2026_11_05_140000_create_kpi_result_goals_and_facts.php'))->up();
        foreach ([2000, 928, 0.0928, 0, -10] as $rate) {
            $this->postJson('/api/properties/'.$property->id.'/deal', $this->salePayload([
                'version' => 1, 'deal_fx_rate' => $rate,
            ]))->assertUnprocessable()->assertJsonValidationErrors('deal_fx_rate', 'details.errors');
            $this->assertSame(1, (int) $property->fresh()->moderation_version);
            $this->assertNull($property->fresh()->deal_fx_rate);
        }
        $this->postJson('/api/properties/'.$property->id.'/deal', $this->salePayload([
            'version' => 1, 'deal_fx_rate' => 9.28,
        ]))->assertOk();
        $this->assertSame(9.28, (float) $property->fresh()->deal_fx_rate);
    }

    public function test_participant_payout_only_edit_records_complete_financial_snapshot(): void
    {
        [$actor, $property] = $this->workflowFixture();
        (require database_path('migrations/2026_11_05_140000_create_kpi_result_goals_and_facts.php'))->up();
        (require database_path('migrations/2026_11_07_150000_add_kpi_amount_bases.php'))->up();
        Property::setEventDispatcher(app('events'));
        $payload = $this->salePayload(['version' => 1, 'deal_fx_rate' => 10,
            'agents' => [['agent_id' => $actor->id, 'role' => 'partner', 'commission_amount' => 1000, 'commission_currency' => 'USD']]]);
        $this->postJson('/api/properties/'.$property->id.'/deal', $payload)->assertOk();
        $facts = app(\App\Services\Kpi\ResultFactService::class);
        $this->assertSame(31000.0, $facts->amount($facts->currentQuery()->sole(), 'TJS', null, 'company_and_agents'));
        $this->assertDatabaseHas('property_agent_sales', ['property_id' => $property->id, 'agent_commission_amount' => 1000, 'agent_commission_currency' => 'TJS']);
        $this->assertSame('TJS', json_decode($facts->currentQuery()->sole()->participant_commissions, true)[0]['currency']);
        $previousId = $facts->currentQuery()->sole()->id;
        $payload['version'] = 2;
        $payload['agents'][0]['commission_amount'] = 500;
        $this->postJson('/api/properties/'.$property->id.'/deal', $payload)->assertOk();
        $this->assertSame(30500.0, $facts->amount($facts->currentQuery()->sole(), 'TJS', null, 'company_and_agents'));
        $this->assertSame((int) $previousId, (int) $facts->currentQuery()->sole()->supersedes_id);
        $this->assertSame(1, $facts->currentQuery()->count());
    }

    public function test_dismissal_blocks_new_deal_assignments_and_preserves_existing_sale_history(): void
    {
        [$actor, $property] = $this->workflowFixture();
        $employee = $this->makeUser($actor->role, $actor->branch_id, 'former');
        $otherProperty = $this->makeProperty($actor, $property->type, $property->status);
        $otherProperty->forceFill(['moderation_version' => 1])->saveQuietly();
        $url = '/api/properties/'.$property->id.'/deal';
        $otherUrl = '/api/properties/'.$otherProperty->id.'/deal';
        $participant = ['agent_id' => $employee->id, 'role' => 'partner', 'commission_amount' => 100];
        $existingSale = $this->salePayload(['version' => 1, 'sale_user_id' => $employee->id, 'agents' => [$participant]]);
        $this->postJson($url, $existingSale)->assertOk();
        $employee->forceFill(['status' => User::STATUS_INACTIVE])->saveQuietly();

        foreach ([
            'deposit_user_id' => $this->depositPayload(['version' => 1, 'deposit_user_id' => $employee->id]),
            'sale_user_id' => $existingSale,
            'agents.0.agent_id' => $this->salePayload(['version' => 1, 'agents' => [$participant]]),
        ] as $field => $payload) {
            $errors = $this->postJson($otherUrl, $payload)->assertUnprocessable()->json('details.errors');
            $this->assertArrayHasKey($field, $errors);
        }
        $this->assertEquals(1, $otherProperty->fresh()->moderation_version);
        $this->assertFalse($otherProperty->saleAgents()->exists());

        $existingSale['version'] = 2;
        $existingSale['agents'][] = ['agent_id' => $actor->id, 'role' => 'main'];
        $this->postJson($url, $existingSale)->assertOk();
        $this->assertEquals($employee->id, $property->fresh()->sale_user_id);
        $this->assertEquals(100, $property->saleAgents()->findOrFail($employee->id)->pivot->agent_commission_amount);
    }

    public function test_refusal_unpublishes_and_legacy_closed_rows_are_never_public(): void
    {
        [, $property] = $this->workflowFixture();
        $this->assertTrue(Property::publicSearchable()->whereKey($property->id)->exists());
        $this->postJson('/api/properties/'.$property->id.'/deal', [
            'deal_status' => 'client_denied', 'version' => 1, 'status_comment' => 'Sold by another agency',
        ])->assertOk();
        $this->assertSame('archived', $property->fresh()->publication_status);
        $this->assertSame('denied', $property->fresh()->moderation_status);
        $this->assertNull($property->fresh()->sold_at);
        $this->assertNull($property->fresh()->sale_user_id);
        Sanctum::actingAs($this->makeUser(Role::firstOrCreate(['slug' => 'client'], ['name' => 'Client']), 1, 'public-refusal'));
        $this->getJson('/api/properties/'.$property->id)->assertNotFound();
        foreach (['client_denied', 'sold', 'rented', 'sold_by_owner'] as $status) {
            $property->refresh()->forceFill(['publication_status' => 'published', 'moderation_status' => 'approved', 'deal_status' => $status])->saveQuietly();
            $this->assertFalse(Property::publicSearchable()->whereKey($property->id)->exists(), $status);
            $this->getJson('/api/properties/'.$property->id)->assertNotFound();
        }
        $property->refresh()->forceFill(['deal_status' => 'available', 'moderation_status' => 'denied'])->saveQuietly();
        $this->assertFalse(Property::publicSearchable()->whereKey($property->id)->exists());
    }

    public function test_direct_closing_can_omit_a_deposit_and_record_rental_security_separately(): void
    {
        [, $property] = $this->workflowFixture();
        (require database_path('migrations/2026_12_19_210000_record_deposit_events.php'))->up();
        $property->forceFill(['offer_type' => 'rent'])->saveQuietly();
        $url = '/api/properties/'.$property->id.'/deal';
        $payload = $this->salePayload(['version' => 1, 'deal_status' => 'rented', 'has_deposit' => false, 'rental_security_amount' => 600]);
        $this->postJson($url, $payload + ['deposit_amount' => 600])->assertUnprocessable();
        $this->postJson($url, array_replace($payload, ['has_deposit' => true]))->assertUnprocessable();
        $this->postJson($url, $payload)->assertOk();
        $this->assertNull($property->refresh()->deposit_received_at);
        $this->assertEquals(600, $property->rental_security_amount);
        $this->assertDatabaseCount('property_deposit_events', 0);
    }

    public function test_direct_sale_with_deposit_records_receipt_and_credit_once(): void
    {
        [$actor, $property] = $this->workflowFixture();
        (require database_path('migrations/2026_12_19_210000_record_deposit_events.php'))->up();
        $url = '/api/properties/'.$property->id.'/deal';
        $payload = $this->salePayload(['version' => 1, 'has_deposit' => true, 'deposit_amount' => 500,
            'deposit_received_at' => '2026-05-01', 'deposit_currency' => 'TJS', 'money_holder' => 'company']);
        $this->postJson($url, ['deposit_received_at' => '2099-10-31'] + $payload)->assertUnprocessable();
        $this->postJson($url, $payload)->assertOk();
        $this->assertEquals($actor->id, $property->refresh()->deposit_user_id);
        $this->assertTrue((bool) $property->deposit_confirmed);
        $this->assertSame(['received', 'credited'], DB::table('property_deposit_events')->orderBy('id')->pluck('event')->all());
    }

    public function test_receipt_is_preserved_on_closing_and_not_duplicated_on_correction(): void
    {
        [$actor, $property] = $this->workflowFixture();
        (require database_path('migrations/2026_12_19_210000_record_deposit_events.php'))->up();
        $url = '/api/properties/'.$property->id.'/deal';
        $this->postJson($url, $this->depositPayload(['version' => 1]))->assertOk();
        $this->postJson($url, $this->salePayload(['version' => 2, 'has_deposit' => false]))->assertUnprocessable();
        $this->postJson($url, $this->salePayload(['version' => 2]))->assertOk();
        $this->postJson($url, $this->salePayload(['version' => 3, 'status_comment' => 'Correction']))->assertOk();
        $this->assertEquals($actor->id, $property->refresh()->deposit_user_id);
        $this->assertEquals(1000, $property->deposit_amount);
        $this->assertSame(['received', 'credited'], DB::table('property_deposit_events')->orderBy('id')->pluck('event')->all());
    }

    public function test_cancelling_deposit_restores_available_state_and_clears_current_deposit(): void
    {
        [, $property] = $this->workflowFixture();
        (require database_path('migrations/2026_12_12_150000_create_cancelled_deposits.php'))->up();
        (require database_path('migrations/2026_12_19_210000_record_deposit_events.php'))->up();
        $this->postJson('/api/properties/'.$property->id.'/deal', $this->depositPayload(['version' => 1]))->assertOk();
        $this->postJson('/api/properties/'.$property->id.'/deal', ['deal_status' => 'available', 'version' => 2])->assertOk();
        $property->refresh();
        $this->assertSame('available', $property->deal_status);
        $this->assertSame('approved', $property->moderation_status);
        $this->assertSame('published', $property->publication_status);
        foreach (['deposit_amount', 'deposit_received_at', 'deposit_taken_at', 'deposit_user_id', 'company_expected_income', 'planned_contract_signed_at'] as $field) {
            $this->assertNull($property->{$field}, $field);
        }
        $this->postJson('/api/properties/'.$property->id.'/deal', $this->depositPayload(['version' => 3]))->assertOk();
        $this->assertSame('deposit', $property->fresh()->deal_status);
        $property->refresh()->forceFill(['publication_status' => 'pending'])->saveQuietly();
        $this->postJson('/api/properties/'.$property->id.'/deal', ['deal_status' => 'available', 'version' => 4])->assertOk();
        $this->assertSame('pending', $property->fresh()->moderation_status);
        $this->assertSame('pending', $property->fresh()->publication_status);
        $this->assertSame(2, DB::table('cancelled_deposits')->where('property_id', $property->id)->count());
        $this->assertSame(['received', 'cancelled', 'received', 'cancelled'], DB::table('property_deposit_events')->orderBy('id')->pluck('event')->all());
        app(\App\Services\CancelledDepositRecorder::class)->backfill();
        $this->assertSame(2, DB::table('cancelled_deposits')->where('property_id', $property->id)->count());
        $snapshot = json_decode(DB::table('cancelled_deposits')->first()->snapshot, true);
        $this->assertNotNull($snapshot['amount']);
        $this->assertNotNull($snapshot['employee_id']);

    }

    public function test_explicit_sale_date_is_saved_corrected_and_validated(): void
    {
        [, $property] = $this->workflowFixture();
        config(['app.timezone' => 'UTC']);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-02 10:00:00', 'UTC'));
        $url = '/api/properties/'.$property->id.'/deal';
        $this->postJson($url, $this->salePayload(['version' => 1, 'sold_at' => '2026-11-30']))->assertOk();
        $this->assertSame('2026-11-29 19:00:00', $property->fresh()->getRawOriginal('sold_at'));
        $this->postJson($url, $this->salePayload(['version' => 2, 'sold_at' => '2026-12-01']))->assertOk();
        $this->assertSame('2026-11-30 19:00:00', $property->fresh()->getRawOriginal('sold_at'));
        foreach (['2026-12-03', '2026-02-30', '', null] as $invalid) {
            $this->postJson($url, $this->salePayload(['version' => 3, 'sold_at' => $invalid]))->assertUnprocessable()->assertJsonValidationErrors('sold_at', 'details.errors');
        }
        $this->postJson($url, ['version' => 3, 'deal_status' => 'available', 'sold_at' => '2026-12-01'])->assertUnprocessable()->assertJsonValidationErrors('sold_at', 'details.errors');
        $this->assertSame('2026-11-30 19:00:00', $property->fresh()->getRawOriginal('sold_at'));
        $this->travelBack();
    }

    public function test_editing_closed_deals_preserves_sale_date_and_seller_and_checks_version(): void
    {
        [$actor, $property] = $this->workflowFixture();
        $seller = $this->makeUser($actor->role, $actor->branch_id, 'original-seller');
        foreach (['sold', 'rented', 'sold_by_owner'] as $status) {
            $property->refresh()->forceFill(['offer_type' => $status === 'rented' ? 'rent' : 'sale',
                'sold_at' => null, 'sale_user_id' => null, 'deal_status' => 'available',
                'moderation_status' => 'approved', 'publication_status' => 'published', 'moderation_version' => 1])->saveQuietly();
            $this->travelTo(\Illuminate\Support\Carbon::parse('2026-09-18 12:00:00'));
            Sanctum::actingAs($seller);
            $this->postJson('/api/properties/'.$property->id.'/deal', $this->salePayload(['deal_status' => $status, 'version' => 1]))->assertOk();
            $this->assertSame($seller->id, $property->fresh()->sale_user_id);
            $closedAt = $property->fresh()->getRawOriginal('sold_at');
            $this->travelTo(\Illuminate\Support\Carbon::parse('2026-10-29 12:00:00'));
            Sanctum::actingAs($actor);
            $payload = $this->salePayload(['deal_status' => $status, 'version' => 2, 'status_comment' => 'Corrected details']);
            $this->postJson('/api/properties/'.$property->id.'/deal', $payload)->assertOk();
            $this->assertSame($closedAt, $property->fresh()->getRawOriginal('sold_at'));
            $this->assertSame($seller->id, $property->fresh()->sale_user_id);
            $this->postJson('/api/properties/'.$property->id.'/deal', $payload)->assertConflict();
            $this->postJson('/api/properties/'.$property->id.'/deal', $this->salePayload([
                'deal_status' => $status, 'version' => 3, 'sale_user_id' => $actor->id,
            ]))->assertOk();
            $this->assertSame($actor->id, $property->fresh()->sale_user_id);
            $this->assertSame($closedAt, $property->fresh()->getRawOriginal('sold_at'));
        }
        $this->travelBack();
    }

    public function test_editing_legacy_closed_deal_does_not_invent_missing_date_or_seller(): void
    {
        [, $property] = $this->workflowFixture();
        $property->refresh()->forceFill(['deal_status' => 'sold', 'moderation_status' => 'sold',
            'publication_status' => 'archived', 'sold_at' => null, 'sale_user_id' => null])->saveQuietly();
        $this->postJson('/api/properties/'.$property->id.'/deal', $this->salePayload(['version' => 1]))->assertOk();
        $this->assertNull($property->fresh()->sold_at);
        $this->assertNull($property->fresh()->sale_user_id);
    }

    public function test_state_reconciliation_preserves_sale_history_and_audits_cancelled_deposit(): void
    {
        [$actor, $property] = $this->workflowFixture();
        $property->refresh()->forceFill(['deal_status' => 'client_denied', 'moderation_status' => 'denied'])->saveQuietly();
        $cancelled = $this->makeProperty($actor, $property->type, $property->status);
        $cancelled->forceFill(['deal_status' => 'available', 'moderation_status' => 'deposit', 'publication_status' => 'published',
            'deposit_amount' => 1000, 'deposit_currency' => 'USD', 'moderation_version' => 7])->saveQuietly();
        $timestamp = $property->fresh()->getRawOriginal('updated_at');
        $migration = require database_path('migrations/2026_10_29_140000_reconcile_property_deal_states.php');
        $migration->up();
        $this->assertSame('archived', $property->fresh()->publication_status);
        $this->assertSame($timestamp, $property->fresh()->getRawOriginal('updated_at'));
        $this->assertNull($property->fresh()->sale_user_id);
        $this->assertNull($property->fresh()->sold_at);
        $this->assertSame('approved', $cancelled->fresh()->moderation_status);
        $this->assertNull($cancelled->fresh()->deposit_amount);
        $this->assertSame(8, $cancelled->fresh()->moderation_version);
        $log = \Illuminate\Support\Facades\DB::table('property_logs')->where('property_id', $cancelled->id)->where('action', 'deal_state_reconciled')->first();
        $this->assertEquals(1000, json_decode($log->changes, true)['deposit_amount']['old']);
        $migration->up();
        $this->assertSame(2, \Illuminate\Support\Facades\DB::table('property_logs')->where('action', 'deal_state_reconciled')->count());
    }

    private function runCase(string $key, string $method, string $url, array $body, int $propertyId): array
    {
        $response = $this->{$method}($url, $body);
        $getResponse = $this->getJson("/api/properties/{$propertyId}");

        return [
            'case' => $key,
            'request' => [
                'method' => strtoupper(str_replace('Json', '', $method)),
                'url' => $url,
                'body' => $body,
            ],
            'response' => [
                'status' => $response->status(),
                'body' => $response->json(),
            ],
            'get_after' => [
                'status' => $getResponse->status(),
                'body' => $getResponse->json(),
            ],
        ];
    }

    private function makeUser(Role $role, int $branchId, string $suffix): User
    {
        static $i = 0;
        $i++;

        return User::create([
            'name' => "User {$suffix}",
            'phone' => '93000'.str_pad((string) $i, 5, '0', STR_PAD_LEFT),
            'email' => "{$suffix}{$i}@example.test",
            'password' => bcrypt('password'),
            'role_id' => $role->id,
            'branch_id' => $branchId,
            'status' => 'active',
            'auth_method' => 'password',
        ]);
    }

    private function makeProperty(User $agent, PropertyType $type, PropertyStatus $status): Property
    {
        return Property::create([
            'title' => 'Scoped Property '.$agent->id,
            'type_id' => $type->id,
            'status_id' => $status->id,
            'price' => 100000,
            'currency' => 'USD',
            'offer_type' => 'sale',
            'moderation_status' => 'approved',
            'created_by' => $agent->id,
            'agent_id' => $agent->id,
        ]);
    }

    private function depositPayload(array $overrides = []): array
    {
        return array_merge([
            'deal_status' => 'deposit',
            'version' => 0,
            'buyer_full_name' => 'Buyer One',
            'buyer_phone' => '900000111',
            'deposit_amount' => 1000,
            'deposit_currency' => 'USD',
            'deposit_received_at' => '2026-05-01',
            'planned_contract_signed_at' => '2026-05-15',
            'company_expected_income' => 200,
            'company_expected_income_currency' => 'USD',
            'money_holder' => 'company',
        ], $overrides);
    }

    private function salePayload(array $overrides = []): array
    {
        return array_merge([
            'deal_status' => 'sold',
            'version' => 0,
            'actual_sale_price' => 120000,
            'actual_sale_currency' => 'USD',
            'company_commission_amount' => 3000,
            'company_commission_currency' => 'USD',
        ], $overrides);
    }
}
