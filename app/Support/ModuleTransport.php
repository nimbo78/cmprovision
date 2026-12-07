<?php

namespace App\Support;

/** Enrolled modules resolve absolute paths against the station stored in their own boot image. */
final class ModuleTransport
{
    public const ENROLLED = '';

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
