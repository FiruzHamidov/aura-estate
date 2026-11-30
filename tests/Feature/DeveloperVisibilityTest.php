<?php

namespace Tests\Feature;

use App\Models\Developer;
use App\Models\NewBuilding;
use App\Models\Property;
use App\Models\Role;
use App\Models\User;
use App\Services\PublicPropertyPresenter;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ResidentialSchema;
use Tests\TestCase;

class DeveloperVisibilityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        ResidentialSchema::create();
        \Illuminate\Support\Facades\Schema::create('personal_access_tokens', function (\Illuminate\Database\Schema\Blueprint $table) {
            $table->id();
            $table->morphs('tokenable');
        });
        $this->withoutMiddleware([\App\Http\Middleware\EnsureDailyReportSubmitted::class, \App\Http\Middleware\LogApiRequest::class]);
    }

    public function test_public_list_and_direct_links_hide_every_unapproved_status_even_with_filters(): void
    {
        $published = Developer::create(['name' => 'Published', 'moderation_status' => 'approved']);
        foreach (['draft', 'pending', 'rejected', 'deleted'] as $status) {
            $hidden = Developer::create(['name' => 'Hidden '.$status, 'moderation_status' => $status]);
            $this->getJson('/api/developers/'.$hidden->id)->assertNotFound();
            $this->getJson('/api/developers?status='.$status)->assertOk()->assertJsonCount(0, 'data');
        }
        $this->getJson('/api/developers')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $published->id);
        $this->getJson('/api/developers/'.$published->id)->assertOk();
    }

    public function test_internal_catalog_requires_authentication_and_an_active_authorized_user(): void
    {
        $draft = Developer::create(['name' => 'Draft', 'moderation_status' => 'draft']);
        $this->getJson('/api/admin/developers')->assertUnauthorized();
        $this->getJson('/api/admin/developers/'.$draft->id)->assertUnauthorized();
        foreach (['client', 'accountant'] as $slug) {
            $this->actor($slug);
            $this->getJson('/api/admin/developers')->assertForbidden();
            $this->getJson('/api/admin/developers/'.$draft->id)->assertForbidden();
        }
        $actor = $this->actor('agent');
        $this->getJson('/api/admin/developers')->assertOk()->assertJsonPath('data.0.id', $draft->id);
        $this->getJson('/api/admin/developers/'.$draft->id)->assertOk();
        // Being an employee does not make the public endpoint a private one.
        $this->getJson('/api/developers')->assertOk()->assertJsonCount(0, 'data');
        $actor->update(['status' => 'inactive']);
        Sanctum::actingAs($actor->fresh());
        $this->getJson('/api/admin/developers')->assertForbidden();
    }

    public function test_unapproved_developer_is_not_embedded_in_a_published_building(): void
    {
        $developer = Developer::create(['name' => 'Private developer', 'moderation_status' => 'draft']);
        $building = NewBuilding::create(['title' => 'Public building', 'publication_status' => 'published', 'moderation_status' => 'approved', 'developer_id' => $developer->id]);
        $this->getJson('/api/new-buildings/'.$building->id)->assertOk()->assertJsonPath('data.developer', null);
        $developer->update(['moderation_status' => 'approved']);
        $this->getJson('/api/new-buildings/'.$building->id)->assertOk()->assertJsonPath('data.developer.name', 'Private developer');
    }

    public function test_nullable_developer_fields_can_be_cleared_by_multipart_update(): void
    {
        $this->actor('agent');
        $developer = Developer::create(['name' => 'Company', 'phone' => '+992901234567', 'description' => 'About', 'founded_year' => 2010, 'website' => 'https://example.com', 'facebook' => 'fb', 'instagram' => 'ig', 'telegram' => 'tg']);
        $fields = ['phone', 'description', 'founded_year', 'website', 'facebook', 'instagram', 'telegram'];
        $response = $this->post('/api/developers/'.$developer->id.'?_method=PUT', ['name' => 'Company', ...array_fill_keys($fields, '')], ['Accept' => 'application/json'])->assertOk();
        foreach ($fields as $field) $response->assertJsonPath($field, null);
    }

    public function test_public_property_cards_and_details_hide_unapproved_developer(): void
    {
        $presenter = app(PublicPropertyPresenter::class);
        $property = new Property(['title' => 'Public listing']);
        foreach ($presenter->relations() as $relation) {
            $property->setRelation(explode('.', $relation)[0], null);
        }
        $property->setRelation('creator', null)->setRelation('agent', null);
        foreach (['draft', 'pending', 'rejected', 'deleted', 'approved'] as $status) {
            $developer = new Developer(['name' => 'Company', 'moderation_status' => $status]);
            $property->setRelation('developer', $developer);
            foreach (['present', 'presentCard'] as $method) {
                $payload = $presenter->$method($property);
                $this->assertSame($status === 'approved' ? $developer->toArray() : null, $payload['developer']);
            }
        }
    }

    private function actor(string $slug): User
    {
        $role = Role::firstOrCreate(['slug' => $slug], ['name' => $slug]);
        $user = User::create(['name' => 'QA', 'phone' => '+992'.random_int(100000000, 999999999), 'role_id' => $role->id, 'status' => 'active', 'auth_method' => 'password']);
        Sanctum::actingAs($user);
        return $user;
    }
}
