<?php

namespace App\Http\Controllers;

use App\Models\BiguConnection;
use App\Services\Bigu\Catalog;
use App\Services\Bigu\LeadIntake;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class BiguApiController extends Controller
{
    public function identity(Request $request): JsonResponse
    {
        $connection = $this->connection($request);

        return response()->json([
            'connection_id' => $connection->id, 'company_id' => $connection->company_id,
            'realtor' => ['id' => $connection->user_id, 'name' => $request->user()->name],
            'capabilities' => ['catalog:read', ...($request->user()->hasPermission('leads.create') ? ['leads:write'] : [])],
            'expires_at' => $connection->expires_at->toIso8601String(),
        ]);
    }

    public function properties(Request $request, Catalog $catalog): JsonResponse
    {
        $data = $request->validate([
            'offer_type' => ['sometimes', Rule::in(['sale', 'rent'])],
            'type_id' => ['sometimes', 'integer', 'min:1'],
            'location_id' => ['sometimes', 'integer', 'min:1'],
            'rooms' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'currency' => ['required_with:price_min,price_max', Rule::in(['TJS', 'USD'])],
            'price_min' => ['sometimes', 'numeric', 'min:0'],
            'price_max' => ['sometimes', 'numeric', 'min:0', ...($request->has('price_min') ? ['gte:price_min'] : [])],
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:20'],
        ]);
        $query = $catalog->query();
        foreach (['offer_type', 'type_id', 'location_id', 'rooms', 'currency'] as $field) {
            if (isset($data[$field])) {
                $query->where('properties.'.$field, $data[$field]);
            }
        }
        foreach (['price_min' => '>=', 'price_max' => '<='] as $field => $operator) {
            if (isset($data[$field])) {
                $query->whereRaw("CAST(COALESCE(NULLIF(properties.discount_price, 0), properties.price) AS DECIMAL(18,2)) {$operator} ?", [$data[$field]]);
            }
        }
        $page = $query->orderByDesc('properties.id')->simplePaginate($data['per_page'] ?? 10);

        return response()->json(['data' => $page->getCollection()->map(fn ($property) => $catalog->project($property)),
            'page' => $page->currentPage(), 'has_more' => $page->hasMorePages()]);
    }

    public function property(string $property, Catalog $catalog): JsonResponse
    {
        return response()->json(['data' => $catalog->project($catalog->query()->findOrFail($property))]);
    }

    public function lead(Request $request, LeadIntake $intake): JsonResponse
    {
        $input = $request->all();
        $input['idempotency_key'] = $request->header('Idempotency-Key');
        // Reject routing overrides rather than silently accepting an unsafe contract.
        $data = Validator::make($input, [
            'name' => ['required', 'string', 'min:2', 'max:255'],
            'phone' => ['required', 'string', new \App\Rules\InternationalPhoneNumber],
            'comment' => ['nullable', 'string', 'max:5000'],
            'property_id' => ['nullable', 'integer', 'min:1'],
            'intent' => ['required', Rule::in(['consultation', 'viewing', 'similar_selection'])],
            'channel' => ['required', Rule::in(['whatsapp', 'instagram', 'telegram', 'telegram_business'])],
            'conversation_id' => ['required', 'uuid'],
            'consent' => ['required', 'accepted'],
            'consent_version' => ['required', 'string', 'max:100'],
            'idempotency_key' => ['required', 'string', 'min:16', 'max:128'],
            'responsible_agent_id' => ['prohibited'], 'branch_id' => ['prohibited'],
            'branch_group_id' => ['prohibited'], 'created_by' => ['prohibited'], 'company_id' => ['prohibited'],
        ])->validate();
        $key = $data['idempotency_key'];
        unset($data['idempotency_key']);
        $result = $intake->accept($this->connection($request), $data, $key);

        return response()->json($result, $result['replayed'] ? 200 : 201);
    }

    private function connection(Request $request): BiguConnection
    {
        return $request->attributes->get('bigu.connection');
    }
}
