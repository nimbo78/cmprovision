<?php

namespace App\Http\Middleware;

use App\Services\StationUpdatesControl;
use Closure;

class StationUpdateMaintenance
{
    public function handle($request, Closure $next)
    {
        if (app(StationUpdatesControl::class)->pending()
            && !($request->isMethod('GET') && $request->is('settings/updates/status', 'updates/health', 'login', 'up'))) {
            $browser = $request->isMethod('GET') && $request->is('settings') && !$request->expectsJson();
            $response = $browser
                ? response()->view('station-update-maintenance', [], 503)
                : response('A station update is in maintenance. Retry after it finishes. If recovery is required, use SSH or the local console.', 503)
                    ->header('Content-Type', 'text/plain');
            return $response->header('Retry-After', $browser ? '8' : '10')->header('Cache-Control', 'no-store')
                ->header('X-Cmprovision-Maintenance', 'station-update');
        }
        return $next($request);
    }
}
