<?php

namespace Tests\Support;

use App\Services\UsbPrep;
use App\Services\UsbPrepBootService;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;

trait FakesUsbPrepBootService
{
    use UtilityOsTree;

    protected string $rpibootActive = 'inactive';
    protected string $rpibootEnabled = 'disabled';
    protected string $rpibootLoad = 'loaded';
    protected ?string $rpibootFailure = null;
    protected array $rpibootActions = [];

    protected function fakeRpiboot(string $directory): void
    {
        $this->makeTree();
        config(['cmprovision.usb_prep_runtime_dir' => $directory]);
        Process::fake(function (PendingProcess $process) {
            $command = $process->command;
            $unit = UsbPrepBootService::UNIT;
            if ($command === ['/bin/systemctl', 'show', '--property=LoadState,UnitFileState,ActiveState', $unit]) {
                return Process::result("LoadState={$this->rpibootLoad}\nActiveState={$this->rpibootActive}\nUnitFileState={$this->rpibootEnabled}\n");
            }
            $action = $command[3] ?? null;
            $this->assertContains($action, ['start', 'stop']);
            $this->assertSame(['/usr/bin/sudo', '-n', '/bin/systemctl', $action, $unit], $command);
            $this->assertSame($action === 'start', app(UsbPrep::class)->active(), 'Publish the prep mode before starting rpiboot.');
            $this->rpibootActions[] = $action;
            if ($action === $this->rpibootFailure) return Process::result(exitCode: 1);
            $this->rpibootActive = $action === 'start' ? 'active' : 'inactive';

            return Process::result();
        });
    }
}
