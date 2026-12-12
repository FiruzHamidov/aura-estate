<?php

namespace App\Http\Controllers;

use App\Models\Property;
use App\Services\DepositCustody;
use App\Support\RopGroupAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class PropertyDepositCustodyController extends Controller
{
    private function property(Request $request, int $id, bool $lock=false): Property
    {
        $user=$request->user();
        abort_unless($user?->hasPermission('properties.deposit.custody'),403);
        $q=Property::query()->whereKey($id)->where('moderation_status','deposit');
        if ($user->usesAssignedGroupScope()) app(RopGroupAccess::class)->scope($q,$user,'properties.branch_group_id','properties.branch_id');
        if ($user->hasPermission('property_reports.scope.branch')) $q->where('branch_id',$user->branch_id ?? 0);
        elseif ($user->hasPermission('property_reports.scope.group')) $q->where('branch_group_id',$user->branch_group_id ?? 0)->where('branch_id',$user->branch_id ?? 0);
        elseif (!$user->hasPermission('property_reports.scope.all')) abort(403);
        return ($lock ? $q->lockForUpdate() : $q)->firstOrFail();
    }
    public function show(Request $request, int $id)
    {
        $property=$this->property($request,$id);
        return response()->json(['custody'=>app(DepositCustody::class)->active($property),
            'history'=>DB::table('property_deposit_custody_events')->where('property_id',$id)->orderByDesc('id')->get()->map(function ($e) {
                $e->snapshot=json_decode($e->snapshot,true); return $e;
            })])->header('Cache-Control','private, no-store');
    }
    public function store(Request $request, int $id)
    {
        abort_unless($request->user()?->hasPermission('properties.deposit.custody'),403);
        $data=$request->validate([
            'context'=>'required|string|size:64','version'=>'required|integer|min:0','allocations'=>'required|array|min:1|max:50',
            'allocations.*.key'=>'required|string|max:80','allocations.*.holder'=>'required|string|max:30',
            'allocations.*.name'=>'required|string|max:250','allocations.*.amount'=>['required','regex:/^\d{1,15}(\.\d{1,2})?$/'],
            'comment'=>'required|string|max:3000',
        ]);
        DB::transaction(function () use ($request,$id,$data) {
            $property=$this->property($request,$id,true);
            abort_unless((float)$property->deposit_amount>0 && $property->deposit_currency,422,'В залоге не указаны сумма или валюта.');
            $service=app(DepositCustody::class);
            $current=$service->active($property);
            abort_unless($current['context']===$data['context'] && $current['version']===(int)$data['version'],409,'Распределение уже изменилось. Обновите данные.');
            $items=$service->normalize($data['allocations'],(string)$property->deposit_amount);
            DB::table('property_deposit_custody')->updateOrInsert(['property_id'=>$id],[
                'currency'=>$property->deposit_currency,'version'=>$current['version']+1,'allocations'=>json_encode($items),'comment'=>$data['comment'],
            ]);
            DB::table('property_deposit_custody_events')->insert(['property_id'=>$id,
                'actor_id'=>$request->user()->id,'actor_name'=>$request->user()->name,'created_at'=>now(),
                'snapshot'=>json_encode(['allocations'=>$items,'comment'=>$data['comment'],'amount'=>$property->deposit_amount,'currency'=>$property->deposit_currency])]);
        });
        return $this->show($request,$id);
    }
}
