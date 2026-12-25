<?php

namespace Tests\Feature;

use App\Services\EepromFlashScript;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class UsbPrepBatchClientTest extends TestCase
{
    private const BATCH = '00000000-0000-4000-8000-000000000001';
    private const SERIAL = '0000000000000042';
    private const CID = '0123456789abcdef0123456789abcdef';
    private string $dir;
    private string $busybox;

    protected function setUp(): void
    {
        parent::setUp();
        $this->busybox = trim((string) shell_exec('command -v busybox 2>/dev/null'));
        if ($this->busybox === '' || !trim((string) shell_exec('command -v flock 2>/dev/null'))) {
            $this->markTestSkipped('needs BusyBox sh and flock');
        }
        $this->dir = sys_get_temp_dir().'/cmprovision-usb-batch-'.bin2hex(random_bytes(6));
        foreach (['bin', 'tmp', 'run', 'proc/device-tree/chosen/bootloader', 'proc/sys/kernel/random', 'mmcblk0/device', 'leds/ACT', 'leds/PWR', 'driver/leds', 'spi'] as $path) {
            mkdir($this->dir.'/'.$path, 0700, true);
        }
        foreach (['ACT', 'PWR'] as $led) {
            touch($this->dir.'/leds/'.$led.'/trigger');
        }
        foreach (['driver/bind', 'driver/unbind', 'spi/bind'] as $file) {
            touch($this->dir.'/'.$file);
        }
        file_put_contents($this->dir.'/proc/cpuinfo', "Serial : ".self::SERIAL."\n");
        file_put_contents($this->dir.'/proc/device-tree/model', "Raspberry Pi Compute Module 4 Rev 1.1\0");
        file_put_contents($this->dir.'/proc/device-tree/chosen/bootloader/boot-mode', pack('N', 3));
        file_put_contents($this->dir.'/proc/sys/kernel/random/boot_id', "00000000-0000-4000-8000-000000000002\n");
        file_put_contents($this->dir.'/mmcblk0/device/type', "MMC\n");
        file_put_contents($this->dir.'/mmcblk0/device/cid', self::CID."\n");
        symlink($this->busybox, $this->dir.'/bin/sh');
        $this->binary('vcgencmd', <<<'SH'
if [ "$1" = get_throttled ]; then
    echo sample >> "$BOARD/diagnostics"
    [ ! "/proc/$$/fd/8" -ef "$BOARD/run/usb-project-jobs" ] || touch "$BOARD/diagnostics-lock"
    echo throttled=0x0
else
    echo temp=42.0
fi
SH);
        $this->binary('dmesg', 'exit 0');
        $this->binary('ip', 'exit 0');
        $this->binary('blkdiscard', 'echo discard >> "$BOARD/discards"');
        $this->binary('partprobe', 'exit 0');
        $this->binary('flashrom', <<<'SH'
case "$*" in
    *' -w '*)
        if [ -f "$BOARD/led-pid" ] && kill -0 "$(cat "$BOARD/led-pid")" 2>/dev/null; then
            echo overlap > "$BOARD/led-overlap"
        fi
        echo write >> "$BOARD/writes" ;;
esac
SH);
        $this->binary('curl', <<<'SH'
prev=
for arg in "$@"; do
    case "$prev" in --output|-o) out=$arg ;; esac
    prev=$arg
done
case "$arg" in
    *'usb_batch='*)
        poll=$(( $(wc -l < "$BOARD/polls") + 1 ))
        echo "$arg $(cat "$LEDS/ACT/trigger") $(cat "$LEDS/ACT/delay_on")" >> "$BOARD/polls"
        if [ -e "$BOARD/bg-started" ] && [ ! -e "$BOARD/bg-done" ]; then touch "$BOARD/bg-overlap"; fi
        read -r status rc body < "$BOARD/reply-$poll" || exit 7
        [ "$body" = - ] || cat "$BOARD/$body" > "$out"
        [ "$status" != 410 ] || touch "$BOARD/stopped"
        printf '%s' "$status"
        exit "$rc" ;;
    *'identify=poll'*)
        if [ -e "$BOARD/bg-started" ] && [ ! -e "$BOARD/bg-done" ]; then
            echo poll >> "$BOARD/identify-during-job"
            [ "$(wc -l < "$BOARD/identify-during-job")" -lt 3 ] || touch "$BOARD/bg-release"
        fi
        if [ -e "$BOARD/stopped" ]; then
            echo poll >> "$BOARD/identify"
            [ "$(wc -l < "$BOARD/identify")" -lt 3 ] || echo USB_BATCH_TEST_PARKED >&2
        fi ;;
    *'usb_project_begin=1'*)
        echo begin >> "$BOARD/begins"
        attempt=${out%/begin}; attempt=${attempt##*-}
        boot=${arg##*boot_id=}
        case "${BEGIN_REPLY:-}" in
            shell) printf '#!/bin/sh\necho legacy\n' > "$out" ;;
            html) printf '<html>Sign in</html>\n' > "$out" ;;
            wrong-boot) printf 'USB-BEGIN %s %s\n' "$attempt" '00000000-0000-4000-8000-000000000003' > "$out" ;;
            wrong-attempt) printf 'USB-BEGIN %064d %s\n' 0 "$boot" > "$out" ;;
            extra-newline) printf 'USB-BEGIN %s %s\n\n' "$attempt" "$boot" > "$out" ;;
            *) printf 'USB-BEGIN %s %s\n' "$attempt" "$boot" > "$out" ;;
        esac
        printf '%s' "${BEGIN_HTTP:-200}" ;;
    *'alldone=1'*) echo done >> "$BOARD/done"; printf 200 ;;
    *'diagnostics=1'*) printf 204 ;;
    *'retcode=0&phase='*)
        if [ "${arg##*phase=}" = "${REFUSE_EVIDENCE:-}" ]; then printf 409; exit 22; fi
        printf 200 ;;
    *'retcode=1'*) echo "$arg" >> "$BOARD/failures"; printf 200 ;;
    *'/tools/ledpattern') [ -f "$BOARD/helper" ] && cp "$BOARD/helper" "$out" || exit 7 ;;
    *'/test-eeprom.bin') printf firmware > "$out" ;;
    *'/test.img') cat "$BOARD/source.img"; echo "FETCHED $(wc -c < "$BOARD/source.img")" >&2 ;;
    *) printf 200 ;;
esac
SH);
        touch($this->dir.'/polls');
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            File::deleteDirectory($this->dir);
        }
        parent::tearDown();
    }

    private function binary(string $name, string $body): void
    {
        file_put_contents($this->dir.'/bin/'.$name, "#!/bin/sh\n".$body."\n");
        chmod($this->dir.'/bin/'.$name, 0700);
    }

    private function script(bool $write, array $postinstall = [], array $vars = []): string
    {
        $vars += [
            'server' => 'station.example.test', 'serial' => self::SERIAL, 'storage' => '/dev/mmcblk0',
            'usbBatchId' => self::BATCH, 'usbBatchAttempt' => str_repeat($write ? 'b' : 'a', 64),
            'usbBatchPollUrl' => 'http://station.example.test/scriptexecute?usb_batch='.self::BATCH.'&usb_after='.($write ? 2 : 1),
        ];
        if ($write) {
            $script = view('scriptexecute', $vars + [
                'cm' => (object) ['serial' => self::SERIAL, 'cid' => self::CID, 'report_token' => 'synthetic-token'],
                'project' => (object) ['verify' => true], 'part1' => '/dev/mmcblk0p1', 'part2' => '/dev/mmcblk0p2',
                'usbProject' => true, 'bootmode' => 3, 'resumed' => false, 'os_check' => false, 'image_url' => null,
                'preinstall_scripts' => [(object) ['id' => 0, 'name' => 'Test EEPROM', 'bg' => false,
                    'script' => EepromFlashScript::make('http://station.example.test/test-eeprom.bin', hash('sha256', 'firmware'))]],
                'postinstall_scripts' => $postinstall,
            ])->render();
        } else {
            $script = view('scriptexecute.usb-batch-wait', $vars)->render();
        }

        return strtr($script, [
            '/proc/cpuinfo' => $this->dir.'/proc/cpuinfo', '/proc/device-tree' => $this->dir.'/proc/device-tree',
            '/proc/sys/kernel/random/boot_id' => $this->dir.'/proc/sys/kernel/random/boot_id',
            '/sys/class/block/mmcblk0' => $this->dir.'/mmcblk0', '/run/cmprovision-usb-project' => $this->dir.'/run/usb-project',
            '/tmp/' => $this->dir.'/tmp/', '/dev/spidev0.0' => '/dev/null', '/dev/urandom' => '/dev/null',
        ]);
    }

    private function shell(string $script, array $env = []): Process
    {
        file_put_contents($this->dir.'/start.sh', $script);
        return new Process([$this->busybox, 'sh', $this->dir.'/start.sh'], $this->dir, $env + [
            'PATH' => $this->dir.'/bin:'.getenv('PATH'), 'BOARD' => $this->dir, 'LED_TMP' => $this->dir.'/tmp',
            'LEDS' => $this->dir.'/leds', 'LEDS_DRIVER' => $this->dir.'/driver', 'LED_SPI_DRIVER' => $this->dir.'/spi',
            'LED_POLL_SECONDS' => '0.02', 'CMP_DIAG_TMP' => $this->dir.'/tmp', 'CMP_DIAG_PROC' => $this->dir.'/proc',
            'CMP_DIAG_SYS' => $this->dir.'/sys', 'CMP_DIAG_ETC' => $this->dir.'/etc',
        ]);
    }

    private function park(string $script, array $replies, array $env = []): void
    {
        foreach ($replies as $i => $reply) {
            file_put_contents($this->dir.'/reply-'.($i + 1), $reply."\n");
        }
        $process = $this->shell($script, $env);
        $process->setTimeout(8)->start();
        try {
            $this->assertTrue($process->waitUntil(fn ($type, $buffer) => str_contains($buffer, 'USB_BATCH_TEST_PARKED')),
                $process->getOutput().$process->getErrorOutput());
        } finally {
            $process->stop(0);
        }
    }

    public function test_a_parked_board_executes_only_one_complete_approved_repeat_and_keeps_showing_done(): void
    {
        $approved = $this->script(true);
        file_put_contents($this->dir.'/approved', $approved);
        file_put_contents($this->dir.'/truncated', substr($approved, 0, strrpos($approved, '# cmprovision-usb-batch-end')));
        file_put_contents($this->dir.'/other-batch', str_replace(self::BATCH, '00000000-0000-4000-8000-000000000003', $approved));
        file_put_contents($this->dir.'/other-board', str_replace(self::SERIAL, '0000000000000043', $approved));
        file_put_contents($this->dir.'/finished', str_replace(str_repeat('b', 64), str_repeat('a', 64), $approved));
        file_put_contents($this->dir.'/legacy', "#!/bin/sh\ntouch \"\$BOARD/unapproved\"\n");
        $this->park($this->script(false), [
            '204 0 approved', '302 0 approved', '503 0 approved', '200 18 approved', '200 0 truncated',
            '200 0 legacy', '200 0 other-batch', '200 0 other-board', '200 0 finished',
            '200 0 approved', '200 0 approved', '410 0 approved',
        ]);

        $polls = file($this->dir.'/polls', FILE_IGNORE_NEW_LINES);
        $this->assertCount(12, $polls);
        $this->assertSame(10, substr_count(implode("\n", $polls), 'usb_after=1 timer 1500'));
        $this->assertSame(2, substr_count(implode("\n", $polls), 'usb_after=2 timer 1500'));
        $this->assertSame("begin\n", file_get_contents($this->dir.'/begins'));
        $this->assertSame("write\n", file_get_contents($this->dir.'/writes'));
        $this->assertSame("done\n", file_get_contents($this->dir.'/done'));
        $this->assertSame("fe204000.spi\n", file_get_contents($this->dir.'/spi/bind'));
        $this->assertFileDoesNotExist($this->dir.'/unapproved');
        $this->assertSame([], glob($this->dir.'/tmp/cmprovision-usb-batch.*'));
    }

    public function test_waiting_for_a_previous_writer_includes_the_local_boot_id_in_the_poll(): void
    {
        $this->park($this->script(false, [], ['usbBatchRunning' => true]), ['410 0 -']);
        $this->assertStringContainsString('usb_after=1&usb_boot_id=00000000-0000-4000-8000-000000000002 ',
            file_get_contents($this->dir.'/polls'));
        $this->assertFileDoesNotExist($this->dir.'/writes');
    }

    public static function refused(): array
    {
        return [
            ['serial'], ['cid'], ['microSD'], ['other-model'], ['network-boot'], ['unknown-boot'],
            ['redirect'], ['no-content'], ['shell'], ['html'], ['wrong-boot'], ['wrong-attempt'], ['extra-newline'], ['SPI'],
        ];
    }

    public function test_a_truncated_initial_script_cannot_claim_the_attempt_or_write_even_when_legacy_init_executes_it(): void
    {
        $write = $this->script(true);
        $partial = substr($write, 0, strrpos($write, '# cmprovision-usb-batch-end'));
        $process = $this->shell($partial);
        $this->assertSame(1, $process->run());
        $this->assertStringContainsString('Incomplete USB batch script.', $process->getOutput());
        $this->assertFileDoesNotExist($this->dir.'/begins');
        $this->assertFileDoesNotExist($this->dir.'/writes');
        $this->assertSame([], glob($this->dir.'/run/*'));
    }

    public function test_a_run_replayed_in_the_same_boot_leaves_the_result_visible_and_never_rebinds_an_active_spi_driver(): void
    {
        mkdir($this->dir.'/spi/fe204000.spi');
        $write = $this->script(true);
        $this->park($write, ['410 0 -']);
        $this->assertSame('', file_get_contents($this->dir.'/spi/bind'));
        $this->assertSame(1, $this->shell($write)->run());
        $this->assertSame("begin\n", file_get_contents($this->dir.'/begins'));
        $this->assertSame("write\n", file_get_contents($this->dir.'/writes'));
        $this->assertSame("1500\n", file_get_contents($this->dir.'/leds/ACT/delay_on'));
    }

    public function test_the_done_led_helper_and_diagnostics_release_the_lock_and_the_pin_before_a_repeat(): void
    {
        file_put_contents($this->dir.'/helper', <<<'SH'
#!/bin/sh
[ "$1" != check ] || exit 0
[ ! "/proc/$$/fd/8" -ef "$BOARD/run/usb-project-jobs" ] || touch "$BOARD/led-lock"
[ "$(wc -l < "$BOARD/done")" -eq 1 ] || exit 0
echo "$$" > "$BOARD/led-pid"
exec sleep 4
SH);
        $write = $this->script(true, [], ['diagnosticsToken' => 'synthetic-diagnostics-token']);
        file_put_contents($this->dir.'/approved', str_replace(str_repeat('b', 64), str_repeat('c', 64), $write));
        $this->park($write, ['204 0 -', '200 0 approved', '410 0 -']);
        $this->assertFileExists($this->dir.'/led-pid');
        $this->assertFileDoesNotExist($this->dir.'/led-lock');
        $this->assertCount(4, file($this->dir.'/diagnostics'));
        $this->assertFileDoesNotExist($this->dir.'/diagnostics-lock');
        $this->assertFileDoesNotExist($this->dir.'/led-overlap');
        $this->assertSame("write\nwrite\n", file_get_contents($this->dir.'/writes'));
    }

    public function test_an_independent_delivery_waits_for_the_previous_lock_before_requesting_begin(): void
    {
        $this->binary('flock', <<<'SH'
[ "$1" != -x ] || echo LOCK_REQUESTED >&2
PATH=${PATH#*:}
exec flock "$@"
SH);
        $lock = fopen($this->dir.'/run/usb-project-jobs', 'ce');
        flock($lock, LOCK_EX);
        file_put_contents($this->dir.'/reply-1', "410 0 -\n");
        $process = $this->shell($this->script(true));
        $process->setTimeout(8)->start();
        try {
            $this->assertTrue($process->waitUntil(fn ($type, $buffer) => str_contains($buffer, 'LOCK_REQUESTED')));
            $this->assertFileDoesNotExist($this->dir.'/begins');
            $this->assertFileDoesNotExist($this->dir.'/writes');
            flock($lock, LOCK_UN);
            $this->assertTrue($process->waitUntil(fn ($type, $buffer) => str_contains($buffer, 'USB_BATCH_TEST_PARKED')));
            $this->assertSame("begin\n", file_get_contents($this->dir.'/begins'));
            $this->assertSame("write\n", file_get_contents($this->dir.'/writes'));
        } finally {
            fclose($lock);
            $process->stop(0);
        }
    }

    public function test_a_background_project_job_finishes_before_the_next_write_while_the_board_still_answers_identify(): void
    {
        $post = (object) ['id' => 1, 'name' => 'Finish in background', 'progress' => '', 'bg' => true, 'script' => <<<'SH'
touch "$BOARD/bg-started"
for tick in $(seq 1 200); do
    if [ -e "$BOARD/bg-release" ]; then touch "$BOARD/bg-done"; exit 0; fi
    sleep 0.02
done
SH];
        file_put_contents($this->dir.'/approved', str_replace(str_repeat('b', 64), str_repeat('c', 64), $this->script(true)));
        $this->park($this->script(true, [$post]), ['200 0 approved', '410 0 -']);
        $this->assertFileExists($this->dir.'/bg-done');
        $this->assertGreaterThanOrEqual(3, count(file($this->dir.'/identify-during-job')));
        $this->assertFileDoesNotExist($this->dir.'/bg-overlap');
        $this->assertSame("write\nwrite\n", file_get_contents($this->dir.'/writes'));
        $this->assertSame("done\ndone\n", file_get_contents($this->dir.'/done'));
    }

    public static function evidencePhases(): array
    {
        return [['preinstall'], ['postinstall']];
    }

    #[DataProvider('evidencePhases')]
    public function test_rejected_evidence_stops_the_write_at_that_phase_and_reports_failure(string $phase): void
    {
        $source = str_repeat('I', 2 * 1024 * 1024);
        file_put_contents($this->dir.'/source.img', $source);
        file_put_contents($this->dir.'/emmc.img', 'untouched');
        $verify = (object) ['id' => 1, 'name' => 'Verify', 'progress' => 'verify', 'bg' => false,
            'script' => 'cmp "$STORAGE" "$BOARD/source.img" && touch "$BOARD/verified"'];
        $script = $this->script(true, [$verify], [
            'storage' => 'emmc.img', 'image_url' => 'http://station.example.test/test.img', 'image_bytes' => strlen($source),
            'resume' => null, 'pieces' => null, 'decompress' => 'cat',
        ]);
        // The image writer uses the private regular file as its eMMC.
        $script = str_replace('if [ ! -b "$STORAGE" ]; then', 'if [ ! -f "$STORAGE" ]; then', $script);
        $this->park($script, ['410 0 -'], ['REFUSE_EVIDENCE' => $phase]);
        $this->assertFileDoesNotExist($this->dir.'/done');
        $this->assertStringContainsString('phase='.$phase, file_get_contents($this->dir.'/failures'));
        $this->assertStringContainsString("did not acknowledge the $phase log", file_get_contents($this->dir.'/tmp/usb-batch-failure.log'));
        $this->assertSame("none\n", file_get_contents($this->dir.'/leds/ACT/trigger'));
        if ($phase === 'preinstall') {
            $this->assertFileDoesNotExist($this->dir.'/discards');
            $this->assertSame('untouched', file_get_contents($this->dir.'/emmc.img'));
        } else {
            $this->assertSame("discard\n", file_get_contents($this->dir.'/discards'));
            $this->assertFileExists($this->dir.'/verified');
        }
    }

    #[DataProvider('refused')]
    public function test_hardware_approval_and_spi_failures_leave_the_board_parked_without_writing(string $failure): void
    {
        $env = [];
        switch ($failure) {
            case 'serial': file_put_contents($this->dir.'/proc/cpuinfo', "Serial : 0000000000000043\n"); break;
            case 'cid': file_put_contents($this->dir.'/mmcblk0/device/cid', str_repeat('f', 32)); break;
            case 'microSD': file_put_contents($this->dir.'/mmcblk0/device/type', "SD\n"); break;
            case 'other-model': file_put_contents($this->dir.'/proc/device-tree/model', 'Raspberry Pi 4'); break;
            case 'network-boot': file_put_contents($this->dir.'/proc/device-tree/chosen/bootloader/boot-mode', pack('N', 2)); break;
            case 'unknown-boot': unlink($this->dir.'/proc/device-tree/chosen/bootloader/boot-mode'); break;
            case 'redirect': $env['BEGIN_HTTP'] = '302'; break;
            case 'no-content': $env['BEGIN_HTTP'] = '204'; break;
            case 'SPI': unlink($this->dir.'/spi/bind'); break;
            default: $env['BEGIN_REPLY'] = $failure;
        }
        $this->park($this->script(true), ['410 0 -'], $env);
        $this->assertFileDoesNotExist($this->dir.'/writes');
        $this->assertFileDoesNotExist($this->dir.'/done');
        $this->assertSame("none\n", file_get_contents($this->dir.'/leds/ACT/trigger'));
        if (in_array($failure, ['serial', 'cid', 'microSD', 'other-model', 'network-boot', 'unknown-boot'])) {
            $this->assertFileDoesNotExist($this->dir.'/begins');
            $this->assertStringContainsString('phase=storage', file_get_contents($this->dir.'/failures'));
        }
    }
}
