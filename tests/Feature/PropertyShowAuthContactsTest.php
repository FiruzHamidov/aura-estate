<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientType;
use App\Models\Developer;
use App\Models\Property;
use App\Models\PropertyStatus;
use App\Models\PropertyType;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PropertyShowAuthContactsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropAllTables();

        Schema::create('branch_groups', function (Blueprint $table) { $table->id(); $table->unsignedBigInteger('branch_id'); $table->string('name'); $table->timestamps(); });
        \Illuminate\Support\Facades\DB::table('branch_groups')->insert(['id' => 100, 'branch_id' => 10, 'name' => 'Group 100']);
        \Illuminate\Support\Facades\DB::table('branch_groups')->insert(['id' => 200, 'branch_id' => 20, 'name' => 'Group 200']);
        \Illuminate\Support\Facades\DB::table('branch_groups')->insert(['id' => 300, 'branch_id' => 30, 'name' => 'Group 300']);

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('description')->nullable();
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->nullable()->unique();
            $table->string('phone')->unique();
            $table->string('password')->nullable();
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('branch_group_id')->nullable();
            $table->string('status')->default('active');
            $table->string('auth_method')->default('password');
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
            $table->string('email')->nullable();
            $table->text('note')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('branch_group_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('responsible_agent_id')->nullable();
            $table->unsignedBigInteger('client_type_id')->nullable();
            $table->string('contact_kind', 16)->default(Client::CONTACT_KIND_BUYER);
            $table->string('status')->default('active');
            $table->unsignedBigInteger('bitrix_contact_id')->nullable();
            $table->json('meta')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('property_types', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->timestamps();
        });

        Schema::create('property_statuses', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->timestamps();
        });

        Schema::create('building_types', function (Blueprint $table) {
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
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('branch_group_id')->nullable();
            $table->string('district')->nullable();
            $table->string('address')->nullable();
            $table->string('owner_phone')->nullable();
            $table->string('listing_type')->default('regular');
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
            $table->unsignedBigInteger('contract_type_id')->nullable();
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
        (require database_path('migrations/2026_11_05_100000_add_owner_price_to_properties.php'))->up();
    }

    public function test_owner_price_is_hidden_from_guests_clients_inactive_accounts_and_out_of_scope_rops(): void
    {
        [$rop, $property, $agent] = $this->publicRopFixture();
        $property->forceFill(['owner_price' => 80000.50])->saveQuietly();
        $this->assertArrayNotHasKey('owner_price', $property->toArray());
        $this->assertArrayNotHasKey('owner_price', app(\App\Services\PublicPropertyPresenter::class)->present($property));

        $viewers = [null, $rop];
        foreach (['client', 'external_agent', 'admin', 'branch_director'] as $index => $slug) {
            $role = Role::create(['name' => $slug, 'slug' => $slug]);
            $viewers[] = User::create(['name' => $slug, 'phone' => '94000000'.$index, 'role_id' => $role->id,
                'branch_id' => 20, 'status' => 'active']);
        }
        $viewers[] = $agent;
        $viewers[] = User::create(['name' => 'Inactive agent', 'phone' => '940000009', 'role_id' => $agent->role_id, 'status' => 'inactive']);

        foreach ($viewers as $viewer) {
            $this->app['auth']->forgetGuards();
            $this->withHeader('Authorization', $viewer ? 'Bearer '.$viewer->createToken('test')->plainTextToken : '');
            $response = $this->getJson('/api/properties/'.$property->id)->assertOk();
            $allowed = $viewer && $viewer->status === 'active' && in_array($viewer->role->slug, ['agent', 'admin', 'branch_director']);
            if ($allowed) {
                $response->assertJsonPath('owner_price', '80000.50')->assertJsonPath('capabilities.can_view_owner_price', true);
                $this->getJson('/api/properties')->assertOk()->assertJsonPath('data.0.owner_price', '80000.50');
            } else {
                $response->assertJsonMissingPath('owner_price');
                $this->assertNotSame(true, $response->json('capabilities.can_view_owner_price'));
                $this->getJson('/api/properties')->assertOk()->assertJsonMissingPath('data.0.owner_price');
                $this->getJson('/api/properties?compact=1')->assertOk()->assertJsonMissingPath('data.0.owner_price');
            }
        }
    }

    public function test_other_agents_cannot_read_or_write_owner_price_even_as_author_or_co_owner(): void
    {
        [, $property, $agent] = $this->publicRopFixture();
        Schema::table('properties', fn (Blueprint $table) => $table->unsignedBigInteger('co_owner_user_id')->nullable());
        Schema::create('property_agent_sales', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('property_id'); $table->unsignedBigInteger('agent_id');
            $table->string('role')->nullable(); $table->decimal('agent_commission_amount', 15, 2)->nullable();
            $table->string('agent_commission_currency')->nullable(); $table->timestamp('agent_paid_at')->nullable(); $table->timestamps();
        });
        $other = User::create(['name' => 'Previous agent', 'phone' => '900666666', 'role_id' => $agent->role_id,
            'branch_id' => 20, 'branch_group_id' => 200, 'status' => 'active']);
        $property->forceFill(['created_by' => $other->id, 'co_owner_user_id' => $other->id, 'owner_price' => 80000.50])->saveQuietly();
        $log = \App\Models\PropertyLog::create(['property_id' => $property->id, 'user_id' => $agent->id, 'action' => 'updated',
            'changes' => ['owner_price' => ['old' => 70000, 'new' => 80000.50], 'title' => ['old' => 'Old', 'new' => 'New']]]);
        $this->withHeader('Authorization', 'Bearer '.$other->createToken('test')->plainTextToken);
        $this->getJson('/api/properties/'.$property->id)->assertOk()->assertJsonMissingPath('owner_price')
            ->assertJsonPath('capabilities.can_view_owner_price', false);
        foreach (['/api/properties', '/api/properties?compact=1', '/api/my-properties'] as $url) {
            $this->getJson($url)->assertOk()->assertJsonPath('data.0.id', $property->id)->assertJsonMissingPath('data.0.owner_price');
        }
        $history = $this->getJson('/api/properties/'.$property->id.'/logs')->assertOk()->assertJsonMissingPath('data.0.property');
        $entry = collect($history->json('data'))->firstWhere('id', $log->id);
        $this->assertNotNull($entry);
        $this->assertArrayNotHasKey('owner_price', $entry['changes']);
        $this->assertArrayNotHasKey('owner_price', $log->fresh()->toArray()['changes']);
        foreach ([90000, null] as $price) {
            $this->putJson('/api/properties/'.$property->id, ['owner_price' => $price])->assertForbidden();
        }
        $this->assertDatabaseHas('properties', ['id' => $property->id, 'owner_price' => 80000.50]);

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$agent->createToken('test')->plainTextToken);
        $this->getJson('/api/properties/'.$property->id)->assertOk()->assertJsonPath('owner_price', '80000.50')
            ->assertJsonPath('capabilities.can_view_owner_price', true);
        $history = $this->getJson('/api/properties/'.$property->id.'/logs')->assertOk();
        $entry = collect($history->json('data'))->firstWhere('id', $log->id);
        $this->assertSame(80000.50, $entry['changes']['owner_price']['new']);

        // Reassignment removes the old agent's access immediately, including historical amounts.
        $property->forceFill(['agent_id' => $other->id])->saveQuietly();
        $this->getJson('/api/properties/'.$property->id)->assertOk()->assertJsonMissingPath('owner_price');
        $this->assertArrayNotHasKey('owner_price', $log->fresh()->toArray()['changes']);
    }

    public function test_owner_price_allows_scoped_leaders_but_not_other_staff_roles(): void
    {
        [$rop, $property, $agent] = $this->publicRopFixture();
        $property->forceFill(['owner_price' => 80000.50])->saveQuietly();
        $rop->forceFill(['branch_id' => 20])->saveQuietly();
        $rop->supervisedGroups()->sync([200]);
        $this->withHeader('Authorization', 'Bearer '.$rop->createToken('test')->plainTextToken);
        $this->getJson('/api/properties/'.$property->id)->assertOk()->assertJsonPath('owner_price', '80000.50');

        foreach (['superadmin', 'admin', 'branch_director', 'manager', 'marketing', 'security', 'custom_staff'] as $i => $slug) {
            $role = Role::create(['name' => $slug, 'slug' => $slug]);
            $viewer = User::create(['name' => $slug, 'phone' => '95000000'.$i, 'role_id' => $role->id, 'branch_id' => 20]);
            $this->app['auth']->forgetGuards();
            $this->withHeader('Authorization', 'Bearer '.$viewer->createToken('test')->plainTextToken);
            $response = $this->getJson('/api/properties/'.$property->id)->assertOk();
            if (in_array($slug, ['superadmin', 'admin', 'branch_director'], true)) $response->assertJsonPath('owner_price', '80000.50');
            else $response->assertJsonMissingPath('owner_price');
        }
    }

    public function test_client_presentation_forces_public_projection_even_with_employee_token(): void
    {
        [, $property, $agent] = $this->publicRopFixture();
        (require database_path('migrations/2025_09_05_111318_create_developers_table.php'))->up();
        $developer = Developer::create(['name' => 'Private company', 'moderation_status' => 'pending']);
        $property->forceFill(['developer_id' => $developer->id])->saveQuietly();
        Schema::create('contract_types', function (Blueprint $table) { $table->id(); $table->string('name'); });
        \Illuminate\Support\Facades\DB::table('contract_types')->insert(['id' => 1, 'name' => 'Private contract']);
        $property->forceFill(['owner_price' => 80000, 'address' => 'Private street 18, apartment 42',
            'landmark' => 'Private entrance', 'latitude' => 38.568765, 'longitude' => 68.776543,
            'object_key' => 'Internal keys', 'contract_type_id' => 1])->saveQuietly();
        $this->withHeader('Authorization', 'Bearer '.$agent->createToken('presentation')->plainTextToken);
        $this->getJson('/api/properties/'.$property->id)->assertOk()->assertJsonPath('owner_price', '80000.00');

        $this->withHeader('X-Aura-Client-Presentation', '1');
        $detail = $this->getJson('/api/properties/'.$property->id)->assertOk()
            ->assertJsonPath('public_view_only', true)
            ->assertJsonPath('price', 100000)
            ->assertJsonPath('developer', null)
            ->assertJsonPath('latitude', 38.57)
            ->assertJsonPath('longitude', 68.78)
            ->assertJsonPath('responsible_agent.phone', $agent->phone);
        $this->assertStringContainsString('no-store', $detail->headers->get('Cache-Control'));
        foreach (['owner_price', 'owner_phone', 'owner_name', 'buyer_phone', 'buyer_full_name',
            'status_comment', 'company_commission_amount', 'object_key', 'address', 'landmark',
            'contract_type_id', 'contract_type', 'co_owner'] as $field) {
            $detail->assertJsonMissingPath($field);
        }
        foreach (['', '?compact=1'] as $query) {
            $this->getJson('/api/properties'.$query)->assertOk()
                ->assertJsonPath('data.0.public_view_only', true)
                ->assertJsonPath('data.0.developer', null)
                ->assertJsonMissingPath('data.0.owner_price')
                ->assertJsonMissingPath('data.0.address')
                ->assertJsonMissingPath('data.0.owner_phone');
        }
        foreach ([10, 14] as $zoom) {
            $this->getJson('/api/properties/map?bbox=38,68,39,69&zoom='.$zoom)->assertOk()
                ->assertJsonPath('features.0.geometry.coordinates', [38.57, 68.78]);
        }

        // The preference does not alter the employee session or permissions.
        $this->withHeader('X-Aura-Client-Presentation', '0');
        $this->getJson('/api/properties/'.$property->id)->assertOk()
            ->assertJsonPath('owner_price', '80000.00')
            ->assertJsonPath('address', 'Private street 18, apartment 42');
    }

    public function test_client_presentation_hides_unpublished_properties_and_projects_favorites(): void
    {
        [, $property, $agent] = $this->publicRopFixture();
        Schema::create('favorites', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('user_id'); $table->unsignedBigInteger('property_id');
            $table->string('entity_type')->default('property'); $table->unsignedBigInteger('entity_id')->nullable(); $table->timestamps();
        });
        \Illuminate\Support\Facades\DB::table('favorites')->insert([
            'user_id' => $agent->id, 'property_id' => $property->id, 'entity_type' => 'property', 'entity_id' => $property->id,
        ]);
        $this->withHeaders(['Authorization' => 'Bearer '.$agent->createToken('presentation')->plainTextToken,
            'X-Aura-Client-Presentation' => '1']);
        $this->getJson('/api/favorites')->assertOk()->assertJsonPath('0.property.public_view_only', true)
            ->assertJsonMissingPath('0.property.address')->assertJsonMissingPath('0.property.owner_phone');

        $property->forceFill(['publication_status' => 'unpublished'])->saveQuietly();
        $this->getJson('/api/properties/'.$property->id)->assertNotFound();
        $this->getJson('/api/properties')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/favorites')->assertOk()->assertJsonCount(0);
    }

    private function publicRopFixture(): array
    {
        Schema::create('branches', function (Blueprint $table) { $table->id(); $table->string('name'); $table->timestamps(); });
        \Illuminate\Support\Facades\DB::table('branches')->insert([['id' => 10, 'name' => 'Own'], ['id' => 20, 'name' => 'Other']]);
        (require database_path('migrations/2026_09_08_120000_create_rop_group_access.php'))->up();
        (require database_path('migrations/2026_09_04_100000_add_property_moderation_workflow.php'))->up();
        $role = Role::create(['name' => 'ROP', 'slug' => 'rop']);
        $agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);
        $rop = User::create(['name' => 'ROP', 'phone' => '900111111', 'role_id' => $role->id, 'branch_id' => 10, 'status' => 'active']);
        $rop->supervisedGroups()->attach(100);
        $agent = User::create(['name' => 'Public agent', 'phone' => '900222222', 'role_id' => $agentRole->id, 'branch_id' => 20, 'branch_group_id' => 200]);
        $property = Property::create(['title' => 'Public listing', 'type_id' => PropertyType::create(['name' => 'Apartment'])->id,
            'status_id' => PropertyStatus::create(['name' => 'Available'])->id, 'price' => 100000, 'currency' => 'TJS',
            'created_by' => $agent->id, 'agent_id' => $agent->id, 'branch_id' => 20, 'branch_group_id' => 200,
            'moderation_status' => 'approved', 'publication_status' => 'published', 'deal_status' => 'available',
            'owner_phone' => '900333333', 'owner_name' => 'Private owner', 'buyer_phone' => '900444444',
            'buyer_full_name' => 'Private buyer', 'status_comment' => 'Internal note', 'company_commission_amount' => 200]);

        return [$rop, $property, $agent];
    }

    public function test_property_contact_uses_the_assigned_employee_for_guest_and_authenticated_views(): void
    {
        [$rop, $property, $agent] = $this->publicRopFixture();
        Schema::table('users', fn (Blueprint $table) => $table->string('photo')->nullable());
        $author = User::create(['name' => 'Former author', 'phone' => '900555555',
            'role_id' => $agent->role_id, 'status' => 'inactive']);
        $property->forceFill(['created_by' => $author->id])->saveQuietly();
        $agent->forceFill(['photo' => 'agents/current.jpg', 'email' => 'private@example.test'])->saveQuietly();

        foreach ([null, $rop, $agent] as $viewer) {
            $this->app['auth']->forgetGuards();
            $this->withHeader('Authorization', $viewer ? 'Bearer '.$viewer->createToken('test')->plainTextToken : '');
            $response = $this->getJson('/api/properties/'.$property->id)->assertOk()
                ->assertJsonPath('creator.id', $author->id)
                ->assertJsonPath('responsible_agent.id', $agent->id)
                ->assertJsonPath('responsible_agent.name', $agent->name)
                ->assertJsonPath('responsible_agent.phone', $agent->phone)
                ->assertJsonPath('responsible_agent.photo', 'agents/current.jpg')
                ->assertJsonPath('responsible_agent.role.slug', 'agent')
                ->assertJsonMissingPath('responsible_agent.email')
                ->assertJsonMissingPath('responsible_agent.password');
            $this->assertEqualsCanonicalizing(['id', 'name', 'phone', 'photo', 'role'], array_keys($response->json('responsible_agent')));
        }
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', '');
        $property->forceFill(['agent_id' => null])->saveQuietly();
        $this->getJson('/api/properties/'.$property->id)->assertOk()->assertJsonPath('responsible_agent', null);
        $property->forceFill(['agent_id' => 999999])->saveQuietly();
        $this->getJson('/api/properties/'.$property->id)->assertOk()->assertJsonPath('responsible_agent', null);
    }

    public function test_deal_editor_can_detect_a_deleted_buyer_without_exposing_it_on_the_public_card(): void
    {
        [$rop, $property, $agent] = $this->publicRopFixture();
        $buyer = Client::create(['full_name' => 'Buyer', 'created_by' => $agent->id]);
        $property->forceFill(['buyer_client_id' => $buyer->id])->saveQuietly();
        $url = '/api/properties/'.$property->id;
        $this->getJson($url)->assertOk()->assertJsonMissingPath('buyer_client_unavailable');
        $this->withToken($agent->createToken('deal')->plainTextToken);
        $this->getJson($url)->assertOk()->assertJsonPath('buyer_client_unavailable', false);
        $buyer->delete();
        $this->getJson($url)->assertOk()->assertJsonPath('buyer_client_unavailable', true)->assertJsonPath('buyerClient', null);
        $this->app['auth']->forgetGuards();
        $this->withToken($rop->createToken('out-of-scope')->plainTextToken)->getJson($url)
            ->assertOk()->assertJsonMissingPath('buyer_client_unavailable');
    }

    public function test_rop_reads_public_foreign_listing_without_private_fields_or_actions(): void
    {
        [$rop, $property, $agent] = $this->publicRopFixture();
        $guest = $this->getJson('/api/properties/'.$property->id)->assertOk()->assertJsonMissingPath('moderation_version')->json();
        $this->withToken($rop->createToken('test')->plainTextToken);
        $response = $this->getJson('/api/properties/'.$property->id)->assertOk()
            ->assertJsonPath('public_view_only', true)->assertJsonPath('title', $guest['title'])
            ->assertJsonPath('price', $guest['price'])->assertJsonPath('creator.name', $agent->name)
            ->assertJsonPath('creator.phone', $agent->phone);
        foreach (['owner_phone', 'owner_name', 'owner_client_id', 'owner_client', 'buyer_phone', 'buyer_full_name',
            'buyer_client', 'company_commission_amount', 'status_comment', 'moderation_cases', 'moderation_version', 'external_source'] as $field) {
            $this->assertArrayNotHasKey($field, $response->json());
        }
        foreach ($response->json('capabilities') as $value) $this->assertFalse($value);
        $response->assertHeader('X-Access-Scope-Version', '0');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->getJson('/api/properties/'.$property->id.'/logs')->assertNotFound();
        $this->getJson('/api/properties/'.$property->id.'/duplicate-candidates')->assertNotFound();
        $this->putJson('/api/properties/'.$property->id, ['title' => 'Changed'])->assertNotFound();
        $this->deleteJson('/api/properties/'.$property->id)->assertNotFound();
        $this->postJson('/api/properties/'.$property->id.'/moderation/approve-all', ['version' => 0])->assertNotFound();
        $this->assertSame('Public listing', $property->fresh()->title);
    }

    public function test_rop_cannot_read_unpublished_foreign_listing(): void
    {
        [$rop, $property] = $this->publicRopFixture();
        $this->withToken($rop->createToken('test')->plainTextToken);
        foreach (['pending', 'draft', 'archived'] as $state) {
            $property->forceFill(['publication_status' => $state, 'moderation_status' => 'pending'])->saveQuietly();
            $this->getJson('/api/properties/'.$property->id)->assertNotFound();
        }
    }

    public function test_group_revocation_downgrades_published_card_to_public_view_and_hides_pending_card(): void
    {
        [$rop, $property] = $this->publicRopFixture();
        $property->forceFill(['branch_id' => 10, 'branch_group_id' => 100])->saveQuietly();
        $this->withToken($rop->createToken('test')->plainTextToken);
        $this->getJson('/api/properties/'.$property->id)->assertOk()->assertJsonPath('capabilities.can_edit', true);
        $rop->supervisedGroups()->detach();
        $this->getJson('/api/properties/'.$property->id)->assertOk()->assertJsonPath('public_view_only', true)->assertJsonPath('capabilities.can_edit', false);
        $property->forceFill(['publication_status' => 'pending', 'moderation_status' => 'pending'])->saveQuietly();
        $this->getJson('/api/properties/'.$property->id)->assertNotFound();
    }

    public function test_security_can_read_published_history_and_author_but_cannot_change_the_property(): void
    {
        [, $property, $agent] = $this->publicRopFixture();
        $role = Role::create(['name' => 'Security', 'slug' => 'security']);
        $user = User::create(['name' => 'Security reader', 'phone' => '930000560', 'role_id' => $role->id, 'status' => 'active']);
        (require database_path('migrations/2026_10_10_000000_add_role_permissions.php'))->up();
        (require database_path('migrations/2026_11_18_120000_allow_security_published_property_history.php'))->up();
        (require database_path('migrations/2026_11_18_130000_add_role_permission_expirations.php'))->up();
        (require database_path('migrations/2026_11_18_140000_limit_security_history_to_one_month.php'))->up();
        $log = $property->logs()->create(['user_id' => $agent->id, 'action' => 'updated',
            'changes' => ['price' => ['old' => 90000, 'new' => 100000]]]);
        $this->withToken($user->createToken('test')->plainTextToken);

        $this->getJson('/api/properties/'.$property->id)->assertOk()
            ->assertJsonPath('capabilities.can_view_history', true)
            ->assertJsonPath('capabilities.can_edit', false)
            ->assertJsonPath('capabilities.can_moderate', false);
        $this->getJson('/api/properties/'.$property->id.'/logs')->assertOk()
            ->assertJsonFragment(['id' => $log->id, 'action' => 'updated',
                'changes' => ['price' => ['old' => 90000, 'new' => 100000]]])
            ->assertJsonFragment(['name' => $agent->name]);
        $this->putJson('/api/properties/'.$property->id, ['title' => 'Changed'])->assertForbidden();
        $this->deleteJson('/api/properties/'.$property->id)->assertForbidden();
        $this->postJson('/api/properties/'.$property->id.'/refresh-listing-date')->assertForbidden();
        $this->assertSame('Public listing', $property->fresh()->title);

        $deadline = \Carbon\Carbon::parse($role->fresh()->permission_expirations['properties.history.published']);
        $this->travelTo($deadline);
        $this->getJson('/api/properties/'.$property->id.'/logs')->assertForbidden();
        $this->getJson('/api/properties/'.$property->id)->assertOk()->assertJsonPath('capabilities.can_view_history', false);
        $this->travelBack();

        foreach (['properties.history.published', 'properties.history.view'] as $revoked) {
            $role->forceFill(['permissions' => array_values(array_diff(
                [...app(\App\Services\Rbac\PermissionCatalog::class)->defaults('security'), 'properties.history.published'], [$revoked]
            ))])->save();
            $this->app['auth']->forgetGuards();
            $this->getJson('/api/properties/'.$property->id)->assertOk()
                ->assertJsonPath('capabilities.can_view_history', false);
            $this->getJson('/api/properties/'.$property->id.'/logs')->assertForbidden();
        }
    }

    public function test_published_history_permission_preserves_publication_and_assigned_group_boundaries(): void
    {
        [$rop, $property] = $this->publicRopFixture();
        (require database_path('migrations/2026_10_10_000000_add_role_permissions.php'))->up();
        $rop->role->forceFill(['permissions' => [
            'properties.history.view', 'properties.history.published', 'data.scope.assigned_groups',
        ]])->save();
        $this->withToken($rop->createToken('test')->plainTextToken);
        $this->getJson('/api/properties/'.$property->id.'/logs')->assertNotFound();
        $property->forceFill(['branch_id' => 10, 'branch_group_id' => 100])->saveQuietly();
        $this->getJson('/api/properties/'.$property->id.'/logs')->assertOk();

        foreach (['draft', 'pending', 'unpublished', 'archived'] as $state) {
            $property->forceFill(['publication_status' => $state])->saveQuietly();
            $this->getJson('/api/properties/'.$property->id.'/logs')->assertForbidden();
        }
        $property->forceFill(['publication_status' => 'published'])->saveQuietly();
        $case = $property->moderationCases()->create([
            'type' => 'duplicate_review', 'status' => 'open', 'blocking' => true,
            'submitted_by' => $rop->id, 'submitted_at' => now(),
        ]);
        $this->getJson('/api/properties/'.$property->id.'/logs')->assertForbidden();
        $case->forceFill(['status' => 'approved'])->save();
        $this->getJson('/api/properties/'.$property->id.'/logs')->assertOk();
    }

    public function test_security_can_read_closed_report_cards_and_history_but_cannot_edit(): void
    {
        $role = Role::create(['name' => 'Security', 'slug' => 'security']);
        $user = User::create(['name' => 'Security reader', 'phone' => '930000559', 'role_id' => $role->id, 'status' => 'active']);
        $type = PropertyType::create(['name' => 'Apartment']);
        $status = PropertyStatus::create(['name' => 'Closed']);
        $token = $user->createToken('test')->plainTextToken;
        foreach (['deposit', 'sold', 'sold_by_owner', 'rented', 'deleted', 'pending', 'denied'] as $state) {
            $property = Property::create(['title' => 'Access test', 'type_id' => $type->id, 'status_id' => $status->id,
                'price' => 100, 'moderation_status' => $state, 'created_by' => $user->id]);
            $allowed = in_array($state, ['deposit', 'sold', 'sold_by_owner', 'rented', 'deleted', 'denied'], true);
            $this->withToken($token)->getJson('/api/properties/'.$property->id)->assertStatus($allowed ? 200 : 404);
            $this->withToken($token)->getJson('/api/properties/'.$property->id.'/logs')->assertStatus($allowed ? 200 : 403);
            $access = app(\App\Services\PropertyModeration\PropertyModerationAccess::class);
            $this->assertFalse($access->canEdit($user, $property));
            $this->assertFalse($access->canModerate($user, $property));
            $this->withToken($token)->deleteJson('/api/properties/'.$property->id)->assertForbidden();
            $this->app['auth']->forgetGuards();
            $this->withHeader('Authorization', '')->getJson('/api/properties/'.$property->id)->assertNotFound();
        }
    }

    public function test_public_property_show_with_bearer_token_includes_owner_and_buyer_contacts(): void
    {
        $agentRole = Role::create([
            'name' => 'Agent',
            'slug' => 'agent',
        ]);

        $user = User::create([
            'name' => 'Agent User',
            'phone' => '930000101',
            'password' => bcrypt('password'),
            'role_id' => $agentRole->id,
            'status' => 'active',
        ]);

        $individualType = ClientType::create([
            'name' => 'Individual',
            'slug' => ClientType::SLUG_INDIVIDUAL,
            'is_business' => false,
        ]);

        $businessType = ClientType::create([
            'name' => 'Business',
            'slug' => ClientType::SLUG_BUSINESS_OWNER,
            'is_business' => true,
        ]);

        $ownerClient = Client::create([
            'full_name' => 'Owner Client',
            'phone' => '930000201',
            'client_type_id' => $individualType->id,
            'contact_kind' => Client::CONTACT_KIND_SELLER,
        ]);

        $buyerClient = Client::create([
            'full_name' => 'Buyer Client',
            'phone' => '930000202',
            'client_type_id' => $businessType->id,
            'contact_kind' => Client::CONTACT_KIND_BUYER,
        ]);

        $propertyType = PropertyType::create(['name' => 'Apartment']);
        $propertyStatus = PropertyStatus::create(['name' => 'Available']);

        $property = Property::create([
            'title' => 'Test property',
            'type_id' => $propertyType->id,
            'status_id' => $propertyStatus->id,
            'price' => 250000,
            'currency' => 'TJS',
            'offer_type' => 'sale',
            'moderation_status' => 'approved',
            'created_by' => $user->id,
            'owner_client_id' => $ownerClient->id,
            'owner_name' => 'Owner Snapshot',
            'owner_phone' => '930000201',
            'buyer_client_id' => $buyerClient->id,
            'buyer_full_name' => 'Buyer Snapshot',
            'buyer_phone' => '930000202',
        ]);

        $token = $user->createToken(
            'api-token',
            ['*'],
            now()->addHours(24)
        )->plainTextToken;

        $response = $this->withToken($token)->getJson('/api/properties/'.$property->id);

        $response->assertOk();
        $response->assertJsonPath('owner_client_id', $ownerClient->id);
        $response->assertJsonPath('owner_name', 'Owner Snapshot');
        $response->assertJsonPath('owner_phone', '930000201');
        $response->assertJsonPath('owner_client.id', $ownerClient->id);
        $response->assertJsonPath('owner_client.full_name', 'Owner Client');
        $response->assertJsonPath('ownerClient.id', $ownerClient->id);
        $response->assertJsonPath('buyer_client_id', $buyerClient->id);
        $response->assertJsonPath('buyer_full_name', 'Buyer Snapshot');
        $response->assertJsonPath('buyer_phone', '930000202');
        $response->assertJsonPath('buyer_client.id', $buyerClient->id);
        $response->assertJsonPath('buyer_client.full_name', 'Buyer Client');
        $response->assertJsonPath('buyerClient.id', $buyerClient->id);

        Schema::table('roles', fn (Blueprint $table) => $table->json('permissions')->nullable());
        Schema::table('properties', fn (Blueprint $table) => $table->unsignedBigInteger('external_property_request_id')->nullable());
        Schema::create('external_property_requests', function (Blueprint $table) {
            $table->id();
            $table->softDeletes();
            $table->string('status')->default('draft');
            $table->string('owner_name');
            $table->string('owner_phone');
        });
        \Illuminate\Support\Facades\DB::table('external_property_requests')->insert(['id' => 71, 'owner_name' => 'External owner', 'owner_phone' => '930000201']);
        $property->forceFill(['external_property_request_id' => 71])->saveQuietly();
        foreach ([[], ['properties.list.internal', 'properties.list.scope.all', 'properties.contacts.view'], []] as $permissions) {
            $agentRole->forceFill(['slug' => 'custom_contacts', 'permissions' => $permissions])->save();
            \Laravel\Sanctum\Sanctum::actingAs($user->fresh());
            $response = $this->getJson('/api/properties/'.$property->id)->assertOk();
            $response->assertJsonPath('capabilities.can_view_contacts', $permissions !== []);
            if ($permissions !== []) {
                $response->assertJsonPath('owner_phone', '930000201')->assertJsonPath('buyerClient.id', $buyerClient->id)->assertJsonPath('external_property_request.owner_phone', '930000201');
            } else {
                foreach (['owner_client_id', 'owner_name', 'owner_phone', 'buyer_client_id', 'buyer_full_name', 'buyer_phone', 'owner_client', 'buyer_client', 'ownerClient', 'buyerClient', 'external_property_request'] as $field) {
                    $response->assertJsonMissingPath($field);
                }
            }
        }
    }

    public function test_property_show_returns_stable_branch_ids_for_property_and_creator(): void
    {
        $agentRole = Role::create([
            'name' => 'Agent',
            'slug' => 'agent',
        ]);

        $creator = User::create([
            'name' => 'Creator User',
            'phone' => '930000301',
            'password' => bcrypt('password'),
            'role_id' => $agentRole->id,
            'branch_id' => 10,
            'branch_group_id' => 100,
            'status' => 'active',
        ]);

        $agent = User::create([
            'name' => 'Responsible Agent',
            'phone' => '930000302',
            'password' => bcrypt('password'),
            'role_id' => $agentRole->id,
            'branch_id' => 20,
            'branch_group_id' => 200,
            'status' => 'active',
        ]);

        $propertyType = PropertyType::create(['name' => 'Apartment']);
        $propertyStatus = PropertyStatus::create(['name' => 'Available']);

        $propertyWithOwnBranch = Property::create([
            'title' => 'Property with own branch',
            'type_id' => $propertyType->id,
            'status_id' => $propertyStatus->id,
            'price' => 250000,
            'currency' => 'TJS',
            'offer_type' => 'sale',
            'moderation_status' => 'approved',
            'created_by' => $creator->id,
            'agent_id' => $agent->id,
            'branch_id' => 30,
            'branch_group_id' => 300,
        ]);

        $propertyWithAgentBranch = Property::create([
            'title' => 'Property with agent branch',
            'type_id' => $propertyType->id,
            'status_id' => $propertyStatus->id,
            'price' => 260000,
            'currency' => 'TJS',
            'offer_type' => 'sale',
            'moderation_status' => 'approved',
            'created_by' => $creator->id,
            'agent_id' => $agent->id,
            'branch_id' => null,
            'branch_group_id' => null,
        ]);

        $this->getJson('/api/properties/'.$propertyWithOwnBranch->id)
            ->assertOk()
            ->assertJsonPath('created_by', $creator->id)
            ->assertJsonPath('agent_id', $agent->id)
            ->assertJsonPath('branch_id', 30)
            ->assertJsonPath('branch_group_id', 300)
            ->assertJsonPath('creator.id', $creator->id)
            ->assertJsonPath('creator.branch_id', 10)
            ->assertJsonPath('creator.branch_group_id', 100);

        $this->getJson('/api/properties/'.$propertyWithAgentBranch->id)
            ->assertOk()
            ->assertJsonPath('created_by', $creator->id)
            ->assertJsonPath('agent_id', $agent->id)
            ->assertJsonPath('branch_id', 20)
            ->assertJsonPath('branch_group_id', 200)
            ->assertJsonPath('creator.id', $creator->id)
            ->assertJsonPath('creator.branch_id', 10)
            ->assertJsonPath('creator.branch_group_id', 100);
    }
}
