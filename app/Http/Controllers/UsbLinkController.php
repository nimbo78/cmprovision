<?php

namespace App\Http\Controllers;

use App\Models\Cm;
use App\Models\Image;
use App\Models\UsbPrepBoard;
use App\Services\UsbPrep;
use App\Support\ModuleTransport;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class UsbLinkController
{
    public function ready(Request $request, UsbPrep $usb): Response
    {
        abort_unless(ModuleTransport::usbSerial($request) !== null, 403);
        if (!$usb->active()) return response('', 409);
        return response('USB1 '.($usb->batch()['id'] ?? 'bootloader'))
            ->header('Content-Type', 'text/plain')->header('Cache-Control', 'no-store');
    }

    /** Authorize each GET/Range against the actual attempt, including a running write after Stop.
     * nginx sends the bytes from its internal location, leaving the PHP worker free for progress. */
    public function download(Request $request, string $file): Response
    {
        $serial = ModuleTransport::usbSerial($request);
        abort_unless($serial && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,254}\z/', $file), 403);
        $cm = Cm::where('serial', $serial)->first();
        abort_unless($cm?->usb_fallback && !$cm->pinned_transport, 403);
        if ($cm->usb_prep_at) {
            abort_unless($cm->phase === 'preinstall' && $file === basename(UsbPrep::IMAGE), 403);
        } else {
            $board = UsbPrepBoard::find($serial);
            abort_unless($board && $board->origin === ModuleTransport::USB_HOST && $board->state === 'running'
                && $board->setRelation('module', $cm)->matchesAttempt(), 403);
            // Stop leaves a started transfer running. The project can already point at the next image.
            $approved = Image::where('filename', $cm->image_filename)->where('sha256', $cm->image_sha256)
                ->where('uncompressed_sha256', $board->image_sha);
            if ($file !== basename(UsbPrep::projectImage($board->batch_id))) {
                $approved->where(fn ($query) => $query->where('filename_on_server', $file)->orWhere('split_filename', $file));
            }
            abort_unless($approved->exists(), 403);
        }
        return response('')->header('X-Accel-Redirect', '/_usb_files/'.$file);
    }
}
