<?php

namespace App\Services;

use App\Models\Cm;
use App\Models\Setting;
use App\Support\NetBoxLinks;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class NetBoxDevices
{
    public const RULES = 'netbox_project_status';

    public static function rules(): array
    {
        $rules = json_decode((string) Setting::find(self::RULES)?->value, true);
        return is_array($rules) ? $rules : [];
    }

    /** A QR destination alone never opts in or redirects credentials. */
    public static function mode(): string
    {
        $mode = config('services.netbox.mode');
        if (!in_array($mode, ['preview', 'write'], true)) return 'off';
        $host = (string) config('services.netbox.host');
        if ($host === '' || NetBoxLinks::normalize($host) !== $host || NetBoxLinks::domain() !== $host
            || !preg_match('/\A[!-~]+\z/', (string) config('services.netbox.token'))) return 'unavailable';
        return $mode;
    }

    /** Only full runs with a real, unicast Ethernet address qualify. */
    public static function plan(Cm $cm): ?array
    {
        if ($cm->phase !== 'done' || !$cm->provisioning_complete_at || $cm->usb_prep_at || !$cm->project_id) return null;
        $mode = self::mode();
        if (!in_array($mode, ['preview', 'write'], true)) return null;
        $status = self::rules()[$cm->project_id] ?? null;
        if (!in_array($status, NetBoxExport::STATUSES, true)) return null;
        $serial = $cm->netBoxSerial();
        if ($serial === '') return null;

        $s = NetBoxExport::settings();
        $name = $cm->os_check === 'passed' && NetBoxExport::usable($cm->hostname) ? $cm->hostname : null;
        return [
            'mode' => $mode, 'host' => config('services.netbox.host'),
            'run' => [$cm->project_id, $cm->stationSetupGeneration(), $cm->provisioning_started_at?->timestamp,
                $cm->provisioning_complete_at->timestamp],
            'name' => $name, 'serial' => $serial, 'status' => $status,
            'site' => ['name' => $s['site']], 'role' => ['name' => $s['role']],
            'device_type' => ['model' => $s['device_type'], 'manufacturer' => ['name' => $s['manufacturer']]],
        ];
    }

    private static function statusOf(object $device): ?string
    {
        $status = $device->status->value ?? $device->status ?? null;
        return is_string($status) && $status !== '' ? $status : null;
    }

    /** A null result is a transient lookup failure. Never retry a write with an unknown outcome. */
    public static function sync(Cm $cm, array $plan, bool $previewOnly = false): ?string
    {
        $host = config('services.netbox.host');
        if ($plan['host'] !== $host || $plan['mode'] !== self::mode() || !in_array($plan['mode'], ['preview', 'write'], true))
            return 'API settings changed. No changes made.';
        $url = 'https://'.$host.'/api/dcim/devices/';
        $token = config('services.netbox.token');
        $client = Http::acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(8)
            ->withToken($token, str_starts_with($token, 'nbt_') ? 'Bearer' : 'Token');
        try {
            $response = $client->get($url, ['serial' => $plan['serial'], 'limit' => 2]);
        } catch (ConnectionException) {
            return null;
        }
        if ($response->serverError() || $response->status() === 429) return null;
        if (!$response->ok()) return 'lookup failed (HTTP '.$response->status().').';
        // Keep JSON objects distinct from arrays. Only an explicit empty list permits creation.
        $list = $response->object();
        $rows = $list->results ?? null;
        if (!is_array($rows) || !is_int($list->count ?? null)
            || !property_exists($list, 'next')) return 'invalid lookup response. No changes made.';
        if ($list->count > 1 || $list->next !== null || $list->count !== count($rows))
            return 'ambiguous serial. No changes made.';

        // A second board can finish while this job is waiting. Keep its hostname out of the run fingerprint.
        $name = $plan['name'];
        if ($name !== null && Cm::where('id', '!=', $cm->id)->where('phase', 'done')
            ->whereNull('usb_prep_at')->whereRaw('lower(hostname) = ?', [strtolower($name)])->exists()) {
            $name = null;
        }
        $create = !$rows;
        if ($create) {
            $fields = array_intersect_key($plan, array_flip(['serial', 'site', 'role', 'device_type', 'status']));
            $fields['name'] = $name ?? NetBoxExport::NAME_PREFIX.$plan['serial'];
        } else {
            $row = $rows[0];
            $id = $row->id ?? null;
            if (!is_int($id) || $id < 1 || ($row->serial ?? null) !== $plan['serial']
                || !property_exists($row, 'name') || ($row->name !== null && !is_string($row->name))
                || self::statusOf($row) === null)
                return 'unexpected device in lookup. No changes made.';
            $fields = [];
            if ($name !== null && $name !== $row->name) $fields['name'] = $name;
            if ($plan['status'] !== self::statusOf($row)) $fields['status'] = $plan['status'];
            if (!$fields) return 'already current.';
        }
        if ($previewOnly || $plan['mode'] !== 'write')
            return $create ? 'would create device.' : 'would update '.implode(', ', array_keys($fields)).'.';

        // A new flash or a settings change during the lookup invalidates this operation.
        $latest = $cm->fresh();
        if (!$latest || self::plan($latest) !== $plan) return 'run or settings changed. No changes made.';
        try {
            $result = $create ? $client->post($url, $fields) : $client->patch($url.$id.'/', $fields);
        } catch (ConnectionException) {
            return 'write outcome unknown. Check the device before retrying.';
        }
        if ($result->status() !== ($create ? 201 : 200)) return 'write not confirmed (HTTP '.$result->status().').';
        $device = $result->object();
        if (($device->serial ?? null) !== $plan['serial'] || !is_int($device->id ?? null) || $device->id < 1
            || (!$create && $device->id !== $id) || self::statusOf($device) !== $plan['status']
            || (isset($fields['name']) && ($device->name ?? null) !== $fields['name']))
            return 'unexpected write response. Check the device.';
        return $create ? 'created device.' : 'updated '.implode(', ', array_keys($fields)).'.';
    }
}
