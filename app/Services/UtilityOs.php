<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use RuntimeException;

/** Verified 64-bit boot trees. Ethernet and USB both follow etc/boot. */
class UtilityOs
{
    const DIRS = ['scriptexecute64'];
    const REQUIRED = [
        'kernel8.img', 'cmdline.txt', 'config.txt', 'scriptexecute.img', 'start4.elf', 'fixup4.dat',
        'bcm2711-rpi-cm4.dtb', 'bcm2711-rpi-4-b.dtb', 'bcm2711-rpi-400.dtb', 'overlays/dwc2.dtbo',
        'overlays/spi-gpio40-45.dtbo', 'usb/boot.img', 'usb/config.txt', 'usb/bootfiles.bin',
    ];
    const MANAGED = '/var/lib/cmprovision-utility-os/releases';

    /** Operational callers recheck after an hour. Boot service starts and switches always verify afresh. */
    const VERIFIED_SECONDS = 3600;

    private bool $displayOnly = false;
    private bool $cachedOnly = false;

    /** Settings may display the last verification while the inventory is unchanged.
     * Keep this policy local to the view, even when the container shares a service instance.
     */
    public function forDisplay(bool $cachedOnly = false): static
    {
        $view = clone $this;
        $view->displayOnly = true;
        $view->cachedOnly = $cachedOnly;
        return $view;
    }

    public function link(): string
    {
        return config('cmprovision.boot_link');
    }

    protected function root(): string
    {
        return rtrim(config('cmprovision.boot_root'), '/');
    }

    protected function path(string $dir): ?string
    {
        if (in_array($dir, self::DIRS, true)) return $this->root().'/'.$dir;
        if (!preg_match('/\Amanaged:([0-9]{4}\.[0-9]{2}(?:\.[0-9]+)?)\z/D', $dir, $m)) return null;
        $base = self::MANAGED.'/'.$m[1];
        foreach (['/var/lib/cmprovision-utility-os', self::MANAGED, $base, $base.'/boot', $base.'/receipt.json'] as $path) {
            $info = @lstat($path);
            if (!$info || $info['uid'] !== 0 || ($info['mode'] & 0022) || is_link($path)) return null;
        }
        $receipt = json_decode((string) @file_get_contents($base.'/receipt.json', false, null, 0, 131073), true);
        if (($receipt['manifest']['component'] ?? '') !== 'utility-os' || ($receipt['manifest']['version'] ?? '') !== $m[1]) return null;
        return $base.'/boot';
    }

    public function selector(): ?string
    {
        return match ($current = $this->current()) {
            'scriptexecute64' => 'bundled-modern', default => $current,
        };
    }

    public function select(string $selector): void
    {
        $dir = match ($selector) { 'bundled-modern' => 'scriptexecute64', default => $selector };
        $this->switchTo($dir);
    }

    /** Every OS of the package with a good MANIFEST: dir => what it says */
    public function systems(): array
    {
        $systems = [];
        $dirs = self::DIRS;
        foreach (glob(self::MANAGED.'/*', GLOB_ONLYDIR) ?: [] as $path) $dirs[] = 'managed:'.basename($path);
        foreach ($dirs as $dir)
            if (($manifest = $this->manifest($dir)) !== null)
                $systems[$dir] = $manifest;
        return $systems;
    }

    /** The MANIFEST of one directory: its key=value lines, the file= lines as files; null when it is no OS of the package */
    public function manifest(string $dir, bool $fresh = false): ?array
    {
        if (($base = $this->path($dir)) === null)
            return null;
        $text = @file_get_contents($base.'/MANIFEST');
        if ($text === false)
            return null;
        $values = ['dir' => $dir, 'files' => []];
        foreach (preg_split('/\r?\n/', $text) as $line)
        {
            if ($line === '' || $line[0] === '#' || !str_contains($line, '='))
                continue;
            [$key, $value] = explode('=', $line, 2);
            if ($key === 'file')
            {
                if (!preg_match('/^([0-9a-f]{64}) (\d+) (.+)$/', $value, $m) || isset($values['files'][$m[3]]))
                    return null;
                $values['files'][$m[3]] = ['sha256' => $m[1], 'size' => (int) $m[2]];
            }
            elseif (array_key_exists($key, $values))
                return null;
            else
                $values[$key] = $value;
        }
        if (!preg_match('/^[0-9A-Za-z.-]{1,32}$/D', $values['version'] ?? '') || ($values['bits'] ?? '') !== '64'
            || array_diff(self::REQUIRED, array_keys($values['files'])))
            return null;
        return $this->filesMatch($dir, $values['files'], $fresh) ? $values : null;
    }

    /** A readable inventory is not enough: an incomplete or damaged directory must never be offered for boot. */
    protected function filesMatch(string $dir, array $files, bool $fresh = false): bool
    {
        $path = $this->path($dir);
        $base = $path ? realpath($path) : false;
        if ($base === false || is_link($path))
            return false;
        $stats = [];
        foreach ($files as $path => $expected)
        {
            if ($path[0] === '/' || str_contains($path, '\\') || preg_match('/[\x00-\x1f\x7f]/', $path)
                || preg_match('#(?:^|/)\.{1,2}(?:/|$)#', $path))
                return false;
            $file = $base.'/'.$path;
            clearstatcache(true, $file);
            $real = realpath($file);
            if ($real === false || !str_starts_with($real, $base.'/') || is_link($file) || !is_file($file))
                return false;
            $stat = @stat($file);
            if (!$stat || $stat['size'] !== $expected['size'])
                return false;
            $stats[$path] = [$stat['dev'], $stat['ino'], $stat['size'], $stat['mtime'], $stat['ctime']];
        }
        $actual = [];
        try
        {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file)
            {
                if ($file->isLink())
                    return false;
                if ($file->isFile())
                {
                    $path = substr($file->getPathname(), strlen($base) + 1);
                    if ($path !== 'MANIFEST')
                        $actual[] = $path;
                }
            }
        }
        catch (\UnexpectedValueException $e)
        {
            return false;
        }
        $listed = array_keys($files);
        sort($actual, SORT_STRING);
        sort($listed, SORT_STRING);
        return $actual === $listed && $this->contentsMatch($base, $files, $stats, $fresh);
    }

    /** Keep one successful result per directory. Reading Settings must never extend its operational lifetime. */
    protected function contentsMatch(string $base, array $files, array $stats, bool $fresh): bool
    {
        $key = 'utility-os-verified-v2:'.hash('sha256', $base);
        $fingerprint = hash('sha256', serialize([$files, $stats]));
        if (!$fresh) {
            $last = Cache::get($key);
            if (($last['fingerprint'] ?? null) === $fingerprint) {
                $age = now()->getTimestamp() - $last['at'];
                if ($this->displayOnly || ($age >= 0 && $age < self::VERIFIED_SECONDS))
                    return true;
            }
            if ($this->cachedOnly)
                return false;
        }

        foreach ($files as $path => $expected)
            if ($this->hash($base.'/'.$path) !== $expected['sha256']) {
                Cache::forget($key);
                return false;
            }
        Cache::forever($key, ['fingerprint' => $fingerprint, 'at' => now()->getTimestamp()]);
        return true;
    }

    /** The one place a file is hashed (the tests count it) */
    protected function hash(string $file): string|false
    {
        return @hash_file('sha256', $file);
    }

    /** The directory modules get now: where the link points, when that is an OS of the package */
    public function current(bool $fresh = false): ?string
    {
        return $this->currentManifest($fresh)['dir'] ?? null;
    }

    public function currentManifest(bool $fresh = false): ?array
    {
        $target = @readlink($this->link());
        if ($target === false)
            return null;
        foreach (self::DIRS as $dir)
            if ($target === '../'.$dir)
                return $this->manifest($dir, $fresh);
        if (preg_match('#\A'.preg_quote(self::MANAGED, '#').'/([0-9]{4}\.[0-9]{2}(?:\.[0-9]+)?)/boot\z#D', $target, $m))
            return $this->manifest('managed:'.$m[1], $fresh);
        return null;
    }

    /** Serve the OS in $dir to modules from now on: a new link next to the old one, renamed over it, so there is never a
        moment without one */
    public function switchTo(string $dir): void
    {
        if ($this->manifest($dir, true) === null)
            throw new InvalidArgumentException(($dir === '' ? 'nothing' : $dir).' is not a utility OS of the package');
        $link = $this->link();
        $new = dirname($link).'/.boot-'.bin2hex(random_bytes(4));
        $target = str_starts_with($dir, 'managed:') ? $this->path($dir) : '../'.$dir;
        if (!@symlink($target, $new))
            throw new RuntimeException('cannot create '.$new);
        if (!@rename($new, $link))
        {
            @unlink($new);
            throw new RuntimeException('cannot replace '.$link);
        }
    }

    /** Where dnsmasq serves files from (tftp-root of its configuration), or null when the configuration cannot be read */
    public function tftpRoot(): ?string
    {
        $conf = @file_get_contents(config('cmprovision.dnsmasq_conf'));
        if ($conf === false || !preg_match('/^tftp-root=(.*)$/m', $conf, $m))
            return null;
        return rtrim(trim($m[1]), '/');
    }

    /** Does dnsmasq follow the link? null: its configuration cannot be read, so the page does not warn */
    public function tftpRootFollowsLink(): ?bool
    {
        if (@file_get_contents(config('cmprovision.dnsmasq_conf')) === false)
            return null;
        return $this->tftpRoot() === $this->link();
    }

    /** Display the version and architecture in one line. */
    public static function label(?array $system): string
    {
        if (!$system)
            return 'none';
        return $system['version'].(isset($system['bits']) ? ' ('.$system['bits'].'-bit)' : '');
    }
}
