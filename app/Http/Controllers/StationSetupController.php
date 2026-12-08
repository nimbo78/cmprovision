<?php

namespace App\Http\Controllers;

use App\Models\Cm;
use App\Models\StationSetupRun;
use App\Services\ModuleOperationBusy;
use App\Services\ModuleOperationLock;
use App\Services\Sensor\ProvisionerKey;
use App\Services\StationSetupSsh;
use App\Support\ImageAccessFailure;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class StationSetupController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $serial = $request->input('serial');
        $generation = $request->input('run');
        $hostKey = $request->input('host_key');
        $address = (string) $request->server('REMOTE_ADDR');
        if (!is_string($serial) || !preg_match('/^[a-f0-9]{16}$/D', $serial) || !is_string($generation)
            || !preg_match('/^[A-Za-z0-9]{40}$/D', $generation) || !is_string($hostKey) || !StationSetupSsh::hostKey($hostKey)
            || !filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || !str_starts_with($address, '172.20.')
            || in_array($address, ['172.20.0.0', '172.20.0.1', '172.20.0.2', '172.20.255.255'], true))
            return response('Invalid station setup request.', 403)->header('Cache-Control', 'no-store');

        try {
            $reply = ModuleOperationLock::run([$serial], fn () => $this->apply($serial, $generation, $hostKey, $address, $request->isSecure()));
        } catch (ModuleOperationBusy $e) {
            $reply = response('Station setup is busy.', 503)->header('Retry-After', '5');
        }
        return $reply->header('Cache-Control', 'no-store');
    }

    private function apply(string $serial, string $generation, string $hostKey, string $address, bool $secure): Response
    {
        $unavailable = 'Station setup is not available for this run.';
        $cm = Cm::where('serial', $serial)->first();
        if ($cm?->pinned_transport && !$secure)
            return response('', 403);
        if (!$cm || !$cm->station_setup_required || $cm->stationSetupGeneration() !== $generation)
            return response($unavailable, 409);

        // A poll only reads public enrollment state. The settings snapshot is fetched after matching its independent grant.
        $run = StationSetupRun::forTarget($cm)->where('expires_at', '>', now())->first(['id', 'state', 'approved_fingerprint']);
        if (!$run || ($cm->phase !== 'postinstall' && !($run->state === 'applied' && in_array($cm->phase, ['firstboot', 'done'], true))))
            return response($unavailable, 409);
        if ($run->state === 'pending' && $run->approved_fingerprint === null)
            return response('Waiting for target authorization.', 202)->header('Retry-After', '10');

        $fingerprint = ProvisionerKey::fingerprint($hostKey);
        if (!hash_equals((string) $run->approved_fingerprint, $fingerprint))
            return response('The target key does not match this authorization.', 409);
        if ($run->state === 'applied') return response('applied');
        $grant = fn () => $run->pendingGrant($cm, $generation, $fingerprint);
        $authorized = $grant()->first(['settings', 'web_setup_code']);
        if (!$authorized) return response($unavailable, 409);
        try {
            $settings = $authorized->settings;
            if (($settings['schema'] ?? null) === 3) {
                if (!$authorized->web_setup_code) throw new \RuntimeException('Missing setup code.');
                unset($settings['web_setup']);
                $settings['web_setup_code'] = $authorized->web_setup_code;
            }
            app(StationSetupSsh::class)->deliver($address, $hostKey,
                ['schema' => 1, 'serial' => $serial, 'cid' => $cm->cid, 'run' => $generation],
                $settings, fn () => $grant()->exists());
        } catch (ImageAccessFailure $e) {
            return response($e->response(), 502);
        } catch (\Throwable $e) {
            // Process exceptions can contain the private SSH input.
            return response('Station setup failed; check the board connection and image compatibility.', 502);
        }

        // Recheck the generation and phase in the UPDATE itself after the network round trip.
        if ($grant()->update(['state' => 'applied', 'settings' => null]) !== 1) return response($unavailable, 409);
        return response('applied');
    }
}
