<?php

namespace App\Http\Middleware;

use App\Services\StationBackupsControl;
use App\Services\StationUpdatesControl;
use App\Support\ManagementOrigin;
use Closure;
use Illuminate\Http\Request;

class ManagementTransport
{
    public function __construct(private ManagementOrigin $origin) {}

    public function handle(Request $request, Closure $next)
    {
        // Only nginx or the administrator's isolated FastCGI terminator sets this parameter.
        if (in_array(strtolower((string) $request->server('HTTPS')), ['on', '1'], true)) {
            $canonical = $this->origin->read();
            // The stand can use its own TLS listener for these sessionless module requests.
            if ($canonical !== null && !$request->is('scriptexecute/secure', 'station-setup')
                && $request->getSchemeAndHttpHost() !== $canonical) {
                return response('Use the configured station HTTPS address.', 421, ['Cache-Control' => 'no-store']);
            }
            $response = $next($request);
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
            if ($request->isMethod('GET') && $request->is('login') && $request->headers->has('X-Cmprovision-Probe')) {
                $proof = $this->origin->proof((string) $request->header('X-Cmprovision-Probe'));
                if ($proof !== null) {
                    $response->headers->set('X-Cmprovision-Proof', $proof);
                    $response->headers->set('Cache-Control', 'no-store');
                }
            }
            return $response;
        }

        // These are sessionless routes. Their own middleware checks the TCP peer.
        if ($request->is('scriptexecute', 'station-setup', 'updates/health')) {
            return $next($request);
        }

        $clean = $request->isMethod('GET') && !$request->getQueryString()
            && !$request->headers->has('Authorization') && !$request->headers->has('Cookie')
            && $request->cookies->count() === 0;
        if ($clean && $request->is('login') && in_array($request->server('REMOTE_ADDR'), ['127.0.0.1', '::1'], true)
            && (app(StationUpdatesControl::class)->pending() || app(StationBackupsControl::class)->pending())) {
            // Previous update/restore workers check the real view's controls while FPM is live.
            return response()->view('auth.login-probe')->header('Cache-Control', 'no-store');
        }
        if ($clean && $request->is('/', 'login', 'setup')) {
            if ($origin = $this->origin->read()) {
                return response('', 302, ['Location' => $origin.$request->getPathInfo(), 'Cache-Control' => 'no-store']);
            }
        }
        return response("Management requires HTTPS. Use the station's configured HTTPS address.\n", 403,
            ['Content-Type' => 'text/plain', 'Cache-Control' => 'no-store']);
    }
}
