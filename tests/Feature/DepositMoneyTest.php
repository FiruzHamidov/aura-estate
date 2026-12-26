<?php
namespace Tests\Feature;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};
use Laravel\Sanctum\Sanctum;
class DepositMoneyTest extends \Tests\TestCase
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

        (require database_path('migrations/2026_12_12_150000_create_cancelled_deposits.php'))->up();
        (require database_path('migrations/2026_12_12_180000_add_cancelled_deposit_refunds.php'))->up();
        Schema::table('properties',function(Blueprint $t){$t->decimal('deposit_amount',18,2)->nullable();$t->string('deposit_currency')->nullable();$t->string('money_holder')->nullable();$t->string('deal_status')->nullable();});
        DB::table('properties')->insert(['id'=>55,'branch_id'=>1,'branch_group_id'=>10,'moderation_status'=>'deposit','deal_status'=>'deposit','deposit_amount'=>'10000.00','deposit_currency'=>'TJS','money_holder'=>'company']);
        DB::table('cancelled_deposits')->insert(['id'=>1,'property_log_id'=>1,'property_id'=>55,'branch_id'=>1,'branch_group_id'=>10,'cancelled_at'=>'2026-12-01','snapshot'=>json_encode(['amount'=>10000,'currency'=>'TJS','money_holder'=>'company','rops'=>[],'rop_ids'=>[],'branch_name'=>'Test'])]);
        Sanctum::actingAs(User::findOrFail(101));
    }


    private function parts(): array {return [['key'=>'a','holder'=>'company','name'=>'Касса Аура','amount'=>'4000.00'],['key'=>'b','holder'=>'owner','name'=>'Учебный собственник','amount'=>'6000.00']];}
    private function refund(array $extra=[]): array {return array_replace(['request_id'=>(string)\Illuminate\Support\Str::uuid(),'version'=>1,'action'=>'refund','amount'=>'1000.00','recipient'=>'Учебный покупатель','returned_at'=>now('Asia/Dushanbe')->toDateString(),'money_from'=>'b','comment'=>'Возврат по расписке'],$extra);}
    public function test_confirmed_income_is_separate_from_custody_and_refunds(): void
    {
        $url = '/api/reports/properties/cancelled-deposits/1/refunds';
        $this->postJson($url, ['request_id'=>(string)\Illuminate\Support\Str::uuid(), 'version'=>0,
            'action'=>'distribution', 'allocations'=>$this->parts(), 'comment'=>'По ведомости'])->assertOk()->assertJsonPath('refund.retained', '0.00');
        $request = $this->refund(['action'=>'retain','money_from'=>'a','amount'=>'1234.56']);
        $this->postJson($url, $request)->assertUnprocessable();
        $request['confirmed'] = true;
        $this->postJson($url, ['money_from'=>'b'] + $request)->assertUnprocessable();
        $this->postJson($url, ['amount'=>'4000.01'] + $request)->assertUnprocessable();
        $this->postJson($url, $request)->assertOk()->assertJsonPath('refund.retained','1234.56')
            ->assertJsonPath('refund.returned','0.00')->assertJsonPath('refund.remaining','8765.44');
        $this->postJson($url, $request)->assertOk()->assertJsonCount(2,'history');
        $this->postJson($url, $this->refund())->assertConflict();
        $this->postJson($url, $this->refund(['version'=>2]))->assertOk()->assertJsonPath('refund.remaining','7765.44');
        $service = app(\App\Services\CancelledDepositRefunds::class);
        $facts = $service->attach(collect([['id'=>1]]));
        $balance = (array)$service->balances($facts)['currencies'];
        self::assertSame('2765.44', $balance['TJS']['company']);
        self::assertSame('5000.00', $balance['TJS']['owner']);
        self::assertSame('1000.00', $balance['TJS']['returned']);
        self::assertSame('1234.56', $balance['TJS']['retained']);
        $this->postJson($url, $this->refund(['version'=>3,'amount'=>'5000']))->assertOk();
        $this->postJson($url, $this->refund(['version'=>4,'amount'=>'2765.44','money_from'=>'a','action'=>'retain','confirmed'=>true]))
            ->assertOk()->assertJsonPath('refund.status','settled')->assertJsonPath('refund.remaining','0.00')
            ->assertJsonPath('refund.retained','4000.00')->assertJsonPath('refund.returned','6000.00');
        $this->postJson($url, $this->refund(['version'=>5]))->assertUnprocessable();
    }

    public function test_missing_currency_requires_explicit_confirmation_and_preserves_snapshot(): void
    {
        $url = '/api/reports/properties/cancelled-deposits/1/refunds';
        $before = json_encode(['amount'=>100,'money_holder'=>'company']);
        DB::table('cancelled_deposits')->where('id',1)->update(['snapshot'=>$before]);
        $request = ['request_id'=>(string)\Illuminate\Support\Str::uuid(),'version'=>0,'action'=>'currency','comment'=>'По квитанции','currency'=>'USD','confirmed'=>true];
        $this->postJson($url, $request)->assertOk()->assertJsonPath('refund.currency','USD')->assertJsonPath('refund.remaining','100.00');
        $this->postJson($url, $this->refund(['action'=>'retain','money_from'=>'original','confirmed'=>true,'amount'=>'10']))->assertUnprocessable();
        $this->postJson($url, ['version'=>1,'request_id'=>(string)\Illuminate\Support\Str::uuid(),'currency'=>'TJS'] + $request)->assertUnprocessable();
        self::assertSame($before, DB::table('cancelled_deposits')->where('id',1)->value('snapshot'));
    }

    public function test_distribution_then_partial_and_full_refunds_are_exact_and_idempotent(): void
    {
        $url='/api/reports/properties/cancelled-deposits/1/refunds';
        $this->postJson($url,['request_id'=>(string)\Illuminate\Support\Str::uuid(),'version'=>0,'action'=>'distribution','allocations'=>$this->parts(),'comment'=>'Передано собственнику'])->assertOk()->assertJsonPath('refund.remaining','10000.00');
        $payload=$this->refund();
        $this->postJson($url,$payload)->assertOk()->assertJsonPath('refund.remaining','9000.00')->assertJsonPath('refund.allocations.1.amount','5000.00')->assertJsonPath('refund.status','partial');
        $this->postJson($url,$payload)->assertOk()->assertJsonCount(2,'history');
        $this->postJson($url,array_replace($payload,['amount'=>'2000.00']))->assertConflict();
        $this->postJson($url,$this->refund())->assertConflict();
        $this->postJson($url,$this->refund(['version'=>2,'amount'=>'6000.00']))->assertUnprocessable();
        $this->postJson($url,$this->refund(['version'=>2,'amount'=>'5000.00']))->assertOk()->assertJsonPath('refund.remaining','4000.00');
        $this->postJson($url,$this->refund(['version'=>3,'amount'=>'4000.00','money_from'=>'a']))->assertOk()->assertJsonPath('refund.status','returned')->assertJsonPath('refund.remaining','0.00')->assertJsonCount(0,'refund.allocations');
        $this->postJson($url,$this->refund(['version'=>4]))->assertUnprocessable();
        $this->assertSame('deposit',DB::table('properties')->where('id',55)->value('moderation_status'));
    }
    public function test_active_distribution_does_not_change_deal_and_is_copied_on_cancellation(): void
    {
        $url='/api/properties/55/deposit-custody';
        $context=$this->getJson($url)->assertOk()->json('custody.context');
        $bad=$this->parts();$bad[0]['amount']='1.00';
        $this->postJson($url,['context'=>$context,'version'=>0,'allocations'=>$bad,'comment'=>'Передача'])->assertUnprocessable();
        $this->postJson($url,['context'=>$context,'version'=>0,'allocations'=>$this->parts(),'comment'=>'Передача по расписке'])->assertOk()->assertJsonPath('custody.allocations.1.amount','6000.00');
        $this->postJson($url,['context'=>$context,'version'=>0,'allocations'=>$this->parts(),'comment'=>'Повтор'])->assertConflict();
        $this->assertEquals(10000,DB::table('properties')->where('id',55)->value('deposit_amount'));
        $log=new \App\Models\PropertyLog;
        $log->forceFill(['id'=>2,'property_id'=>55,'user_id'=>101,'created_at'=>now(),'changes'=>['moderation_status'=>['old'=>'deposit','new'=>'approved'],'deal_status'=>['old'=>'deposit','new'=>'available']]]);
        app(\App\Services\CancelledDepositRecorder::class)->record($log,['moderation_status'=>'deposit','deal_status'=>'deposit','deposit_amount'=>'10000.00','deposit_currency'=>'TJS','branch_id'=>1,'branch_group_id'=>10]);
        $snapshot=json_decode(DB::table('cancelled_deposits')->where('property_log_id',2)->value('snapshot'),true);
        $this->assertSame($this->parts(),$snapshot['allocations']);
        $property=\App\Models\Property::findOrFail(55);$property->moderation_status='approved';$property->deal_status='available';
        app(\App\Services\DepositCustody::class)->archive($property,['moderation_status'=>'deposit']);
        $this->assertSame(0,DB::table('property_deposit_custody')->count());
        $this->assertSame(1,DB::table('property_deposit_custody_events')->count());
    }
    public function test_read_only_roles_scope_unknown_amounts_and_separate_cancellations(): void
    {
        DB::table('roles')->insert(['id'=>9,'slug'=>'security','name'=>'СБ']);
        DB::table('users')->where('id',101)->update(['role_id'=>9]);
        Sanctum::actingAs(User::findOrFail(101));
        $this->getJson('/api/reports/properties/cancelled-deposits/1/refunds')->assertOk();
        $this->postJson('/api/reports/properties/cancelled-deposits/1/refunds',$this->refund())->assertForbidden();
        $this->postJson('/api/reports/properties/cancelled-deposits/1/refunds',
            $this->refund(['action'=>'retain','money_from'=>'original','confirmed'=>true,'version'=>0]))->assertForbidden();
        $this->getJson('/api/properties/55/deposit-custody')->assertForbidden();
        Sanctum::actingAs(User::findOrFail(123));
        $this->getJson('/api/reports/properties/cancelled-deposits/1/refunds')->assertNotFound();
        Sanctum::actingAs(User::findOrFail(102));
        DB::table('cancelled_deposits')->insert(['id'=>2,'property_log_id'=>2,'property_id'=>55,'branch_id'=>1,'branch_group_id'=>10,'cancelled_at'=>'2026-12-01','snapshot'=>json_encode(['amount'=>null,'currency'=>'TJS'])]);
        $this->postJson('/api/reports/properties/cancelled-deposits/2/refunds',$this->refund(['version'=>0]))->assertUnprocessable();
        $this->getJson('/api/reports/properties/cancelled-deposits/1/refunds')->assertOk()->assertJsonPath('refund.returned','0.00');
    }
    public function test_accountant_can_record_custody_but_cannot_close_sale(): void
    {
        DB::table('roles')->insert(['id'=>9,'slug'=>'accountant','name'=>'Бухгалтер']);
        DB::table('users')->where('id',101)->update(['role_id'=>9]);
        $actor=User::findOrFail(101);
        Sanctum::actingAs($actor);
        $context=$this->getJson('/api/properties/55/deposit-custody')->assertOk()->json('custody.context');
        $this->postJson('/api/properties/55/deposit-custody',['context'=>$context,'version'=>0,'allocations'=>$this->parts(),'comment'=>'Передача','moderation_status'=>'sold','deposit_amount'=>999])->assertOk();
        $this->assertSame('deposit',DB::table('properties')->where('id',55)->value('moderation_status'));
        $this->assertEquals(10000,DB::table('properties')->where('id',55)->value('deposit_amount'));
        $this->assertFalse($actor->hasPermission('properties.deal.manage'));
        $this->postJson('/api/properties/55/deal',['deal_status'=>'sold'])->assertForbidden();
        DB::table('properties')->where('id',55)->update(['deposit_currency'=>'USD']);
        $this->getJson('/api/properties/55/deposit-custody')->assertOk()->assertJsonCount(0,'custody.allocations');
        $this->postJson('/api/properties/55/deposit-custody',['context'=>$context,'version'=>1,'allocations'=>$this->parts(),'comment'=>'Устаревшие данные'])->assertConflict();
    }

}
