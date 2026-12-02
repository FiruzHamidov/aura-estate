<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Services\SaleCommissionPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class SaleCommissionSettingsController extends Controller
{
    public function show(SaleCommissionPolicy $policy)
    {
        return response()->json($policy->current());
    }

    public function update(Request $request, SaleCommissionPolicy $policy)
    {
        abort_unless($request->user()?->role?->slug === 'superadmin', 403);
        $data = $request->validate([
            'total_percent' => 'required|numeric|between:0.01,100|decimal:0,2',
            'company_percent' => 'required|numeric|between:0,100|lte:total_percent|decimal:0,2',
            'listing_share_percent' => 'required|numeric|between:0,100|decimal:0,2',
        ]);
        $data = array_map('floatval', $data);
        DB::transaction(function () use ($data, $request) {
            Setting::updateOrCreate(['key' => SaleCommissionPolicy::KEY], ['value' => json_encode($data, JSON_THROW_ON_ERROR)]);
            DB::table('sale_commission_policy_history')->insert([
                'user_id' => $request->user()->id, 'policy' => json_encode($data, JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);
        });
        return response()->json($policy->current());
    }
}
