<?php

namespace Tests\Feature;

use App\Http\Livewire\Projects;
use App\Models\Image;
use App\Models\Project;
use App\Models\Setting;
use App\Models\User;
use App\Services\EepromImage;
use App\Services\ProjectActivator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Activating a project has side effects beyond the "active_project" setting: the EEPROM image
 * the modules download (public/uploads/pieeprom.bin) is rebuilt with the project's settings.
 * Every path that changes the active project must go through the same code.
 */
class ProjectActivationTest extends TestCase
{
    use RefreshDatabase;

    protected $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/cmprovision-act-'.uniqid();
        mkdir($this->dir.'/default', 0755, true);
        config(['cmprovision.firmware_dir' => $this->dir]);
        file_put_contents($this->dir.'/default/pieeprom-2026-09-23.bin', self::eepromImage("[all]\nBOOT_UART=0\n"));
        @unlink(public_path('uploads/pieeprom.bin'));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        @unlink(public_path('uploads/pieeprom.bin'));
        parent::tearDown();
    }

    /** A minimal bootloader image: one bootconf.txt section, then erased flash. */
    public static function eepromImage($config)
    {
        $section = pack('N', EepromImage::FILE_MAGIC)
            .pack('N', strlen($config) + EepromImage::FILENAME_LEN + 4)
            .str_pad("bootconf.txt", EepromImage::FILENAME_LEN, "\0")
            ."\0\0\0\0"
            .$config;
        return str_pad($section, 16384, "\xff");
    }

    protected function project(array $attrs = [])
    {
        return Project::create(array_merge([
            'name' => 'p-'.uniqid(), 'device' => 'cm4', 'storage' => '/dev/mmcblk0', 'label_moment' => 'never', 'verify' => false,
            'eeprom_firmware' => 'default/pieeprom-2026-09-23.bin',
            'eeprom_settings' => "[all]\nBOOT_UART=0\nBOOT_ORDER=0xf21\n",
        ], $attrs));
    }

    private function image(): Image
    {
        return Image::forceCreate(['filename' => 'sensor.img.gz', 'filename_on_server' => 'sensor.gz',
            'filename_extension' => 'gz', 'sha256' => str_repeat('a', 64)]);
    }

    public function test_existing_project_warns_before_activation_and_still_flashes_its_own_settings(): void
    {
        $settings = "[all]\nBOOT_UART=0\n";
        $project = $this->project(['image_id' => $this->image()->id, 'split_image' => true, 'eeprom_settings' => $settings]);

        Livewire::test(Projects::class)->assertSeeText('may need USB recovery')->assertSeeText('BOOT_ORDER=0xf21')
            ->call('setActive', $project->id)->assertSet('activeProject', $project->id);

        $this->assertSame($settings, EepromImage::getConfig(file_get_contents(public_path('uploads/pieeprom.bin'))));
        $this->assertSame($settings, $project->fresh()->eeprom_settings);
    }

    #[DataProvider('projectEditors')]
    public function test_the_editor_warns_at_the_activation_choice_and_accepts_it(string $editor): void
    {
        Bus::fake();
        $this->actingAs(User::factory()->create());
        $image = $this->image();
        $form = Livewire::test(Projects::class)->call($editor)->set('name', 'Sensor')
            ->set('image_id', $image->id)->set('split_image', true)->set('firmware', 'default/pieeprom-2026-09-23.bin');
        if ($editor === 'create') {
            $form->assertSeeHtml('wire:model.live="eeprom_settings"')
                ->assertSeeHtml('x-bind:disabled="($wire.eeprom_settings ??');
        }
        if ($editor === 'createWizard') {
            while ($form->get('wizardStep') < 7) $form->call('nextWizardStep')->assertHasNoErrors();
        }

        $form->assertSeeText('Set as active project')->assertSeeText('may need USB recovery')
            ->set('active', true)->call('store')->assertHasNoErrors()->assertSet('isOpen', false);
        $this->assertSame('Sensor', Project::getActive()->name);
        $this->assertSame("[all]\nBOOT_UART=0\n", EepromImage::getConfig(file_get_contents(public_path('uploads/pieeprom.bin'))));
    }

    public static function projectEditors(): array
    {
        return ['full form' => ['create'], 'wizard summary' => ['createWizard']];
    }

    public function test_only_projects_that_write_a_split_image_and_flash_eeprom_need_the_warning(): void
    {
        $image = $this->image();
        $this->project(['image_id' => $image->id, 'eeprom_settings' => '', 'split_image' => false]);
        $this->project(['image_id' => $image->id, 'eeprom_firmware' => null, 'eeprom_settings' => 'BOOT_ORDER=0xf41', 'split_image' => true]);
        $this->project(['image_id' => null, 'eeprom_settings' => '', 'split_image' => true]);

        Livewire::test(Projects::class)->assertDontSeeText('may need USB recovery');
    }

    #[DataProvider('bootOrderSettings')]
    public function test_the_warning_uses_reachable_boot_modes_and_effective_settings(string $settings, bool $warn): void
    {
        $this->project(['image_id' => $this->image()->id, 'split_image' => true, 'eeprom_settings' => $settings]);

        $page = Livewire::test(Projects::class);
        if ($warn) $page->assertSeeText('may need USB recovery');
        else $page->assertDontSeeText('may need USB recovery');
    }

    public static function bootOrderSettings(): array
    {
        return [
            'firmware default with no explicit order' => ['', true],
            'only a commented order' => ["[all]\n# BOOT_ORDER=0xf21", true],
            'eMMC then Ethernet' => ['BOOT_ORDER=0xf21', false],
            'eMMC retries forever before Ethernet' => ["BOOT_ORDER=0xf21\nSD_BOOT_MAX_RETRIES=-1", true],
            'Ethernet is first even with infinite retries' => ["SD_BOOT_MAX_RETRIES=-1\nBOOT_ORDER=0xf12", false],
            'finite retries override infinite retries' => ["SD_BOOT_MAX_RETRIES=-1\nBOOT_ORDER=0xf21\nSD_BOOT_MAX_RETRIES=3", false],
            'only the CM4 retries forever' => ["BOOT_ORDER=0xf21\n[cm4]\nSD_BOOT_MAX_RETRIES=-1", true],
            'conditional retries and order on opposite pin levels' => ["BOOT_ORDER=0xf12\n[gpio4=0]\nBOOT_ORDER=0xf21\n[gpio4=1]\nSD_BOOT_MAX_RETRIES=-1", false],
            'conditional retries and order on independent pins' => ["BOOT_ORDER=0xf12\n[gpio4=0]\nBOOT_ORDER=0xf21\n[gpio5=1]\nSD_BOOT_MAX_RETRIES=-1", true],
            'both GPIO levels cover the default' => ["[gpio4=0]\nBOOT_ORDER=0xf21\n[gpio4=1]\nBOOT_ORDER=0xf12", false],
            'different values of the same EEPROM register' => ["BOOT_ORDER=0xf12\n[bootvar0=1]\nBOOT_ORDER=0xf21\n[bootvar0=2]\nSD_BOOT_MAX_RETRIES=-1", false],
            'the same partition in hex and decimal' => ["BOOT_ORDER=0xf12\n[partition=0x3e]\nBOOT_ORDER=0xf21\n[partition=62]\nSD_BOOT_MAX_RETRIES=-1", true],
            'Ethernet first' => ['BOOT_ORDER=0xf12', false],
            'other storage before Ethernet and uppercase hex' => ["[pi4]\r\n# eMMC, USB, Ethernet\r\nBOOT_ORDER=0XF241", false],
            'property names are case-sensitive' => ['boot_order=0xf21', true],
            'only local storage' => ['BOOT_ORDER=0xf41', true],
            'HTTP install alone cannot resume from the TFTP stand' => ['BOOT_ORDER=0xf71', true],
            'restart before Ethernet' => ['BOOT_ORDER=0x2F1', true],
            'stop before Ethernet' => ['BOOT_ORDER=0x2E1', true],
            'USB device mode waits forever' => ['BOOT_ORDER=0x231', true],
            'waiting for a card change on eMMC' => ['BOOT_ORDER=0x201', true],
            'later assignment removes Ethernet' => ["BOOT_ORDER=0xf21\nBOOT_ORDER=0xf41", true],
            'later assignment restores Ethernet' => ["BOOT_ORDER=0xf41\nBOOT_ORDER=0xf21", false],
            'malformed order replaces an earlier one' => ["BOOT_ORDER=0xf21\nBOOT_ORDER=no2", true],
            'inactive block cannot add Ethernet' => ["[none]\nBOOT_ORDER=0xf21", true],
            'unrelated model cannot remove Ethernet' => ["BOOT_ORDER=0xf21\n[pi5]\nBOOT_ORDER=0xf41", false],
            'board-type and model cover both supported boards' => ["[board-type=0x11]\nBOOT_ORDER=0xf21\n[cm4]\nBOOT_ORDER=0xf12", false],
            'conditional alone cannot guarantee Ethernet' => ["[gpio4=1]\nBOOT_ORDER=0xf21", true],
            'model filter keeps earlier GPIO restriction' => ["[gpio4=1]\n[pi4]\nBOOT_ORDER=0xf21", true],
            'later value wins in the same conditional block' => ["BOOT_ORDER=0xf21\n[gpio4=1]\nBOOT_ORDER=0xf41\nBOOT_ORDER=0xf12", false],
            'GPIO filters replace each other' => ["BOOT_ORDER=0xf21\n[gpio2=0]\n[gpio4=1]\nBOOT_ORDER=0xf41\n[all]\n[gpio2=0]\nBOOT_ORDER=0xf21", true],
            'expression filters replace each other' => ["BOOT_ORDER=0xf21\n[partition=62]\n[bootvar0=1]\nBOOT_ORDER=0xf41\n[all]\n[partition=62]\nBOOT_ORDER=0xf21", true],
            'one target may lose Ethernet' => ["BOOT_ORDER=0xf21\n[cm4]\nBOOT_ORDER=0xf41", true],
            'later universal order applies to every board' => ["[gpio4=1]\nBOOT_ORDER=0xf41\n[all]\nBOOT_ORDER=0xf21", false],
        ];
    }

    public function test_activating_a_project_builds_the_eeprom_image_with_its_settings()
    {
        $project = $this->project();

        (new ProjectActivator)->activate($project);

        $this->assertSame((string) $project->id, Setting::find('active_project')->value);
        $image = file_get_contents(public_path('uploads/pieeprom.bin'));
        $this->assertSame("[all]\nBOOT_UART=0\nBOOT_ORDER=0xf21\n", EepromImage::getConfig($image));
        $this->assertSame(hash('sha256', $image), Setting::find('active_eeprom_sha256')->value);
    }

    public function test_activating_a_project_without_firmware_removes_the_eeprom_image()
    {
        (new ProjectActivator)->activate($this->project());
        $this->assertFileExists(public_path('uploads/pieeprom.bin'));

        (new ProjectActivator)->activate($this->project(['eeprom_firmware' => null, 'eeprom_settings' => null]));

        $this->assertFileDoesNotExist(public_path('uploads/pieeprom.bin'));
    }

    public function test_a_missing_firmware_file_is_reported_and_leaves_no_stale_image()
    {
        (new ProjectActivator)->activate($this->project());
        $project = $this->project(['eeprom_firmware' => 'default/pieeprom-2099-01-01.bin']);

        try {
            (new ProjectActivator)->activate($project);
            $this->fail('expected an exception about the missing firmware file');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('pieeprom-2099-01-01.bin', $e->getMessage());
        }

        $this->assertSame((string) $project->id, Setting::find('active_project')->value);
        $this->assertFileDoesNotExist(public_path('uploads/pieeprom.bin'));
    }

    public function test_only_images_from_the_firmware_store_are_accepted()
    {
        file_put_contents($this->dir.'/secret.txt', 'not a firmware');
        $project = $this->project(['eeprom_firmware' => '../'.basename($this->dir).'/secret.txt']);

        try {
            (new ProjectActivator)->activate($project);
            $this->fail('a path outside the channel directories must be rejected');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('no longer available', $e->getMessage());
        }
        $this->assertFileDoesNotExist(public_path('uploads/pieeprom.bin'));
    }

    public function test_patching_the_active_project_through_the_api_rebuilds_the_eeprom_image()
    {
        $project = $this->project();
        (new ProjectActivator)->activate($project);
        $before = Setting::find('active_eeprom_sha256')->value;
        Sanctum::actingAs(User::factory()->create(), ['update']);

        $this->patchJson("/api/projects/{$project->id}", ['eeprom_settings' => "[all]\nBOOT_UART=1\n"])->assertOk();

        $image = file_get_contents(public_path('uploads/pieeprom.bin'));
        $this->assertSame("[all]\nBOOT_UART=1\n", EepromImage::getConfig($image));
        $this->assertNotSame($before, Setting::find('active_eeprom_sha256')->value);
    }

    public function test_patching_an_inactive_project_through_the_api_leaves_the_eeprom_image_alone()
    {
        $active = $this->project();
        (new ProjectActivator)->activate($active);
        $other = $this->project(['name' => 'other']);
        Sanctum::actingAs(User::factory()->create(), ['update']);

        $this->patchJson("/api/projects/{$other->id}", ['eeprom_settings' => "[all]\nBOOT_UART=1\n"])->assertOk();

        $this->assertSame("[all]\nBOOT_UART=0\nBOOT_ORDER=0xf21\n", EepromImage::getConfig(file_get_contents(public_path('uploads/pieeprom.bin'))));
    }

    public function test_eeprom_image_config_roundtrip_and_corruption_detection()
    {
        $image = self::eepromImage("[all]\nA=1\n");
        $this->assertSame("[all]\nA=1\n", EepromImage::getConfig($image));

        $this->assertTrue(EepromImage::setConfig($image, "[all]\nB=2\nC=3\n"));
        $this->assertSame("[all]\nB=2\nC=3\n", EepromImage::getConfig($image));
        $this->assertSame(16384, strlen($image));

        $garbage = str_repeat("\x00", 4096);
        $this->assertFalse(EepromImage::getConfig($garbage));
        $this->assertFalse(EepromImage::setConfig($garbage, "x"));
    }
}
