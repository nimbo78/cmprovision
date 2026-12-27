<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use App\Events\CmProvisioningComplete;
use App\Events\CmProvisioningFailed;
use App\Events\CmProvisioningStarted;
use App\Jobs\FirstBootTimeout;
use App\Jobs\PrintLabel;
use App\Jobs\ResolveBoards;
use App\Models\Cm;
use App\Models\Cmlog;
use App\Models\EthernetSwitch;
use App\Models\Image;
use App\Models\NotificationBatch;
use App\Models\ProductionAttempt;
use App\Models\Project;
use App\Models\Script;
use App\Models\Setting;
use App\Models\StationSetupRun;
use App\Models\UsbPrepBoard;
use App\Services\EepromFlashScript;
use App\Services\EepromImage;
use App\Services\UsbPrep;
use App\Support\ModuleTransport;
use App\Services\LabelPrinter;
use App\Support\ImagePieces;
use App\Support\ModuleDiagnostics;
use App\Support\RunProgress;
use App\Services\ModuleOperationLock;
use App\Services\ModuleOperationBusy;
use App\Services\StationSetup;
use App\Services\NetworkChangeGate;
use App\Services\Sensor\ModuleMark;
use App\Services\Sensor\ReprovisionAgent;
use App\Services\Sensor\ProvisionerKey;
use App\Services\Sensor\ReprovisionIntent;
use App\Models\ReprovisionOperation;

class ScriptExecuteController extends Controller
{
    public $serial, $cm;
    private ?array $usbProject = null;
    const MAX_LOG_SIZE = 1*1024*1024;
    const DECOMPRESSORS = ['gz' => 'gzip -dc', 'xz' => 'xz -dc', 'bz2' => 'bunzip2 -dc'];
    /* Phases a module may report with ?progress= (see progress_mark in scriptexecute.blade.php) */
    const PROGRESS_PHASES = ['preinstall', 'write', 'verify', 'postinstall'];
    /* The line the generated flash script prints after flashrom: the chip was written, or it held the image already */
    const EEPROM_RESULT_LINE = '/^EEPROM_RESULT=(written|identical)\s*$/m';

    /* What a run that goes on finds on a storage written since its write stopped (storage_unchanged in
       scriptexecute/write.blade.php): its marks no longer hold */
    const STORAGE_WRITTEN = 'the storage was written after the write stopped';

    /* What the output of a failed image write usually means. Pattern => explanation. */
    const WRITE_FAILURE_HINTS = [
        '/'.self::STORAGE_WRITTEN.'/' => self::STORAGE_WRITTEN.' (flashed elsewhere, or another card), so the next start writes the image from the beginning',
        '/the image on the server ends at \d+ of \d+ bytes/' => 'the image file on the server is shorter than expected (damaged or replaced)',
        '/the first MiB in the script is broken/' => 'the first MiB of the pieces copy is damaged',
        '/\bdd: cannot execute binary file: Exec format error/i' => 'the image writer (dd) cannot run in this utility OS (invalid executable format)',
        // A failed target can also break the pipe upstream and stop the decompressor or curl.
        '/^dd: .*Input\/output error/im' => 'the storage device reported an I/O error (failing eMMC/SD card or power problem)',
        '/no data from the provisioning server for \d+ minutes/' => 'the provisioning server sent nothing for 10 minutes (network or server down)',
        '/curl exit code 22\b/' => 'the server answered with an error: the image or its pieces were removed',
        '/curl exit code 33\b/' => 'the server would not send the rest of the file',
        '/curl exit code (18|56|55|52)\b/' => 'the connection to the provisioning server was closed before the download finished (server timeout, network problem or server restart)',
        '/curl exit code (7|28)\b/'        => 'the module could not reach the provisioning server (connection refused or timed out)',
        '/curl exit code 6\b/'             => 'the provisioning server name could not be resolved',
        '/(invalid magic|not in gzip format|File format not recognized|unsupported compression|Not a bzip2 file)/i' => 'the downloaded data is not a valid compressed image (wrong file type, or an HTTP error page instead of the image)',
        '/(unexpected end of (file|input)|bunzip error -3\b|corrupt|crc error|data integrity)/i' => 'the compressed image is truncated or corrupted (interrupted download or a bad upload)',
        '/(No space left on device|cannot open .*mmcblk|No such file or directory)/i' => 'the storage device could not be written (missing, too small or failing eMMC/SD card)',
        '/Input\/output error/i' => 'the storage device reported an I/O error (failing eMMC/SD card or power problem)',
        '/curl exit code 23\b/' => 'the decompressor stopped accepting data; see its message below',
    ];

    /**
     * Handle the incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function __invoke(Request $req)
    {
        $this->usbProject = null;
        $this->cm = null;
        if ($req->routeIs('module.enrolled') && !$req->isSecure())
            return response('', 403)->header('Cache-Control', 'no-store');
        $this->serial = $req->query('serial');
        if (!$this->serial)
            abort(401);

        // Bad or stale diagnostic uploads must never fail or restart a provisioning run.
        if ($req->query('diagnostics') === '1')
            return $this->registerModuleDiagnostics($req);
        if ($req->query('usb_project_begin') === '1')
            return app(NetworkChangeGate::class)->start(fn () => $this->registerRunReport($req, 'beginUsbProject'));

        // Report rejections and temporary server errors must not enter the start-script failure handler.
        $report = match (true) {
            (bool) $req->query('alldone') => 'provisioningComplete',
            (bool) $req->query('firstboot') => 'registerFirstBoot',
            $req->hasFile('log') => 'registerLogFile',
            $req->hasFile('eeprom_version') => 'registerFirmware',
            (bool) $req->query('progress') => 'registerProgress',
            default => null,
        };
        if ($report !== null)
            return $this->registerRunReport($req, $report);

        try
        {
            if ($req->query("markkey"))
            {
                return $this->moduleMarkKey($req);
            }
            else if ($req->query("identify"))
            {
                return $this->identifyPoll($req);
            }
            else
            {
                return $this->startProvisoning($req);
            }
        }
        catch (\Throwable $e)
        {
            /* The module runs whatever we answer and retries an HTTP 500 for a quarter of an hour,
               so answer with a script that shows the problem, and keep it in the web log too */
            report($e);
            $msg = "Provisioning server error: ".$e->getMessage()." (".basename($e->getFile()).":".$e->getLine().")";
            $this->logInfo($msg, 'error');
            try
            {
                if ($this->cm)
                {
                    $this->cm->markFailed($msg)->save();
                    $this->failed();
                    $this->lookUpBoardLater();
                }
            }
            catch (\Throwable $ignored)
            {
            }

            try
            {
                return $this->failureScript($req, $msg);
            }
            catch (\Throwable $ignored)
            {
                return response("#!/bin/sh
echo ".escapeshellarg($msg)."
exit 1
", 200)
                    ->header('Content-Type', 'text/plain');
            }
        }
    }

    protected function registerRunReport(Request $req, string $method)
    {
        try
        {
            // SQLite IMMEDIATE serializes this check and every report write with start/reset writes.
            // A check outside the transaction could accept an old token just before a new run starts.
            return \Illuminate\Support\Facades\DB::transaction(function () use ($req, $method) {
                $cm = Cm::where('serial', $this->serial)->first();
                if (!$cm)
                    return response('Unknown provisioning run.', 404);
                if ($cm->pinned_transport && !$req->routeIs('module.enrolled'))
                    return response('', 403);
                if ($cm->usb_fallback !== (ModuleTransport::usbSerial($req) !== null))
                    return response('', 403);
                $token = $req->header('X-Cmprovision-Run');
                if ($cm->report_token !== null && (!is_string($token) || !hash_equals($cm->report_token, $token)))
                    return response('This report belongs to another provisioning run.', 409);
                if (is_string($token) && $token !== '' && in_array($cm->phase, ['done', 'failed'], true)) {
                    if ($this->usbBoardForToken($token)) {
                        return $method === 'beginUsbProject' ? response('', 409) : '';
                    }
                }
                // Also reject an explicitly stale diagnostics token from earlier clients.
                if ($req->has('diagnostics_token') && (!is_string($req->input('diagnostics_token'))
                    || !$cm->diagnostics_token || !hash_equals($cm->diagnostics_token, $req->input('diagnostics_token'))))
                    return response('This report belongs to another provisioning run.', 409);
                if (!$cm->station_setup_required) return $this->{$method}($req);
                // A report must not supersede an authorized setup while SSH is delivering its settings.
                try {
                    return ModuleOperationLock::run([$cm->serial], function () use ($cm, $req, $method) {
                        if (in_array($method, ['provisioningComplete', 'registerFirstBoot'], true)
                            && !in_array($cm->phase, ['done', 'failed'], true) && !StationSetupRun::applied($cm)->exists())
                            return response('Installed OS access is awaiting confirmed delivery.', 409);
                        return $this->{$method}($req);
                    });
                } catch (ModuleOperationBusy $e) {
                    return response('Installed OS access is busy.', 503)->header('Retry-After', '5');
                }
            });
        }
        catch (\Throwable $e)
        {
            report($e);
            return response('Report temporarily unavailable; retry delivery.', 503);
        }
    }

    /* The module's key for the provisioner's mark (ModuleMark), asked for by the agent's installer while its run is in the
       post-installation step of a project with the mark: that script runs under sh -v, and a key written in it would land
       in the log. Nothing of it is logged here */
    protected function moduleMarkKey(Request $req)
    {
        $cm = Cm::where('serial', $this->serial)->first();
        $usbLink = ModuleTransport::usbSerial($req) !== null;
        if ($usbLink !== (bool) $cm?->usb_fallback || ($usbLink && (!$cm->report_token
            || !hash_equals($cm->report_token, (string) $req->header('X-Cmprovision-Run')))))
            return response('', 403)->header('Cache-Control', 'no-store');
        if ($cm?->pinned_transport && (!$req->routeIs('module.enrolled') || !$cm->report_token ||
            !hash_equals($cm->report_token, (string) $req->header('X-Cmprovision-Run'))))
            return response('', 403)->header('Cache-Control', 'no-store');
        $project = $cm && $cm->phase === 'postinstall' && $cm->project_id ? Project::find($cm->project_id) : null;
        $key = $project && $project->reprovision && $project->mark_boots > 0 ? app(ModuleMark::class)->moduleKey($cm->mac) : null;
        return response($key === null ? '' : $key."\n", $key === null ? 404 : 200)
            ->header('Content-Type', 'text/plain')->header('Cache-Control', 'no-store');
    }

    /* Address of this server as the module reached it, for the links in the module's script */
    protected function moduleServer(Request $req)
    {
        if (ModuleTransport::usbSerial($req) !== null) return ModuleTransport::USB_HOST;
        return $req->routeIs('module.enrolled') ? \App\Support\ModuleTransport::ENROLLED : $req->getHttpHost();
    }

    /* What a module runs when it cannot be provisioned: the reason on its console, the failed state
       on its LEDs, and it waits for the operator (resources/views/scriptexecute/failed.blade.php) */
    protected function failureScript(Request $req, $message)
    {
        return response()->view('scriptexecute.failed', [
            'message' => $message,
            'server' => $this->moduleServer($req),
            'serial' => $this->serial,
            'storage' => $this->cm?->provisioning_storage ?: '/dev/mmcblk0',
            'diagnosticsToken' => $this->cm?->diagnostics_token,
            'refusedUsbBatch' => $this->cm?->usb_fallback ? ($this->usbProject['id'] ?? null) : null,
        ])->header('Content-Type', 'text/plain');
    }

    public function startProvisoning(Request $req)
    {
        // The root network transaction takes this lock when checking active runs and setting its pending flag.
        // Keep it until the new run's active phase is saved, so a change cannot race a module just starting.
        return app(NetworkChangeGate::class)->start(function () use ($req) {
            // a module may say a serial that another row has: hold the lock of both serials
            $serials = array_unique(array_merge(
                ModuleOperationLock::targetKeys($this->serial, Cm::normalizeMac($req->query('mac'))),
                array_filter([$this->findForStart($req)?->serial])));

            try {
                return ModuleOperationLock::run($serials, fn () => $this->startLockedProvisioning($req));
            } catch (\App\Services\ModuleOperationBusy $e) {
                return response('Another operation is running on this module; retry shortly.', 503)
                    ->header('Content-Type', 'text/plain')->header('Retry-After', '10');
            }
        });
    }

    /* The module of a start. The MAC is its key: a module is found by it first. One that comes with another MAC but a
       serial the server knows is the same board (a new network adapter): it keeps its row. */
    protected function findForStart(Request $req): ?Cm
    {
        $mac = Cm::normalizeMac($req->query('mac'));

        return (Cm::isMac($mac) ? Cm::where('mac', $mac)->first() : null) ?? Cm::where('serial', $this->serial)->first();
    }

    /* The MAC the module said (what is not a MAC is not taken for one); without one the row's own, and for a module the
       server has not met, one made of its serial. */
    protected function macOf(Request $req): string
    {
        $mac = Cm::normalizeMac($req->query('mac'));

        return Cm::isMac($mac) ? $mac : (Cm::where('serial', $this->serial)->value('mac') ?: Cm::freePseudoMac($this->serial));
    }

    /* The row takes a new MAC; its lines of the log go with it. */
    protected function adoptMac(Cm $cm, string $mac): void
    {
        if ($cm->mac !== $mac)
        {
            Cmlog::where('cm', $cm->mac)->update(['cm' => $mac]);
            Cmlog::create(['cm' => $mac, 'board' => $cm->provisioning_board, 'loglevel' => 'warning', 'ip' => request()->ip(),
                'msg' => 'The module has a new MAC address: it was '.$cm->mac.' and its serial is the same.']);
        }
    }

    /* The row of the start: the one found, with the MAC and the serial the module says now (a serial another row has was
       left aside above: $this->serial is the row's own then), or a new one. One step, so that a start that fails on the
       unique index leaves the log where it was. */
    protected function placeModule(?Cm $previous, array $fields): Cm
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($previous, $fields) {
            if (!$previous)
                return Cm::create($fields + ['serial' => $this->serial]);

            $this->adoptMac($previous, $fields['mac']);
            $previous->fill($fields + ['serial' => $this->serial])->save();

            return $previous;
        });
    }

    /** Polls from the parked script must never fall back to the stand project after Stop. */
    private function usbBatchPollUrl(Request $req, string $batch, int $attempt): string
    {
        $hardware = $req->only(['serial', 'model', 'storagesize', 'mac', 'inversejumper', 'memorysize', 'temp', 'cid', 'csd', 'bootmode', 'uos', 'usb_fallback']);
        return \App\Support\ModuleTransport::endpoint($this->moduleServer($req)).'?'.http_build_query(
            array_filter($hardware, 'is_string') + ['usb_batch' => $batch, 'usb_after' => $attempt], '', '&', PHP_QUERY_RFC3986);
    }

    private function usbBoardForToken(?string $token): ?UsbPrepBoard
    {
        return $token ? UsbPrepBoard::whereKey($this->serial)->where('run', hash('sha256', $token))->first() : null;
    }

    private function usbProjectForStart(Request $req, ?Cm $previous, UsbPrep $usb)
    {
        $batch = $usb->batch();
        $poll = $req->has('usb_batch');
        if ($poll && (!$batch || $req->query('usb_batch') !== $batch['id'] || $req->query('bootmode') !== '3')) {
            return response('', 410)->header('Cache-Control', 'no-store');
        }
        // Keep a write already in progress intact even if the operator stops or replaces its batch.
        $record = UsbPrepBoard::find($previous?->serial ?? $this->serial);
        if ($req->has('usb_stop_receipt') || (!$batch && $req->query('bootmode') === '3' && $record?->state === 'cancelled' && !$usb->active())) {
            return $this->usbStopReceipt($req, $record);
        }
        $usbBoot = $req->query('bootmode') === '3';
        if ($why = $record?->bootBlocker($batch['id'] ?? null, $usbBoot))
            return $this->failureScript($req, $why);
        if (!$batch || !$usbBoot) return null;
        $board = $record?->batch_id === $batch['id'] ? $record : null;
        if ($req->routeIs('module.enrolled') || $previous?->pinned_transport) {
            return $this->failureScript($req, 'Enrolled boot cannot replace the station boot key with a generic EEPROM update.');
        }
        $mac = Cm::normalizeMac($req->query('mac'));
        $cid = $req->query('cid');
        // A CM4 without mmcblk0 has no CID, CSD or capacity. Record only a refusal,
        // never replace an identified target or grant a write from a parked poll.
        $missing = !$poll && $cid === null && $req->query('csd') === null
            && in_array($req->query('storagesize'), [null, '0'], true)
            && $this->serial !== '0000000000000000' && $mac !== '00:00:00:00:00:00'
            && Cm::isMac($mac) && !(hexdec($mac[1]) & 1)
            && (!$previous || ($previous->phase === 'failed' && $previous->mac === $mac && !$previous->cid && !$previous->storage))
            && (!$record || ($record->missingStorage() && $record->mac === $mac));
        $detected = is_string($cid) && preg_match('/\A[0-9a-f]{32}\z/i', $cid);
        if (!is_string($this->serial) || !preg_match('/\A[0-9a-f]{16}\z/', $this->serial)
            || !preg_match('/\b(CM4|Compute Module 4)\b/i', (string) $req->query('model')) || !Cm::isMac($mac)
            || (!$detected && !$missing)
            || ($previous && ($previous->serial !== $this->serial || ($previous->mac && $previous->mac !== $mac)
                || ($previous->cid && strcasecmp($previous->cid, $cid) !== 0)))
            || ($board && ($board->mac !== $mac || $board->origin !== $this->moduleServer($req)
                || ($board->missingStorage() ? $poll : strcasecmp($board->cid, $cid) !== 0)))) {
            return $this->failureScript($req, 'The USB target serial, MAC, eMMC or station address does not match.');
        }
        // Only a fresh start can detect a newly available disk. There is no parked writer.
        if ($board?->missingStorage()) $board = null;
        $recoveryBoot = null;
        if ($poll) {
            $after = $req->query('usb_after');
            if (!$board || !is_string($after) || ($after !== (string) $board->attempt
                && !($board->state === 'issued' && $after === (string) ($board->attempt - 1)))) {
                return response('', 410)->header('Cache-Control', 'no-store');
            }
            if ($after === (string) $board->attempt && $board->state !== 'retry') {
                if ($board->project_id !== $batch['project_id'] || $board->image_sha !== $batch['image_sha']
                    || !$usb->recoverOnBoot($board, $previous, $req->query('usb_boot_id')))
                    return response()->noContent()->header('Cache-Control', 'no-store');
                $recoveryBoot = $req->query('usb_boot_id');
                $board->state = 'retry';
            }
        }
        $reissue = $board?->state === 'issued' && $previous?->report_token
            && hash_equals($board->run, hash('sha256', $previous->report_token));
        if ($reissue && $board->boot_id) {
            if ($poll && $req->query('usb_boot_id') !== $board->boot_id) return response('', 410);
            $recoveryBoot = $board->boot_id;
        }
        if ($reissue && ($script = Cache::get('usb-project-script:'.$board->run))) {
            return response(Crypt::decryptString($script))->header('Content-Type', 'text/plain')->header('Cache-Control', 'no-store');
        }
        if ((!$board || $reissue || $board->state === 'retry') && ($reason = $usb->batchProblem($batch))) {
            if ($board?->state !== 'retry') return $this->failureScript($req, $reason);
            // Keep the finished run intact and the utility OS listening for a fresh operator request.
            $board->update(['state' => 'blocked', 'error' => $reason]);
            if ($poll) return response()->noContent()->header('Cache-Control', 'no-store');
        }
        if ($board && !$reissue && $board->state !== 'retry') {
            $awaitingBoot = in_array($board->state, ['running', 'interrupted'], true);
            return response()->view('scriptexecute.usb-batch-wait', [
                'server' => $this->moduleServer($req), 'serial' => $this->serial,
                'usbBatchId' => $batch['id'], 'usbBatchAttempt' => $board->run,
                'usbBatchPollUrl' => $this->usbBatchPollUrl($req, $batch['id'], $board->attempt),
                'usbBatchFailed' => in_array($board->state, ['failed', 'blocked'], true),
                'usbBatchRunning' => $awaitingBoot,
                // A returning board announces its boot unbound until it receives a new attempt.
                'diagnosticsToken' => $awaitingBoot ? null : $previous?->diagnostics_token,
            ])->header('Content-Type', 'text/plain')->header('Cache-Control', 'no-store');
        }
        if (!$reissue && $previous?->isRunning()) return $this->failureScript($req, 'This board already has a running project.');
        $selected = Project::findOrFail($batch['project_id']);
        $selected->verify = true;
        $this->usbProject = $batch + ['mac' => $mac, 'cid' => strtolower((string) $cid), 'origin' => $this->moduleServer($req),
            'recovery_boot' => $recoveryBoot, 'reissue' => $reissue,
            'hostname' => $previous?->hostname ?: $record?->hostname,
            'attempt' => $reissue ? $board->attempt : (($board?->attempt ?? 0) + 1)];
        return $selected;
    }

    /** Older utility images retry the original unscoped URL if the first script download was interrupted. */
    private function usbStopReceipt(Request $req, ?UsbPrepBoard $board)
    {
        if (!$board || $board->serial !== $this->serial || $board->origin !== $this->moduleServer($req) || $board->state !== 'cancelled')
            return response('', 410)->header('Cache-Control', 'no-store');
        $receipt = hash_hmac('sha256', 'usb-stop:'.$board->run, config('app.key'));
        if ($req->has('usb_stop_receipt')) {
            if (!$req->isMethod('post') || $req->query('usb_stop_receipt') !== $board->batch_id
                || !hash_equals($receipt, (string) $req->header('X-Cmprovision-Stop')))
                return response('', 409);
            $board->update(['state' => 'closed']);
            return response()->noContent();
        }
        $url = \App\Support\ModuleTransport::endpoint($board->origin).'?'.http_build_query(['serial' => $this->serial, 'usb_stop_receipt' => $board->batch_id]);
        $script = "#!/bin/sh\necho 'USB Prep stopped before the write began.'\n"
            ."curl --silent --fail --max-time 10 --retry 2 -X POST -H 'X-Cmprovision-Stop: ".$receipt."' -o /dev/null ".escapeshellarg($url)."\n";
        return response($script)->header('Content-Type', 'text/plain')->header('Cache-Control', 'no-store');
    }

    /** Select the image and record its run before another writer can retire its files. */
    protected function claimProvisioning(Request $req)
    {
        if ($req->query('bootmode') == 3 && app(\App\Services\UsbPrepBootService::class)->diagnostics()) {
            return response('', 403)->header('Cache-Control', 'no-store');
        }
        $previous = $this->findForStart($req);
        $enrolled = $req->routeIs('module.enrolled');
        if ($previous?->pinned_transport && !$enrolled
            && ($previous->isActive() || $previous->stoppedInTheWrite()))
            return response('', 403)->header('Cache-Control', 'no-store');
        $usbBoot = $req->query('bootmode') == 3;
        $model = (string) $req->query('model');
        $cm5 = (bool) preg_match('/\b(?:CM5|Compute Module 5)/i', $model);
        if ($cm5 && ($req->query('bootmode') !== '2' || !self::utilityOsOf($req)
            || !preg_match('/\A(?:Raspberry Pi )?(?:CM5|Compute Module 5)(?: Rev [0-9.]+)?\z/iD', $model)
            || !preg_match('/\A[0-9a-f]{32}\z/iD', (string) $req->query('cid')))) {
            return $this->failureScript($req, 'CM5 requires Ethernet boot, the 64-bit Utility OS and an eMMC identity.');
        }
        $usb = app(UsbPrep::class);
        $prep = $usbBoot && $usb->active();
        $fallback = ModuleTransport::usbSerial($req) !== null;
        if ($fallback) {
            if ($req->query('bootmode') !== '3' || !preg_match('/\b(CM4|Compute Module 4)\b/i', $model)
                || !is_string($req->query('usb_fallback')) || $previous?->pinned_transport
                || ($previous && $previous->serial !== $this->serial)) return response('', 403);
            // Recheck the exact mode inside the claim transaction. An expired timer or
            // a stopped batch must never fall through to the stand's ordinary project.
            if (!$prep || $req->query('usb_fallback') !== ($usb->batch()['id'] ?? 'bootloader'))
                return response('', $req->has('usb_batch') ? 410 : 409)->header('Cache-Control', 'no-store');
        }
        $selected = $this->usbProjectForStart($req, $previous, $usb);
        if ($selected !== null && !($selected instanceof Project)) return $selected;
        if ($selected) $prep = false;
        else $selected = Project::getActive();
        if (!$prep && $cm5 !== ($selected?->device === 'cm5')) {
            return $this->failureScript($req, 'The active project and the CM5 target do not match.');
        }
        if ($cm5 && ($selected->storage !== '/dev/mmcblk0' || !$selected->image_id || !$selected->verify
                || $selected->eeprom_firmware || $selected->eeprom_settings || $selected->reprovision)) {
            return $this->failureScript($req, 'CM5 requires a verified eMMC image without Pi 4 EEPROM firmware.');
        }
        if ($reason = ReprovisionIntent::guard($this->serial, $selected, $req->query('mac')))
            return $this->failureScript($req, $reason);
        if ($previous && (($previous->station_setup_required && $previous->isRunning())
            || (!$prep && $selected?->getRawOriginal('station_setup') !== null))) {
            $mac = Cm::normalizeMac($req->query('mac'));
            if ($previous->serial !== $this->serial || $previous->mac !== $mac
                || ($previous->isRunning() && $previous->cid !== $req->query('cid')))
                return $this->failureScript($req, 'This target identity differs from the recorded device. Check the physical target.');
            if ($previous->isRunning())
                return $this->failureScript($req, 'This device already has a live provisioning run. Wait for it to finish or expire.');
        }
        if ($previous && $previous->serial !== $this->serial && Cm::where('serial', $this->serial)->where('id', '!=', $previous->id)->exists())
        {
            // The serial the module says is another module's: it goes on under its own, in the script it gets and in
            // everything it sends back.
            Cmlog::create(['cm' => $previous->mac, 'board' => $previous->provisioning_board, 'loglevel' => 'warning', 'ip' => $req->ip(),
                'msg' => 'The module says its serial is '.$this->serial.', which another module has: it keeps '.$previous->serial.'.']);
            $this->serial = $previous->serial;
        }
        /* The USB preparation (2.12): a board that boots over USB while it is on gets the bootloader and no image */
        $project = $prep ? null : $selected;
        if ($enrolled && ($prep || $project?->eeprom_firmware))
            return $this->refuse('Enrolled boot cannot replace the station boot key with a generic EEPROM update. Stop USB Prep and select a project without EEPROM firmware.');
        if ($usbBoot && !$prep && !$this->usbProject && !app(\App\Services\UsbPrepBootService::class)->permitsProjectBoot($enrolled))
            return $this->failureScript($req, $enrolled
                ? 'Finish USB Prep and enable USB boot in the station role before starting the enrolled USB profile.'
                : 'USB Prep ended. Start USB Prep again or enable the USB boot service for full provisioning.');
        $known = $previous?->serial ?? $this->serial;
        if (!$prep && ($reason = ReprovisionIntent::guard($known, $selected, $req->query('mac'))))
            return $this->failureScript($req, $reason);
        if (ReprovisionOperation::pending($known))
            Cm::where('serial', $known)->update(['durable_bytes' => null, 'durable_at' => null, 'durable_image_id' => null]);
        /* The OS check (2.6.0): a module that comes back to network boot while its new system should be starting did not
           start it. That run fails and the module waits (no second write); its start after that is a new run. A USB boot
           is the operator re-flashing it, and a start long after the reboot finds a run whose timeout was lost: both close
           the waiting run and go on as a new run. */
        if ($previous && $previous->phase === 'firstboot')
        {
            $this->cm = $previous;
            $waited = now()->getTimestamp() - ($previous->phase_started_at ? $previous->phase_started_at->getTimestamp() : 0);
            if ($req->query('bootmode') == 3)
                $this->closeTheCheck('Interrupted: the module was booted over USB.');
            elseif ($waited > Cm::FIRSTBOOT_SECONDS)
                $this->closeTheCheck(Cm::OS_NO_REPORT);
            else
            {
                $this->cm->os_check = 'failed';
                return $this->refuse('The new system did not start: the module came back to network boot.');
            }
        }

        $image   = $project ? $project->image : null;

        /* The image resume (2.6.1): a module that stopped in its write goes on from its last durable piece, on the storage
           that write was on */
        // Enrolled starts fetch all the pieces, including after a change from the legacy transport.
        if (!$this->usbProject && $previous && $project && !$enrolled && $this->sameStorage($previous, $req)
            && $previous->station_setup_required === ($project->getRawOriginal('station_setup') !== null)
            && (!$previous->station_setup_required || (StationSetupRun::forTarget($previous)->where('state', 'pending')
                ->whereNotNull('settings')->where('expires_at', '>', now())->exists() && $previous->cid === $req->query('cid')))
            && ($from = $previous->resumableFrom($project)) !== null)
            return $this->resumeProvisioning($req, $previous, $project, $from);

        $bootmode = $req->query('bootmode');
        // with switches the board is looked up in the background (ResolveBoards): the module gets its script at once
        $lookUp = !$prep && !$fallback && $req->query('mac') && EthernetSwitch::enabled()->exists();
        // with "Split the image into pieces" the module writes the pieces copy. One whose file is gone (a restore without the
        // uploads) is made again in the background: saving the project makes it in the first place, and a failed one waits
        // for Retry on the Images page. Queueing it must not fail the start.
        $split = $project && $project->split_image && $image && $image->splitReady();
        if ($project && $project->split_image && $image && $image->split_filename && !$split)
        {
            try
            {
                $image->queueSplit();
            }
            catch (\Throwable $e)
            {
                report($e);
            }
        }

        $history = RunProgress::history($previous, $project);
        // Rebuilding an issued USB script after cache eviction rotates its tokens, not the attempt.
        $reissue = ($this->usbProject['reissue'] ?? false) && $previous?->production_attempt_id;
        $this->cm = $this->placeModule($previous, array_merge($this->moduleFields($req, $lookUp), [
            'firmware' => $this->usbProject['firmware'] ?? $project?->eeprom_firmware,
            'diagnostics_token' => Str::random(40),
            'report_token' => Str::random(40),
            'pinned_transport' => $enrolled,
            'usb_fallback' => $fallback,
            'station_setup_required' => $project?->getRawOriginal('station_setup') !== null,
            'storage_diagnostics' => null,
            'storage_diagnostics_at' => null,
            'diagnostics_requested_at' => null,
            'pre_script_output' => null,
            'post_script_output' => null,
            'script_return_code' => null,
            'temp2' => null,
            'project_id' => $project ? $project->id : null,
            'provisioning_storage' => $project?->storage,
            'image_filename' => $image ? $image->filename : null,
            'image_sha256'   => $image ? $image->sha256 : null,
            'provisioning_started_at' => $reissue ? $previous->provisioning_started_at : now(),
            'provisioning_complete_at' => null,
            'phase' => null,
            'phase_detail' => null,
            'phase_started_at' => null,
            'progress_bytes' => null,
            'progress_base' => null,
            'progress_total' => $image ? $image->uncompressed_size : null,
            'progress_updated_at' => null,
            'progress_plan' => null,
            'timeline' => [],
            'polled_at' => null,
            'identify_until' => null,
            /* set below once the project is known: a refusal before that belongs to no batch, not to the last run's */
            'notification_batch_id' => null,
            /* the module reports its bootloader once the script runs; the settings are flashed as stored in the image */
            'eeprom_before' => null,
            'eeprom_config_before' => null,
            'eeprom_config_after' => $project?->eeprom_firmware ? EepromImage::normalizeConfig($project->eeprom_settings)
                : ($this->usbProject ? EepromImage::normalizeConfig($usb->settings()) : null),
            'eeprom_result' => null,
            /* the OS check (2.6.0): pending until the image is written; a module booted over USB would only boot over
               USB again, it is not checked */
            'os_check' => $project && $project->os_check ? ($bootmode == 3 ? 'skipped' : 'pending') : null,
            'hostname' => null,
            'os_state' => null,
            'os_failed_units' => null,
            'os_checked_at' => null,
            'os_check_output' => null,
            /* the image resume (2.6.1): how far a run on the pieces copy is written for sure */
            'durable_bytes' => null,
            'durable_image_id' => $split ? $image->id : null,
            'durable_at' => null,
            'usb_prep_at' => $prep ? now() : null,
        ]));

        // The claim transaction owns the transition. A resumed write returns above this point.
        if (!$reissue) {
            $this->cm->production_attempt_id = ProductionAttempt::begin($this->cm, $project);
            $this->cm->saveQuietly();
        }
        if ($this->usbProject) {
            $this->usbProject['run'] = hash('sha256', $this->cm->report_token);
            UsbPrepBoard::updateOrCreate(['serial' => $this->serial], [
                'batch_id' => $this->usbProject['id'], 'project_id' => $project->id, 'image_sha' => $this->usbProject['image_sha'],
                'mac' => $this->usbProject['mac'], 'cid' => $this->usbProject['cid'], 'origin' => $this->usbProject['origin'],
                'hostname' => $this->usbProject['hostname'],
                'state' => 'issued', 'attempt' => $this->usbProject['attempt'], 'run' => $this->usbProject['run'],
                'boot_id' => $this->usbProject['recovery_boot'], 'error' => null,
            ]);
            // End the claim in this transaction, before the attempt can be seen as issued.
            if ($this->usbProject['cid'] === '') return $this->refuse('Missing eMMC/SD card.');
        }
        return [$prep, $project, $image, $split, $history];
    }

    protected function startLockedProvisioning(Request $req)
    {
        $claim = \Illuminate\Support\Facades\DB::transaction(fn () => $this->claimProvisioning($req));
        if (!is_array($claim)) return $claim; // An early refusal/resume already produced a response.
        [$prep, $project, $image, $split, $history] = $claim;

        if ($prep)
            return $this->prepScript($req);

        if (!$project)
        {
            return $this->refuse("Could not provision, because there is no active project", 'No active project set in CMprovisioning');
        }

        if ($project->station_setup !== null && $this->cm->utility_os === null) {
            return $this->refuse('Station setup requires the 64-bit utility OS. Select it in Settings before writing this image.');
        }

        // an image from the internet is written only after it is fetched, repacked and checked
        if ($image && ($reason = $image->notReadyReason()))
        {
            return $this->refuse($reason);
        }

        // A USB batch can run a different project alongside the stand's notification batch.
        if (!$this->usbProject || $project->isActive()) {
            $batch = NotificationBatch::current($project);
            $batch->touchEvent();
            $this->cm->notification_batch_id = $batch->id;
            $this->cm->save();
        }
        if ($project->verify && $image)
        {
            if (!$image->uncompressed_sha256)
            {
                return $this->refuse("Verification enabled, but uncompressed SHA256 not computed yet, try again later...");
            }
            if ($image->uncompressed_size % 512 != 0)
            {
                return $this->refuse("Image is not a valid disk image. Uncompressed size not dividable by sector size of 512 bytes.");
            }
        }
        if ($image && $project->storage == '/dev/mmcblk0')
        {
            if (!$this->cm->storage)
            {
                return $this->refuse("Missing eMMC/SD card.");
            }
            if ($image->uncompressed_size && $this->cm->storage < $image->uncompressed_size)
            {
                return $this->refuse("Image does not fit in storage. Uncompressed image size: ".$image->uncompressed_size." bytes. Available space: ".$this->cm->storage." bytes.",
                                     'Image does not fit in storage.');
            }
        }

        $preinstall_scripts = $project->orderedScripts('preinstall')->get();
        $server = $this->moduleServer($req);

        if ($project->eeprom_firmware || $this->usbProject)
        {
            $eeprom_url = \App\Support\ModuleTransport::origin($server).'/'.($this->usbProject['eeprom_path'] ?? 'uploads/pieeprom.bin');
            $eeprom_sha256 = $this->usbProject['eeprom_sha'] ?? Setting::findOrFail('active_eeprom_sha256')->value;
            $fscript = new Script;
            $fscript->id = 0;
            $fscript->name = 'Flash EEPROM firmware ('.$this->cm->firmware.')';
            $fscript->bg = false;
            /* flashrom leaves the chip alone when it holds the image already; the last line says which it
               was (EEPROM_RESULT_LINE). The script runs under sh -v, which copies every script line into
               the log as well, so the result is printed from a variable and never spelled out in the script. */
            $fscript->script = EepromFlashScript::make($eeprom_url, $eeprom_sha256);
            $preinstall_scripts->prepend($fscript);
        }

        if ($this->cm->station_setup_required) app(StationSetup::class)->begin($this->cm, $project);
        $postinstall_scripts = $this->postinstallScripts($project, $image, $this->moduleServer($req));

        $this->cm->progress_plan = RunProgress::plan($this->cm, $project, $preinstall_scripts->isNotEmpty(), count($postinstall_scripts), $history);
        $this->cm->setPhase(count($preinstall_scripts) ? 'preinstall' : ($image ? 'write' : 'postinstall'))->save();
        CmProvisioningStarted::dispatch($this->cm);

        $msg = ($this->usbProject ? 'USB Prep project started. ' : 'Provisioning started. ')."Utility OS: ".$this->cm->utilityOsLabel().".";
        if ($this->cm->os_check === 'skipped')
            $msg .= " OS check skipped: the module booted over USB.";
        if (!$this->cm->station_setup_required && $project->label_moment == 'preinstall' && $project->label)
        {
            $msg .= $this->cm->board_pending_since ? " Printing label once the switch port is known." : " Printing label.";
        }
        if (count($preinstall_scripts))
        {
            $msg .= " Starting preinstall scripts.";
        }
        else if ($project->image)
        {
            $msg .= " Starting to write image.";
        }
        else
        {
            $msg .= " No image to write.";
        }
        $this->logInfo($msg);

        if (!$this->cm->station_setup_required && $project->label_moment == 'preinstall' && $project->label && !$this->cm->board_pending_since)
        {
            $this->printLabel();
        }

        $this->lookUpBoardLater();
        return $this->moduleScript($req, $project, $preinstall_scripts, $postinstall_scripts,
            $this->writeData($server, $image, $split, null), false);
    }

    /* The image resume (2.6.1): the module stopped in the write of a project that keeps its image in pieces, so the same
       run goes on from the first piece not durably written. Kept: the steps, the bootloader before and after, the
       pre-install log and the start; the batch while it is open. The module skips the bootloader report, the pre-install
       scripts and blkdiscard, and gets the first MiB of the image inside its script. */
    /* The USB preparation of a board (2.12): the script flashes the bootloader of the preparation (network boot first) and
       shows "ready". The run is the board's own and the stand does not hear of it: no batch, no event, no label. */
    protected function prepScript(Request $req)
    {
        $prep = app(UsbPrep::class);
        $problem = $prep->problem();
        if (!$problem)
        {
            try
            {
                $prep->ensureImage();
            }
            catch (\Throwable $e)
            {
                $problem = $e->getMessage();
            }
        }
        if ($problem)
            return $this->refuse('USB prep cannot flash the bootloader: '.$problem);

        $prep->touch();
        $server = $this->moduleServer($req);
        $name = 'Flash EEPROM firmware ('.$prep->firmware().')';
        $this->cm->firmware = $prep->firmware();
        $this->cm->progress_plan = ['preinstall' => 3];
        $this->cm->eeprom_config_after = EepromImage::normalizeConfig($prep->settings());
        $this->cm->setPhase('preinstall', $name)->save();
        $this->logInfo('USB prep started: the bootloader only, no image. Utility OS: '.$this->cm->utilityOsLabel().'.');

        return response()->view('scriptexecute.usbprep', [
            'cm' => $this->cm,
            'server' => $server,
            'storage' => $this->cm->provisioning_storage ?: '/dev/mmcblk0',
            'diagnosticsToken' => $this->cm->diagnostics_token,
            'flash' => EepromFlashScript::make(\App\Support\ModuleTransport::origin($server).'/'.UsbPrep::IMAGE, (string) $prep->imageSha()),
            'flashName' => $name,
        ])->header('Content-Type', 'text/plain');
    }

    /* The bootloader is flashed: the board is ready to be put on the stand's switch. */
    protected function prepComplete(Request $req)
    {
        $this->cm->provisioning_complete_at = now();
        $this->cm->temp2 = $req->query('temp');
        $this->cm->setPhase('done', 'Bootloader ready: unplug the USB cable and the power, then plug the board into the PoE switch.');
        $this->cm->save();
        $this->logInfo('USB prep completed. EEPROM '.($this->cm->eeprom_result ?: 'flashed').': the board boots from the network first.');

        return '';
    }

    protected function resumeProvisioning(Request $req, Cm $previous, Project $project, int $from)
    {
        $image = $project->image;
        $total = (int) $image->uncompressed_size;
        $lookUp = $req->query('mac') && EthernetSwitch::enabled()->exists();
        $this->cm = $previous;
        $settings = $previous->station_setup_required ? StationSetupRun::forTarget($previous)->firstOrFail()->settings : null;
        $this->adoptMac($previous, $this->macOf($req));
        $this->cm->fill(array_merge($this->moduleFields($req, $lookUp), [
            'report_token' => Str::random(40),
            'diagnostics_token' => Str::random(40),
            'diagnostics_requested_at' => null,
            'temp2' => null,
            'script_return_code' => null,
            'post_script_output' => null,
            'provisioning_complete_at' => null,
            'image_filename' => $image->filename,
            'image_sha256' => $image->sha256,
            'progress_total' => $image->uncompressed_size,
            'polled_at' => null,
            'identify_until' => null,
            /* as at any start: booted over USB, the module would only boot over USB again after the write */
            'os_check' => $project->os_check ? ($req->query('bootmode') == 3 ? 'skipped' : 'pending') : null,
        ]));
        $this->cm->resumeWrite(ImagePieces::resumedDetail($from, $total), $from);
        $batch = NotificationBatch::current($project);
        $batch->touchEvent();
        $this->cm->notification_batch_id = $batch->id;
        $this->cm->save();
        if ($settings !== null) app(StationSetup::class)->begin($this->cm, $project, $settings);
        $this->logInfo('Provisioning resumed: the module restarted during the write; continuing from '
            .ImagePieces::gb($from).' of '.ImagePieces::gb($total).'.'
            .' Utility OS: '.$this->cm->utilityOsLabel().'.'
            .($this->cm->os_check === 'skipped' ? ' OS check skipped: the module booted over USB.' : ''));

        $this->lookUpBoardLater();
        $post = $this->postinstallScripts($project, $image, $this->moduleServer($req));
        $plan = $this->cm->progress_plan ?? [];
        $this->cm->progress_plan = RunProgress::plan($this->cm, $project, isset($plan['preinstall']), count($post), $plan);
        if ($this->cm->isDirty('progress_plan')) $this->cm->save();
        return $this->moduleScript($req, $project, collect(), $post,
            $this->writeData($this->moduleServer($req), $image, true, $from), true);
    }

    /* The module starts with the storage its last run wrote: the same CID and size, where the module tells them (a CM4 Lite
       may get another SD card) */
    protected function sameStorage(Cm $previous, Request $req): bool
    {
        $cid = (string) $req->query('cid');
        $size = $req->query('storagesize') ? $req->query('storagesize') * 512 : null;
        return (!$previous->provisioning_storage || $previous->provisioning_storage === Project::getActive()?->storage)
            && ($cid === '' || !$previous->cid || $previous->cid === $cid)
            && (!$size || !$previous->storage || (int) $previous->storage === (int) $size);
    }

    /* What the module tells about itself at its start (cmdline.txt of scriptexecute): the fields of its row */
    protected function moduleFields(Request $req, bool $lookUp): array
    {
        $board = null;
        $jumper = $req->query('inversejumper');
        if (!$lookUp && $jumper)
        {
            // Inverse jumper bits
            for ($i=0; $i<strlen($jumper); $i++)
                $jumper[$i] = $jumper[$i] == "0" ? "1" : "0";
            $board = $jumper.' ('.bindec($jumper).')';
        }
        return [
            'mac'    => $this->macOf($req),
            'mac_unreported' => !Cm::isMac(Cm::normalizeMac($req->query('mac'))),
            'model'  => $req->query('model'),
            'memory_in_gb' => $req->query("memorysize") ? round( ($req->query("memorysize")+200000)/1024/1024 ) : null,
            'storage' => $req->query('storagesize') ? $req->query('storagesize')*512 : null,
            'cid' => $req->query('cid'),
            'csd' => $req->query('csd'),
            'temp1' => $req->query('temp'),
            'utility_os' => self::utilityOsOf($req),
            'provisioning_board' => ModuleTransport::usbSerial($req) !== null ? 'USB fallback · No link at start' : $board,
            'switch_id' => null,
            'switch_name' => null,
            'switch_port' => null,
            'board_pending_since' => $lookUp ? now() : null,
        ];
    }

    /* Ours sends uos=<version>; the legacy utility OS sends nothing. */
    protected static function utilityOsOf(Request $req): ?string
    {
        $uos = $req->query()['uos'] ?? null;
        return is_string($uos) && preg_match('/^[0-9A-Za-z.-]{1,32}$/D', $uos) ? $uos : null;
    }

    /* The project's post-install scripts, the generated SHA256 verification first when the project verifies */
    protected function postinstallScripts(Project $project, ?Image $image, string $server)
    {
        $postinstall_scripts = $project->orderedScripts('postinstall')->get();
        if ($project->verify && $image)
        {
            $fscript = new Script;
            $fscript->id = 0;
            $fscript->name = 'Verifying written image';
            $fscript->bg = false;
            $fscript->progress = 'verify';   // the script counts the sectors read while it runs

            if ($image->uncompressed_size % 1048576 == 0)
                $ddline = "dd if=".$project->storage." bs=1M count=".($image->uncompressed_size / 1048576);
            else
                $ddline = "dd if=".$project->storage." count=".($image->uncompressed_size / 512);

            $fscript->script = "#!/bin/sh\n"
                             . "set -e\n"
                             . "sync; echo 3 > /proc/sys/vm/drop_caches\n"
                             . 'READ_SHA256=$('."$ddline | sha256sum | awk '{print $1}')\n"
                             . 'echo Computed SHA256: "$READ_SHA256"'."\n"
                             . 'if [ "$READ_SHA256" = "'.$image->uncompressed_sha256.'" ]; then echo Verification successful!; else echo Verification failed; exit 2; fi'."\n";
            $postinstall_scripts->prepend($fscript);
        }
        if ($this->cm->station_setup_required) {
            $setup = new Script;
            $setup->id = -2;
            $setup->name = (StationSetupRun::forTarget($this->cm)->firstOrFail()->settings['profile'] ?? 'station') === 'raspios'
                ? 'Configuring installed OS access' : 'Configuring the station';
            $setup->bg = false;
            $setup->script = app(StationSetup::class)->prepare($this->cm, $project, $server);
            // Verification must precede all modifications to the shared image.
            $postinstall_scripts->splice(1, 0, [$setup]);
        }
        if ($project->reprovision && $image)
        {
            $agent = new Script;
            $agent->id = -1;
            $agent->name = 'Re-provision agent';
            $agent->bg = false;
            // the provisioner's mark over LLDP rides with the agent; the module asks for its key (moduleMarkKey())
            $mark = null;
            if ($project->mark_boots > 0)
                $mark = app(ModuleMark::class)->key() === null
                    ? ['skip' => 'no mark key on the provisioner (php artisan sensor:mark-key --generate)']
                    : ['station' => ModuleMark::station(), 'boots' => (int) $project->mark_boots,
                       'url' => \App\Support\ModuleTransport::endpoint($server).'?serial='.rawurlencode((string) $this->cm->serial).'&markkey=1'];
            try {
                $agent->script = app(ReprovisionAgent::class)->install($project->storage, app(ProvisionerKey::class)->ensure(), $mark);
            } catch (\RuntimeException|\InvalidArgumentException $e) {
                $agent->script = "#!/bin/sh\nprintf '%s\\n' ".escapeshellarg('agent skipped: '.$e->getMessage())."\nexit 0\n";
            }
            $postinstall_scripts->push($agent);
        }
        return $postinstall_scripts;
    }

    /* What the write step of the module's script needs (scriptexecute/write.blade.php): the file the module downloads (the
       pieces copy when it writes pieces), its size, the decompressor, the pieces and, for a run that goes on from $from,
       the piece, its offset in the copy and the first MiB of the image (gzip member 0) */
    protected function writeData($server, ?Image $image, bool $split, ?int $from): array
    {
        if (!$image)
            return ['image_url' => null, 'image_bytes' => null, 'decompress' => null, 'pieces' => null, 'resume' => null];
        if (!$split)
            return ['image_url' => \App\Support\ModuleTransport::origin($server).'/uploads/'.$image->filename_on_server, 'image_bytes' => (int) $image->filesize(),
                    'decompress' => self::DECOMPRESSORS[$image->filename_extension], 'pieces' => null, 'resume' => null];

        $mb = (int) $image->split_piece_mb;
        $offsets = $image->splitOffsets();
        $data = ['image_url' => \App\Support\ModuleTransport::origin($server).'/uploads/'.$image->split_filename, 'image_bytes' => (int) end($offsets),
                 'decompress' => self::DECOMPRESSORS['gz'], 'pieces' => ['count' => count($offsets) - 2, 'mb' => $mb], 'resume' => null];
        if ($from !== null)
        {
            $piece = ImagePieces::resumePiece($from, $mb);
            $head = file_get_contents($image->splitPath(), false, null, 0, $offsets[1]);
            $data['resume'] = ['piece' => $piece, 'from_byte' => $offsets[$piece + 1], 'head' => chunk_split(base64_encode($head), 76, "\n"),
                               'detail' => ImagePieces::resumedDetail($from, (int) $image->uncompressed_size),
                               'base_sectors' => intdiv($from, 512)];
        }
        return $data;
    }

    /* The module's script (resources/views/scriptexecute.blade.php), for a start or for a run that goes on */
    protected function moduleScript(Request $req, Project $project, $preinstall_scripts, $postinstall_scripts, array $write, bool $resumed)
    {
        $server = $this->moduleServer($req);
        $storage = $project->storage;
        if (is_numeric($storage[strlen($storage)-1]))
        {
            $part1 = $storage."p1";
            $part2 = $storage."p2";
        }
        else
        {
            $part1 = $storage."1";
            $part2 = $storage."2";
        }
        /* The OS check: its first-boot scripts and packages go into the written system with its service */
        $osCheck = $this->cm->os_check === 'pending';
        $firstboot_scripts = $osCheck ? $project->orderedScripts('firstboot')->get() : collect();
        $packages = $osCheck ? $project->packages()->orderBy('packages.id')->get() : collect();

        if (!$this->cm->diagnostics_token)
        {
            $this->cm->diagnostics_token = Str::random(40);
            $this->cm->save();
        }
        $response = response()->view('scriptexecute', array_merge($write, [
            'cm' => $this->cm,
            'diagnosticsToken' => $this->cm->diagnostics_token,
            'project' => $project,
            'storage' => $storage,
            'part1' => $part1,
            'part2' => $part2,
            'server' => $server,
            'bootmode' => $req->query('bootmode'),
            'resumed' => $resumed,
            'usbProject' => $this->usbProject !== null,
            'usbBatchId' => $this->usbProject['id'] ?? null,
            'usbBatchAttempt' => $this->usbProject['run'] ?? null,
            'usbBatchPollUrl' => $this->usbProject ? $this->usbBatchPollUrl($req, $this->usbProject['id'], $this->usbProject['attempt']) : null,
            'preinstall_scripts' => $preinstall_scripts,
            'postinstall_scripts' => $postinstall_scripts,
            'os_check' => $osCheck,
            'firstboot_scripts' => $firstboot_scripts,
            'firstboot_run' => $osCheck ? view('scriptexecute.firstboot', ['server' => $server, 'serial' => $this->cm->serial,
                'reportToken' => $this->cm->report_token,
                'scripts' => $firstboot_scripts, 'packages' => $packages,
                'identify_run' => (string) $this->cm->provisioning_started_at->getTimestamp()])->render() : null,
            'oscheck_install' => $osCheck ? view('scriptexecute.oscheck-install', ['server' => $server])->render() : null,
        ]))->header('Content-Type', 'text/plain');
        ReprovisionIntent::started($this->cm);
        if ($this->usbProject) {
            Cache::put('usb-project-script:'.$this->usbProject['run'], Crypt::encryptString($response->getContent()), now()->addMinutes(UsbPrep::IDLE_MINUTES));
            $response->header('Cache-Control', 'no-store');
        }
        return $response;
    }

    protected function beginUsbProject(Request $req)
    {
        $board = $this->usbBoardForToken($req->header('X-Cmprovision-Run'));
        $boot = $req->query('boot_id');
        if (!$board || $board->origin !== $this->moduleServer($req) || !is_string($boot) || !Str::isUuid($boot)) return response('', 409);
        $ack = response("USB-BEGIN ".$board->run." ".$boot."\n")->header('Content-Type', 'text/plain')->header('Cache-Control', 'no-store');
        if ($board->state === 'running' && $board->boot_id === $boot) return $ack;
        if ($board->state !== 'issued' || ($board->boot_id && $board->boot_id !== $boot)) return response('', 409);
        $prep = app(UsbPrep::class);
        $batch = $prep->batch();
        if (!$batch || $batch['id'] !== $board->batch_id || $batch['project_id'] !== $board->project_id) return response('', 409);
        if ($reason = $prep->batchProblem($batch)) {
            $this->cm = Cm::where('serial', $this->serial)->firstOrFail();
            $this->cm->markFailed($reason)->save();
            $this->failed();
            return response($reason, 409);
        }
        $board->update(['state' => 'running', 'boot_id' => $boot]);
        Cache::forget('usb-project-script:'.$board->run);
        return $ack;
    }

    public function provisioningComplete(Request $req)
    {
        $this->cm = Cm::where('serial', $this->serial)->firstOrFail();
        if ($this->cm->phase === 'done' || $this->cm->phase === 'failed')
            return ''; // report() may retry after the response was lost; emit completion and labels once.
        if ($this->cm->usb_prep_at !== null)
            return $this->prepComplete($req);
        $board = $this->usbBoardForToken($this->cm->report_token);
        if ($board) {
            $digest = preg_quote($board->image_sha, '/');
            if ($board->state !== 'running' || $req->query('boot_id') !== $board->boot_id || $req->query('verify') !== '1'
                || !in_array($this->cm->eeprom_result, ['written', 'identical'], true)
                || !preg_match('/^Computed SHA256: '.$digest.'\s*$/m', (string) $this->cm->post_script_output)) {
                return response('USB project completion requires the original boot and the verified eMMC digest.', 409);
            }
            $board->update(['state' => 'done']);
            app(UsbPrep::class)->cleanupEeprom($board->batch_id);
            $this->logInfo('USB Prep project verified in boot '.$board->boot_id.'. eMMC SHA256: '.$board->image_sha.'.');
        }
        $project = $this->cm->project;
        if ($this->cm->os_check === 'pending')
            return $this->rebootIntoTheNewSystem($req, $project);
        if ($this->cm->os_check === 'waiting')
            return '';   // report() sent "written" again: the run waits for the new system all the same
        $this->cm->provisioning_complete_at = now();
        $this->cm->temp2 = $req->query('temp');
        $this->cm->setPhase('done');
        $this->cm->progress_bytes = $this->cm->progress_total;
        $this->cm->save();
        $this->touchBatch();

        $msg = 'Provisioning completed.';
        if ($req->query('verify'))
        {
            $msg .= " Verification successful.";
        }
        $printLabel = $project && $project->label && ($project->label_moment === 'postinstall'
            || ($this->cm->station_setup_required && $project->label_moment === 'preinstall'));
        if ($printLabel)
        {
            $msg .= " Printing label.";
        }
        $this->logInfo($msg);

        if ($printLabel)
        {
            $this->printLabel();
        }

        // Emit event
        CmProvisioningComplete::dispatch($this->cm);

        return "";
    }

    /* The image is written and the OS check is due: the module reboots into its new system, whose service reports
       (registerFirstBoot()); FirstBootTimeout fails the run when nothing comes. A label "after writing" prints now. */
    protected function rebootIntoTheNewSystem(Request $req, $project)
    {
        $this->cm->temp2 = $req->query('temp');
        $this->cm->os_check = 'waiting';
        $this->cm->setPhase('firstboot');
        $this->cm->save();
        $this->touchBatch();

        $msg = 'Image written.';
        if ($req->query('verify'))
            $msg .= ' Verification successful.';
        $printLabel = $project && $project->label && ($project->label_moment === 'postinstall'
            || ($this->cm->station_setup_required && $project->label_moment === 'preinstall'));
        if ($printLabel)
            $msg .= ' Printing label.';
        $this->logInfo($msg.' Rebooting into the new system to check it.');
        if ($printLabel)
            $this->printLabel();

        try
        {
            FirstBootTimeout::dispatch($this->cm->id, $this->cm->provisioning_started_at->getTimestamp())
                ->delay(now()->addSeconds(Cm::FIRSTBOOT_SECONDS));
        }
        catch (\Throwable $e)
        {
            report($e);   // the run waits until the module reports or comes back
        }
        return '';
    }

    /* ?firstboot=1: the OS check's report from the new system (resources/views/scriptexecute/firstboot.blade.php) with
       its log, host name, systemd state and failed units; retcode 0 passes the check. A report nobody waits for (the
       service ran again after a reboot of its own) changes nothing. */
    public function registerFirstBoot(Request $req)
    {
        $this->cm = Cm::where('serial', $this->serial)->first();
        if (!$this->cm || !$this->cm->awaitsOsReport())
            return '';

        $log = $req->hasFile('log') ? $req->file('log')->get() : '';
        if (strlen($log) > self::MAX_LOG_SIZE)
            $log = substr($log, 0, self::MAX_LOG_SIZE)."\nLog was bigger than max allowed size. Truncated.";
        $host = substr(preg_replace('/[^A-Za-z0-9.-]/', '', (string) $req->input('hostname')), 0, 64);
        $state = substr(preg_replace('/[^a-z-]/', '', (string) $req->input('state')), 0, 20);
        $units = trim(preg_replace('/\s+/', ' ', (string) $req->input('failed_units')));
        $this->cm->hostname = $host !== '' ? $host : null;
        $this->cm->os_state = $state !== '' ? $state : null;
        $this->cm->os_failed_units = $units !== '' ? Str::limit($units, 2000, '') : null;
        $this->cm->os_checked_at = now();
        $this->cm->os_check_output = $log;

        if ((string) $req->query('retcode') === '0')
        {
            $this->cm->os_check = 'passed';
            $this->cm->provisioning_complete_at = now();
            $this->cm->setPhase('done');
            $this->cm->save();
            $this->touchBatch();
            $project = $this->cm->project;
            $printLabel = $project && $project->label_moment === 'firstboot' && $project->label;
            $this->logInfo('OS check passed'.$this->osAbout().'.'.($printLabel ? ' Printing label.' : '')."\n\n".$log);
            if ($printLabel)
            {
                try
                {
                    PrintLabel::dispatch($this->cm->id, $this->cm->stationSetupGeneration())->afterCommit();
                }
                catch (\Throwable $e)
                {
                    report($e);
                }
            }
            CmProvisioningComplete::dispatch($this->cm);
            return '';
        }

        $reason = Str::limit(trim((string) $req->input('reason')), 200, '');
        $msg = 'OS check failed: '.($reason !== '' ? $reason : 'the new system reported a failure');
        $this->cm->os_check = 'failed';
        $this->logInfo($msg.$this->osAbout().".\n\n".$log, 'error');
        $this->cm->markFailed($msg)->save();
        $this->failed();
        return '';
    }

    /* The waiting run of the OS check ends without a report: failed with $reason, the notification goes out */
    protected function closeTheCheck($reason)
    {
        $this->cm->os_check = 'failed';
        $this->logInfo($reason, 'error');
        $this->cm->markFailed($reason)->save();
        $this->failed();
    }

    /* " on wlanpi-a1b (systemd: degraded; failed: firefox-setup.service)" for the log */
    protected function osAbout()
    {
        $about = $this->cm->hostname ? ' on '.$this->cm->hostname : '';
        $parts = [];
        if ($this->cm->os_state)
            $parts[] = 'systemd: '.$this->cm->os_state;
        if ($this->cm->os_failed_units)
            $parts[] = 'failed: '.$this->cm->os_failed_units;
        return $about.($parts ? ' ('.implode('; ', $parts).')' : '');
    }

    public function registerLogFile(Request $req)
    {
        $this->cm = Cm::where('serial', $this->serial)->firstOrFail();
        if ($this->cm->station_setup_required && (in_array($this->cm->phase, ['done', 'failed', 'firstboot'], true)
            || ($req->query('phase') === 'preinstall' && in_array($this->cm->phase, ['verify', 'postinstall'], true))))
            return '';
        $logfile = $req->file('log')->get();
        if (strlen($logfile) > self::MAX_LOG_SIZE)
            $logfile = substr($logfile, 0, self::MAX_LOG_SIZE)."\nLog was bigger than max allowed size. Truncated.";
        $phase   = $req->query("phase");
        $retcode = $req->query("retcode");
        $this->cm->script_return_code = $retcode;

        if ($phase == "preinstall")
        {
            $this->cm->pre_script_output = $logfile;
            if (preg_match(self::EEPROM_RESULT_LINE, $logfile, $m))
                $this->cm->eeprom_result = $m[1];
            else if ($retcode && $this->cm->eeprom_config_after !== null)
                $this->cm->eeprom_result = 'failed';   // the flash script runs first and did not get to its result
        }
        else if ($phase == "postinstall")
        {
            $this->cm->post_script_output = $logfile;
        }

        if ($retcode)
        {
            if ($phase == "dd" || $phase == "preinstall" || $phase == "storage") {
                /* Failed before or during image write. Clear image fields in database */
                $this->cm->image_filename = null;
                $this->cm->image_sha256 = null;
            }

            $msg = "Error during $phase. Return code $retcode.";
            if ($phase == "dd" && ($diagnosis = self::diagnoseWriteFailure($logfile)))
            {
                $msg .= " Diagnosis: $diagnosis.";
            }
            if ($phase == "dd" && ($codes = self::writeFailureCodes($logfile)))
            {
                /* the front panel names it ("Download cut (curl 18)", ShortCause) */
                $msg .= " Codes: $codes.";
            }
            if ($phase == "dd" && str_contains($logfile, self::STORAGE_WRITTEN))
            {
                /* the image resume (2.6.1): what the marks say was written is no longer there */
                $this->cm->durable_bytes = null;
                $this->cm->durable_at = null;
            }
            $this->logInfo($msg." Script output:\n\n".$logfile, 'error');
            $this->cm->markFailed($msg);
            $failed = true;
        }
        else
        {
            if ($phase == "preinstall")
            {
                $msg = "Preinstall script complete.";
                $hasImage = $this->cm->project && $this->cm->project->image;
                if ($hasImage)
                {
                    $msg .= " Starting to write image.";
                }

                $this->logInfo($msg);
                $this->cm->setPhase($hasImage ? 'write' : 'postinstall');
            }
        }

        $this->cm->save();
        if (!empty($failed))
            $this->failed();
        return "";
    }


    /* The bootloader the module runs before anything is flashed: version, and the settings unless
       the version was read from the flash chip */
    public function registerFirmware(Request $req)
    {
        $this->cm = Cm::where('serial', $this->serial)->firstOrFail();
        $version = $req->file('eeprom_version')->get();

        $regs = [];
        if (preg_match("/BUILD_TIMESTAMP=([0-9]+)/", $version, $regs) )
        {
            /* If we only have a BUILD_TIMESTAMP, also convert it to a human friendly date/time string */
            $version .= date('r', $regs[1]);
        }
        $this->cm->eeprom_before = $version;

        /* vcgencmd answers "error=... error_msg=..." for a command the firmware does not know */
        $config = $req->hasFile('eeprom_config') ? $req->file('eeprom_config')->get() : '';
        $this->cm->eeprom_config_before = (trim($config) === '' || Str::contains($config, 'error_msg=')) ? null : $config;

        /* A project that does not flash the EEPROM leaves it as it was */
        if ($this->cm->eeprom_config_after === null)
            $this->cm->firmware = $version;
        $this->cm->save();
    }

    /* ?identify=poll: a module that finished asks every few seconds whether the operator wants it to
       blink. No log entry; the module is noted as on the bench (polled_at) at most once a minute. */
    public function identifyPoll(Request $req)
    {
        $this->cm = Cm::where('serial', $this->serial)->first();
        if (!$this->cm)
            return '';
        $enrolled = $req->routeIs('module.enrolled');
        if (($this->cm->pinned_transport && !$enrolled) || ($enrolled && $req->query->has('diagnostics_token')))
            return response('', 403);
        // Keep the utility OS bearer out of URLs. The installed system polls with its own run credential.
        $diagnosticPoll = $enrolled ? $req->hasHeader('X-Cmprovision-Diagnostics') : $req->query->has('diagnostics_token');
        $diagnosticToken = $enrolled ? $req->header('X-Cmprovision-Diagnostics') : $req->query('diagnostics_token');
        if ($diagnosticPoll && (!is_string($diagnosticToken) || !$this->cm->diagnostics_token || !hash_equals($this->cm->diagnostics_token, $diagnosticToken)))
            return '';
        if ($this->cm->pinned_transport && !$diagnosticPoll) {
            $runToken = $req->header('X-Cmprovision-Run');
            if (!$req->query->has('identify_run') || !is_string($runToken) || !$this->cm->report_token || !hash_equals($this->cm->report_token, $runToken))
                return response('', 403);
        }

        // New-system loops belong to one run. Older utility OS scripts have no run parameter.
        if ($req->query->has('identify_run') && $req->query('identify_run') !== (string) $this->cm->provisioning_started_at?->getTimestamp())
            return '';

        if (!$this->cm->polled_at || $this->cm->polled_at->getTimestamp() <= now()->getTimestamp() - Cm::POLL_NOTE_SECONDS)
        {
            $this->cm->polled_at = now();
            $this->cm->save();
        }
        if ($this->cm->isIdentifying())
            return 'identify';
        if ($diagnosticPoll && $this->cm->canCollectModuleDiagnostics()
            && $this->cm->diagnostics_requested_at?->gt(now()->subSeconds(ModuleDiagnostics::REQUEST_SECONDS)))
            return 'diagnostics';
        return '';
    }

    /* A read-only snapshot from the current utility-OS script. The per-run token rejects late reports.
       Telemetry does not take the module operation lock: a start, a PoE restart or an SSH re-provision of the same
       module would be refused as busy, or the snapshot lost. The write is bound to the run token instead, so a run
       that started meanwhile (new token) keeps its own state. */
    public function registerModuleDiagnostics(Request $req)
    {
        abort_unless($req->isMethod('POST'), 405);
        $cm = Cm::where('serial', $this->serial)->firstOrFail();
        abort_if($cm->pinned_transport && !$req->routeIs('module.enrolled'), 403);
        abort_if($cm->usb_fallback !== (ModuleTransport::usbSerial($req) !== null), 403);
        $token = $req->input('diagnostics_token');
        abort_unless(is_string($token) && $cm->diagnostics_token && hash_equals($cm->diagnostics_token, $token), 403);
        $file = $req->file('diagnostics');
        abort_unless($file instanceof \Illuminate\Http\UploadedFile && $file->isValid(), 422);
        abort_if($file->getSize() > ModuleDiagnostics::MAX_BYTES, 413);
        try
        {
            $report = ModuleDiagnostics::parse($file->get(), $cm);
            $report['source'] = $cm->usb_fallback ? 'usb' : 'ethernet';
        }
        catch (\InvalidArgumentException $e)
        {
            abort(422, $e->getMessage());
        }
        $previousReport = $cm->storage_diagnostics;
        $report = \App\Support\EmmcHealth::retain($report, $previousReport);
        $summary = ModuleDiagnostics::summary($report);
        $stored = \Illuminate\Support\Facades\DB::transaction(function () use ($cm, $token, $report, $previousReport, $summary, $req) {
            // Recheck the token inside the transaction and fire the model's production result hook.
            $current = Cm::whereKey($cm->id)->where('diagnostics_token', $token)->lockForUpdate()->first();
            if (!$current || !$current->update([
                'storage_diagnostics' => $report, 'storage_diagnostics_at' => now(), 'diagnostics_requested_at' => null]))
                return false;
            if ($report['context'] === 'failure' && $summary['issues'] && $previousReport !== $report)
            {
                foreach ($summary['issues'] as $issue)
                    Cmlog::create(['cm' => $cm->mac, 'board' => $cm->provisioning_board, 'ip' => $req->ip(),
                        'loglevel' => 'error', 'msg' => 'Module diagnostics: '.$issue['title'].'. '.
                            ($issue['evidence'] ? $issue['evidence']."\n" : '').$issue['advice']]);
            }
            return true;
        });
        abort_unless($stored, 409);   // the run changed while the report was parsed
        return response('', 204);
    }

    /* ?progress=<phase>[&detail=<script name>][&sectors=<n>]: where the module is, sent every few seconds
       while the image is written or verified. Best effort on both sides, so never an error and no log entry. */
    public function registerProgress(Request $req)
    {
        $phase = $req->query('progress');
        if (!in_array($phase, self::PROGRESS_PHASES, true))
            return '';

        $this->cm = Cm::where('serial', $this->serial)->first();
        if (!$this->cm || !$this->cm->isActive())
            return '';   // unknown module, or a late report after completion or failure
        if ($this->cm->phase === 'firstboot')
            return '';   // a late mark of the utility OS: the module reboots into its new system
        if ($this->cm->station_setup_required && array_search($phase, Cm::ACTIVE_PHASES, true) < array_search($this->cm->phase, Cm::ACTIVE_PHASES, true))
            return '';

        /* the download broke and goes on (fetch_image in scriptexecute/write.blade.php): a line in the module's log; the
           step stays as it is, a new one would restart the phase clock and the speed would be wrong */
        $resumed = $req->query('resumed');
        if (is_string($resumed) && ctype_digit($resumed))
        {
            $of = $req->query('of');
            $code = $req->query('curl');
            $this->logInfo('Download resumed at '.ImagePieces::gb((int) $resumed)
                .(is_string($of) && ctype_digit($of) && (int) $of > 0 ? ' of '.ImagePieces::gb((int) $of) : '')
                .(is_string($code) && ctype_digit($code) ? ' (the connection broke: curl exit '.$code.').' : '.'));
            return '';
        }

        $previousBytes = $this->cm->station_setup_required && $this->cm->phase === $phase ? $this->cm->progress_bytes : null;
        $this->cm->setPhase($phase, $req->query('detail'));
        $sectors = $req->query('sectors');
        if (is_string($sectors) && ctype_digit($sectors))
            $this->cm->progress_bytes = (int) $sectors * 512;
        if ($previousBytes !== null && ($this->cm->progress_bytes === null || $previousBytes > $this->cm->progress_bytes))
            $this->cm->progress_bytes = $previousBytes;
        /* the image resume (2.6.1): how far a run on the pieces copy is written for sure, in MiB (write_pieces): only up, and
           only where a piece of the image starts, so before its end */
        $durable = $req->query('durable_mb');
        if (!$this->cm->pinned_transport && is_string($durable) && ctype_digit($durable) && strlen($durable) < 10
            && $this->cm->durable_image_id
            && $this->cm->phase === 'write' && (int) $durable * 1048576 > (int) $this->cm->durable_bytes
            && (int) $durable * 1048576 < (int) $this->cm->progress_total)
        {
            $this->cm->durable_bytes = (int) $durable * 1048576;
            $this->cm->durable_at = now();
        }
        $this->cm->save();

        return '';
    }

    /* Do not provision: tell the web log, mark the module failed, show the reason on its console and
       the failed state on its LEDs */
    protected function refuse($reason, $consoleMessage = null)
    {
        $this->logInfo($reason, 'error');
        if ($this->cm)
        {
            $this->cm->markFailed($reason)->save();
            $this->failed();
        }
        $this->lookUpBoardLater();

        return $this->failureScript(request(), $consoleMessage ?: $reason);
    }

    /* The module's provisioning stopped: keep its batch alive and tell the notification channels */
    protected function failed()
    {
        if ($this->cm) app(UsbPrep::class)->failedProject($this->cm);
        $this->touchBatch();
        if ($this->cm && $this->cm->usb_prep_at !== null)
            return;   // a board in its USB preparation is not a run of the stand: the log and the LEDs tell, no channel does
        CmProvisioningFailed::dispatch($this->cm);
    }

    protected function touchBatch()
    {
        if ($this->cm && $this->cm->notification_batch_id)
            NotificationBatch::whereKey($this->cm->notification_batch_id)->update(['last_event_at' => now()]);
    }

    /* Explanation of a failed image write from the log the module sent, or null when nothing is recognised */
    public static function diagnoseWriteFailure($log)
    {
        foreach (self::WRITE_FAILURE_HINTS as $pattern => $hint)
        {
            if (preg_match($pattern, $log))
                return $hint;
        }
        return null;
    }

    /* "curl 18": the last non-zero exit code of curl in the log of a failed image write, or null */
    public static function writeFailureCodes($log)
    {
        $codes = preg_match_all('/curl exit code (\d+)\b/', (string) $log, $m) ? array_filter($m[1], fn ($c) => $c !== '0') : [];
        return $codes ? 'curl '.end($codes) : null;
    }

    public function logInfo($msg, $loglevel = 'info')
    {
        Cmlog::create([
            'cm' => $this->cm?->mac ?: $this->serial,
            'board' => $this->cm ? $this->cm->provisioning_board : null,
            'loglevel' => $loglevel,
            'ip' => request()->ip(),
            'msg' => $msg
        ]);
    }

    public function fatal($msg)
    {
        $this->logInfo($msg, 'error');
        abort(500);
    }

    public function printLabel()
    {
        // Keep the accepted run's label data, but release SQLite's writer before FTP or a print command.
        $cm = clone $this->cm;
        $cm->loadMissing('project.label');
        $ip = request()->ip();
        \Illuminate\Support\Facades\DB::afterCommit(fn () => LabelPrinter::print($cm, $ip));
    }

    /* The module's board, when its start waits for one: queued once the start is decided, refused or not, so the job
       knows a refused module as one. A queueing error must not fail the start: the next run finds the module anyway */
    protected function lookUpBoardLater()
    {
        if (!$this->cm || !$this->cm->board_pending_since)
            return;
        try
        {
            ResolveBoards::dispatch();
        }
        catch (\Throwable $e)
        {
            report($e);
        }
    }
}
