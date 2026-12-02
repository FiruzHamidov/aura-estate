<?php

namespace App\Http\Controllers;

use App\Models\BiguConnection;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BiguConnectionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => BiguConnection::query()
            ->where('user_id', $request->user()->id)->latest()->get()
            ->map(fn ($connection) => $this->summary($connection))], 200, ['Cache-Control' => 'no-store']);
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless(config('bigu.enabled'), 503, 'BIGU_DISABLED');
        $data = $request->validate(['company_id' => ['required', 'uuid']]);

        return DB::transaction(function () use ($request, $data) {
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            abort_unless($user->status === 'active' && ! $user->isDeletedAccount()
                && $user->hasPermission('integrations.bigu.connect'), 403, 'BIGU_ACCESS_DENIED');
            $token = 'aura_bigu_'.bin2hex(random_bytes(32));
            $connection = BiguConnection::query()->firstOrNew([
                'user_id' => $user->id, 'company_id' => strtolower($data['company_id']),
            ]);
            // Stable ID preserves idempotency across token rotation/reconnection.
            $connection->id ??= (string) Str::uuid();
            $connection->fill([
                'token_hash' => hash('sha256', $token), 'expires_at' => now()->addDays(90), 'revoked_at' => null,
            ])->save();

            return response()->json($this->summary($connection) + ['token' => $token], 201, ['Cache-Control' => 'no-store']);
        });
    }

    public function destroy(Request $request, string $connection): JsonResponse
    {
        // Owners can always disconnect, including after permissions or rollout change.
        $record = BiguConnection::query()->where('user_id', $request->user()->id)->findOrFail($connection);
        $record->update(['revoked_at' => now()]);

        return response()->json(['disconnected' => true], 200, ['Cache-Control' => 'no-store']);
    }

    private function summary(BiguConnection $connection): array
    {
        return $connection->only(['id', 'company_id', 'expires_at', 'revoked_at']);
    }
}
