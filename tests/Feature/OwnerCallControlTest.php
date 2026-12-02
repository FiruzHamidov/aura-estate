<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\PropertyOwnerCall;
use App\Models\Role;
use App\Models\User;
use App\Services\Crm\OwnerCallAccess;
use App\Services\Crm\OwnerCallService;
use App\Services\Crm\OwnerCallTransferService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class OwnerCallControlTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Property::unsetEventDispatcher();
        Schema::dropAllTables();
        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('slug');
            $t->json('permissions')->nullable();
            $t->timestamps();
        });
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->unsignedBigInteger('role_id');
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('branch_group_id')->nullable();
            $t->string('status')->default('active');
            $t->timestamp('deleted_at')->nullable();
            $t->timestamp('deletion_requested_at')->nullable();
            $t->timestamps();
        });
        Schema::create('branch_groups', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('branch_id');
            $t->boolean('is_archived')->default(false);
        });
        Schema::create('rop_branch_groups', function (Blueprint $t) {
            $t->unsignedBigInteger('rop_id');
            $t->unsignedBigInteger('branch_group_id');
        });
        Schema::create('properties', function (Blueprint $t) {
            $t->id();
            $t->string('title')->nullable();
            $t->unsignedBigInteger('agent_id')->nullable();
            $t->unsignedBigInteger('created_by');
            $t->unsignedBigInteger('co_owner_user_id')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('branch_group_id')->nullable();
            $t->string('moderation_status')->default('approved');
            $t->string('deal_status')->nullable();
            $t->timestamp('sold_at')->nullable();
            $t->integer('moderation_version')->default(0);
            $t->timestamps();
        });
        DB::table('branch_groups')->insert([['id' => 1, 'branch_id' => 1], ['id' => 2, 'branch_id' => 2]]);
        (require database_path('migrations/2026_12_02_140000_create_property_owner_calls.php'))->up();
        $this->travelTo(now()->startOfDay());
    }

    private function agent(string $role = 'agent', int $group = 1): User
    {
        $permissions = ['properties.list.internal'];
        if ($role === 'rop') {
            $permissions[] = 'data.scope.assigned_groups';
        }
        $r = Role::forceCreate(['name' => $role, 'slug' => $role, 'permissions' => $permissions]);

        return User::forceCreate(['name' => 'Agent', 'role_id' => $r->id, 'branch_id' => $group, 'branch_group_id' => $group]);
    }

    private function property(User $agent): Property
    {
        $p = Property::forceCreate(['title' => 'Test', 'agent_id' => $agent->id, 'created_by' => $agent->id,
            'branch_id' => $agent->branch_id, 'branch_group_id' => $agent->branch_group_id, 'moderation_status' => 'approved']);
        app(OwnerCallService::class)->sync($p);

        return $p;
    }

    private function recordCall(Property $p, User $a, string $outcome = 'connected', ?string $id = null): PropertyOwnerCall
    {
        return app(OwnerCallService::class)->record($a, $p, ['request_id' => $id ?? (string) Str::uuid(),
            'responsible_agent_id' => $p->agent_id, 'outcome' => $outcome, 'note' => 'Владелец подтвердил актуальность']);
    }

    public function test_turns_red_at_ten_days_and_transfers_only_after_three_more_days(): void
    {
        $a = $this->agent();
        $b = $this->agent();
        $p = $this->property($a);
        $this->travel(10)->days();
        $this->assertSame('overdue', app(OwnerCallService::class)->present($p, $a)['status']);
        $this->assertFalse(app(OwnerCallTransferService::class)->transfer($p->id));
        $this->travel(3)->days();
        $this->assertTrue(app(OwnerCallTransferService::class)->transfer($p->id));
        $p->refresh();
        $this->assertSame($b->id, $p->agent_id);
        $this->assertSame('new_assignment', app(OwnerCallService::class)->present($p, $b)['status']);
        $this->assertNull(app(OwnerCallService::class)->present($p, $a));
        $this->assertFalse(app(OwnerCallTransferService::class)->transfer($p->id));
        $this->assertDatabaseCount('property_call_transfers', 1);
        $this->assertDatabaseCount('property_call_notices', 2);
    }

    public function test_only_connected_call_resets_interval_and_retries_are_idempotent(): void
    {
        $a = $this->agent();
        $p = $this->property($a);
        $this->travel(11)->days();
        $this->recordCall($p, $a, 'no_answer');
        $this->assertSame('overdue', app(OwnerCallService::class)->present($p, $a)['status']);
        $id = (string) Str::uuid();
        $one = $this->recordCall($p, $a, 'connected', $id);
        $two = $this->recordCall($p, $a, 'connected', $id);
        $this->assertSame($one->id, $two->id);
        $this->assertSame('current', app(OwnerCallService::class)->present($p, $a)['status']);
        $this->assertDatabaseCount('property_owner_calls', 2);
        $this->assertDatabaseCount('property_call_violations', 1);
        $this->travel(9)->days();
        $this->assertFalse(app(OwnerCallTransferService::class)->transfer($p->id));
    }

    public function test_prefers_clean_agent_and_fallback_uses_fewest_violations(): void
    {
        $a = $this->agent();
        $b = $this->agent();
        $c = $this->agent();
        $p = $this->property($a);
        $pb = $this->property($b);
        $pc = $this->property($c);
        $this->travel(13)->days();
        foreach ([$p, $pb, $pc] as $item) {
            app(OwnerCallService::class)->recordViolation($item);
        }
        DB::table('property_call_violations')->insert(['property_id' => $pb->id, 'agent_id' => $b->id,
            'branch_id' => 1, 'branch_group_id' => 1, 'due_at' => now()->subDays(20)]);
        $this->assertTrue(app(OwnerCallTransferService::class)->transfer($p->id));
        $this->assertSame($c->id, $p->fresh()->agent_id);
    }

    public function test_no_eligible_recipient_keeps_object_red_and_never_crosses_groups(): void
    {
        $a = $this->agent();
        $this->agent('agent', 2);
        $p = $this->property($a);
        $this->travel(13)->days();
        $this->assertFalse(app(OwnerCallTransferService::class)->transfer($p->id));
        $this->assertSame($a->id, $p->fresh()->agent_id);
        $this->assertSame('overdue', app(OwnerCallService::class)->present($p, $a)['status']);
    }

    public function test_visibility_is_limited_to_responsible_and_scoped_management(): void
    {
        $a = $this->agent();
        $other = $this->agent();
        $p = $this->property($a);
        $rop = $this->agent('rop');
        $this->assertFalse(app(OwnerCallAccess::class)->allows($rop, $p));
        DB::table('rop_branch_groups')->insert(['rop_id' => $rop->id, 'branch_group_id' => 1]);
        $this->assertTrue(app(OwnerCallAccess::class)->allows($rop, $p));
        $this->assertFalse(app(OwnerCallAccess::class)->allows($other, $p));
        $director = $this->agent('branch_director', 2);
        $this->assertFalse(app(OwnerCallAccess::class)->allows($director, $p));
        $this->assertNull(app(OwnerCallService::class)->present($p, null));
    }

    public function test_closing_and_reopening_resets_control_without_old_penalty(): void
    {
        $a = $this->agent();
        $p = $this->property($a);
        $this->travel(20)->days();
        $p->moderation_status = 'sold';
        $p->save();
        app(OwnerCallService::class)->sync($p);
        $this->assertFalse(app(OwnerCallTransferService::class)->transfer($p->id));
        $p->moderation_status = 'approved';
        $p->save();
        app(OwnerCallService::class)->sync($p);
        $this->assertSame('current', app(OwnerCallService::class)->present($p, $a)['status']);
    }
}
