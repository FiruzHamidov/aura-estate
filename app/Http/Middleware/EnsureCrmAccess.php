<?php

namespace App\Http\Middleware;

use App\Services\Crm\CrmAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureCrmAccess
{
    /** Shared contact operations are also used by property and booking forms.
     * Their controllers still enforce client permissions, visibility and branch/group scope.
     */
    private function isContactOperation(Request $request): bool
    {
        if ($request->isMethod('GET')) {
            if ($request->is('api/clients/settings')) return true;
            if ($request->is('api/clients')) {
                $search = $request->query('search');
                return is_string($search) && mb_strlen(trim($search)) >= 2
                    && ! preg_match('/[%_\\\\]/u', $search);
            }
            // Basic selected-contact hydration, never CRM history/needs expansion.
            return preg_match('~^api/clients/[0-9]+$~', $request->path()) === 1
                && ! $request->has('include');
        }
        if ($request->isMethod('POST') && $request->is('api/clients', 'api/clients/duplicate-check', 'api/clients/attach-existing', 'api/clients/restore')) {
            return in_array($request->input('context_type'), [null, '', 'client', 'property'], true);
        }
        // Booking quick-create can retry assigning the automatic "Показ" source.
        return in_array($request->method(), ['PUT', 'PATCH'], true)
            && preg_match('~^api/clients/[0-9]+$~', $request->path()) === 1
            && array_keys($request->all()) === ['source_id'];
    }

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
            if (! CrmAccess::allows($user) && ! ($user && $this->isContactOperation($request))) {
                return response()->json(['message' => 'CRM временно доступна только администраторам.', 'code' => 'CRM_ADMIN_ONLY'], $user ? 403 : 401);
            }
        }

        return $next($request);
    }
}
