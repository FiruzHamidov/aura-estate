<?php

namespace App\Http\Middleware;

use App\Models\BiguConnection;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateBiguConnection
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config('bigu.enabled'), 503, 'BIGU_DISABLED');
        $token = $request->bearerToken() ?? '';
        abort_unless(preg_match('/^aura_bigu_[a-f0-9]{64}$/D', $token), 401, 'BIGU_UNAUTHENTICATED');
        $connection = BiguConnection::query()->where('token_hash', hash('sha256', $token))->first();
        abort_unless($connection?->usable(), 401, 'BIGU_UNAUTHENTICATED');
        $user = $connection->user;
        abort_unless($user && $user->status === 'active' && ! $user->isDeletedAccount()
            && $user->hasPermission('integrations.bigu.connect'), 403, 'BIGU_ACCESS_REVOKED');
        // Bigu credentials are deliberately separate from Sanctum login tokens.
        $request->attributes->set('bigu.connection', $connection);
        Auth::setUser($user);
        $request->setUserResolver(fn () => $user);
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
