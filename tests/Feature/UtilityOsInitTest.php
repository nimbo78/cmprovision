<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * The init of our utility OS (utility-os/board/cmprovision/rootfs-overlay/etc/init.d/S99scriptexec) under BusyBox sh:
 * the same start parameters in the same formats as the legacy OS's init, plus uos=. The kernel's files come from a tree in
 * the test's directory (UOS_PROC, UOS_SYS, UOS_TMP), the hardware and the network from stubs. And its two templates.
 */
class UtilityOsInitTest extends TestCase
{
    const APPLETS = ['sh', 'cat', 'tr', 'sed', 'awk', 'od', 'head', 'tail', 'grep', 'cut'];
    const VERSION = '2026.10';

    protected $dir, $busybox;

    protected function setUp(): void
    {
        parent::setUp();
        $this->busybox = trim((string) shell_exec('command -v busybox 2>/dev/null'));
        $applets = $this->busybox ? explode("\n", (string) shell_exec(escapeshellarg($this->busybox).' --list')) : [];
        foreach (self::APPLETS as $applet)
            if (!in_array($applet, $applets, true))
                $this->markTestSkipped('needs busybox with '.$applet);
        $this->dir = sys_get_temp_dir().'/cmprovision-uos-init-'.uniqid();
        foreach (['bin', 'tmp', 'responses'] as $sub)
            mkdir($this->dir.'/'.$sub, 0755, true);
        foreach (self::APPLETS as $applet)
            symlink($this->busybox, $this->dir.'/bin/'.$applet);
        // the module's world: every call noted; curl answers from responses/<n>.code and <n>.body
        foreach (['udhcpc', 'ip', 'getty', 'mount'] as $name)
            $this->stub($name, 'echo "'.$name.' $*" >> "$T/calls"');
        $this->stub('sleep', 'echo "sleep $*" >> "$T/calls"');
        $this->stub('vcgencmd', '[ -f "$T/vcgencmd" ] && cat "$T/vcgencmd" || exit 1');
        // pinctrl lev 5 prints the level and a newline (pinctrl.c, raspberrypi/utils)
        $this->stub('pinctrl', '[ "$1" = lev ] && [ -f "$T/gpio/$2" ] || exit 1'."\n".'cat "$T/gpio/$2"; echo');
        $this->stub('curl', implode("\n", [
            'n=$(( $(cat "$T/curl.count" 2>/dev/null || echo 0) + 1 )); echo $n > "$T/curl.count"',
            'for a in "$@"; do printf "%s\n" "$a"; done >> "$T/curl.args"; echo --- >> "$T/curl.args"',
            'out=; while [ $# -gt 0 ]; do [ "$1" = -o ] && out=$2; shift; done',
            'code=$(cat "$T/responses/$n.code" 2>/dev/null || echo 000)',
            '[ "$code" = 000 ] && { printf 000; exit $(cat "$T/responses/$n.exit" 2>/dev/null || echo 7); }',
            'cat "$T/responses/$n.body" > "$out"; printf "%s" "$code"',
            'exit $(cat "$T/responses/$n.exit" 2>/dev/null || echo 0)',
        ]));
        $this->world();
    }

    protected function tearDown(): void
    {
        if ($this->dir)
            File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    protected function stub(string $name, string $body): void
    {
        file_put_contents($this->dir.'/bin/'.$name, "#!/bin/sh\nT=".escapeshellarg($this->dir)."\n".$body."\n");
        chmod($this->dir.'/bin/'.$name, 0755);
    }

    protected static function path(string $file): string
    {
        return dirname(__DIR__, 2).'/utility-os/board/cmprovision/'.$file;
    }

    /** the kernel command line the firmware hands over: its own words, then cmdline.txt of the new OS */
    protected function cmdline(bool $readjumper = true): string
    {
        $line = str_replace('@UOS_VERSION@', self::VERSION, trim(file_get_contents(self::path('cmdline.txt'))));
        return 'coherent_pool=1M 8250.nr_uarts=0 '.($readjumper ? $line : str_replace('readjumper ', '', $line));
    }

    /** A CM4 4 GB with eMMC, booted from the network, jumpers 1 0 1; $over replaces (or with null removes) files */
    protected function world(array $over = []): void
    {
        $files = array_merge([
            'proc/cmdline' => $this->cmdline()."\n",
            'proc/cpuinfo' => "processor\t: 0\nBogoMIPS\t: 108.00\n\nRevision\t: d03140\nSerial\t\t: 10000000e611110c\nModel\t\t: Raspberry Pi Compute Module 4 Rev 1.1\n",
            'proc/meminfo' => "MemTotal:        3884356 kB\nMemFree:         3700000 kB\n",
            'proc/device-tree/model' => "Raspberry Pi Compute Module 4 Rev 1.1\0",
            'proc/device-tree/serial-number' => "10000000e611110c\0",
            'proc/device-tree/chosen/bootloader/boot-mode' => "\0\0\0\2",
            'sys/class/net/eth0/address' => "e4:5f:01:62:9f:d3\n",
            'sys/class/net/eth0/carrier' => "1\n",
            'sys/block/mmcblk0/size' => "61071360\n",
            'sys/block/mmcblk0/device/cid' => "1501004a3a3333475012345678abcd00\n",
            'sys/block/mmcblk0/device/csd' => "d02700328f5903ffffffffef8a404000\n",
            'sys/class/thermal/thermal_zone0/temp' => "47900\n",
            'sys/class/leds/ACT/trigger' => "none [mmc0] timer\n",
            'sys/class/leds/ACT/brightness' => "255\n",
            'gpio/5' => '1', 'gpio/13' => '0', 'gpio/21' => '1',
            'vcgencmd' => "temp=48.3'C\n",
            'responses/1.code' => '200',
            'responses/1.body' => 'echo RAN > '.escapeshellarg($this->dir.'/ran')."\nexit 3\n",
        ], $over);
        foreach ($files as $path => $content)
        {
            $file = $this->dir.'/'.$path;
            if ($content === null)
            {
                @unlink($file);
                continue;
            }
            @mkdir(dirname($file), 0755, true);
            file_put_contents($file, $content);
        }
    }

    /** runs the init as rcS does ("start"); its console */
    protected function boot(): string
    {
        $env = ['PATH' => $this->dir.'/bin:'.dirname(self::path('rootfs-overlay/usr/bin/cmprovision-request')).':'.getenv('PATH'),
                'UOS_PROC' => $this->dir.'/proc', 'UOS_SYS' => $this->dir.'/sys', 'UOS_TMP' => $this->dir.'/tmp',
                'UOS_ETC' => $this->dir.'/etc', 'CMP_TRANSPORT_PROFILE' => $this->dir.'/tmp/transport'];
        $prefix = '';
        foreach ($env as $name => $value)
            $prefix .= $name.'='.escapeshellarg($value).' ';
        exec($prefix.'timeout 20 '.escapeshellarg($this->busybox).' sh '
            .escapeshellarg(self::path('rootfs-overlay/etc/init.d/S99scriptexec')).' start 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        return implode("\n", $out);
    }

    /** the curl calls: each a list of its arguments */
    protected function curlCalls(): array
    {
        $calls = [];
        foreach (explode("---\n", (string) @file_get_contents($this->dir.'/curl.args')) as $call)
            if ($call !== '')
                $calls[] = explode("\n", rtrim($call, "\n"));
        return $calls;
    }

    protected function startUrl(int $call = 0): string
    {
        return end($this->curlCalls()[$call]);
    }

    private function linkDown(string $mode = "\3", int $linkAt = 68, string $state = 'configured'): void
    {
        $this->world([
            'proc/device-tree/chosen/bootloader/boot-mode' => "\0\0\0".$mode,
            'sys/class/net/eth0/carrier' => '0',
            'sys/class/net/usb0/carrier' => $state === 'configured' ? '1' : '0',
            'sys/kernel/config/usb_gadget/cmprovision/UDC' => "test.usb\n",
            'sys/class/udc/test.usb/state' => $state."\n",
            'sys/class/udc/test.usb/soft_connect' => 'untouched',
            'responses/1.body' => 'USB1 bootloader',
            'responses/2.code' => '200',
            'responses/2.body' => "#!/bin/sh\n# cmprovision-usb-bootloader\necho RAN > ".escapeshellarg($this->dir.'/ran')."\n",
        ]);
        // A late carrier also bounds the test on older clients that wait indefinitely.
        $this->stub('sleep', 'echo "sleep $*" >> "$T/calls"
            echo tick >> "$T/ticks"
            [ "$(wc -l < "$T/ticks")" -lt '.$linkAt.' ] || echo 1 > "$T/sys/class/net/eth0/carrier"');
    }

    public function test_diagnostic_boot_is_isolated_even_with_ethernet_and_when_the_probe_fails(): void
    {
        $this->stub('cmprovision-sensor-check', 'echo "$1" >> "$T/probes"; [ "$1" = ram ] || exit 1; echo passed');
        $this->world([
            'proc/cmdline' => "cmprovision.diagnostics=usb-v1\n",
            'proc/device-tree/chosen/bootloader/boot-mode' => "\0\0\0\3",
            'sys/class/block/mmcblk0/device/type' => "MMC\n",
        ]);
        $this->assertStringContainsString('Diagnostics only', $this->boot());
        $state = $this->dir.'/tmp/cmprovision-diagnostics/';
        $this->assertSame("ram\nemmc\n", file_get_contents($this->dir.'/probes'));
        $this->assertSame("diagnostics\n", file_get_contents($state.'network-stage'));
        $this->assertSame("passed\n", file_get_contents($state.'sensor-ram'));
        $this->assertSame("unavailable\n", file_get_contents($state.'sensor-emmc'));
        $this->assertSame("ready\n", file_get_contents($state.'sensor-ready'));
        $this->assertSame([], $this->curlCalls());
        $this->assertFileDoesNotExist($this->dir.'/ran');
        $this->assertSame("ip link set dev eth0 up\n", file_get_contents($this->dir.'/calls'));
    }

    public function test_diagnostics_bring_up_late_ethernet_for_carrier_only(): void
    {
        $this->world(['proc/cmdline' => "cmprovision.diagnostics=usb-v1\n",
            'proc/device-tree/chosen/bootloader/boot-mode' => "\0\0\0\3", 'sys/class/block/mmcblk0/device/type' => "MMC\n"]);
        rename($this->dir.'/sys/class/net/eth0', $this->dir.'/delayed');
        $this->stub('cmprovision-sensor-check', '
            if [ "$1" = ram ]; then mv "$T/delayed" "$T/sys/class/net/eth0"; echo passed 128; else echo passed passed 800000; fi');
        $this->boot();
        $this->assertSame("ip link set dev eth0 up\n", file_get_contents($this->dir.'/calls'));
        $this->assertSame([], $this->curlCalls());
        $this->assertFileExists($this->dir.'/tmp/cmprovision-diagnostics/sensor-ready');
    }

    public function test_diagnostic_audit_brackets_the_checks_and_never_requests_a_project(): void
    {
        $this->stub('cmprovision-sensor-check', 'echo "$1" >> "$T/steps"; [ "$1" = ram ] && echo passed 128 || echo passed passed 800000');
        $this->stub('cmprovision-compare-storage', 'echo "compare-$1" >> "$T/steps"');
        $this->world(['proc/cmdline' => "cmprovision.diagnostics=usb-v1 cmprovision.compare=sha256\n",
            'proc/device-tree/chosen/bootloader/boot-mode' => "\0\0\0\3", 'sys/class/block/mmcblk0/device/type' => "MMC\n"]);
        $this->boot();
        $this->assertSame("compare-before\nram\nemmc\ncompare-after\n", file_get_contents($this->dir.'/steps'));
        $state = $this->dir.'/tmp/cmprovision-diagnostics/';
        $this->assertSame("128\n", file_get_contents($state.'ram-mib'));
        $this->assertSame("800000\n", file_get_contents($state.'read-us'));
        $this->assertSame("passed\n", file_get_contents($state.'read-status'));
        $this->assertSame([], $this->curlCalls());
        $this->assertFileDoesNotExist($this->dir.'/ran');
    }

    public function test_mixed_unknown_and_non_usb_diagnostic_profiles_cannot_fall_back_to_a_project(): void
    {
        $flag = 'cmprovision.diagnostics=usb-v1';
        foreach ([
            [$flag, 2], [$flag.' '.$flag, 3], [$flag.' cmprovision.transport=spki-v1', 3],
            [$flag.' '.$this->cmdline(), 3], [$this->cmdline().' cmprovision.diagnostics=bad', 3],
            ['cmprovision.diagnostics '.$this->cmdline(), 3],
            ['cmprovision.compare=sha256 '.$this->cmdline(), 3],
            [$flag.' cmprovision.compare=bad', 3],
        ] as [$command, $mode]) {
            $this->world(['proc/cmdline' => $command."\n", 'proc/device-tree/chosen/bootloader/boot-mode' => pack('N', $mode)]);
            $this->assertStringContainsString('Diagnostics refused', $this->boot());
            $this->assertSame([], $this->curlCalls());
            $this->assertFileDoesNotExist($this->dir.'/ran');
            $this->assertFileDoesNotExist($this->dir.'/calls');
        }
    }

    public function test_only_a_usb_boot_with_no_carrier_uses_the_usb_peer_and_the_original_mac(): void
    {
        $this->linkDown();
        $this->assertStringContainsString('no Ethernet link after 60s, checking USB fallback', $this->boot());
        $this->assertSame(60, count(file($this->dir.'/ticks')));
        $this->assertSame('http://169.254.77.1:8080/usb-ready', $this->startUrl());
        $this->assertStringStartsWith('http://169.254.77.1:8080/scriptexecute?', $this->startUrl(1));
        $this->assertStringContainsString('usb_fallback=bootloader', $this->startUrl(1));
        $this->assertStringContainsString('mac='.trim(file_get_contents($this->dir.'/sys/class/net/eth0/address')), $this->startUrl(1));
        $this->assertStringNotContainsString('udhcpc', file_get_contents($this->dir.'/calls'));
        $this->assertFileExists($this->dir.'/ran');
        $this->assertSame('untouched', file_get_contents($this->dir.'/sys/class/udc/test.usb/soft_connect'));
    }

    public function test_usb_reconnects_once_when_the_host_missed_the_bootloader_handoff(): void
    {
        $this->linkDown(state: 'not attached');
        $this->stub('sleep', 'case "$(cat "$T/sys/class/udc/test.usb/soft_connect")" in
            disconnect) wc -l < "$T/ticks" >> "$T/disconnected" ;;
            connect) echo 1 > "$T/sys/class/net/usb0/carrier" ;;
        esac
        echo tick >> "$T/ticks"
        [ "$(wc -l < "$T/ticks")" -lt 70 ] || echo 1 > "$T/sys/class/net/eth0/carrier"');
        $this->assertStringContainsString('USB fallback active', $this->boot());
        $this->assertSame("60\n", file_get_contents($this->dir.'/disconnected'));
        $this->assertSame("connect\n", file_get_contents($this->dir.'/sys/class/udc/test.usb/soft_connect'));
        $this->assertCount(2, $this->curlCalls());
        $this->assertFileExists($this->dir.'/ran');
    }

    private function stalledUsb(int $attempts): void
    {
        $this->linkDown(linkAt: 110);
        $files = ['proc/net/arp' => "169.254.77.1 0x1 0x0 00:00:00:00:00:00 * usb0\n"];
        for ($i = 1; $i <= $attempts; $i++) {
            $files["responses/$i.code"] = '000';
            $files["responses/$i.exit"] = '28';
        }
        $files['responses/'.($attempts + 1).'.code'] = '200';
        $files['responses/'.($attempts + 1).'.body'] = 'USB1 bootloader';
        $files['responses/'.($attempts + 2).'.code'] = '200';
        $files['responses/'.($attempts + 2).'.body'] = file_get_contents($this->dir.'/responses/2.body');
        foreach ($files as $path => $content) {
            @mkdir(dirname($this->dir.'/'.$path), 0755, true);
            file_put_contents($this->dir.'/'.$path, $content);
        }
    }

    public function test_one_local_reconnect_only_after_three_unanswered_usb_probes_before_start(): void
    {
        $this->stalledUsb(6);
        $out = $this->boot();
        $this->assertSame(1, substr_count($out, 'USB peer unresolved'));
        $this->assertSame("connect\n", file_get_contents($this->dir.'/sys/class/udc/test.usb/soft_connect'));
        $this->assertStringContainsString('USB fallback active', $out);
        $this->assertCount(8, $this->curlCalls());
        $this->assertStringContainsString('usb_fallback=bootloader', $this->startUrl(7));
        $this->assertFileExists($this->dir.'/ran');
    }

    public function test_a_slow_listener_or_a_station_refusal_does_not_disconnect_configured_usb(): void
    {
        foreach (['short', 'resolved', 'refused', 'other_port', 'missing_arp'] as $case) {
            $this->stalledUsb($case === 'short' ? 2 : 5);
            $arp = $this->dir.'/proc/net/arp';
            if ($case === 'resolved') file_put_contents($arp, "169.254.77.1 0x1 0x2 02:00:00:00:00:01 * usb0\n");
            if ($case === 'refused') file_put_contents($this->dir.'/responses/1.code', '409');
            if ($case === 'other_port') file_put_contents($arp, "169.254.77.1 0x1 0x0 00:00:00:00:00:00 * eth0\n");
            if ($case === 'missing_arp') unlink($arp);
            $this->assertStringNotContainsString('USB peer unresolved', $this->boot(), $case);
            $this->assertSame('untouched', file_get_contents($this->dir.'/sys/class/udc/test.usb/soft_connect'), $case);
            unlink($this->dir.'/ticks');
            unlink($this->dir.'/curl.count');
        }
    }

    public function test_usb_never_cycles_a_configured_gadget_while_waiting_for_a_carrier(): void
    {
        $this->linkDown();
        file_put_contents($this->dir.'/sys/class/net/usb0/carrier', '0');
        $this->boot();
        $this->assertSame('untouched', file_get_contents($this->dir.'/sys/class/udc/test.usb/soft_connect'));
        $this->assertStringContainsString('udhcpc -i eth0', file_get_contents($this->dir.'/calls'));
    }

    public function test_usb_batch_is_bound_to_the_approved_batch_and_never_switches_after_start(): void
    {
        $this->linkDown("\3", 61);
        $id = '00000000-0000-4000-8000-000000000001';
        file_put_contents($this->dir.'/responses/1.body', 'USB1 '.$id);
        file_put_contents($this->dir.'/responses/2.body', "#!/bin/sh\n# cmprovision-usb-batch $id\nsleep 1\necho OK > ".escapeshellarg($this->dir.'/ran'));
        $this->boot();
        $this->assertSame("OK\n", file_get_contents($this->dir.'/ran'));
        $this->assertSame('1', trim(file_get_contents($this->dir.'/sys/class/net/eth0/carrier')));
        $this->assertCount(2, $this->curlCalls());
        $this->assertStringEndsWith('&usb_fallback='.$id, $this->startUrl(1));
        $this->assertStringNotContainsString('udhcpc', file_get_contents($this->dir.'/calls'));
    }

    public function test_a_mismatched_script_is_never_run_even_if_the_usb_peer_returned_success(): void
    {
        $this->linkDown();
        file_put_contents($this->dir.'/responses/1.body', 'USB1 00000000-0000-4000-8000-000000000001');
        $this->assertStringContainsString('USB fallback refused', $this->boot());
        $this->assertFileDoesNotExist($this->dir.'/ran');
    }

    public function test_a_missing_usb_service_keeps_waiting_for_ethernet(): void
    {
        $this->linkDown("\3", 63);
        file_put_contents($this->dir.'/responses/1.code', '000');
        $this->boot();
        $this->assertStringContainsString('udhcpc -i eth0', file_get_contents($this->dir.'/calls'));
        $this->assertStringNotContainsString('usb_fallback', $this->startUrl(1));
        $this->assertFileExists($this->dir.'/ran');
    }

    public function test_an_enrolled_usb_boot_never_probes_the_plaintext_cable(): void
    {
        $this->linkDown(state: 'not attached');
        $pin = 'sha256//'.base64_encode(str_repeat('x', 32));
        file_put_contents($this->dir.'/proc/cmdline', $this->cmdline().' cmprovision.transport=spki-v1 cmprovision.origin=https://stand.test cmprovision.spki='.$pin);
        @mkdir($this->dir.'/etc');
        file_put_contents($this->dir.'/etc/cmprovision-uos', self::VERSION);
        $this->boot();
        $this->assertCount(1, $this->curlCalls());
        $this->assertStringStartsWith('https://stand.test/scriptexecute/secure?', $this->startUrl());
        $this->assertSame('untouched', file_get_contents($this->dir.'/sys/class/udc/test.usb/soft_connect'));
    }

    public function test_ethernet_wins_at_the_deadline_and_network_boot_never_probes_usb(): void
    {
        $this->linkDown("\3", 60, 'not attached');
        $this->boot();
        $this->assertCount(1, $this->curlCalls());
        $this->assertStringContainsString('udhcpc -i eth0', file_get_contents($this->dir.'/calls'));
        unlink($this->dir.'/ticks');
        $this->linkDown("\2", state: 'not attached');
        $this->boot();
        $this->assertCount(2, $this->curlCalls());
        $this->assertStringNotContainsString('usb_fallback', $this->startUrl(1));
        $this->assertSame('untouched', file_get_contents($this->dir.'/sys/class/udc/test.usb/soft_connect'));
    }

    public function test_the_start_has_the_legacy_parameters_in_the_legacy_formats()
    {
        $this->boot();

        $this->assertSame('http://172.20.0.1/scriptexecute?serial=10000000e611110c&model=Raspberry+Pi+Compute+Module+4+Rev+1.1'
            .'&storagesize=61071360&mac=e4:5f:01:62:9f:d3&inversejumper=101&memorysize=3884356&temp=48.3\'C'
            .'&cid=1501004a3a3333475012345678abcd00&csd=d02700328f5903ffffffffef8a404000&bootmode=2&uos=2026.10', $this->startUrl());
        $this->assertSame(['-g', '--retry', '10', '--retry-connrefused', '-o', $this->dir.'/tmp/script', '-w', '%{http_code}'],
            array_slice($this->curlCalls()[0], 0, 8));
    }

    public function test_cm5_accepts_only_an_explicitly_targeted_network_script_and_skips_cm4_jumpers()
    {
        $this->world([
            'proc/device-tree/model' => "Raspberry Pi Compute Module 5 Rev 1.0\0",
            'sys/block/mmcblk0/device/type' => "MMC\n",
            'responses/1.body' => "#!/bin/sh\n# cmprovision-target cm5-network-emmc-v1\necho cm5-accepted\n",
        ]);
        $this->assertStringContainsString('cm5-accepted', $this->boot());
        $this->assertStringContainsString('&inversejumper=&', $this->startUrl());
    }

    public function test_cm5_reports_the_refusal_without_executing_the_response()
    {
        $this->world(['proc/device-tree/model' => "Raspberry Pi Compute Module 5 Rev 1.0\0",
            'sys/block/mmcblk0/device/type' => "MMC\n",
            'responses/1.body' => "#!/bin/sh\n\n# cmprovision-refused Project mismatch.\033\n".'touch '.$this->dir."/ran\n"]);
        $this->assertStringEndsWith('cmprovision: Project mismatch.', $this->boot());
        $this->assertFileDoesNotExist($this->dir.'/ran');
    }

    public function test_cm5_does_not_run_an_older_stations_cm4_script()
    {
        $this->world(['proc/device-tree/model' => "Raspberry Pi Compute Module 5 Rev 1.0\0",
            'sys/block/mmcblk0/device/type' => "MMC\n"]);
        $this->assertStringContainsString('did not authorize', $this->boot());
        $this->assertFileDoesNotExist($this->dir.'/ran');
    }

    public function test_cm5_rejects_sd_and_usb_boot_before_requesting_a_project()
    {
        foreach ([["\0\0\0\2", 'SD'], ["\0\0\0\3", 'MMC']] as [$mode, $type]) {
            $this->world(['proc/device-tree/model' => "Raspberry Pi Compute Module 5 Rev 1.0\0",
                'proc/device-tree/chosen/bootloader/boot-mode' => $mode,
                'sys/block/mmcblk0/device/type' => $type."\n"]);
            $this->assertStringContainsString('requires network boot', $this->boot());
            $this->assertSame([], $this->curlCalls());
        }
    }

    public function test_an_incomplete_enrollment_stops_before_downloading_or_running_a_script()
    {
        $this->world(['proc/cmdline' => $this->cmdline().' cmprovision.transport=spki-v1']);
        $this->boot();
        $this->assertSame([], $this->curlCalls());
        $this->assertFileDoesNotExist($this->dir.'/ran');
    }

    public function test_an_enrolled_boot_expects_the_new_protocol_from_its_own_station()
    {
        $pin = 'sha256//'.base64_encode(str_repeat('x', 32));
        $this->world(['proc/cmdline' => $this->cmdline().' cmprovision.transport=spki-v1 cmprovision.origin=https://stand.test cmprovision.spki='.$pin,
                      'etc/cmprovision-uos' => self::VERSION]);
        $this->boot();
        $this->assertStringStartsWith('https://stand.test/scriptexecute/secure?serial=', $this->startUrl());
        $this->assertContains($pin, $this->curlCalls()[0]);
        $this->assertFileDoesNotExist($this->dir.'/ran', 'the previous HTTP script format is refused');
    }

    public function test_without_readjumper_the_jumpers_stay_unread()
    {
        $this->world(['proc/cmdline' => $this->cmdline(false)."\n"]);

        $this->boot();

        $this->assertStringContainsString('&inversejumper=&memorysize=', $this->startUrl());
    }

    public function test_gpio_diagnostics_are_not_used_as_jumper_levels()
    {
        $this->world(['gpio/5' => 'No GPIO chips found', 'gpio/13' => null, 'gpio/21' => null]);

        $this->boot();

        $this->assertStringContainsString('&inversejumper=&memorysize=', $this->startUrl());
    }

    public function test_a_partial_jumper_read_is_unknown()
    {
        $this->world(['gpio/5' => null]);

        $this->boot();

        $this->assertStringContainsString('&inversejumper=&memorysize=', $this->startUrl());
    }

    public function test_serial_and_temperature_have_fallbacks()
    {
        // a kernel without the Serial line, a firmware vcgencmd cannot reach
        $this->world(['proc/cpuinfo' => "processor\t: 0\n", 'vcgencmd' => null]);

        $this->boot();

        $this->assertStringContainsString('?serial=10000000e611110c&', $this->startUrl());
        $this->assertStringContainsString("&temp=47.9'C&", $this->startUrl());
    }

    public function test_a_missing_source_leaves_its_value_empty()
    {
        $this->world(['sys/block/mmcblk0/size' => null, 'sys/block/mmcblk0/device/cid' => null, 'sys/block/mmcblk0/device/csd' => null,
                      'proc/device-tree/chosen/bootloader/boot-mode' => null, 'vcgencmd' => null,
                      'sys/class/thermal/thermal_zone0/temp' => null]);

        $this->boot();

        $url = $this->startUrl();
        foreach (['storagesize', 'temp', 'cid', 'csd', 'bootmode'] as $name)
            $this->assertStringContainsString($name.'=', $url);
        $this->assertStringContainsString('&storagesize=&mac=', $url);
        $this->assertStringContainsString('&temp=&cid=&csd=&bootmode=&uos=2026.10', $url);
        $this->assertStringNotContainsString('{', $url, 'every placeholder filled in');
    }

    public function test_a_server_error_is_tried_again_and_its_page_never_runs()
    {
        // 502: php-fpm restarting under a package upgrade; the legacy init ran nginx's error page as the script
        $this->world(['responses/1.code' => '502', 'responses/1.body' => 'echo RAN-502 > '.escapeshellarg($this->dir.'/ran-502')."\n",
                      'responses/2.code' => '200', 'responses/2.body' => 'echo RAN > '.escapeshellarg($this->dir.'/ran')."\n"]);

        $console = $this->boot();

        $this->assertFileDoesNotExist($this->dir.'/ran-502');
        $this->assertFileExists($this->dir.'/ran');
        $this->assertCount(2, $this->curlCalls());
        $this->assertStringContainsString('no answer from the server (HTTP 502): trying again in 10 seconds', $console);
        $this->assertStringContainsString('sleep 10', file_get_contents($this->dir.'/calls'));
    }

    public function test_no_connection_is_tried_again()
    {
        $this->world(['responses/1.code' => null, 'responses/1.body' => null,
                      'responses/2.code' => '200', 'responses/2.body' => 'echo RAN > '.escapeshellarg($this->dir.'/ran')."\n"]);

        $console = $this->boot();

        $this->assertFileExists($this->dir.'/ran');
        $this->assertStringContainsString('(HTTP 000)', $console);
    }

    public function test_an_incomplete_200_download_is_never_executed()
    {
        $this->world(['responses/1.code' => '200', 'responses/1.exit' => '18',
                      'responses/1.body' => 'echo PARTIAL > '.escapeshellarg($this->dir.'/partial')."\n",
                      'responses/2.code' => '200',
                      'responses/2.body' => 'echo COMPLETE > '.escapeshellarg($this->dir.'/complete')."\n"]);

        $console = $this->boot();

        $this->assertFileDoesNotExist($this->dir.'/partial');
        $this->assertFileExists($this->dir.'/complete');
        $this->assertCount(2, $this->curlCalls());
        $this->assertStringContainsString('curl exit 18', $console);
    }

    public function test_another_answer_stops_the_module_without_running_it()
    {
        $this->world(['responses/1.code' => '404', 'responses/1.body' => 'echo RAN > '.escapeshellarg($this->dir.'/ran')."\n"]);

        $console = $this->boot();

        $this->assertFileDoesNotExist($this->dir.'/ran');
        $this->assertCount(1, $this->curlCalls());
        $this->assertStringContainsString('the server answered HTTP 404: stopping', $console);
    }

    public function test_a_script_that_returns_is_not_run_again()
    {
        $console = $this->boot();

        $this->assertFileExists($this->dir.'/ran');
        $this->assertCount(1, $this->curlCalls());
        $this->assertStringContainsString('the script ended with exit code 3: nothing more to do', $console);
    }

    public function test_act_goes_dark_and_a_shell_waits_on_tty2()
    {
        $console = $this->boot();

        $this->assertSame("none\n", file_get_contents($this->dir.'/sys/class/leds/ACT/trigger'));
        $this->assertSame("0\n", file_get_contents($this->dir.'/sys/class/leds/ACT/brightness'));
        $calls = file_get_contents($this->dir.'/calls');
        $this->assertStringContainsString('getty -L tty2 0 vt100', $calls);
        $this->assertStringContainsString('udhcpc -i eth0', $calls);
        $this->assertStringContainsString('Note: shell is available on tty2 for debugging purposes', $console);
    }

    public function test_cmdline_uses_the_provisioning_endpoint_and_appends_the_utility_version()
    {
        $line = trim(file_get_contents(self::path('cmdline.txt')));
        $this->assertStringStartsWith('readjumper script=http://'.\App\Services\NetworkStatus::SERVER_ADDRESS.'/scriptexecute?', $line);
        $this->assertStringEndsWith('&bootmode={bootmode}&uos=@UOS_VERSION@', $line);
        $this->assertSame(1, substr_count($line, '&uos='));
    }

    public function test_config_requests_64_bit_boot_and_keeps_jumper_and_flash_interfaces()
    {
        $lines = array_values(array_filter(array_map('trim', file(self::path('config.txt'))), fn ($l) => $l !== '' && $l[0] !== '#'));
        $this->assertSame(['arm_64bit=1', 'initramfs scriptexecute.img followkernel',
            '[pi5]', 'kernel=kernel8.img', '[pi4]', 'gpio=5,13,21=pu', 'dtoverlay=dwc2', 'dtparam=audio=off', 'dtoverlay=spi-gpio40-45'], $lines);
    }
}
