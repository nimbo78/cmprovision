<?php

namespace App\Services;

use Illuminate\Http\Request;

class DeviceVault
{
    public const COOKIE = '__Host-cmprov-vault';

    public function request(#[\SensitiveParameter] array $payload): array
    {
        return LocalJsonSocket::request('/run/cmprovision-device-vault.sock', $payload, 8, 262144)
            ?? ['ok' => false, 'message' => 'The device vault is unavailable.'];
    }

    public static function proof(Request $request): ?string
    {
        $nonce = $request->cookie(self::COOKIE);
        if (!$request->isSecure() || !$request->user()?->can('manage-serial-console') || !is_string($nonce)
            || strlen($nonce) !== 64 || $request->session()->get('vault.until', 0) <= time()) return null;
        $proof = hash_hmac('sha256', $nonce, SerialConsoleBroker::owner($request, $request->user()->getAuthIdentifier()));
        return hash_equals((string) $request->session()->get('vault.proof'), $proof) ? $proof : null;
    }

}
