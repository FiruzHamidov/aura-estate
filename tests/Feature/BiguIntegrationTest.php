<?php

namespace Tests\Feature;

use App\Models\BiguConnection;
use App\Models\Lead;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class BiguIntegrationTest extends TestCase
{
    private User $agent;

    private string $company;

    private string $token;

    private string $login;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        config(['bigu.enabled' => true, 'audit.api_requests.enabled' => false]);
        Schema::dropAllTables();
        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('slug');
            $t->json('permissions')->nullable();
            $t->timestamps();
        });
        foreach (['branches', 'clients'] as $name) {
            Schema::create($name, function (Blueprint $t) {
                $t->id();
            });
        }
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('status')->default('active');
            $t->unsignedBigInteger('role_id');
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('branch_group_id')->nullable();
            $t->timestamps();
        });
        foreach (['2025_06_23_015158_create_personal_access_tokens_table.php', '2026_03_07_120000_create_leads_table.php',
            '2026_03_07_120100_create_crm_audit_logs_table.php', '2026_08_28_120000_create_lead_intakes_table.php',
            '2026_11_30_120000_create_bigu_connections_table.php'] as $file) {
            (require database_path('migrations/'.$file))->up();
        }
        Schema::table('leads', fn (Blueprint $t) => $t->unsignedBigInteger('branch_group_id')->nullable());
        Schema::create('property_types', function (Blueprint $t) {
            $t->id();
            $t->string('name');
        });
        Schema::create('locations', function (Blueprint $t) {
            $t->id();
            $t->string('city');
        });
        Schema::create('properties', function (Blueprint $t) {
            $t->id();
            $t->string('title');
            $t->unsignedBigInteger('type_id')->nullable();
            $t->unsignedBigInteger('location_id')->nullable();
            $t->string('district')->nullable();
            $t->string('offer_type')->default('sale');
            $t->integer('rooms')->nullable();
            $t->float('total_area')->nullable();
            $t->decimal('price', 15, 2);
            $t->decimal('discount_price', 15, 2)->nullable();
            $t->string('currency')->default('TJS');
            $t->string('publication_status')->default('published');
            $t->string('moderation_status')->default('approved');
            $t->timestamp('sold_at')->nullable();
            $t->string('owner_phone')->nullable();
            $t->decimal('owner_price')->nullable();
            $t->timestamps();
        });
        Schema::create('property_moderation_cases', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('property_id');
            $t->string('status');
            $t->boolean('blocking')->default(false);
        });
        Schema::create('property_duplicate_candidates', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('moderation_case_id');
            $t->string('decision');
            $t->timestamp('reversed_at')->nullable();
        });
        $role = Role::create(['name' => 'Agent', 'slug' => 'agent']);
        DB::table('branches')->insert(['id' => 1]);
        $this->agent = User::create(['name' => 'Fixture Realtor', 'status' => 'active', 'role_id' => $role->id, 'branch_id' => 1]);
        $this->company = (string) Str::uuid();
        $this->login = $this->agent->createToken('fixture')->plainTextToken;
        $this->token = $this->issue()['token'];
    }

    private function headers(?string $token = null): array
    {
        Auth::forgetGuards();

        return ['Authorization' => 'Bearer '.($token ?? $this->token)];
    }

    private function issue(?string $company = null): array
    {
        return $this->postJson('/api/integrations/bigu/connections', ['company_id' => $company ?? $this->company], $this->headers($this->login))
            ->assertCreated()->assertHeader('Cache-Control', 'no-store, private')->json();
    }

    private function payload(array $extra = []): array
    {
        return array_replace(['name' => 'Test Client', 'phone' => '+992900123456', 'intent' => 'viewing',
            'channel' => 'telegram_business', 'conversation_id' => 'ad5ab362-2efe-4c92-b0c1-0e0c9e9a3a91',
            'consent' => true, 'consent_version' => '2026-11-30'], $extra);
    }

    private function submit(array $payload, string $key, ?string $token = null)
    {
        return $this->postJson('/api/integrations/bigu/v1/leads', $payload, $this->headers($token) + ['Idempotency-Key' => $key]);
    }

    private function property(array $extra = []): int
    {
        return DB::table('properties')->insertGetId(array_replace(['title' => 'Public fixture', 'price' => 100000,
            'owner_phone' => 'PRIVATE_OWNER', 'owner_price' => 70000, 'rooms' => 2, 'created_at' => now(), 'updated_at' => now()], $extra));
    }

    public function test_tokens_are_hashed_rotatable_expiring_and_separate_from_login(): void
    {
        $record = BiguConnection::firstOrFail();
        $this->assertSame(hash('sha256', $this->token), $record->token_hash);
        $this->getJson('/api/integrations/bigu/v1/me', $this->headers())->assertOk()->assertJsonPath('company_id', $this->company);
        $this->getJson('/api/integrations/bigu/connections', $this->headers())->assertUnauthorized();
        $this->getJson('/api/integrations/bigu/v1/me', $this->headers($this->login))->assertUnauthorized();
        $this->getJson('/api/integrations/bigu/connections', $this->headers($this->login))->assertOk()->assertDontSee($this->token)->assertDontSee('token_hash');
        $rotated = $this->issue();
        $this->assertSame($record->id, $rotated['id']);
        $this->assertDatabaseCount('bigu_connections', 1);
        $this->getJson('/api/integrations/bigu/v1/me', $this->headers())->assertUnauthorized();
        $record->refresh()->update(['expires_at' => now()->subSecond()]);
        $this->getJson('/api/integrations/bigu/v1/me', $this->headers($rotated['token']))->assertUnauthorized();
    }

    public function test_revocation_and_disabled_feature_stop_calls_but_owner_can_disconnect(): void
    {
        config(['bigu.enabled' => false]);
        $this->getJson('/api/integrations/bigu/v1/me', $this->headers())->assertStatus(503);
        $this->postJson('/api/integrations/bigu/connections', ['company_id' => $this->company], $this->headers($this->login))->assertStatus(503);
        $this->deleteJson('/api/integrations/bigu/connections/'.BiguConnection::first()->id, [], $this->headers($this->login))->assertOk();
        config(['bigu.enabled' => true]);
        $this->getJson('/api/integrations/bigu/v1/me', $this->headers())->assertUnauthorized();
    }

    public function test_current_status_permissions_and_connection_ownership_are_enforced(): void
    {
        $other = User::create(['name' => 'Other', 'status' => 'active', 'role_id' => $this->agent->role_id, 'branch_id' => 1]);
        $otherLogin = $other->createToken('fixture')->plainTextToken;
        $this->deleteJson('/api/integrations/bigu/connections/'.BiguConnection::first()->id, [], $this->headers($otherLogin))->assertNotFound();
        $this->agent->update(['status' => 'inactive']);
        $this->getJson('/api/integrations/bigu/v1/me', $this->headers())->assertForbidden();
        $this->agent->update(['status' => 'active']);
        $clientRole = Role::create(['name' => 'Client', 'slug' => 'client']);
        $this->agent->update(['role_id' => $clientRole->id]);
        $this->getJson('/api/integrations/bigu/v1/me', $this->headers())->assertForbidden();
        $this->postJson('/api/integrations/bigu/connections', ['company_id' => $this->company], $this->headers($this->login))->assertForbidden();
    }

    public function test_catalog_obeys_publication_filters_and_never_exposes_owner_data(): void
    {
        $visible = $this->property(['discount_price' => 90000]);
        $draft = $this->property(['publication_status' => 'draft']);
        $this->property(['sold_at' => now()]);
        $this->property(['moderation_status' => 'sold']);
        $this->property(['currency' => 'USD']);
        $blocked = $this->property();
        DB::table('property_moderation_cases')->insert(['property_id' => $blocked, 'status' => 'open', 'blocking' => true]);
        $response = $this->getJson('/api/integrations/bigu/v1/properties?currency=TJS&price_max=95000&rooms=2', $this->headers())
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $visible)
            ->assertDontSee('PRIVATE_OWNER')->assertDontSee('owner_price')->assertDontSee('owner_phone');
        $this->assertSame(90000.0, (float) $response->json('data.0.effective_price'));
        $this->getJson('/api/integrations/bigu/v1/properties/'.$draft, $this->headers())->assertNotFound();
        $this->getJson('/api/integrations/bigu/v1/properties/'.$visible, $this->headers())->assertOk();
        $this->getJson('/api/integrations/bigu/v1/properties?price_max=95000', $this->headers())->assertUnprocessable();
        $this->getJson('/api/integrations/bigu/v1/properties?per_page=5000', $this->headers())->assertUnprocessable();
    }

    public function test_leads_are_assigned_to_realtor_and_replays_survive_rotation(): void
    {
        $key = (string) Str::uuid();
        $first = $this->submit($this->payload(), $key)->assertCreated()->assertJsonPath('booking_confirmed', false)->json();
        $lead = Lead::firstOrFail();
        $this->assertSame($this->agent->id, $lead->responsible_agent_id);
        $this->assertSame(1, $lead->branch_id);
        $this->assertSame($this->company, $lead->meta['bigu']['company_id']);
        $this->assertSame('bigu-telegram_business', $lead->source);
        $rotated = $this->issue();
        $this->submit($this->payload(), $key, $rotated['token'])->assertOk()->assertJsonPath('lead_id', $first['lead_id'])->assertJsonPath('replayed', true);
        $this->submit($this->payload(['name' => 'Different']), $key, $rotated['token'])->assertConflict();
        $this->assertDatabaseCount('leads', 1);
        $this->assertDatabaseCount('crm_audit_logs', 1);
    }

    public function test_lead_consent_routing_publication_and_live_crm_rights(): void
    {
        $this->submit($this->payload(['consent' => false]), (string) Str::uuid())->assertUnprocessable();
        $this->submit($this->payload(['responsible_agent_id' => 900]), (string) Str::uuid())->assertUnprocessable();
        $this->submit($this->payload(['property_id' => $this->property(['publication_status' => 'draft'])]), (string) Str::uuid())->assertNotFound();
        $this->submit($this->payload(), '')->assertUnprocessable();
        $externalRole = Role::create(['name' => 'External', 'slug' => 'external_agent']);
        $this->agent->update(['role_id' => $externalRole->id]);
        $this->getJson('/api/integrations/bigu/v1/me', $this->headers())->assertOk()->assertJsonPath('capabilities', ['catalog:read']);
        $this->submit($this->payload(), (string) Str::uuid())->assertForbidden();
        $this->assertDatabaseCount('leads', 0);
        $this->assertDatabaseCount('lead_intakes', 0);
    }

    public function test_same_idempotency_key_is_isolated_between_companies(): void
    {
        $second = $this->issue((string) Str::uuid());
        $key = (string) Str::uuid();
        $this->submit($this->payload(), $key)->assertCreated();
        $this->submit($this->payload(), $key, $second['token'])->assertCreated();
        $this->assertDatabaseCount('leads', 2);
    }
}
