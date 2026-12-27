<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class SerialConsoleBroker
{
    private const UNAVAILABLE = ['ok' => false, 'error' => 'unavailable', 'message' => 'USB console service unavailable.'];
    private const MAX_REPLY = 3145728;

    public static function owner(Request $request, int|string $userId): string
    {
        return hash_hmac('sha256', 'serial-console:'.$userId.':'.$request->session()->getId(), config('app.key'));
    }

    /** This fixed local endpoint accepts one bounded JSON exchange per connection. */
    public function request(#[\SensitiveParameter] array $payload): array
    {
        $timeout = ($payload['op'] ?? null) === 'reset' ? 6 : 2;
        return LocalJsonSocket::request(config('services.serial_console.socket'), $payload, $timeout, self::MAX_REPLY)
            ?? self::UNAVAILABLE;
    }

    public function hasPorts(): bool
    {
        return Cache::remember('serial-console:present', 4, function () {
            $reply = $this->request(['op' => 'ports']);
            return $reply['ok'] && !empty($reply['ports']);
        });
    }

    public static function labelKey(string $port): string
    {
        return 'serial_console_label_'.hash('sha256', $port);
    }

    public static function wakeKey(string $port): string
    {
        return 'serial_console_wake_'.hash('sha256', $port);
    }

    public function ports(): array
    {
        $reply = $this->request(['op' => 'ports']);
        if (!$reply['ok'] || empty($reply['ports'])) {
            return $reply;
        }
        $ports = array_column($reply['ports'], 'id');
        $keys = array_merge(array_map(self::labelKey(...), $ports), array_map(self::wakeKey(...), $ports));
        $preferences = Setting::whereIn('key', $keys)->pluck('value', 'key');
        foreach ($reply['ports'] as &$port) {
            $port['label'] = $preferences->get(self::labelKey($port['id']), '');
            $port['wake_on_connect'] = isset($port['wake_scope'])
                && $preferences->get(self::wakeKey($port['id'])) === $port['wake_scope'];
            unset($port['wake_scope']);
        }
        return $reply;
    }
}
