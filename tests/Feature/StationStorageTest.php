<?php
namespace Tests\Feature;

use App\Http\Livewire\StationStorage;
use App\Models\Image;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class StationStorageTest extends TestCase
{
    use RefreshDatabase;
    private array $files = [];
    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
        $this->withSession(['auth.password_confirmed_at'=>time()]);
    }
    protected function tearDown(): void
    {
        foreach ($this->files as $file) @unlink($file);
        parent::tearDown();
    }
    private function image(string $name): Image
    {
        $image = new Image;
        $image->filename=$name; $image->filename_extension='gz';
        $image->filename_on_server='storage-'.bin2hex(random_bytes(8)).'.gz';
        $image->sha256=hash('sha256','fixture');
        $image->uncompressed_sha256=hash('sha256','disk');
        $image->save();
        file_put_contents($image->imagepath(),'fixture'); $this->files[]=$image->imagepath();
        return $image;
    }
    public function test_preview_is_read_only_and_confirm_does_not_include_newly_unused_images(): void
    {
        $old=$this->image('old.img.gz');
        $page=Livewire::test(StationStorage::class)->call('previewCleanup')->assertSee('old.img.gz');
        $new=$this->image('new.img.gz');
        $this->assertFileExists($old->imagepath());
        $page->assertSet('selected', [])->set('selected', [$old->id])->call('clean');
        $this->assertDatabaseMissing('images',['id'=>$old->id]);
        $this->assertFileExists($new->imagepath());
    }
    public function test_image_claimed_after_preview_is_skipped(): void
    {
        $image=$this->image('claimed.img.gz');
        $page=Livewire::test(StationStorage::class)->call('previewCleanup');
        Project::create(['name'=>'new project','device'=>'cm4','storage'=>'/dev/mmcblk0','image_id'=>$image->id,'label_moment'=>'never']);
        $page->set('selected', [$image->id])->call('clean')->assertSee('protected');
        $this->assertFileExists($image->imagepath());
    }
    public function test_only_surplus_copy_is_selected_and_unreviewed_ids_are_ignored(): void
    {
        $copy = $this->image('copy.gz');
        $keep = $this->image('original.gz');
        $other = $this->image('other.gz');
        $other->sha256 = str_repeat('b', 64);
        $other->save();
        Project::create(['name'=>'current', 'device'=>'cm4', 'storage'=>'/dev/mmcblk0',
            'image_id'=>$keep->id, 'label_moment'=>'never']);
        Livewire::test(StationStorage::class)->call('previewCleanup')
            ->assertSet('selected', [$copy->id])->assertSee('Copy of #'.$keep->id)
            ->set('selected', [$copy->id, $keep->id, 999])->call('clean');
        $this->assertFileExists($keep->imagepath());
        $this->assertFileExists($other->imagepath());
        $this->assertFileDoesNotExist($copy->imagepath());
    }

    public function test_stale_digest_on_either_file_keeps_both_and_pending_uploads_stay_out_of_cleanup(): void
    {
        $original = $this->image('original.gz');
        $copy = $this->image('copy.gz');
        $pending = $this->image('pending.gz');
        $pending->uncompressed_sha256 = null;
        $pending->save();
        foreach ([$original, $copy] as $damaged) {
            file_put_contents($damaged->imagepath(), 'damaged');
            Livewire::test(StationStorage::class)->call('previewCleanup')
                ->assertDontSee('pending.gz')->assertSet('selected', [$copy->id])
                ->call('clean')->assertSee('protected');
            $this->assertFileExists($original->imagepath());
            $this->assertFileExists($copy->imagepath());
            file_put_contents($damaged->imagepath(), 'fixture');
        }
    }

    public function test_losing_the_original_does_not_remove_the_last_copy(): void
    {
        $original = $this->image('original.gz');
        $copy = $this->image('copy.gz');
        $page = Livewire::test(StationStorage::class)->call('previewCleanup')->assertSet('selected', [$copy->id]);
        unlink($original->imagepath());
        $page->call('clean')->assertSee('protected');
        $this->assertFileExists($copy->imagepath());
    }

    public function test_explicit_delete_can_retire_library_entry_while_rollback_keeps_the_file(): void
    {
        $image = $this->image('retired.gz');
        $pin = $image->imagepath().'.linked';
        $this->files[] = $pin;
        link($image->imagepath(), $pin);
        Livewire::test(StationStorage::class)->call('previewCleanup')->assertSet('preview', []);
        app(\App\Services\ImageRemoval::class)->remove($image->id);
        $this->assertFileDoesNotExist($image->imagepath());
        $this->assertSame('fixture', file_get_contents($pin));
    }

    public function test_another_file_of_the_same_length_at_the_original_path_invalidates_the_review(): void
    {
        $original = $this->image('original.gz');
        $copy = $this->image('copy.gz');
        $page = Livewire::test(StationStorage::class)->call('previewCleanup');
        $other = $this->image('other.gz');
        rename($other->imagepath(), $original->imagepath());
        $page->call('clean')->assertSee('protected');
        $this->assertFileExists($copy->imagepath());
    }

    public function test_pins_protect_an_image_and_its_pieces_even_after_review(): void
    {
        $image = $this->image('active.gz');
        $page = Livewire::test(StationStorage::class)->call('previewCleanup');
        $pin = $image->imagepath().'.linked';
        $this->files[] = $pin;
        link($image->imagepath(), $pin);
        $page->set('selected', [$image->id])->call('clean')->assertSee('protected');
        $this->assertFileExists($image->imagepath());
        unlink($pin);
        $page->call('previewCleanup')->assertSee('active.gz');
    }

    public function test_cleanup_requires_password_confirmation_and_a_server_preview(): void
    {
        $image=$this->image('protected.img.gz');
        Livewire::test(StationStorage::class)->call('clean')->assertForbidden();
        $this->withSession(['auth.password_confirmed_at'=>1]);
        Livewire::test(StationStorage::class)->call('previewCleanup')->call('clean')->assertForbidden();
        $this->assertFileExists($image->imagepath());
    }

    public function test_measurements_load_only_on_request_and_unknown_is_not_zero(): void
    {
        $control = new class extends \App\Services\StationStorage {
            public int $calls = 0;
            public function status(bool $refresh = false): array {
                $this->calls++;
                return ['schema'=>1, 'measured_at'=>time(), 'filesystem'=>['free'=>2000000000,'total'=>32000000000,'used'=>30000000000],
                    'categories'=>array_fill_keys(array_keys(self::CATEGORIES), ['bytes'=>null,'state'=>'unknown']),
                    'snapshot'=>app(\App\Services\StationUpdates::class)->spaceEstimate()];
            }
        };
        $this->app->instance(\App\Services\StationStorage::class, $control);
        $broker = new class extends \App\Services\StationUpdatesControl {
            public array $calls = [];
            public function request(array $request): array {
                $this->calls[] = $request;
                if (count($this->calls) > 1) throw new \RuntimeException('Maintenance in progress.');
                return ['sufficient'=>false, 'volumes'=>[
                    ['location'=>'/recovery','required'=>536870912,'free'=>268435456,'reclaimable'=>268435456,'shortfall'=>0],
                    ['location'=>'/tmp','required'=>134217728,'free'=>67108864,'reclaimable'=>0,'shortfall'=>67108864],
                ]];
            }
        };
        $this->app->instance(\App\Services\StationUpdatesControl::class, $broker);
        $page = Livewire::test(StationStorage::class);
        $this->assertSame(0, $control->calls);
        $page->call('refreshStatus')->assertSee('Unknown')->assertSee('Check space')
            ->assertSee('/recovery')->assertSee('512.0 MiB')->assertSee('Potential release')
            ->assertSee('/tmp')->assertSee('128.0 MiB')->assertSee('Shortfall')->assertSee('64.0 MiB');
        $this->assertSame(1, $control->calls);
        $this->assertSame([['action'=>'space','component'=>'application']], $broker->calls);
        $page->call('refreshStatus', true)->assertSee('Maintenance in progress.')->assertSee('Image library')
            ->assertDontSee('Space available')->assertDontSee('512.0 MiB');
    }

    public function test_a_retried_download_is_protected_from_an_old_cleanup_preview(): void
    {
        $image=$this->image('retry.img.gz');
        $image->download_state='failed'; $image->save();
        $page=Livewire::test(StationStorage::class)->call('previewCleanup');
        $image->download_state='queued'; $image->save();
        $page->set('selected', [$image->id])->call('clean')->assertSee('protected');
        $this->assertFileExists($image->imagepath());
        $this->assertDatabaseHas('images',['id'=>$image->id,'download_state'=>'queued']);
    }
}
