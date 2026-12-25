<?php

namespace Tests\Support;

use App\Models\{Cm, Image, Project, UsbPrepBoard};
use App\Services\UsbPrep;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Feature\ProjectActivationTest;

trait UsbBatchFixture
{
    use FakesUsbPrepBootService;

    private string $dir;
    private UsbPrep $prep;
    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/cmprovision-usb-batch-'.Str::uuid();
        mkdir($this->dir.'/uploads', 0755, true);
        mkdir($this->dir.'/default');
        $this->app->usePublicPath($this->dir);
        $this->fakeRpiboot($this->dir);
        config(['cmprovision.firmware_dir' => $this->dir]);
        file_put_contents($this->dir.'/default/pieeprom-example.bin', ProjectActivationTest::eepromImage("[all]\nBOOT_UART=0\n"));
        $bytes = str_repeat('x', 512);
        $source = gzencode($bytes);
        $image = Image::forceCreate(['filename' => 'example.img.gz', 'filename_on_server' => 'example.gz',
            'filename_extension' => 'gz', 'sha256' => hash('sha256', $source), 'uncompressed_sha256' => hash('sha256', $bytes),
            'uncompressed_size' => strlen($bytes)]);
        file_put_contents($image->imagepath(), $source);
        $this->project = Project::create(['name' => 'Fixture', 'device' => 'cm4', 'storage' => '/dev/mmcblk0',
            'label_moment' => 'never', 'image_id' => $image->id]);
        $this->prep = app(UsbPrep::class);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function startBatch(): array
    {
        $this->prep->start($this->prep->reviewProject($this->project->id));
        return $this->prep->batch();
    }

    private function board(array $batch, int $number, string $state): UsbPrepBoard
    {
        $token = Str::random(40);
        $cm = Cm::create(['serial' => sprintf('%016x', $number), 'mac' => sprintf('02:00:00:00:00:%02x', $number),
            'cid' => sprintf('%032x', $number), 'hostname' => 'cm-'.$number, 'report_token' => $token,
            'project_id' => $batch['project_id'], 'phase' => in_array($state, ['done', 'failed']) ? $state : 'preinstall',
            'provisioning_started_at' => now()]);
        return UsbPrepBoard::create(['serial' => $cm->serial, 'batch_id' => $batch['id'], 'project_id' => $batch['project_id'],
            'mac' => $cm->mac, 'cid' => $cm->cid, 'hostname' => $cm->hostname, 'state' => $state, 'attempt' => 1, 'image_sha' => $batch['image_sha'],
            'origin' => 'http://usb.example.test', 'run' => hash('sha256', $token),
            'boot_id' => $state === 'running' ? (string) Str::uuid() : null]);
    }
}
