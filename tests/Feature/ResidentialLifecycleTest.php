<?php

namespace Tests\Feature;

use App\Models\Developer;
use App\Models\NewBuilding;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ResidentialSchema;
use Tests\TestCase;

class ResidentialLifecycleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        ResidentialSchema::create();
        $this->withoutMiddleware([\App\Http\Middleware\EnsureDailyReportSubmitted::class, \App\Http\Middleware\LogApiRequest::class]);
        $role = Role::create(['name' => 'Admin', 'slug' => 'admin']);
        $actor = User::create(['name' => 'QA', 'phone' => '+992900000001', 'role_id' => $role->id]);
        Sanctum::actingAs($actor);
    }

    public function test_developer_edit_publish_withdraw_and_delete_with_logo_cleanup(): void
    {
        Storage::fake('public');
        $developer = $this->post('/api/developers', ['name' => 'Company', 'logo' => UploadedFile::fake()->image('logo.png')], ['Accept' => 'application/json'])->assertCreated()->json();
        $id = $developer['id'];
        Storage::disk('public')->assertExists($developer['logo_path']);
        $this->getJson('/api/developers/'.$id)->assertNotFound();
        foreach (['approved', 'draft', 'pending', 'rejected', 'deleted', 'approved'] as $status) {
            $this->patchJson('/api/developers/'.$id, ['name' => 'Edited company', 'moderation_status' => $status])->assertOk();
            $this->getJson('/api/developers/'.$id)->assertStatus($status === 'approved' ? 200 : 404);
            $this->getJson('/api/developers?search=Edited')->assertOk()->assertJsonCount($status === 'approved' ? 1 : 0, 'data');
        }
        $updated = $this->post('/api/developers/'.$id.'?_method=PUT', ['logo' => UploadedFile::fake()->image('replacement.png')], ['Accept' => 'application/json'])->assertOk()->json();
        Storage::disk('public')->assertMissing($developer['logo_path']);
        Storage::disk('public')->assertExists($updated['logo_path']);
        $this->deleteJson('/api/developers/'.$id)->assertNoContent();
        $this->getJson('/api/admin/developers/'.$id)->assertNotFound();
        Storage::disk('public')->assertMissing($updated['logo_path']);
        $this->deleteJson('/api/developers/'.$id)->assertNotFound();
    }

    public function test_failed_logo_upload_preserves_original_logo_and_fields(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('developers/original.png', 'original');
        $developer = Developer::create(['name' => 'Original company', 'logo_path' => 'developers/original.png']);
        $disk = Storage::disk('public');
        // A disk with throw=false reports a failed write as false.
        $failedDisk = \Mockery::mock($disk)->makePartial();
        $failedDisk->shouldReceive('putFileAs')->andReturn(false);
        Storage::swap(new class($failedDisk) extends \Illuminate\Filesystem\FilesystemManager {
            public function __construct(private $testDisk) {}
            public function disk($name = null) { return $this->testDisk; }
        });
        $this->post('/api/developers/'.$developer->id.'?_method=PUT', ['name' => 'Lost change', 'logo' => UploadedFile::fake()->image('new.png')], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertSame('Original company', $developer->fresh()->name);
        $this->assertSame('developers/original.png', $developer->fresh()->logo_path);
        $disk->assertExists('developers/original.png');
        $this->post('/api/developers', ['name' => 'Failed creation', 'logo' => UploadedFile::fake()->image('new.png')], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertSame(1, Developer::count());
    }

    public function test_failed_database_save_cleans_new_upload_and_preserves_original_logo(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('developers/original.png', 'original');
        $developer = Developer::create(['name' => 'Original', 'logo_path' => 'developers/original.png']);
        Developer::updating(fn () => throw new \RuntimeException('Simulated database failure'));
        $this->withoutExceptionHandling();
        try {
            $this->post('/api/developers/'.$developer->id.'?_method=PUT', ['name' => 'Changed', 'logo' => UploadedFile::fake()->image('new.png')], ['Accept' => 'application/json']);
            $this->fail('The failed save must not be reported as successful.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Simulated database failure', $exception->getMessage());
        } finally {
            \Illuminate\Support\Facades\Event::forget('eloquent.updating: '.Developer::class);
        }
        $this->assertSame('Original', $developer->fresh()->name);
        $this->assertSame('developers/original.png', $developer->fresh()->logo_path);
        $this->assertSame(['developers/original.png'], Storage::disk('public')->allFiles('developers'));
    }

    public function test_building_publish_edit_withdraw_archive_and_restore_preserve_inventory(): void
    {
        $actor = auth()->user();
        $location = \App\Models\Location::create(['city' => 'Душанбе']);
        $building = $this->postJson('/api/new-buildings', ['title' => 'Lifecycle', 'location_id' => $location->id, 'address' => 'Test address', 'publication_status' => 'draft'])->assertCreated()->json();
        $id = $building['id'];
        $version = $building['version'];
        $this->patchJson('/api/new-buildings/'.$id, ['version' => $version, 'publication_status' => 'published'])->assertUnprocessable();
        $this->assertSame($version, NewBuilding::findOrFail($id)->version);
        $unit = NewBuilding::findOrFail($id)->units()->create(['name' => 'Unit', 'area' => 50, 'rooms' => 1, 'publication_status' => 'published', 'moderation_status' => 'available', 'availability_status' => 'available']);
        foreach (['published', 'pending', 'published', 'draft', 'published', 'rejected', 'published'] as $status) {
            $saved = $this->patchJson('/api/new-buildings/'.$id, ['version' => $version, 'title' => 'Updated '.$status, 'publication_status' => $status, 'responsible_agent_id' => $actor->id, 'data_verified_at' => now()->toIso8601String()])->assertOk()->json();
            $version = $saved['version'];
            $this->getJson('/api/new-buildings/'.$id)->assertStatus($status === 'published' ? 200 : 404);
            $this->getJson('/api/new-buildings/'.$id.'/units/'.$unit->id)->assertStatus($status === 'published' ? 200 : 404);
        }
        $this->deleteJson('/api/new-buildings/'.$id, ['version' => $version - 1])->assertConflict();
        $this->assertSame('published', NewBuilding::findOrFail($id)->publication_status);
        $this->deleteJson('/api/new-buildings/'.$id, ['version' => $version])->assertNoContent();
        $this->getJson('/api/new-buildings/'.$id)->assertNotFound();
        $this->getJson('/api/new-buildings/'.$id.'/units/'.$unit->id)->assertNotFound();
        $this->assertDatabaseHas('developer_units', ['id' => $unit->id, 'new_building_id' => $id]);
        $this->patchJson('/api/new-buildings/'.$id, ['version' => $version + 1, 'publication_status' => 'published'])->assertOk();
        $this->getJson('/api/new-buildings/'.$id.'/units/'.$unit->id)->assertOk();
    }
}
