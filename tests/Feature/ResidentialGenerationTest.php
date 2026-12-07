<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDailyReportSubmitted;
use App\Http\Middleware\LogApiRequest;
use App\Models\DeveloperUnit;
use App\Models\NewBuilding;
use App\Models\Role;
use App\Models\User;
use App\Services\Residential\InventoryWriter;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ResidentialSchema;
use Tests\TestCase;

class ResidentialGenerationTest extends TestCase
{
    private NewBuilding $building;

    private User $actor;

    private array $input;

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        ResidentialSchema::create();
        $this->withoutMiddleware([EnsureDailyReportSubmitted::class, LogApiRequest::class, \Illuminate\Routing\Middleware\ThrottleRequests::class]);
        $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'admin']);
        $this->actor = User::create(['name' => 'QA', 'phone' => '+992900000001', 'role_id' => $role->id]);
        Sanctum::actingAs($this->actor);
        $this->building = NewBuilding::create(['title' => 'Generation', 'publication_status' => 'draft']);
        $block = $this->building->blocks()->create(['name' => 'A', 'floors_from' => 1, 'floors_to' => 16]);
        $entrance = $this->building->entrances()->create(['block_id' => $block->id, 'name' => '1', 'residential_floor_from' => 2, 'residential_floor_to' => 15, 'technical_floors' => [16]]);
        $positions = [];
        foreach ([42, 64, 64, 86, 32, 48] as $i => $area) {
            $layout = $this->building->layouts()->firstOrCreate(['code' => (string) $area], ['rooms' => $i === 4 ? 0 : 2, 'typical_area' => $area]);
            $positions[] = ['position_on_floor' => $i + 1, 'layout_id' => $layout->id, 'rooms' => $i === 4 ? 0 : 2, 'area' => (string) $area, 'pricing_basis' => 'per_sqm', 'price_per_sqm' => '12000.00'];
        }
        $this->input = ['request_key' => (string) Str::uuid(), 'building_version' => 1, 'inventory_revision' => 1, 'block_id' => $block->id, 'entrance_id' => $entrance->id, 'entrance_version' => 1, 'floors' => range(2, 15), 'positions' => $positions, 'numbering' => ['mode' => 'sequential', 'first_number' => 5]];
        $this->path = '/api/admin/new-buildings/'.$this->building->id.'/unit-generations';
    }

    private function apply(array $batch)
    {
        return $this->postJson($this->path.'/'.$batch['id'].'/apply', ['confirmed' => true, 'request_hash' => $batch['request_hash']]);
    }

    public function test_84_units_are_drafts_and_preview_and_apply_are_idempotent(): void
    {
        $batch = $this->postJson($this->path.'/preview', $this->input)->assertCreated()->assertJsonPath('counts.create', 84)->json();
        $this->assertDatabaseCount('developer_units', 0);
        $this->assertDatabaseCount('crm_audit_logs', 0);
        $this->postJson($this->path.'/preview', $this->input)->assertCreated()->assertJsonPath('id', $batch['id']);
        $this->apply($batch)->assertOk()->assertJsonPath('status', 'applied');
        $this->apply($batch)->assertOk();
        $this->assertDatabaseCount('developer_units', 84);
        $this->assertSame(84, DeveloperUnit::where('publication_status', 'draft')->count());
        $this->assertDatabaseHas('developer_units', ['number' => '88', 'floor' => 15, 'position_on_floor' => 6, 'area' => 48, 'total_price' => 576000]);
    }

    public function test_exception_creates_83_and_preserves_numbers_and_price(): void
    {
        $e = $this->input['entrance_id'];
        $this->input['overrides'] = [['row_key' => "$e:15:6", 'skip' => true], ['row_key' => "$e:15:4", 'area' => '92.00']];
        $batch = $this->postJson($this->path.'/preview', $this->input)->assertCreated()->assertJsonPath('counts.create', 83)->assertJsonPath('counts.skip', 1)->json();
        $this->apply($batch)->assertOk();
        $this->assertDatabaseMissing('developer_units', ['number' => '88']);
        $this->assertDatabaseHas('developer_units', ['number' => '86', 'area' => 92, 'total_price' => 1104000]);
    }

    public function test_new_occupied_position_and_stale_inventory_block_entire_batch(): void
    {
        $batch = $this->postJson($this->path.'/preview', $this->input)->assertCreated()->json();
        $unit = app(InventoryWriter::class)->unit($this->actor, $this->building, ['block_id' => $this->input['block_id'], 'entrance_id' => $this->input['entrance_id'], 'floor' => 15, 'position_on_floor' => 6, 'number' => '88', 'area' => 48, 'price_on_request' => true]);
        $this->apply($batch)->assertConflict();
        $this->assertDatabaseCount('developer_units', 1);
        $this->input['inventory_revision'] = $this->building->fresh()->inventory_revision;
        $this->input['request_key'] = (string) Str::uuid();
        $invalid = $this->postJson($this->path.'/preview', $this->input)->assertCreated()->assertJsonPath('status', 'invalid')->json();
        $this->apply($invalid)->assertConflict();
        $this->input['request_key'] = (string) Str::uuid();
        $this->input['overrides'] = [['row_key' => $this->input['entrance_id'].':15:6', 'skip' => true]];
        $skip = $this->postJson($this->path.'/preview', $this->input)->assertCreated()->assertJsonPath('counts.create', 83)->json();
        $this->apply($skip)->assertOk();
        $this->assertEquals($unit->getAttributes(), $unit->fresh()->getAttributes());
    }

    public function test_invalid_floor_foreign_layout_duplicate_position_and_unknown_override(): void
    {
        $data = $this->input;
        $data['floors'] = [16];
        $this->postJson($this->path.'/preview', $data)->assertUnprocessable();
        $data = $this->input;
        $data['positions'][1]['position_on_floor'] = 1;
        $this->postJson($this->path.'/preview', $data)->assertUnprocessable();
        $data = $this->input;
        $data['positions'][0]['layout_id'] = 99999;
        $this->postJson($this->path.'/preview', $data)->assertUnprocessable();
        $data = $this->input;
        $data['overrides'] = [['row_key' => '999:2:1', 'skip' => true]];
        $this->postJson($this->path.'/preview', $data)->assertUnprocessable();
        $this->assertDatabaseCount('developer_units', 0);
    }

    public function test_expiry_request_hash_and_actor_scope(): void
    {
        $batch = $this->postJson($this->path.'/preview', $this->input)->assertCreated()->json();
        $data = $this->input;
        $data['numbering']['first_number'] = 20;
        $this->postJson($this->path.'/preview', $data)->assertConflict();
        $this->travel(16)->minutes();
        $this->apply($batch)->assertConflict();
        $this->travelBack();
        $other = User::create(['name' => 'Other', 'phone' => '+992900000002', 'role_id' => $this->actor->role_id]);
        Sanctum::actingAs($other);
        $this->getJson($this->path.'/'.$batch['id'])->assertNotFound();
        $this->apply($batch)->assertNotFound();
        $this->assertDatabaseCount('developer_units', 0);
    }

    public function test_template_changes_invalidate_preview_without_changing_units(): void
    {
        $url = '/api/admin/new-buildings/'.$this->building->id.'/floor-templates';
        $template = $this->postJson($url, ['name' => 'Six', 'positions' => $this->input['positions']])->assertCreated()->json();
        $data = $this->input;
        unset($data['positions']);
        $data['template_id'] = $template['id'];
        $data['template_version'] = 1;
        $batch = $this->postJson($this->path.'/preview', $data)->assertCreated()->json();
        $this->patchJson($url.'/'.$template['id'], ['name' => 'Updated', 'positions' => $this->input['positions'], 'version' => 1])->assertOk();
        $this->apply($batch)->assertConflict();
    }

    public function test_draft_creation_is_idempotent_and_admin_grid_does_not_leak_publicly(): void
    {
        $data = ['request_key' => (string) Str::uuid(), 'title' => 'New'];
        $draft = $this->postJson('/api/admin/new-building-drafts', $data)->assertCreated()->assertJsonPath('publication_status', 'draft')->json();
        $this->postJson('/api/admin/new-building-drafts', $data)->assertOk()->assertJsonPath('id', $draft['id']);
        $batch = $this->postJson($this->path.'/preview', $this->input)->assertCreated()->json();
        $this->apply($batch)->assertOk();
        $this->getJson('/api/admin/new-buildings/'.$this->building->id.'/availability-grid?'.http_build_query(['block_id' => $this->input['block_id'], 'entrance_id' => $this->input['entrance_id'], 'floor_from' => 2, 'floor_to' => 15]))->assertOk()->assertJsonCount(84, 'cells');
        $this->getJson('/api/new-buildings/'.$this->building->id.'/availability-grid?'.http_build_query(['block_id' => $this->input['block_id'], 'entrance_id' => $this->input['entrance_id']]))->assertNotFound();
    }

    public function test_author_can_generate_only_owned_building_and_cannot_publish_through_payload(): void
    {
        $role = Role::firstOrCreate(['slug' => 'agent'], ['name' => 'agent']);
        $author = User::create(['name' => 'Author', 'phone' => '+992900000003', 'role_id' => $role->id]);
        $this->building->update(['created_by' => $author->id, 'responsible_agent_id' => $author->id]);
        Sanctum::actingAs($author);
        $batch = $this->postJson($this->path.'/preview', $this->input)->assertCreated()->json();
        $this->apply($batch)->assertOk();
        $this->assertSame(84, DeveloperUnit::where('publication_status', 'draft')->count());
        $this->building->update(['created_by' => $this->actor->id, 'responsible_agent_id' => $this->actor->id]);
        $this->getJson($this->path.'/'.$batch['id'])->assertForbidden();
        $this->apply($batch)->assertForbidden();
    }

    public function test_single_position_manual_numbering_and_money_rounding(): void
    {
        $this->input['positions'] = [$this->input['positions'][0]];
        $this->input['positions'][0]['area'] = '42.15';
        $this->input['positions'][0]['price_per_sqm'] = '12345.67';
        $this->input['numbering'] = ['mode' => 'single_position', 'first_number' => 5, 'step' => 4];
        $batch = $this->postJson($this->path.'/preview', $this->input)->assertCreated()->assertJsonPath('counts.create', 14)->json();
        $this->apply($batch)->assertOk();
        $this->assertDatabaseHas('developer_units', ['number' => '57', 'floor' => 15, 'total_price' => '520369.99']);
    }

    public function test_position_regions_resolve_per_floor_and_exception_splits_without_overlap(): void
    {
        $batch = $this->postJson($this->path.'/preview', $this->input)->assertCreated()->json();
        $this->apply($batch)->assertOk();
        $this->building->update(['publication_status' => 'published']);
        DeveloperUnit::query()->update(['publication_status' => 'published']);
        $plan = $this->building->floorPlans()->create(['block_id' => $this->input['block_id'], 'entrance_id' => $this->input['entrance_id'], 'floor_from' => 2, 'floor_to' => 15, 'region_binding' => 'position', 'position_regions' => [['position_on_floor' => 2, 'points' => [[0, 0], [100, 0], [100, 100]]]], 'image_path' => 'new-buildings/qa.png']);
        foreach ([2 => '6', 3 => '12'] as $floor => $number) {
            $unit = DeveloperUnit::where('floor', $floor)->where('position_on_floor', 2)->first();
            $this->getJson('/api/new-buildings/'.$this->building->id.'/units/'.$unit->id.'/floor-plan')->assertOk()->assertJsonPath('data.unit_regions.0.unit_id', $unit->id)->assertJsonPath('data.unit_regions.0.number', $number);
        }
        $url = '/api/admin/new-buildings/'.$this->building->id.'/floor-plans/'.$plan->id.'/exception';
        $this->postJson($url, ['floor' => 10, 'version' => 1])->assertOk()->assertJsonPath('floor_from', 10)->assertJsonPath('floor_to', 10);
        $this->assertDatabaseHas('building_floor_plans', ['floor_from' => 2, 'floor_to' => 9]);
        $this->assertDatabaseHas('building_floor_plans', ['floor_from' => 11, 'floor_to' => 15]);
        $this->postJson($url, ['floor' => 10, 'version' => 1])->assertConflict();
    }

    public function test_readiness_submit_is_atomic_and_does_not_publish(): void
    {
        $batch = $this->postJson($this->path.'/preview', $this->input)->assertCreated()->json();
        $this->apply($batch)->assertOk();
        $this->building->update(['address' => 'QA address', 'responsible_agent_id' => $this->actor->id, 'data_verified_at' => now(), 'location_id' => \App\Models\Location::create(['city' => 'QA'])->id]);
        $url = '/api/admin/new-buildings/'.$this->building->id;
        $ready = $this->getJson($url.'/readiness')->assertOk()->assertJsonCount(84, 'units')->json();
        $targets = array_map(fn ($u) => ['id' => $u['id'], 'version' => $u['version']], $ready['units']);
        $wrong = $targets;
        $wrong[83]['version'] = 99;
        $this->postJson($url.'/submit-review', ['version' => $ready['building_version'], 'inventory_revision' => $ready['inventory_revision'], 'units' => $wrong])->assertConflict();
        $this->assertSame(84, DeveloperUnit::where('publication_status', 'draft')->count());
        $this->postJson($url.'/submit-review', ['version' => $ready['building_version'], 'inventory_revision' => $ready['inventory_revision'], 'units' => $targets])->assertOk();
        $this->assertSame(84, DeveloperUnit::where('publication_status', 'pending')->count());
        $this->assertSame('pending', $this->building->fresh()->publication_status);
    }

    public function test_thousand_rows_late_collision_is_atomic_and_limit_is_enforced(): void
    {
        $this->input['floors'] = [2, 3];
        $this->input['positions'] = array_map(fn ($n) => ['position_on_floor' => $n, 'rooms' => 0, 'area' => '32.00', 'price_on_request' => true], range(1, 500));
        $start = microtime(true);
        $batch = $this->postJson($this->path.'/preview', $this->input)->assertCreated()->assertJsonPath('counts.create', 1000)->assertJsonCount(100, 'data')->json();
        $previewMs = round((microtime(true) - $start) * 1000);
        $unit = app(InventoryWriter::class)->unit($this->actor, $this->building, ['block_id' => $this->input['block_id'], 'entrance_id' => $this->input['entrance_id'], 'floor' => 3, 'position_on_floor' => 500, 'number' => '1004', 'rooms' => 0, 'area' => '32', 'price_on_request' => true]);
        $this->apply($batch)->assertConflict();
        $this->assertDatabaseCount('developer_units', 1);
        $this->input['request_key'] = (string) Str::uuid();
        $this->input['inventory_revision'] = $this->building->fresh()->inventory_revision;
        $this->input['overrides'] = [['row_key' => $this->input['entrance_id'].':3:500', 'skip' => true]];
        $batch = $this->postJson($this->path.'/preview', $this->input)->assertCreated()->assertJsonPath('counts.create', 999)->json();
        $start = microtime(true);
        $this->apply($batch)->assertOk();
        $applyMs = round((microtime(true) - $start) * 1000);
        $this->assertDatabaseCount('developer_units', 1000);
        $this->assertSame($unit->getAttributes(), $unit->fresh()->getAttributes());
        $this->input['request_key'] = (string) Str::uuid();
        $this->input['inventory_revision'] = $this->building->fresh()->inventory_revision;
        $this->input['floors'] = [2, 3, 4];
        $this->postJson($this->path.'/preview', $this->input)->assertUnprocessable();
        fwrite(STDERR, "\nGeneration 1000: preview {$previewMs} ms, apply 999 {$applyMs} ms\n");
    }
}
