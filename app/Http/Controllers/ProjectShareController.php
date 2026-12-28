<?php

namespace App\Http\Controllers;

use App\Models\ConfigurationTransferOperation;
use App\Services\Configuration\ProjectAuthority;
use App\Services\Configuration\SyncTransport;
use App\Services\Configuration\TransferWorkspace;
use Illuminate\Http\Request;

/** Only encrypted members of a live direct publication are addressable. No remote write endpoint. */
class ProjectShareController extends Controller
{
    public function __invoke(Request $request, string $publication, string $member, TransferWorkspace $work, ProjectAuthority $authority)
    {
        abort_unless($request->isSecure() && preg_match(SyncTransport::MEMBER, $member)
            && preg_match('/\A[0-9a-f]{64}\z/', (string) $request->bearerToken()), 404);
        $op = ConfigurationTransferOperation::whereKey($publication)->where('direction', 'export')
            ->where('status', 'ready')->where('expires_at', '>', now())->firstOrFail();
        $options = $op->options;
        abort_unless(($options['sync'] ?? null) === 'https' && ($op->result['channel'] ?? null) === 'https'
            && hash_equals(hash('sha256', $options['key']), $request->bearerToken()), 404);
        if ($member !== 'manifest') {
            [$file, $index] = explode('-', $member);
            abort_unless((int) $index < ($options['parts'][$file] ?? 0), 404);
        }
        try {
            $authority->checkPublisher($options['project'], $options['policy']);
            $path = $work->path($op, $member);
        } catch (\RuntimeException) {
            abort(404);
        }
        abort_unless(is_file($path), 404);
        return response()->file($path, ['Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }
}
