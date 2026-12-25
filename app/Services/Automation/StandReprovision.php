<?php

namespace App\Services\Automation;

use App\Models\{Cm, Project, ReprovisionOperation, User};
use App\Services\Sensor\{Reprovision, ReprovisionIntent, TargetInspection};
use RuntimeException;

final class StandReprovision
{
    public function __construct(private Reprovision $service) {}

    public function run(Action $action, User $user, array $args): array
    {
        $token = $user->currentAccessToken();
        // Reuse the web flow's session binding, but isolate each bearer token even for one operator.
        $session = 'stand:'.$token->id.':'.$token->token;
        if ($action === Action::Prepare)
            return $this->prepare($user, $session, $args);

        $op = ReprovisionOperation::whereKey($args['operation_id'])->where('user_id', $user->id)
            ->where('session_hash', hash('sha256', $session))->first();
        abort_unless($op, 404, 'Unknown operation for this token.');
        if ($action === Action::Operation)
            return $this->status($op);

        abort_unless($op->serial === $args['confirm_serial'] && $op->project_id === (int) $args['project_id'],
            409, 'The approval does not match the inspected serial and project.');
        if (in_array($op->state, [...ReprovisionOperation::PENDING, 'booted', 'superseded'], true))
            return $this->status($op);

        abort_unless($op->state === 'checked' && $op->method === 'key' && !$op->expires_at->isPast()
            && !$op->supersedes_id && TargetInspection::bootReady($op->identity['boot_order'] ?? ''),
            409, 'No valid inspection. Check the module and prepare again.');
        try {
            $op = $this->service->wipe($op->id, $user->id, $session, 'API user #'.$user->id.' token #'.$token->id);
        } catch (RuntimeException|\InvalidArgumentException $e) {
            // Shell/transport exceptions may include untrusted output. Never repeat an uncertain dispatch.
            abort(409, 'Confirmation could not be completed. Check the operation and station before any further action.');
        }
        return $this->status($op);
    }

    private function prepare(User $user, string $session, array $args): array
    {
        $cm = Cm::where('serial', $args['serial'])->first();
        abort_unless($cm, 404, 'Unknown module serial.');
        $project = Project::getActive();
        abort_unless($project?->id === (int) $args['project_id'] && $project->image,
            409, 'Review the active project and its OS image.');
        abort_if($this->service->blocker($cm), 409, 'Module busy or incompatible with the active project.');
        try {
            $op = $this->service->checkTarget($cm->mac, null, $user->id, $session, keyOnlySerial: $cm->serial);
        } catch (RuntimeException|\InvalidArgumentException $e) {
            abort(409, 'Check the current lease, station role, project readiness and pending operations in the web UI.');
        }
        abort_unless($op->state === 'checked', 409, $op->message === TargetInspection::BOOT_WARNING
            ? 'Network boot is not confirmed. Inspect the module in the web UI.'
            : 'Could not verify the installed key, inspection agent or disk. Inspect the module in the web UI.');
        $project = Project::getActive();
        if (!$project?->image || $op->project_id !== (int) $args['project_id'] || $op->project_id !== $project->id
            || !hash_equals($op->project_hash, ReprovisionIntent::fingerprint($project))) {
            $this->service->cancel($op->id, $user->id, $session);
            abort(409, 'The active project changed during inspection.');
        }

        return $this->status($op) + [
            'warning' => 'Confirmation erases the installed system and requests network boot.',
            'mac' => $op->mac, 'storage' => $op->identity['storage'], 'disk_bytes' => (int) $op->identity['sectors'] * 512,
            'project' => $project->name,
            'image' => $project->image->only(['id', 'filename', 'sha256', 'uncompressed_sha256', 'uncompressed_size']),
        ];
    }

    private function status(ReprovisionOperation $op): array
    {
        $expired = $op->state === 'checked' && $op->expires_at->isPast();
        return [
            'operation_id' => $op->id, 'serial' => $op->serial, 'project_id' => $op->project_id,
            'state' => $expired ? 'expired' : $op->state,
            'confirm_until' => $op->state === 'checked' ? $op->expires_at->toISOString() : null,
            'updated_at' => $op->updated_at?->toISOString(),
        ];
    }
}
