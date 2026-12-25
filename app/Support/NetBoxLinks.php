<?php

namespace App\Support;

use App\Models\Setting;

final class NetBoxLinks
{
    public const DOMAIN = 'netbox_domain';
    public const LABELS = 'netbox_label_qr';

    public static function domain(): string
    {
        return (string) Setting::find(self::DOMAIN)?->value;
    }

    public static function normalize(string $input): ?string
    {
        if (trim($input) === '') return '';
        $host = preg_replace('~^https://|/$~', '', strtolower(trim($input)));
        // A 63-byte host keeps the full URL within QR version 6 at correction level M.
        return strlen($host) <= 63 && preg_match('/\.[a-z][a-z0-9-]*\z/', $host)
            && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) ? $host : null;
    }

    public static function qrContent(string $id, string $domain): string
    {
        if ($domain === '') return $id;
        if (self::normalize($domain) !== $domain || !preg_match('/\A[0-9a-f]{12}\z/', $id))
            throw new \DomainException('Invalid NetBox label destination.');
        return 'https://'.$domain.'/dcim/devices/?serial='.$id;
    }
}
