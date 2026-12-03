<?php

namespace Tests\Feature;

use App\Models\Developer;
use App\Models\Location;
use App\Models\Property;
use App\Models\PropertyPhoto;
use App\Models\PropertyStatus;
use App\Models\PropertyType;
use App\Models\Role;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PropertySearchFeatureTest extends TestCase
{
    private Role $agentRole;

    private User $agent;

    private PropertyType $apartmentType;

    private PropertyType $houseType;

    private PropertyStatus $activeStatus;

    private Location $dushanbe;

    private Developer $developer;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropAllTables();

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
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

        Schema::create('locations', function (Blueprint $table) {
            $table->id();
            $table->string('city');
            $table->string('district')->nullable();
            $table->decimal('latitude', 10, 8)->nullable();
            $table->decimal('longitude', 11, 8)->nullable();
            $table->timestamps();
        });

        Schema::create('developers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('moderation_status')->default('approved');
            $table->timestamps();
        });

        Schema::create('properties', function (Blueprint $table) {
            $table->id();
            $table->string('title')->nullable();
            $table->text('description')->nullable();
            $table->unsignedBigInteger('type_id');
            $table->unsignedBigInteger('status_id');
            $table->unsignedBigInteger('location_id')->nullable();
            $table->decimal('price', 15, 2);
            $table->decimal('discount_price', 15, 2)->nullable();
            $table->decimal('effective_price', 15, 2)
                ->storedAs('COALESCE(NULLIF(discount_price, 0), price)')
                ->index();
            $table->string('currency')->default('USD');
            $table->string('offer_type')->default('sale');
            $table->string('listing_type')->default('regular');
            $table->tinyInteger('rooms')->nullable();
            $table->float('total_area')->nullable();
            $table->string('moderation_status')->default('approved');
            $table->string('landmark')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('agent_id')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('branch_group_id')->nullable();
            $table->string('district')->nullable();
            $table->string('address')->nullable();
            $table->string('owner_phone')->nullable();
            $table->string('owner_name')->nullable();
            $table->unsignedBigInteger('developer_id')->nullable();
            $table->timestamp('sold_at')->nullable();
            $table->timestamps();
        });

        Schema::create('property_photos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('property_id');
            $table->string('file_path');
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('tags', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('slug', 120)->unique();
            $table->string('color', 20)->nullable();
            $table->timestamps();
        });

        Schema::create('property_tag', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('property_id');
            $table->unsignedBigInteger('tag_id');
            $table->timestamps();
            $table->unique(['property_id', 'tag_id']);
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

        $this->agentRole = Role::create(['name' => 'Agent', 'slug' => 'agent']);
        $this->agent = User::create([
            'name' => 'Агент',
            'phone' => '992900000001',
            'password' => bcrypt('password'),
            'role_id' => $this->agentRole->id,
            'status' => 'active',
        ]);

        $this->apartmentType = PropertyType::create(['name' => 'Apartment', 'slug' => 'apartment']);
        $this->houseType = PropertyType::create(['name' => 'House', 'slug' => 'house']);
        $this->activeStatus = PropertyStatus::create(['name' => 'Active', 'slug' => 'active']);
        $this->dushanbe = Location::create(['city' => 'Душанбе', 'district' => 'Сино']);
        $this->developer = Developer::create(['name' => 'Aura Development']);
    }

    public function test_short_query_returns_clear_validation_message(): void
    {
        $this->getJson('/api/properties/search?q=a')
            ->assertStatus(422)
            ->assertJsonPath('message', 'Минимум 2 символа для поиска');
    }

    public function test_public_search_finds_by_id_and_hides_non_public_properties(): void
    {
        $visible = $this->createProperty([
            'title' => '2 room apartment',
            'district' => 'Сино',
        ]);

        $hidden = $this->createProperty([
            'title' => 'Hidden apartment',
            'moderation_status' => 'draft',
        ]);

        $response = $this->getJson('/api/properties/search?q='.$visible->id);

        $response->assertOk();
        $response->assertJsonPath('total', 1);
        $response->assertJsonPath('data.0.id', $visible->id);
        $response->assertJsonMissing(['id' => $hidden->id]);
    }

    public function test_filters_work_together_with_text_query_and_pagination(): void
    {
        $match = $this->createProperty([
            'title' => 'Modern apartment near park',
            'district' => 'Сино',
            'price' => 85000,
            'rooms' => 2,
            'total_area' => 64,
            'offer_type' => 'sale',
            'type_id' => $this->apartmentType->id,
        ]);

        $this->createProperty([
            'title' => 'Modern apartment near park',
            'district' => 'Сино',
            'price' => 150000,
            'rooms' => 4,
            'total_area' => 120,
            'offer_type' => 'rent',
            'type_id' => $this->houseType->id,
        ]);

        $response = $this->getJson('/api/properties/search?'.http_build_query([
            'q' => 'modern',
            'deal_type' => 'sale',
            'property_type_id' => $this->apartmentType->id,
            'price_from' => 80000,
            'price_to' => 90000,
            'currency' => 'USD',
            'rooms_from' => 2,
            'rooms_to' => 2,
            'area_from' => 60,
            'area_to' => 70,
            'page' => 1,
            'per_page' => 1,
        ]));

        $response->assertOk();
        $response->assertJsonPath('total', 1);
        $response->assertJsonPath('per_page', 1);
        $response->assertJsonPath('data.0.id', $match->id);
        $response->assertJsonPath('data.0.location.name', 'Душанбе');
        $response->assertJsonPath('data.0.type', 'apartment');
        $response->assertJsonPath('data.0.creator.phone', '992900000001');
    }

    public function test_search_handles_cyrillic_room_query_with_bearer_token(): void
    {
        $match = $this->createProperty([
            'title' => '2 комнатная квартира',
            'description' => 'Светлая квартира в центре',
            'rooms' => 2,
        ]);

        $this->createProperty([
            'title' => '3 комнатная квартира',
            'rooms' => 3,
        ]);

        $token = $this->agent->createToken('api-token', ['*'], now()->addHours(24))->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/properties/search?'.http_build_query([
                'page' => 1,
                'per_page' => 20,
                'sort' => 'relevance',
                'q' => '2 комнат',
            ]))
            ->assertOk()
            ->assertJsonPath('data.0.id', $match->id);
    }

    public function test_search_finds_by_tag_text_and_filters_by_tag_id(): void
    {
        $mountainView = Tag::query()->create([
            'name' => 'Вид на горы',
            'slug' => 'mountain-view',
            'color' => '#2563EB',
        ]);
        $urgent = Tag::query()->create([
            'name' => 'Срочная продажа',
            'slug' => 'urgent-sale',
            'color' => '#DC2626',
        ]);

        $match = $this->createProperty(['title' => 'Просторная квартира']);
        $match->tags()->sync([$mountainView->id, $urgent->id]);

        $other = $this->createProperty(['title' => 'Квартира во дворе']);
        $other->tags()->sync([$urgent->id]);

        $this->getJson('/api/properties/search?q='.urlencode('горы'))
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $match->id)
            ->assertJsonPath('data.0.tags.0.slug', 'mountain-view');

        $response = $this->getJson('/api/properties/search?'.http_build_query([
            'tag_ids' => [$mountainView->id],
        ]));

        $response->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $match->id);

        $this->assertNotContains($other->id, collect($response->json('data'))->pluck('id')->all());
    }

    public function test_owner_name_search_requires_bearer_token(): void
    {
        $property = $this->createProperty([
            'title' => 'Quiet apartment',
            'owner_name' => 'CRM Owner',
        ]);

        $this->getJson('/api/properties/search?q=owner')
            ->assertOk()
            ->assertJsonPath('total', 0);

        $token = $this->agent->createToken('api-token', ['*'], now()->addHours(24))->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/properties/search?q=owner')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $property->id);
    }

    public function test_public_catalog_never_serializes_crm_contacts_or_employee_profiles(): void
    {
        $this->agent->forceFill([
            'email' => 'private-agent@example.test',
            'auth_method' => 'password',
        ])->save();
        $source = $this->createProperty([
            'title' => 'Public source',
            'owner_name' => 'Private Owner',
            'owner_phone' => '992900001111',
        ]);
        $similar = $this->createProperty([
            'title' => 'Public similar',
            'owner_name' => 'Other Private Owner',
            'owner_phone' => '992900002222',
        ]);

        $list = $this->getJson('/api/properties?per_page=10')->assertOk();
        $list->assertJsonMissingPath('data.0.owner_name')
            ->assertJsonMissingPath('data.0.owner_phone')
            ->assertJsonMissingPath('data.0.creator.email')
            ->assertJsonMissingPath('data.0.creator.auth_method');

        $this->getJson('/api/properties/'.$source->id)
            ->assertOk()
            ->assertJsonMissingPath('owner_name')
            ->assertJsonMissingPath('owner_phone')
            ->assertJsonMissingPath('creator.email')
            ->assertJsonMissingPath('creator.auth_method');

        $this->getJson('/api/properties/'.$source->id.'/similar?use_radius=0&price_tolerance=1')
            ->assertOk()
            ->assertJsonFragment(['id' => $similar->id])
            ->assertJsonMissingPath('0.owner_name')
            ->assertJsonMissingPath('0.owner_phone')
            ->assertJsonMissingPath('0.creator.email')
            ->assertJsonMissingPath('0.creator.auth_method');

        $this->getJson('/api/properties/count?owner_phone=992900001111')->assertForbidden();
    }

    public function test_internal_owner_filter_and_contacts_still_require_employee_permissions(): void
    {
        $property = $this->createProperty([
            'owner_name' => 'Private Owner',
            'owner_phone' => '992900003333',
        ]);

        \Laravel\Sanctum\Sanctum::actingAs($this->agent);
        $this->getJson('/api/properties/count?owner_phone=992900003333')
            ->assertOk()
            ->assertJsonPath('count', 1);
        $this->getJson('/api/properties?owner_phone=992900003333')
            ->assertOk()
            ->assertJsonPath('data.0.id', $property->id)
            ->assertJsonPath('data.0.owner_name', 'Private Owner')
            ->assertJsonPath('data.0.owner_phone', '992900003333');

        $foreign = $this->createProperty([
            'created_by' => 999,
            'agent_id' => 999,
            'owner_name' => 'Foreign Private Owner',
            'owner_phone' => '992900003334',
        ]);
        $this->getJson('/api/properties/'.$foreign->id)
            ->assertOk()
            ->assertJsonPath('capabilities.can_view_contacts', false)
            ->assertJsonMissingPath('owner_name')
            ->assertJsonMissingPath('owner_phone');

        $clientRole = Role::create(['name' => 'Client', 'slug' => 'client']);
        $client = User::create([
            'name' => 'Client',
            'phone' => '930000099',
            'role_id' => $clientRole->id,
            'status' => 'active',
        ]);
        \Laravel\Sanctum\Sanctum::actingAs($client);
        $this->getJson('/api/properties/'.$property->id)
            ->assertOk()
            ->assertJsonMissingPath('owner_name')
            ->assertJsonMissingPath('owner_phone');
        $this->getJson('/api/properties/count?owner_phone=992900003333')->assertForbidden();
    }

    public function test_internal_list_flag_without_a_scope_cannot_unlock_private_property_fields(): void
    {
        Schema::table('roles', fn (Blueprint $table) => $table->json('permissions')->nullable());
        $property = $this->createProperty([
            'owner_name' => 'Scope Protected Owner',
            'owner_phone' => '992900004444',
        ]);
        $this->agentRole->forceFill([
            'slug' => 'custom_internal_without_scope',
            'permissions' => ['properties.list.internal', 'properties.contacts.view'],
        ])->save();
        \Laravel\Sanctum\Sanctum::actingAs($this->agent->fresh());

        $this->getJson('/api/properties/'.$property->id)
            ->assertOk()
            ->assertJsonPath('public_view_only', true)
            ->assertJsonPath('capabilities.can_view_contacts', false)
            ->assertJsonMissingPath('owner_name')
            ->assertJsonMissingPath('owner_phone')
            ->assertJsonMissingPath('owner_client');
    }

    public function test_external_agent_list_scope_cannot_open_unpublished_catalog_records(): void
    {
        $draft = $this->createProperty([
            'title' => 'Unpublished external record',
            'moderation_status' => 'pending',
            'owner_name' => 'Private Draft Owner',
            'owner_phone' => '992900005555',
        ]);
        $externalRole = Role::create(['name' => 'External agent', 'slug' => 'external_agent']);
        $external = User::create([
            'name' => 'External agent',
            'phone' => '930000098',
            'role_id' => $externalRole->id,
            'status' => 'active',
        ]);
        \Laravel\Sanctum\Sanctum::actingAs($external);

        $this->getJson('/api/properties?moderation_status=pending')
            ->assertOk()
            ->assertJsonPath('total', 0)
            ->assertJsonMissing(['id' => $draft->id]);
        $this->getJson('/api/properties/'.$draft->id)->assertNotFound();
        $this->getJson('/api/properties/search?q=Private+Draft+Owner')->assertOk()->assertJsonPath('total', 0);
    }

    public function test_owner_search_grant_can_be_assigned_and_revoked_without_expanding_the_list_scope(): void
    {
        Schema::table('roles', fn (Blueprint $table) => $table->json('permissions')->nullable());
        $own = $this->createProperty(['title' => 'Quiet apartment', 'owner_name' => 'Privateowner', 'owner_phone' => '992987654321']);
        $this->createProperty(['title' => 'Foreign apartment', 'created_by' => 999, 'owner_name' => 'Privateowner', 'owner_phone' => '992987654321']);
        $this->agentRole->forceFill(['slug' => 'custom_search', 'permissions' => ['properties.list.internal', 'properties.list.scope.own']])->save();

        foreach ([false, true, false] as $grant) {
            $this->agentRole->forceFill(['permissions' => ['properties.list.internal', 'properties.list.scope.own', ...($grant ? ['properties.search.owner'] : [])]])->save();
            \Laravel\Sanctum\Sanctum::actingAs($this->agent->fresh());
            foreach (['Privateowner', '992987654321'] as $term) {
                $response = $this->getJson('/api/properties/search?q='.$term)->assertOk()->assertJsonPath('total', $grant ? 1 : 0);
                if ($grant) {
                    $response->assertJsonPath('data.0.id', $own->id);
                    $response->assertJsonMissingPath('data.0.owner_name')->assertJsonMissingPath('data.0.owner_phone');
                }
            }
            $this->getJson('/api/properties/search?q=Quiet')->assertOk()->assertJsonPath('total', 1);
        }

        $this->agentRole->forceFill(['permissions' => ['properties.search.owner']])->save();
        \Laravel\Sanctum\Sanctum::actingAs($this->agent->fresh());
        $this->getJson('/api/properties/search?q=Privateowner')->assertOk()->assertJsonPath('total', 0);
    }

    public function test_public_search_price_sort_returns_only_open_active_properties(): void
    {
        $closedStatus = PropertyStatus::create(['name' => 'Sold', 'slug' => 'sold']);

        $active = $this->createProperty([
            'title' => 'Open listing',
            'price' => 90000,
        ]);

        $soldModeration = $this->createProperty([
            'title' => 'Sold listing',
            'price' => 10000,
            'moderation_status' => 'sold',
        ]);

        $soldStatus = $this->createProperty([
            'title' => 'Status sold listing',
            'price' => 20000,
            'status_id' => $closedStatus->id,
        ]);

        $completedDeal = $this->createProperty([
            'title' => 'Completed deal listing',
            'price' => 30000,
            'sold_at' => now(),
        ]);

        $response = $this->getJson('/api/properties/search?page=1&per_page=20&sort=price_asc');

        $response->assertOk();

        $ids = collect($response->json('data'))->pluck('id')->all();

        $this->assertContains($active->id, $ids);
        $this->assertNotContains($soldModeration->id, $ids);
        $this->assertNotContains($soldStatus->id, $ids);
        $this->assertNotContains($completedDeal->id, $ids);
    }

    public function test_similar_returns_only_open_active_properties(): void
    {
        $closedStatus = PropertyStatus::create(['name' => 'Rented', 'slug' => 'rented']);

        $source = $this->createProperty([
            'title' => 'Source listing',
            'price' => 100000,
        ]);

        $activeSimilar = $this->createProperty([
            'title' => 'Active similar listing',
            'price' => 95000,
        ]);

        $soldModeration = $this->createProperty([
            'title' => 'Sold similar listing',
            'price' => 96000,
            'moderation_status' => 'sold',
        ]);

        $rentedStatus = $this->createProperty([
            'title' => 'Rented status similar listing',
            'price' => 97000,
            'status_id' => $closedStatus->id,
        ]);

        $closedDeal = $this->createProperty([
            'title' => 'Closed deal similar listing',
            'price' => 98000,
            'sold_at' => now(),
        ]);

        $response = $this->getJson("/api/properties/{$source->id}/similar");

        $response->assertOk();

        $ids = collect($response->json())->pluck('id')->all();

        $this->assertContains($activeSimilar->id, $ids);
        $this->assertNotContains($soldModeration->id, $ids);
        $this->assertNotContains($rentedStatus->id, $ids);
        $this->assertNotContains($closedDeal->id, $ids);
    }

    public function test_search_filter_sort_and_similar_use_effective_price(): void
    {
        $discounted = $this->createProperty([
            'title' => 'Discounted searchable listing',
            'price' => 150000,
            'discount_price' => 85000,
        ]);
        $regular = $this->createProperty([
            'title' => 'Regular listing',
            'price' => 100000,
        ]);

        $filtered = $this->getJson('/api/properties/search?'.http_build_query([
            'price_from' => 84000,
            'price_to' => 86000,
            'currency' => 'USD',
            'sort' => 'price_asc',
        ]))->assertOk();

        $filtered->assertJsonPath('total', 1);
        $filtered->assertJsonPath('data.0.id', $discounted->id);
        $filtered->assertJsonPath('data.0.discount_price', 85000);

        $sorted = $this->getJson('/api/properties/search?sort=price_asc')->assertOk();
        $sortedIds = collect($sorted->json('data'))->pluck('id')->all();
        $this->assertLessThan(
            array_search($regular->id, $sortedIds, true),
            array_search($discounted->id, $sortedIds, true)
        );

        $similarDiscounted = $this->createProperty([
            'title' => 'Similar through discount',
            'price' => 250000,
            'discount_price' => 88000,
        ]);
        $similarIds = collect(
            $this->getJson("/api/properties/{$discounted->id}/similar?use_radius=0")
                ->assertOk()
                ->json()
        )->pluck('id')->all();

        $this->assertContains($similarDiscounted->id, $similarIds);

        $chatResults = app(\App\Services\Chat\PropertyRepository::class)->search([
            'price_min' => 84000,
            'price_max' => 86000,
            'currency' => 'USD',
        ]);
        $this->assertCount(1, $chatResults);
        $this->assertSame($discounted->id, $chatResults[0]['id']);
        $this->assertSame(85000.0, $chatResults[0]['price']);
        $this->assertSame(150000.0, $chatResults[0]['original_price']);
        $this->assertSame(85000.0, $chatResults[0]['discount_price']);
    }

    public function test_current_responsible_filter_includes_transfers_and_unassigned_authored_listings(): void
    {
        $recipient = $this->agent->id;
        $transferred = $this->createProperty(['created_by' => 999, 'agent_id' => $recipient]);
        $unassigned = $this->createProperty(['agent_id' => null]);
        $this->createProperty(['agent_id' => 999]); // Authored here, now assigned away.
        $this->createProperty(['created_by' => 999, 'agent_id' => null]);
        $this->createProperty(['agent_id' => $recipient, 'moderation_status' => 'pending']);

        $response = $this->getJson('/api/properties?responsible_user_id='.$recipient)->assertOk();
        $this->assertEqualsCanonicalizing([$transferred->id, $unassigned->id], array_column($response->json('data'), 'id'));
        $this->getJson('/api/properties/count?responsible_user_id='.$recipient)->assertOk()->assertJsonPath('count', 2);
        $this->getJson('/api/properties?responsible_user_id=')->assertOk()->assertJsonPath('total', 4);
    }

    public function test_public_cards_return_current_assignee_without_exposing_employee_fields(): void
    {
        $property = $this->createProperty(['created_by' => 999, 'agent_id' => $this->agent->id]);
        foreach (['0', '1'] as $compact) {
            $response = $this->getJson('/api/properties?compact='.$compact)->assertOk()
                ->assertJsonPath('data.0.id', $property->id)
                ->assertJsonPath('data.0.agent_id', $this->agent->id)
                ->assertJsonPath('data.0.responsible_agent.name', $this->agent->name);
            $contact = $response->json('data.0.responsible_agent');
            $this->assertSame($this->agent->id, $contact['id']);
            $this->assertEmpty(array_diff(array_keys($contact), ['id', 'name', 'photo']));
            $this->assertArrayNotHasKey('agent', $response->json('data.0'));
        }
        $property->updateQuietly(['agent_id' => null]);
        $this->getJson('/api/properties')->assertOk()->assertJsonPath('data.0.responsible_agent', null);
    }

    public function test_room_selection_counts_and_results_share_agent_city_and_visibility_filters(): void
    {
        Schema::table('properties', function (Blueprint $table) {
            $table->string('apartment_type')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
        });
        foreach ([1, 2, 2, 3, 5, 6] as $rooms) {
            $property = $this->createProperty(['rooms' => $rooms]);
            $property->forceFill(['latitude' => 38.57, 'longitude' => 68.78])->saveQuietly();
        }
        $this->createProperty(['rooms' => 2, 'moderation_status' => 'pending']);
        $this->createProperty(['rooms' => 2, 'location_id' => null]);
        foreach (['2' => 2, '2,3' => 3, '5' => 1, '5+' => 2, '2,5+' => 4] as $rooms => $expected) {
            $query = http_build_query(['rooms' => $rooms, 'responsible_user_id' => $this->agent->id,
                'include_co_owned' => true, 'location_id' => $this->dushanbe->id]);
            $this->getJson('/api/properties/count?'.$query)->assertOk()->assertJsonPath('count', $expected);
            $this->getJson('/api/properties?'.$query)->assertOk()->assertJsonPath('total', $expected)->assertJsonCount($expected, 'data');
            $this->getJson('/api/feed/properties/stats?'.$query)->assertOk()->assertJsonPath('total', $expected);
            $this->getJson('/api/properties/map?'.$query.'&bbox=38,68,39,69&zoom=12')->assertOk()->assertJsonCount($expected, 'features');
        }
        foreach (['two', '2,', '-1', '5plusplus'] as $invalid) {
            $this->getJson('/api/properties/count?'.http_build_query(['rooms' => $invalid]))->assertUnprocessable();
        }
    }

    public function test_workspace_search_respects_scope_and_owner_search_grant(): void
    {
        $this->withoutMiddleware(\App\Http\Middleware\EnsureDailyReportSubmitted::class);
        if (! Schema::hasColumn('roles', 'permissions')) {
            Schema::table('roles', fn (Blueprint $t) => $t->json('permissions')->nullable());
        }
        $own = $this->createProperty(['agent_id' => $this->agent->id, 'owner_name' => 'Secret Owner', 'title' => 'Search Apartment']);
        $this->createProperty(['agent_id' => null, 'created_by' => 999, 'owner_name' => 'Secret Owner', 'title' => 'Search Apartment']);
        $this->agentRole->forceFill(['slug' => 'custom_search', 'permissions' => ['properties.list.internal', 'properties.list.scope.own']])->save();
        \Laravel\Sanctum\Sanctum::actingAs($this->agent->fresh());
        $this->getJson('/api/agent-search?q='.urlencode('Secret'))->assertOk()->assertJsonCount(0, 'properties');
        $this->getJson('/api/agent-search?q='.urlencode('Search Apartment'))->assertOk()->assertJsonCount(1, 'properties')->assertJsonPath('properties.0.id', $own->id)->assertJsonCount(0, 'clients');
        $this->agentRole->forceFill(['permissions' => ['properties.list.internal', 'properties.list.scope.own', 'properties.search.owner']])->save();
        \Laravel\Sanctum\Sanctum::actingAs($this->agent->fresh());
        $this->getJson('/api/agent-search?q='.urlencode('Secret'))->assertOk()->assertJsonCount(1, 'properties')->assertJsonMissingPath('properties.0.owner_name');
    }

    public function test_property_search_preserves_literal_wildcards_and_escape_characters(): void
    {
        $this->withoutMiddleware(\App\Http\Middleware\EnsureDailyReportSubmitted::class);
        Schema::table('roles', fn (Blueprint $t) => $t->json('permissions')->nullable());
        $this->agentRole->forceFill(['slug' => 'custom_search', 'permissions' => ['properties.list.internal', 'properties.list.scope.own']])->save();
        $cases = [
            ['Lot 100%', 'Lot 1000', '100%'],
            ['Block_A', 'BlockXA', 'Block_A'],
            ['Lot!A', 'LotA', 'Lot!A'],
            ['Lot\\A', 'LotA', 'Lot\\A'],
        ];
        foreach ($cases as [$title, $decoy, $term]) {
            $match = $this->createProperty(['title' => $title, 'agent_id' => $this->agent->id]);
            $this->createProperty(['title' => $decoy, 'agent_id' => $this->agent->id]);
            $this->getJson('/api/properties/search?q='.urlencode($term))->assertOk()
                ->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $match->id);
        }
        \Laravel\Sanctum\Sanctum::actingAs($this->agent->fresh());
        foreach ($cases as [$title, $decoy, $term]) {
            $this->getJson('/api/agent-search?q='.urlencode($term))->assertOk()
                ->assertJsonCount(1, 'properties')->assertJsonPath('properties.0.label', $title);
        }
    }

    public function test_employee_catalog_colors_foreign_objects_without_exposing_contacts(): void
    {
        (require database_path('migrations/2026_12_02_140000_create_property_owner_calls.php'))->up();
        $p = $this->createProperty(['agent_id' => 999, 'created_by' => 999, 'owner_phone' => '992900003334']);
        app(\App\Services\Crm\OwnerCallService::class)->sync($p);
        $this->travel(5)->days();
        $this->getJson('/api/properties?public_catalog=1')->assertOk()->assertJsonMissingPath('data.0.owner_call_control');
        \Laravel\Sanctum\Sanctum::actingAs($this->agent);
        $this->getJson('/api/properties?public_catalog=1')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.0.owner_call_control.status', 'warning')
            ->assertJsonPath('data.0.owner_call_control.can_record', false)
            ->assertJsonMissingPath('data.0.owner_phone');
        $this->withHeader('X-Aura-Client-Presentation', '1')->getJson('/api/properties?public_catalog=1')
            ->assertOk()->assertJsonMissingPath('data.0.owner_call_control');
    }

    private function createProperty(array $attributes = []): Property
    {
        $property = Property::create(array_merge([
            'title' => '2 room apartment',
            'description' => 'Good property',
            'type_id' => $this->apartmentType->id,
            'status_id' => $this->activeStatus->id,
            'location_id' => $this->dushanbe->id,
            'price' => 85000,
            'currency' => 'USD',
            'offer_type' => 'sale',
            'rooms' => 2,
            'total_area' => 64,
            'moderation_status' => 'approved',
            'district' => 'Сино',
            'address' => 'Душанбе, Сино',
            'landmark' => 'Парк',
            'created_by' => $this->agent->id,
            'developer_id' => $this->developer->id,
        ], $attributes));

        PropertyPhoto::create([
            'property_id' => $property->id,
            'file_path' => 'properties/'.$property->id.'.jpg',
            'position' => 0,
        ]);

        return $property;
    }
}
