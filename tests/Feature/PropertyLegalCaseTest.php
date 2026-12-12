<?php
namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Database\Schema\Blueprint;
use Laravel\Sanctum\Sanctum;

class PropertyLegalCaseTest extends \Tests\TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\App\Http\Middleware\EnsureDailyReportSubmitted::class);
        Schema::dropAllTables();
        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('slug');
            $t->json('permissions')->nullable();
            $t->unsignedInteger('permissions_version')->default(0);
            $t->json('permission_expirations')->nullable();
            $t->timestamps();
        });
        Schema::create('branches', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->boolean('is_hidden')->default(false);
        });
        Schema::create('branch_groups', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->unsignedBigInteger('branch_id');
            $t->boolean('is_archived')->default(false);
        });
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->unsignedBigInteger('role_id');
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('branch_group_id')->nullable();
            $t->string('status')->default('active');
            $t->softDeletes();
            $t->unsignedInteger('access_scope_version')->default(0);
            $t->timestamps();
        });
        Schema::create('rop_branch_groups', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('rop_id');
            $t->unsignedBigInteger('branch_group_id');
        });
        Schema::create('properties', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('branch_group_id')->nullable();
            $t->unsignedBigInteger('agent_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->string('moderation_status')->nullable();
            $t->string('title')->default('Квартира');
            $t->string('address')->default('Душанбе');
        });
        Schema::create('role_permission_audits', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('role_id');
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->string('role_name');
            $t->json('before');
            $t->json('after');
            $t->unsignedInteger('version');
            $t->timestamp('created_at');
        });
        foreach (['admin', 'superadmin', 'branch_director', 'rop', 'agent'] as $index => $slug) {
            DB::table('roles')->insert(['id' => $index + 1, 'slug' => $slug, 'name' => $slug]);
        }
        foreach ([1 => 'Айни', 2 => '102', 3 => 'Скрытый', 4 => 'Пустой'] as $id => $name) {
            DB::table('branches')->insert(['id' => $id, 'name' => $name, 'is_hidden' => $id === 3]);
        }
        foreach ([10 => 1, 11 => 1, 12 => 1, 20 => 2, 30 => 3] as $id => $branch) {
            DB::table('branch_groups')->insert(['id' => $id, 'branch_id' => $branch, 'name' => 'Группа '.$id, 'is_archived' => $id === 11]);
        }
        foreach ([[101, 1, 1, null], [102, 2, 1, null], [111, 3, 1, null], [112, 3, null, null],
            [121, 4, 1, null], [122, 4, 1, null], [123, 4, 2, null], [124, 4, 1, null], [125, 4, 1, null],
            [201, 5, 1, 10], [202, 5, 2, 20], [203, 5, 1, null]] as [$id,$role,$branch,$group]) {
            DB::table('users')->insert(['id' => $id, 'role_id' => $role, 'branch_id' => $branch, 'branch_group_id' => $group,
                'name' => 'Сотрудник '.$id, 'status' => in_array($id, [125, 201]) ? 'inactive' : 'active']);
        }
        foreach ([[121, 10], [121, 11], [122, 12], [123, 20], [125, 11]] as [$rop,$group]) {
            DB::table('rop_branch_groups')->insert(['rop_id' => $rop, 'branch_group_id' => $group]);
        }


        Schema::table('properties', fn (Blueprint $t) => $t->unsignedBigInteger('deposit_user_id')->nullable());
        Schema::table('roles', fn (Blueprint $t) => $t->text('description')->nullable());
        (require database_path('migrations/2026_12_12_170000_add_property_legal_cases.php'))->up();
        DB::table('users')->where('id',101)->update(['role_id'=>DB::table('roles')->where('slug','lawyer')->value('id')]);
        DB::table('properties')->insert(['id'=>55,'moderation_status'=>'deposit','branch_id'=>2,'branch_group_id'=>20]);
    }
    private function form(array $overrides = []): array
    {
        return array_replace(['version'=>0,'stage'=>'documents','documents_checked'=>false,'parties_checked'=>false,'notes'=>'Проверить оригиналы'], $overrides);
    }
    public function test_lawyer_claims_and_completes_without_changing_sale_and_rejects_stale_updates(): void
    {
        Sanctum::actingAs(User::findOrFail(101));
        $this->getJson('/api/properties/55/legal')->assertOk()->assertJsonPath('case',null);
        $this->patchJson('/api/properties/55/legal',$this->form())->assertOk()->assertJsonPath('case.lawyer_id',101)->assertJsonPath('case.version',1);
        $this->patchJson('/api/properties/55/legal',$this->form())->assertConflict();
        $this->patchJson('/api/properties/55/legal',$this->form(['version'=>1,'stage'=>'completed']))->assertUnprocessable();
        $this->patchJson('/api/properties/55/legal',$this->form(['version'=>1,'stage'=>'completed','documents_checked'=>true,'parties_checked'=>true,'notary_at'=>'2026-12-15T10:30','notary_place'=>'Нотариальная контора']))->assertOk()->assertJsonPath('case.version',2)->assertJsonCount(2,'events');
        $this->assertSame('deposit',DB::table('properties')->where('id',55)->value('moderation_status'));
        $this->assertFalse(User::findOrFail(101)->hasPermission('properties.deal.manage'));
        $this->assertFalse(User::findOrFail(101)->hasPermission('property_reports.view'));
        $access = app(\App\Services\PropertyModeration\PropertyModerationAccess::class);
        $property = \App\Models\Property::findOrFail(55);
        $this->assertTrue($access->canViewClosedProperty(User::findOrFail(101), $property));
        $property->moderation_status = 'sold';
        $this->assertFalse($access->canViewClosedProperty(User::findOrFail(101), $property));
    }
    public function test_readers_cannot_write_other_lawyer_cannot_overwrite_and_non_deposits_are_hidden(): void
    {
        Sanctum::actingAs(User::findOrFail(101));
        $this->patchJson('/api/properties/55/legal',$this->form())->assertOk();
        DB::table('users')->where('id',102)->update(['role_id'=>DB::table('roles')->where('slug','lawyer')->value('id')]);
        Sanctum::actingAs(User::findOrFail(102));
        $this->patchJson('/api/properties/55/legal',$this->form(['version'=>1]))->assertForbidden();
        DB::table('roles')->insert(['slug'=>'security','name'=>'СБ']);
        DB::table('users')->where('id',102)->update(['role_id'=>DB::table('roles')->where('slug','security')->value('id')]);
        Sanctum::actingAs(User::findOrFail(102));
        $this->getJson('/api/properties/55/legal')->assertOk();
        $this->patchJson('/api/properties/55/legal',$this->form(['version'=>1]))->assertForbidden();
        DB::table('properties')->where('id',55)->update(['moderation_status'=>'sold']);
        $this->getJson('/api/properties/55/legal')->assertNotFound();
    }
    public function test_supervisor_can_read_deposit_received_by_own_group_but_not_unrelated_deposit(): void
    {
        DB::table('properties')->where('id',55)->update(['deposit_user_id'=>201]);
        Sanctum::actingAs(User::findOrFail(121));
        $this->getJson('/api/properties/55/legal')->assertOk();
        DB::table('properties')->where('id',55)->update(['deposit_user_id'=>202]);
        $this->getJson('/api/properties/55/legal')->assertNotFound();
        Sanctum::actingAs(User::findOrFail(111));
        $this->getJson('/api/properties/55/legal')->assertNotFound();
    }

}
