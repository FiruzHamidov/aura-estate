<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureCrmAccess;
use App\Models\{Notification, Property, Role, User};
use App\Services\Crm\{CrmAccess, OwnerCallService, OwnerCallTransferService};
use App\Services\GroupAccess\NotificationGroupAccess;
use App\Services\NotificationDeliveryAccess;
use App\Support\Notifications\NotificationType;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Schema};
use Tests\TestCase;

class CrmAdminOnlyTest extends TestCase
{
    private function user(string $role): User
    {
        $user = new User(['name' => 'Test', 'status' => 'active']);
        $user->id = 1;
        $user->setRelation('role', new Role(['slug' => $role, 'permissions' => ['clients.scope.all', 'deals.scope.all', 'properties.list.internal']]));
        return $user;
    }

    public function test_crm_boundary_denies_non_admins_even_with_permissions(): void
    {
        $paths = ['crm/tasks', 'crm/owner-calls/123', 'crm/sms-campaigns', 'clients', 'clients/123',
            'client-needs/123', 'deals/123/move', 'deal-pipelines', 'deal-stages/1', 'leads/1/convert',
            'external-agent-requests', 'location-tracking/map', 'location-tracking/watchlist', 'location-tracking/users/123/history', 'mobile/clients/filters', 'properties/123/matching-clients'];
        foreach (['agent', 'mop', 'rop', 'branch_director', 'marketing', 'security', 'client', 'custom'] as $role) {
            foreach ($paths as $path) {
                foreach (['GET', 'POST', 'PATCH', 'DELETE'] as $method) {
                    $request = Request::create('/api/'.$path, $method);
                    $request->setUserResolver(fn () => $this->user($role));
                    $response = (new EnsureCrmAccess)->handle($request, fn () => response('allowed'));
                    $this->assertSame(403, $response->getStatusCode(), "$role $method $path");
                }
            }
        }
    }

    public function test_administrators_pass_boundary_and_unrelated_routes_remain_available(): void
    {
        foreach (['admin', 'superadmin'] as $role) {
            $request = Request::create('/api/clients/1');
            $request->setUserResolver(fn () => $this->user($role));
            $this->assertSame(200, (new EnsureCrmAccess)->handle($request, fn () => response('allowed'))->getStatusCode());
        }
        foreach (['properties', 'lead-requests', 'client-catalog', 'selections/public/abc', 'external/property-requests', 'reports/properties', 'sms/request'] as $path) {
            $request = Request::create('/api/'.$path);
            $request->setUserResolver(fn () => $this->user('agent'));
            $this->assertSame(200, (new EnsureCrmAccess)->handle($request, fn () => response('allowed'))->getStatusCode(), $path);
        }
        $request = Request::create('/api/clients');
        $request->setUserResolver(fn () => null);
        $this->assertSame(401, (new EnsureCrmAccess)->handle($request, fn () => response('allowed'))->getStatusCode());
    }

    public function test_real_api_rejects_before_resolving_records(): void
    {
        $this->actingAs($this->user('agent'), 'sanctum');
        $this->getJson('/api/clients/999999')->assertForbidden()->assertJsonPath('code', 'CRM_ADMIN_ONLY');
        $this->patchJson('/api/deals/999999/move')->assertForbidden()->assertJsonPath('code', 'CRM_ADMIN_ONLY');
        $this->getJson('/api/crm/tasks')->assertForbidden();
    }

    public function test_crm_notifications_are_hidden_and_not_delivered(): void
    {
        foreach (NotificationType::crmTypes() as $type) {
            $this->assertFalse(NotificationDeliveryAccess::allowsType($type, $this->user('agent')));
            if ($type !== NotificationType::DEAL_ACTIVITY_OVERDUE) {
                $this->assertTrue(NotificationDeliveryAccess::allowsType($type, $this->user('admin')));
            }
        }
        $this->assertTrue(NotificationDeliveryAccess::allowsType(NotificationType::CHAT_NEW_MESSAGE, $this->user('agent')));
        Schema::create('users', function (Blueprint $t) { $t->id(); $t->string('status'); $t->timestamp('deleted_at')->nullable(); });
        Schema::create('notifications', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->string('type'); });
        DB::table('users')->insert(['id' => 1, 'status' => 'active']);
        DB::table('notifications')->insert([
            ['user_id' => 1, 'type' => NotificationType::PROPERTY_CONTROL_NEW],
            ['user_id' => 1, 'type' => NotificationType::CHAT_NEW_MESSAGE],
        ]);
        $scope = app(NotificationGroupAccess::class);
        $this->assertSame([NotificationType::CHAT_NEW_MESSAGE], $scope->scope(Notification::query(), $this->user('agent'))->pluck('type')->all());
        $this->assertSame(2, $scope->scope(Notification::query(), $this->user('admin'))->count());
    }

    public function test_owner_call_automation_does_not_transfer_or_record_violations(): void
    {
        $this->assertTrue(CrmAccess::administratorsOnly());
        // No control tables: these operations must stop before any database work.
        $this->assertFalse(app(OwnerCallTransferService::class)->transfer(123));
        app(OwnerCallService::class)->recordViolation(new Property);
        $this->assertNull(app(OwnerCallService::class)->present(new Property, $this->user('agent')));
        $this->artisan('properties:process-owner-calls')->assertSuccessful();
    }
}
