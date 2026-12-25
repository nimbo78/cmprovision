<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/** A stand token must never inherit the legacy API's raw scripts and module logs. */
final class StandToken
{
    public function handle(Request $request, Closure $next, string $mode = 'stand')
    {
        $token = $request->user()->currentAccessToken();
        $abilities = $token instanceof PersonalAccessToken ? ($token->abilities ?? []) : [];
        if ($mode === 'legacy') {
            abort_if(array_intersect(['stand:read', 'stand:usb', 'stand:reprovision'], $abilities), 403);
            if ($request->isMethodSafe())
                abort_unless($request->user()->tokenCan('read'), 403, 'Missing read permission.');
            return $next($request);
        }

        // Existing wildcard tokens and interactive sessions must not gain automation privileges.
        abort_unless($request->bearerToken() && in_array('stand:read', $abilities, true), 403);
        $origin = $request->headers->get('Origin');
        abort_if($origin !== null && $origin !== $request->getSchemeAndHttpHost(), 403, 'Cross-origin access is disabled.');
        if ($request->isMethod('POST')) {
            abort_unless($request->isJson(), 415, 'Use application/json.');
            abort_if($request->query->count(), 422, 'Pass arguments in the JSON body only.');
        }
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store');
        return $response;
    }
}
