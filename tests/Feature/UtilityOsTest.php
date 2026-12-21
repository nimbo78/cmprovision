<?php

namespace Tests\Feature;

use App\Services\UtilityOs;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\UtilityOsTree;
use Tests\TestCase;

/** App\Services\UtilityOs (2.7.0): the utility OSes of the package, the one the link etc/boot gives modules, the switch */
class UtilityOsTest extends TestCase
{
    use UtilityOsTree;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeTree();
    }

    public function test_only_the_64_bit_system_is_available_even_with_legacy_files_present()
    {
        $systems = app(UtilityOs::class)->systems();

        $this->assertSame(['scriptexecute64'], array_keys($systems));
        $this->assertSame('2026.10', $systems['scriptexecute64']['version']);
        $this->assertSame('64', $systems['scriptexecute64']['bits']);
        $this->assertSame('2026.10 (64-bit)', UtilityOs::label($systems['scriptexecute64']));
        $this->assertSame('bundled-modern', app(UtilityOs::class)->selector());
        $this->assertSame('none', UtilityOs::label(null));
    }

    public function test_the_current_one_is_where_the_link_points()
    {
        $os = app(UtilityOs::class);
        $this->assertSame('scriptexecute64', $os->current());

        unlink($this->tree.'/etc/boot');
        $this->assertNull($os->current(), 'no link');

        symlink('/etc', $this->tree.'/etc/boot');
        $this->assertNull($os->current(), 'a link elsewhere is no OS of the package');
    }

    public function test_switching_replaces_the_link_and_leaves_nothing_behind()
    {
        $os = app(UtilityOs::class);

        $os->switchTo('scriptexecute64');

        $this->assertSame('../scriptexecute64', readlink($this->tree.'/etc/boot'));
        $this->assertSame('scriptexecute64', $os->current());
        $this->assertSame([], glob($this->tree.'/etc/.boot-*'), 'the new link was renamed over the old one');
    }

    public function test_only_an_os_of_the_package_can_be_served()
    {
        $os = app(UtilityOs::class);
        foreach (['../../etc', '/etc', 'storage', 'legacy', 'scriptexecute', ''] as $dir)
        {
            try
            {
                $os->switchTo($dir);
                $this->fail("switched to '$dir'");
            }
            catch (\InvalidArgumentException $e)
            {
                $this->assertSame('../scriptexecute64', readlink($this->tree.'/etc/boot'), "'$dir' left the link alone");
            }
        }
    }

    public function test_a_directory_without_a_good_manifest_is_no_os()
    {
        // a half-copied directory must not become a choice that serves broken files
        file_put_contents($this->tree.'/scriptexecute64/MANIFEST', "# cut short\nbits=64\n");
        $os = app(UtilityOs::class);

        $this->assertSame([], array_keys($os->systems()));
        $this->expectException(\InvalidArgumentException::class);
        $os->switchTo('scriptexecute64');
    }

    public function test_tftp_root_that_follows_the_link()
    {
        $os = app(UtilityOs::class);
        $this->assertTrue($os->tftpRootFollowsLink());
        $this->assertSame($this->tree.'/etc/boot', $os->tftpRoot());

        file_put_contents($this->tree.'/etc/dnsmasq.conf', "enable-tftp\ntftp-root={$this->tree}/scriptexecute\n");
        $this->assertFalse($os->tftpRootFollowsLink());
        $this->assertSame($this->tree.'/scriptexecute', $os->tftpRoot());

        unlink($this->tree.'/etc/dnsmasq.conf');
        $this->assertNull($os->tftpRootFollowsLink(), 'unknown, not a warning');
        $this->assertNull($os->tftpRoot());
    }

    /* the service with a count of the files it reads whole: SHA256 of tens of megabytes is what made Settings take seconds */
    protected function counting(): UtilityOs
    {
        return new class extends UtilityOs {
            public int $hashes = 0;

            protected function hash(string $file): string|false
            {
                $this->hashes++;
                return parent::hash($file);
            }
        };
    }

    public function test_the_files_are_hashed_once_while_they_stay_as_they_are()
    {
        $os = $this->counting();
        $os->systems();
        $first = $os->hashes;
        $this->assertGreaterThan(0, $first);
        $os->systems();
        $os->current();
        $os->manifest('scriptexecute64');
        $this->assertSame($first, $os->hashes, 'a page load must not read the files again');
    }

    public function test_settings_reuse_a_check_after_an_hour_but_operational_reads_still_expire(): void
    {
        $os = $this->counting();
        $display = $os->forDisplay();
        $this->assertSame('scriptexecute64', $display->current());
        $first = $display->hashes;
        $this->assertGreaterThan(0, $first);
        $this->travel(2)->days();
        $display->systems();
        $this->assertSame('scriptexecute64', $display->current());
        $this->assertSame($first, $display->hashes);
        $this->assertSame('scriptexecute64', $os->current());
        $this->assertSame($first, $os->hashes);
        $this->assertSame('scriptexecute64', $display->current(fresh: true));
        $this->assertSame(2 * $first, $display->hashes);
    }

    public function test_checking_the_cached_label_does_not_read_boot_files_or_refresh_the_check(): void
    {
        $os = $this->counting();
        $cached = $os->forDisplay(cachedOnly: true);
        $this->assertNull($cached->currentManifest());
        $this->assertSame(0, $cached->hashes);
        $os->current();
        $this->travel(2)->days();
        $this->assertSame('2026.10', $cached->currentManifest()['version']);
        $this->assertSame(0, $cached->hashes);
        \Illuminate\Support\Facades\Cache::flush();
        $this->assertNull($cached->currentManifest());
        $this->assertSame(0, $cached->hashes);
    }

    public function test_settings_recheck_changed_files_and_forget_a_failed_fresh_check(): void
    {
        $display = $this->counting()->forDisplay();
        $display->current();
        $first = $display->hashes;
        $file = $this->tree.'/scriptexecute64/kernel8.img';
        touch($file, time() + 10);
        $this->assertSame('scriptexecute64', $display->current());
        $this->assertSame(2 * $first, $display->hashes);
        $time = filemtime($file);
        file_put_contents($file, 'KERNEL OF SCRIPTEXECUTE64');
        touch($file, $time);
        $this->assertNull($display->current(fresh: true));
        $this->assertNull($display->current());
    }

    public function test_a_replaced_file_is_hashed_again_and_a_damaged_one_is_refused()
    {
        $os = $this->counting();
        $os->systems();
        $before = $os->hashes;
        $file = $this->tree.'/scriptexecute64/kernel8.img';
        file_put_contents($file, 'KERNEL OF SCRIPTEXECUTE64');   // the same size, other bytes
        touch($file, time() + 5);                                   // and another time, as a replaced file has
        $this->assertNull($os->manifest('scriptexecute64'));
        $this->assertGreaterThan($before, $os->hashes);
    }

    public function test_switching_never_trusts_the_remembered_check()
    {
        $os = $this->counting();
        $os->systems();   // remembered
        $file = $this->tree.'/scriptexecute64/kernel8.img';
        $time = filemtime($file);
        file_put_contents($file, 'KERNEL OF SCRIPTEXECUTE64');   // the same size and, below, the same time: a stat cannot see it
        touch($file, $time);
        $this->expectException(\InvalidArgumentException::class);
        $os->switchTo('scriptexecute64');
    }

    public static function brokenSystems(): array
    {
        return array_map(fn ($case) => [$case], ['wrong-arch', 'missing-usb', 'missing-file', 'wrong-size', 'wrong-hash', 'empty-version',
            'duplicate-file', 'malformed-file', 'traversal', 'unlisted-file', 'outside-symlink', 'null-path']);
    }

    #[DataProvider('brokenSystems')]
    public function test_a_partial_or_damaged_os_cannot_be_selected(string $case)
    {
        $dir = $this->tree.'/scriptexecute64';
        $manifest = file_get_contents($dir.'/MANIFEST');
        $fileLine = 'file='.hash('sha256', 'kernel of scriptexecute64').' 25 kernel8.img';
        switch ($case)
        {
            case 'wrong-arch': $manifest = str_replace('bits=64', 'bits=32', $manifest); break;
            case 'missing-usb':
                unlink($dir.'/usb/boot.img');
                $manifest = preg_replace('#^file=.* usb/boot.img\n#m', '', $manifest);
                break;
            case 'missing-file': unlink($dir.'/kernel8.img'); break;
            case 'wrong-size': file_put_contents($dir.'/kernel8.img', 'short'); break;
            case 'wrong-hash': file_put_contents($dir.'/kernel8.img', 'KERNEL OF SCRIPTEXECUTE64'); break;
            case 'empty-version': $manifest = str_replace('version=2026.10', 'version=', $manifest); break;
            case 'duplicate-file': $manifest .= $fileLine."\n"; break;
            case 'malformed-file': $manifest .= "file=not-a-record\n"; break;
            case 'traversal': $manifest .= 'file='.str_repeat('a', 64)." 1 ../outside\n"; break;
            case 'null-path': $manifest .= 'file='.str_repeat('a', 64)." 1 broken\0path\n"; break;
            case 'unlisted-file': file_put_contents($dir.'/unexpected', 'extra'); break;
            case 'outside-symlink':
                file_put_contents($this->tree.'/outside', 'kernel of scriptexecute64');
                unlink($dir.'/kernel8.img'); symlink('../outside', $dir.'/kernel8.img'); break;
        }
        file_put_contents($dir.'/MANIFEST', $manifest);
        $os = app(UtilityOs::class);
        $this->assertNull($os->manifest('scriptexecute64'));
        $this->assertArrayNotHasKey('scriptexecute64', $os->systems());
        $this->expectException(\InvalidArgumentException::class);
        $os->switchTo('scriptexecute64');
    }

    public function test_the_current_target_must_still_be_a_valid_os()
    {
        unlink($this->tree.'/etc/boot');
        symlink('../scriptexecute64', $this->tree.'/etc/boot');
        unlink($this->tree.'/scriptexecute64/MANIFEST');
        $this->assertNull(app(UtilityOs::class)->current());
    }
}
