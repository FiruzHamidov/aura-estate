<?php

namespace App\Http\Middleware;

use App\Services\Crm\CrmAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureCrmAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        // Public lead intake, shared selections and the buyer catalog remain separate.
        $roots = ['crm', 'clients', 'client-needs', 'deals', 'deal-pipelines', 'deal-stages', 'leads', 'external-agent-requests'];
        $protected = $request->is('api/mobile/clients/*', 'api/properties/*/matching-clients',
            'api/location-tracking/available-users', 'api/location-tracking/watchlist',
            'api/location-tracking/map', 'api/location-tracking/users/*/history', 'api/location-tracking/admin/*');
        foreach ($roots as $root) {
            $protected = $protected || $request->is("api/$root", "api/$root/*");
        }
        if ($protected && CrmAccess::administratorsOnly()) {
            $user = $request->user() ?? $request->user('sanctum');
            if (! CrmAccess::allows($user)) {
                return response()->json(['message' => 'CRM временно доступна только администраторам.', 'code' => 'CRM_ADMIN_ONLY'], $user ? 403 : 401);
            }
        }

        return $next($request);
    }
}
