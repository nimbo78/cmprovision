<?php

namespace App\Support;

use Illuminate\Http\Request;

/** Enrolled modules resolve absolute paths against the station stored in their own boot image. */
final class ModuleTransport
{
    public const ENROLLED = '';
    public const USB_HOST = '169.254.77.1:8080';

    /** Only the isolated FastCGI listener can set this value. Never trust a request header. */
    public static function usbSerial(Request $request): ?string
    {
        $serial = $request->server('CMPROVISION_USB_SERIAL');
        if ($serial === null) return null;

        abort_unless(is_string($serial) && preg_match('/\A[0-9a-f]{16}\z/', $serial)
            && $serial !== '0000000000000000' && $request->server('REMOTE_ADDR') === '169.254.77.2'
            // Debian's fastcgi_params passes $host without its port in HTTP_HOST.
            && $request->getHost().':'.$request->server('SERVER_PORT') === self::USB_HOST, 403);
        return $serial;
    }

    public static function needsRunHeader(string $url): bool
    {
        return str_starts_with($url, '/') || str_starts_with($url, self::origin(self::USB_HOST).'/');
    }

    public static function origin(string $server): string
    {
        return $server === self::ENROLLED ? '' : 'http://'.$server;
    }

    public static function endpoint(string $server): string
    {
        return $server === self::ENROLLED ? '/scriptexecute/secure' : self::origin($server).'/scriptexecute';
    }

    public static function command(string $url): string
    {
        return str_starts_with($url, '/') ? 'cmprovision-request' : 'curl';
    }
}
