<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Process;

class Wallboard
{
    const CONFIG = '/etc/default/cmprovision-wallboard.json';
    const STATUS = '/run/cmprovision-wallboard/status.json';
    const DEFAULTS = ['mode' => 'off', 'palette' => 'warm', 'view' => 'auto', 'rotation' => 12];
    const SLIDE_TIMINGS_KEY = 'hdmi_slide_timings';
    const SLIDE_TIMINGS = ['map_rotation', 'diagnostics_rotation'];
    const VIEWS = [
        'auto' => 'Auto — stand overview, full switch map or failure diagnostics',
        'desk' => 'Stand console', 'map' => 'Full switch map',
        'flow' => 'All device cards', 'engineer' => 'Large device card and diagnostics',
    ];

    public function settings(): array
    {
        $data = json_decode((string) @file_get_contents(self::CONFIG), true);
        if (is_array($data) && isset($data['palette']) && is_string($data['palette']))
            $data['palette'] = ['phosphor' => 'warm', 'mono' => 'neutral'][$data['palette']] ?? $data['palette'];
        $settings = is_array($data) ? array_intersect_key($data, self::DEFAULTS) + self::DEFAULTS : self::DEFAULTS;

        return $settings + self::slideTimings();
    }

    public static function slideTimings(): array
    {
        $stored = json_decode((string) Setting::find(self::SLIDE_TIMINGS_KEY)?->value, true);

        return is_array($stored) ? self::validTimings($stored) : [];
    }

    private static function validTimings(array $input): array
    {
        $timings = [];
        foreach (self::SLIDE_TIMINGS as $field) {
            $seconds = filter_var($input[$field] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 5, 'max_range' => 60]]);
            if ($seconds !== false) $timings[$field] = $seconds;
        }

        return $timings;
    }

    public function status(): array
    {
        $data = json_decode((string) @file_get_contents(self::STATUS), true);
        return is_array($data) ? $data : ['state' => 'not installed', 'connected' => false];
    }

    public function save(array $settings): void
    {
        $config = array_intersect_key($settings, self::DEFAULTS);
        $result = Process::timeout(5)->input(json_encode($config, JSON_THROW_ON_ERROR))
            ->run(['sudo', '-n', '/usr/lib/cmprovision/wallboard-control']);
        if (!$result->successful())
            throw new \RuntimeException('Could not save HDMI settings. Check that the wallboard package is installed.');

        $timings = self::validTimings($settings);
        if ($timings) {
            Setting::updateOrCreate(['key' => self::SLIDE_TIMINGS_KEY], ['value' => json_encode($timings, JSON_THROW_ON_ERROR)]);
        } else {
            Setting::destroy(self::SLIDE_TIMINGS_KEY);
        }
    }
}
