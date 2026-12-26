<?php

namespace Tests\Feature;

use App\Http\Livewire\ImageSources;
use App\Jobs\ComputeSHA256;
use App\Jobs\DownloadImage;
use App\Models\Image;
use App\Models\User;
use App\Services\ImageSpace;
use App\Services\S3ImageCatalog;
use App\Support\ImageSourceException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class S3ImageCatalogTest extends TestCase
{
    use RefreshDatabase;

    private $profile;
    private $key;
    private $entry;
    private $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
        Queue::fake();
        $this->app->instance(ImageSpace::class, new ImageSpace(fn () => 100000000000));
        $this->profile = tempnam(sys_get_temp_dir(), 's3-test-');
        config(['cmprovision.image_catalog' => $this->profile]);
        $keys = sodium_crypto_sign_keypair();
        $this->key = sodium_crypto_sign_secretkey($keys);
        file_put_contents($this->profile, json_encode([
            'endpoint' => 'https://store.example.org:9443', 'region' => 'garage',
            'bucket' => 'images', 'prefix' => 'lab/os', 'access_key' => 'test-reader',
            'secret_key' => 'test-only-secret', 'public_key' => base64_encode(sodium_crypto_sign_publickey($keys)),
        ]));
        $this->store = new class extends S3ImageCatalog {
            public $index;
            public $data;
            public $requests = [];
            public $redirectTo;

            protected function hop(array $checked, array $headers, ?callable $sink, ?float $deadline): array
            {
                $this->requests[] = [$checked['url'], $headers];
                if ($this->redirectTo) {
                    return ['status' => 302, 'headers' => ['location' => $this->redirectTo]];
                }
                $text = str_ends_with($checked['url'], '/catalog.json');
                $offset = $text ? 0 : (int) substr($headers[0], strlen('Range: bytes='));
                $head = $text ? ['status' => 200, 'headers' => []] : ['status' => 206,
                    'headers' => ['content-range' => 'bytes '.$offset.'-'.(strlen($this->data) - 1).'/'.strlen($this->data)]];
                $sink($text ? $this->index : substr($this->data, $offset), $head);

                return $head + ['errno' => 0, 'flag' => null];
            }
        };
        $this->app->instance(S3ImageCatalog::class, $this->store);
        $this->store->data = gzencode(str_repeat('image', 4096));
        $this->entry = ['filename' => 'sample.img.gz', 'version' => '1.2', 'size' => strlen($this->store->data),
            'sha256' => hash('sha256', $this->store->data)];
        $this->publish([$this->entry]);
    }

    protected function tearDown(): void
    {
        foreach (Image::all() as $image) {
            @unlink($image->imagepath());
            @unlink($image->imagepath().'.part');
        }
        @unlink($this->profile);
        parent::tearDown();
    }

    private function publish(array $entries): void
    {
        $payload = json_encode(['schema' => 1, 'images' => $entries]);
        $this->store->index = json_encode(['payload' => base64_encode($payload),
            'signature' => base64_encode(sodium_crypto_sign_detached($payload, $this->key))]);
    }

    public function test_private_catalog_resumes_and_checks_the_file_without_assigning_it_to_a_project(): void
    {
        $view = Livewire::test(ImageSources::class)->assertSee('S3 catalog');
        $this->assertEmpty($this->store->requests);
        $view->set('tab', 's3')->assertSee('sample.img.gz')->assertSee('1.2')
            ->assertDontSee('test-only-secret')->assertDontSee('store.example.org')
            ->call('fetchS3', 0)->assertDispatched('image-sources-closed');
        $image = Image::sole();
        $this->assertSame('s3', $image->source_type);
        $this->assertSame($this->entry['sha256'], $image->expected_sha256);
        $this->assertStringNotContainsString('test-reader', $image->source.$image->download_url);
        $this->assertStringContainsString('1.2', $image->sourceLabel());
        $this->assertSame('sample.img.gz · S3 catalog 1.2', $image->projectLabel());
        $this->assertFalse($image->isReady());
        $this->assertNull($image->checksumLabel());
        Queue::assertPushed(DownloadImage::class);
        file_put_contents($image->imagepath().'.part', substr($this->store->data, 0, 7));
        $this->app->call([new DownloadImage($image), 'handle']);
        $this->assertSame(['https://store.example.org:9443/images/lab/os/objects/'.$this->entry['sha256'],
            ['Range: bytes=7-']], end($this->store->requests));
        Queue::assertPushed(ComputeSHA256::class);
        $this->assertNull($image->refresh()->checksumLabel());
        (new ComputeSHA256($image->refresh()))->handle();
        $this->assertTrue($image->refresh()->isReady());
        $this->assertSame(hash('sha256', gzdecode($this->store->data)), $image->uncompressed_sha256);
        $this->assertSame('verified against the signed S3 catalog', $image->checksumLabel());
        $this->assertDatabaseCount('projects', 0);
        Livewire::test(ImageSources::class)->set('tab', 's3')->assertSee('On station')->call('fetchS3', 0);
        $this->assertDatabaseCount('images', 1);

        file_put_contents($image->imagepath(), 'truncated');
        clearstatcache();
        $this->assertSame([], $this->store->installed([$this->entry]));
        unlink($image->imagepath());
        Livewire::test(ImageSources::class)->set('tab', 's3')->assertDontSee('On station')
            ->call('fetchS3', 0)->assertDispatched('image-sources-closed');
        $this->assertDatabaseCount('images', 2);
    }

    public function test_catalog_reuses_a_verified_local_image_without_changing_provenance(): void
    {
        $image = new Image;
        $image->filename = 'other.img.gz';
        $image->filename_extension = 'gz';
        $image->filename_on_server = bin2hex(random_bytes(20)).'.gz';
        $image->source_type = 'github';
        $image->sha256 = $this->entry['sha256'];
        $image->uncompressed_sha256 = hash('sha256', gzdecode($this->store->data));
        $image->uncompressed_size = strlen(gzdecode($this->store->data));
        $image->save();
        file_put_contents($image->imagepath(), $this->store->data);
        Livewire::test(ImageSources::class)->set('tab', 's3')->assertSee('On station')->call('fetchS3', 0);
        $this->assertSame('github', Image::sole()->source_type);
        Queue::assertNothingPushed();
        $image->source_type = null;
        $image->save();
        $this->assertSame([$image->sha256], $this->store->installed([$this->entry]));
        file_put_contents($image->imagepath(), str_repeat('!', strlen($this->store->data)));
        Livewire::test(ImageSources::class)->set('tab', 's3')->assertSee('On station')
            ->call('fetchS3', 0)->assertDispatched('image-sources-closed');
        $this->assertDatabaseCount('images', 2);
        file_put_contents($image->imagepath(), 'short');
        $this->assertSame([], $this->store->installed([$this->entry]));
    }

    public function test_retry_rechecks_current_bytes_instead_of_trusting_a_previous_worker(): void
    {
        Livewire::test(ImageSources::class)->set('tab', 's3')->call('fetchS3', 0);
        $image = Image::sole();
        $image->download_state = 'failed';
        $image->sha256 = $image->expected_sha256;
        $image->uncompressed_sha256 = str_repeat('b', 64);
        $image->save();
        file_put_contents($image->imagepath(), gzencode('replacement'));
        app(\App\Services\ImageDownloads::class)->retry($image);
        (new ComputeSHA256($image->refresh()))->handle();
        $this->assertSame('failed', $image->refresh()->download_state);
        $this->assertFileDoesNotExist($image->imagepath());
    }

    public function test_changed_bytes_fail_verification_before_use(): void
    {
        Livewire::test(ImageSources::class)->set('tab', 's3')->call('fetchS3', 0);
        $this->store->data[3] = 'X';
        $image = Image::sole();
        $this->app->call([new DownloadImage($image), 'handle']);
        (new ComputeSHA256($image->refresh()))->handle();
        $this->assertSame('failed', $image->refresh()->download_state);
        $this->assertNull($image->checksumLabel());
        $this->assertFileDoesNotExist($image->imagepath());
        $this->assertFalse($image->isReady());
    }

    public function test_unverified_opt_in_cannot_bypass_a_revoked_or_tampered_entry(): void
    {
        $view = Livewire::test(ImageSources::class)->set('unverified', true)->set('tab', 's3');
        $this->publish([]);
        $view->call('fetchS3', 0)->assertNotSet('error', null);
        $this->key = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        $this->publish([$this->entry]);
        $view->call('loadS3')->assertSet('s3Images', [])->assertSee('signature');
        Queue::assertNothingPushed();
    }

    public function test_malformed_or_ambiguous_entries_are_rejected_even_when_signed(): void
    {
        foreach ([['size' => 0], ['sha256' => 'bad'], ['filename' => '../image.gz'], ['version' => ''],
            ['url' => 'https://other.example.org/file.gz']] as $invalid) {
            $this->publish([$invalid + $this->entry]);
            Livewire::test(ImageSources::class)->set('tab', 's3')->assertSet('s3Images', [])->assertNotSet('error', null);
        }
        $this->publish([$this->entry, $this->entry]);
        Livewire::test(ImageSources::class)->set('tab', 's3')->assertSet('s3Images', [])->assertNotSet('error', null);
    }

    public function test_a_missing_profile_hides_s3_and_does_not_fall_back_to_backup_credentials(): void
    {
        unlink($this->profile);
        Livewire::test(ImageSources::class)->assertDontSee('S3 catalog')->call('loadS3')->assertNotSet('error', null);
        $this->assertEmpty($this->store->requests);
    }

    public function test_an_arbitrary_url_cannot_receive_s3_credentials(): void
    {
        $this->expectException(ImageSourceException::class);
        $this->store->text('https://other.example.org/catalog.json');
    }

    public function test_no_redirect_or_plain_http_and_no_shared_profile_secrets(): void
    {
        $this->store->redirectTo = 'https://other.example.org/';
        Livewire::test(ImageSources::class)->set('tab', 's3')->assertSee('redirects are disabled');
        $this->assertCount(1, $this->store->requests);
        $this->store->redirectTo = null;
        chmod($this->profile, 0644);
        clearstatcache();
        Livewire::test(ImageSources::class)->set('tab', 's3')->assertSee('read permissions');
        chmod($this->profile, 0600);
        $original = file_get_contents($this->profile);
        foreach (['http://store.example.org', 'https://other.example.org/../store', 'https://user@store.example.org'] as $url) {
            $profile = json_decode($original, true);
            $profile['endpoint'] = $url;
            file_put_contents($this->profile, json_encode($profile));
            Livewire::test(ImageSources::class)->set('tab', 's3')->assertSee('read permissions')->assertDontSee('test-only-secret');
        }
        $this->assertCount(1, $this->store->requests);
    }

    public function test_the_catalog_cannot_override_the_image_size_limit_or_queue_the_same_object_twice(): void
    {
        config(['cmprovision.image_download_max_gb' => 1]);
        $this->publish([['size' => 1000000001] + $this->entry]);
        Livewire::test(ImageSources::class)->set('tab', 's3')->call('fetchS3', 0)->assertSee('1 GB limit');
        Queue::assertNothingPushed();
        $this->publish([$this->entry]);
        Livewire::test(ImageSources::class)->set('tab', 's3')->call('fetchS3', 0);
        Livewire::test(ImageSources::class)->set('tab', 's3')->call('fetchS3', 0)->assertSee('already being fetched');
        Queue::assertPushed(DownloadImage::class, 1);
    }
}
