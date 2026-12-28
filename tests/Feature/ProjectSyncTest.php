<?php

namespace Tests\Feature;

use App\Http\Livewire\ConfigurationTransfer;
use App\Http\Livewire\ProjectSync;
use App\Models\ConfigurationTransferOperation as Operation;
use App\Models\Image;
use App\Models\Project;
use App\Models\Script;
use App\Models\Setting;
use App\Models\User;
use App\Services\Configuration\ProjectAuthority;
use App\Services\Configuration\ProjectExchange;
use App\Services\Configuration\SyncTransport;
use App\Services\Configuration\TransferCatalog;
use App\Services\Configuration\TransferImporter;
use App\Services\Configuration\TransferWorkspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Support\MemorySyncTransport;
use Tests\Support\TestCertificates;
use Tests\TestCase;

class ProjectSyncTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;
    private User $user;
    private TransferWorkspace $work;
    private Project $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/cmp-sync-'.bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
        $this->work = new TransferWorkspace($this->dir.'/operations');
        $this->app->instance(TransferWorkspace::class, $this->work);
        $this->user = User::factory()->create();
        $this->source = Project::create(['name' => 'Lab sensor', 'device' => 'cm4', 'storage' => '/dev/mmcblk0',
            'label_moment' => 'never', 'verify' => true, 'os_check' => true, 'split_image' => true,
            'reprovision' => false, 'mark_boots' => 5]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function manifest(): array
    {
        $manifest = app(TransferCatalog::class)->export(['projects' => [$this->source->id]], false);
        return app(ProjectAuthority::class)->sign($this->source->id, $manifest);
    }

    public function test_a_receiver_can_publish_back_unless_the_original_signer_is_pinned(): void
    {
        $authority = app(ProjectAuthority::class);
        $manifest = $this->manifest();
        $first = $authority->key();
        $this->assertSame($first, $manifest['sync']['sender']);
        $this->assertSame($manifest, app(TransferCatalog::class)->validate($manifest));
        Setting::destroy('project_sync_identity');
        $this->assertNotSame($first, $authority->key());
        $this->assertSame($manifest['sync']['id'], $this->manifest()['sync']['id']);
        $authority->setMaster($this->source->id, $first);
        $this->expectExceptionMessage('Only the designated master');
        $this->manifest();
    }

    public function test_manifest_tampering_is_rejected_before_review(): void
    {
        $manifest = $this->manifest();
        $manifest['objects'][0]['data']['name'] = 'Changed';
        $this->expectExceptionMessage('signature');
        app(TransferCatalog::class)->validate($manifest);
    }

    public function test_file_round_trip_updates_the_linked_project_and_leaves_local_settings_alone(): void
    {
        $exchange = app(ProjectExchange::class);
        $sender = app(ProjectAuthority::class)->key();
        $password = 'example-transfer-only';
        $export = $exchange->publish($this->user->id, 'browser', $this->source->id, 'file', $password);
        $export->refresh();
        $this->assertSame('ready', $export->status);
        $path = $this->work->path($export, $export->result['member']);
        $this->assertStringNotContainsString('Lab sensor', file_get_contents($path));
        $this->source->delete();
        Setting::destroy('project_sync_identity');
        Setting::updateOrCreate(['key' => 'marker'], ['value' => 'receiver']);
        $import = app(\App\Services\Configuration\TransferRequests::class)->file($this->user->id, 'browser', $path, $password, true)->fresh();
        $preview = $import->options['public_preview'];
        $this->assertSame($sender, $preview['sync']['sender']);
        app(TransferImporter::class)->apply($import, $preview['fingerprint']);
        $local = Project::sole();
        $this->assertSame('receiver', Setting::find('marker')->value);
        $this->assertNotSame($local->id, Project::getActiveId());
        $this->assertSame($sender, DB::table('project_sync_links')->where('project_id', $local->id)->value('last_sender'));
        $local->update(['verify' => false]);
        $again = app(\App\Services\Configuration\TransferRequests::class)->file($this->user->id, 'browser', $path, $password)->fresh();
        $second = $again->options['public_preview'];
        $this->assertSame('replace', $second['objects'][0]['action']);
        $this->assertContains('verify', $second['objects'][0]['differences']);
        app(TransferImporter::class)->apply($again, $second['fingerprint']);
        $this->assertTrue($local->fresh()->verify);
        $this->assertSame(1, Project::count());
    }

    public function test_direct_https_serves_only_authenticated_encrypted_members_and_stops_on_policy_change(): void
    {
        $exchange = app(ProjectExchange::class);
        $op = $exchange->publish($this->user->id, 'browser', $this->source->id, 'https', null)->fresh();
        $code = $exchange->invitation($op);
        [$base, $secret] = explode('#', $code);
        $this->assertSame('https', app(SyncTransport::class)->parse($code)['sync']);
        $this->assertStringNotContainsString($secret, $op->getRawOriginal('options').json_encode($op->result));
        $headers = ['Authorization' => 'Bearer '.hash('sha256', $secret)];
        $this->get($base.'/manifest')->assertNotFound();
        $this->get($base.'/manifest', ['Authorization' => 'Bearer '.$secret])->assertNotFound();
        $this->get($base.'/operation.lock', $headers)->assertNotFound();
        $this->get($base.'/manifest', $headers)->assertOk()->assertHeader('Content-Type', 'application/octet-stream');
        $stale = str_repeat('b', 64).'-0';
        file_put_contents($this->work->path($op, $stale), 'previous attempt');
        $this->get($base.'/'.$stale, $headers)->assertNotFound();
        $this->assertStringNotContainsString('Lab sensor', file_get_contents($this->work->path($op, 'manifest')));
        app(ProjectAuthority::class)->setMaster($this->source->id, bin2hex(random_bytes(32)));
        $this->get($base.'/manifest', $headers)->assertNotFound();
        app(ProjectAuthority::class)->setMaster($this->source->id, null);
        $this->get($base.'/manifest', $headers)->assertNotFound();
    }

    public function test_s3_reuses_only_intact_parts_in_the_same_bucket_and_resumes_a_failed_publication(): void
    {
        $this->app->instance(SyncTransport::class, $store = new MemorySyncTransport());
        $exchange = app(ProjectExchange::class);
        $publish = fn () => $exchange->publish($this->user->id, 'sender', $this->source->id, 's3', null)->fresh();
        $path = public_path('uploads/sync-'.bin2hex(random_bytes(6)).'.gz');
        try {
            $raw = random_bytes(4300000);
            $size = file_put_contents($path, gzencode($raw, 1));
            $sha = hash_file('sha256', $path);
            $image = Image::forceCreate(['filename' => 'sample.img.gz', 'filename_on_server' => basename($path),
                'filename_extension' => 'gz', 'sha256' => $sha, 'uncompressed_sha256' => hash('sha256', $raw),
                'uncompressed_size' => strlen($raw)]);
            $this->source->update(['image_id' => $image->id]);
            $store->failPut = $sha.'-1';
            try {
                $publish();
                $this->fail('The second upload should fail.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('Interrupted upload', $error->getMessage());
            }
            $first = Operation::where('status', 'failed')->sole();
            $this->assertCount(1, $store->records);
            $exchange->retry($first);
            $first->refresh();
            $this->assertSame([$sha.'-0', $sha.'-1', 'manifest'], $store->writes);
            $this->assertSame(4194304, $first->result['reused_bytes']);
            $parts = array_keys($store->records);
            $this->source->update(['name' => 'Second revision']);
            $store->writes = [];
            $second = $publish();
            $this->assertSame(['manifest'], $store->writes);
            $this->assertSame(0, $second->result['uploaded_bytes']);
            $this->assertSame($size, $second->result['reused_bytes']);
            $this->assertNotSame($first->options['key'], $second->options['key']);
            $this->assertCount(3, $store->records);
            $this->assertFalse($second->result['rotation_pending']);
            $this->assertSame([], $store->reads);
            $store->writes = [];
            unset($store->records[$parts[1]]);
            $third = $publish();
            $this->assertSame([$sha.'-1', 'manifest'], $store->writes);
            $this->assertSame($size - 4194304, $third->result['uploaded_bytes']);
            $store->records[$parts[0]][0] = ~$store->records[$parts[0]][0];
            $store->writes = [];
            $this->assertSame(4194304, $publish()->result['uploaded_bytes']);
            $this->assertSame([$sha.'-0', 'manifest'], $store->writes);
            $store->bucket = 'other-bucket';
            $this->assertSame($size, $publish()->result['uploaded_bytes']);
            $this->assertCount(2, DB::table('project_sync_blobs')->get());
        } finally {
            if (is_file($path)) unlink($path);
        }
    }

    public function test_network_download_resumes_at_verified_chunk_and_skips_an_identical_image(): void
    {
        $this->app->instance(SyncTransport::class, $store = new MemorySyncTransport());
        $exchange = app(ProjectExchange::class);
        $path = public_path('uploads/sync-'.bin2hex(random_bytes(6)).'.gz');
        $paths = [$path];
        try {
            $raw = random_bytes(4300000);
            file_put_contents($path, gzencode($raw, 1));
            $sha = hash_file('sha256', $path);
            $image = Image::forceCreate(['filename' => 'sample.img.gz', 'filename_on_server' => basename($path),
                'filename_extension' => 'gz', 'sha256' => $sha, 'uncompressed_sha256' => hash('sha256', $raw),
                'uncompressed_size' => strlen($raw)]);
            $this->source->update(['image_id' => $image->id]);
            $op = $exchange->publish($this->user->id, 'browser', $this->source->id, 's3', null)->fresh();
            $code = $exchange->invitation($op);
            $this->assertCount(3, $store->records);
            $this->assertStringEndsWith('/manifest', array_key_last($store->records));
            $this->assertStringNotContainsString('Lab sensor', $store->records[$op->options['slot'].'/manifest']);
            DB::table('project_sync_blobs')->delete(); // Receiving station has no local blob references.
            $this->source->delete();
            $image->delete();
            Setting::destroy('project_sync_identity');
            $store->interrupt = $sha.'-1';
            try {
                $exchange->receive($this->user->id, 'receiver', $code);
                $this->fail('The second part should not complete.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('Simulated interruption', $error->getMessage());
            }
            $import = Operation::where('direction', 'import')->sole();
            $this->assertSame('failed', $import->status);
            $this->assertSame(4194304, filesize($this->work->path($import, 'part-'.$sha.'.gz')));
            $exchange->retry($import);
            $import->refresh();
            $this->assertSame(['manifest', $sha.'-0', $sha.'-1', 'manifest', $sha.'-1'], $store->reads);
            $this->assertSame('previewed', $import->status);
            $this->assertSame(0, Project::count());
            $this->assertSame(0, DB::table('project_sync_blobs')->count());
            $key = $import->options['s3_cache']['blobs'][$sha]['key'];
            $this->assertNotSame($op->options['key'], $key);
            $this->assertStringNotContainsString($key, $import->getRawOriginal('options').json_encode($import->options['public_preview'])
                .file_get_contents($this->work->path($import, 'manifest.json')));
            app(TransferImporter::class)->apply($import, $import->options['public_preview']['fingerprint']);
            $this->assertSame(1, DB::table('project_sync_blobs')->count());
            $this->assertStringNotContainsString($key, DB::table('project_sync_blobs')->value('descriptor'));
            $store->writes = [];
            $back = $exchange->publish($this->user->id, 'receiver', Project::sole()->id, 's3', null)->fresh();
            $this->assertSame(0, $back->result['uploaded_bytes']);
            $this->assertSame(['manifest'], $store->writes);
            $paths[] = Image::sole()->imagepath();
            $this->assertSame($sha, hash_file('sha256', $paths[1]));
            $this->assertFileDoesNotExist($this->work->path($import, 'part-'.$sha.'.gz'));
            $store->reads = [];
            $same = $exchange->receive($this->user->id, 'receiver', $code)->fresh();
            $this->assertSame(['manifest'], $store->reads);
            $this->assertTrue($same->options['public_preview']['projects_match']);
            $this->assertFalse($same->options['public_preview']['can_apply']);
        } finally {
            foreach ($paths as $file) if (is_file($file)) unlink($file);
        }
    }

    public function test_an_unsigned_file_index_is_rejected_even_with_a_valid_publication_code(): void
    {
        $this->app->instance(SyncTransport::class, $store = new MemorySyncTransport());
        $exchange = app(ProjectExchange::class);
        $op = $exchange->publish($this->user->id, 'sender', $this->source->id, 's3', null)->fresh();
        $manifest = $this->manifest();
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $store->records[$op->options['slot'].'/manifest'] = $nonce.sodium_crypto_secretbox(
            json_encode(['manifest' => $manifest, 'blobs' => ['extra' => ['key' => bin2hex(random_bytes(32))]]]),
            $nonce, hex2bin($op->options['key']));
        $this->expectExceptionMessage('Invalid signed S3 file index.');
        $exchange->receive($this->user->id, 'receiver', $exchange->invitation($op));
    }

    public function test_old_s3_publications_with_one_private_key_for_the_whole_project_still_download(): void
    {
        $this->app->instance(SyncTransport::class, $store = new MemorySyncTransport());
        $exchange = app(ProjectExchange::class);
        $path = public_path('uploads/sync-'.bin2hex(random_bytes(6)).'.gz');
        try {
            $raw = random_bytes(1024);
            $size = file_put_contents($path, gzencode($raw, 1));
            $sha = hash_file('sha256', $path);
            $image = Image::forceCreate(['filename' => 'sample.img.gz', 'filename_on_server' => basename($path),
                'filename_extension' => 'gz', 'sha256' => $sha, 'uncompressed_sha256' => hash('sha256', $raw),
                'uncompressed_size' => strlen($raw)]);
            $this->source->update(['image_id' => $image->id]);
            // Direct HTTPS still produces the original independently sealed members.
            $original = $exchange->publish($this->user->id, 'sender', $this->source->id, 'https', null)->fresh();
            foreach (['manifest', $sha.'-0'] as $member) {
                $store->records[$original->id.'/'.$member] = file_get_contents($this->work->path($original, $member));
            }
            $this->source->delete();
            $image->delete();
            $import = $exchange->receive($this->user->id, 'receiver',
                's3://project-sync/'.$original->id.'#'.$original->options['key'])->fresh();
            $this->assertSame('previewed', $import->status);
            $this->assertSame($size, $import->progress_bytes);
            $this->assertSame(['manifest', $sha.'-0'], $store->reads);
            $this->assertArrayNotHasKey('s3_cache', $import->options);
        } finally {
            if (is_file($path)) unlink($path);
        }
    }

    public function test_rotation_keeps_each_publisher_and_project_and_collects_only_the_final_reference(): void
    {
        $this->app->instance(SyncTransport::class, $store = new MemorySyncTransport());
        $exchange = app(ProjectExchange::class);
        $publish = fn ($project) => $exchange->publish($this->user->id, 'sender', $project->id, 's3', null)->fresh();
        $path = public_path('uploads/sync-'.bin2hex(random_bytes(6)).'.gz');
        try {
            $raw = random_bytes(4300000);
            $size = file_put_contents($path, gzencode($raw, 1));
            $image = Image::forceCreate(['filename' => 'sample.img.gz', 'filename_on_server' => basename($path),
                'filename_extension' => 'gz', 'sha256' => hash_file('sha256', $path), 'uncompressed_sha256' => hash('sha256', $raw),
                'uncompressed_size' => strlen($raw)]);
            $this->source->update(['image_id' => $image->id]);
            $other = $this->source->replicate();
            $other->name = 'Another project';
            $other->save();
            $first = $publish($this->source);
            $old = $exchange->invitation($first);
            $second = $publish($other);
            $this->assertSame($size, $second->result['reused_bytes']);
            $this->assertNotSame($first->options['slot'], $second->options['slot']);
            $this->source->update(['image_id' => null]);
            $before = $store->records;
            $store->failPut = 'manifest';
            try {
                $publish($this->source);
                $this->fail('Manifest update should fail.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('Interrupted upload', $error->getMessage());
            }
            $this->assertSame($before, $store->records);
            $this->assertSame('previewed', $exchange->receive($this->user->id, 'reader', $old)->fresh()->status);
            $new = $publish($this->source);
            $this->assertSame(0, $new->result['removed_parts']);
            $this->assertSame($first->options['slot'], $new->options['slot']);
            $this->assertCount(4, $store->records);
            try {
                $exchange->receive($this->user->id, 'reader', $old);
                $this->fail('Old code cannot open a replacement.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('replaced', $error->getMessage());
            }

            // Same signed project ID, another publisher with the file keys.
            $identity = Setting::findOrFail('project_sync_identity')->value;
            Setting::destroy('project_sync_identity');
            $peer = $publish($other);
            $this->assertNotSame($second->options['slot'], $peer->options['slot']);
            $this->assertSame($size, $peer->result['reused_bytes']);
            $other->update(['image_id' => null]);
            $this->assertSame(0, $publish($other)->result['removed_parts']);
            $this->assertCount(5, $store->records);
            Setting::findOrFail('project_sync_identity')->update(['value' => $identity]);
            $reader = 'project-sync/v2/busy/read/'.str_repeat('f', 32);
            $store->markers[$reader] = true;
            $waiting = $publish($other);
            $this->assertTrue($waiting->result['rotation_pending']);
            $this->assertCount(5, $store->records);
            unset($store->markers[$reader]);
            $store->failDelete = true;
            $pending = $publish($other);
            $this->assertSame('ready', $pending->status);
            $this->assertTrue($pending->result['rotation_pending']);
            $this->assertCount(5, $store->records);
            $store->failDelete = false;
            $clean = $publish($other);
            $this->assertFalse($clean->result['rotation_pending']);
            $this->assertSame(2, $clean->result['removed_parts']);
            $this->assertCount(3, $store->records);
            $this->assertSame([], $store->markers);
            $this->assertArrayHasKey($peer->options['slot'].'/manifest', $store->records);
            $other->update(['image_id' => $image->id]);
            $publish($other);
            $other->update(['image_id' => null]);
            $store->delayDelete = true;
            $this->assertTrue($publish($other)->result['storage_blocked']);
            $this->assertNotNull($store->deferred);
            $this->source->update(['image_id' => $image->id]);
            try {
                $publish($this->source);
                $this->fail('A pending deletion cannot race a new reference.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('S3 guards', $error->getMessage());
            }
            unset($store->records[$store->deferred]);
            $this->assertCount(1, $store->listing([], 'project-sync/v2/sweep/'));
        } finally {
            if (is_file($path)) unlink($path);
        }
    }

    public function test_publication_stops_before_writing_during_a_sweep_or_duplicate_writer_and_rejects_another_slot(): void
    {
        $this->app->instance(SyncTransport::class, $store = new MemorySyncTransport());
        $exchange = app(ProjectExchange::class);
        $publish = fn () => $exchange->publish($this->user->id, 's', $this->source->id, 's3', null)->fresh();
        $op = $publish();
        $slot = $op->options['slot'];
        $before = $store->records;
        foreach (['sweep/', 'busy/'.$slot.'/'] as $prefix) {
            $path = 'project-sync/v2/'.$prefix.str_repeat('a', 32);
            $store->markers[$path] = true;
            try {
                $publish();
                $this->fail('Another operation must block the writer.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('Retry', $error->getMessage());
            }
            $this->assertSame($before, $store->records);
            $this->assertSame([$path], array_keys($store->markers));
            unset($store->markers[$path]);
        }
        $wrong = str_repeat('0', 64);
        $store->records[$wrong.'/manifest'] = $store->records[$slot.'/manifest'];
        $this->expectExceptionMessage('does not match the S3 publication');
        $exchange->receive($this->user->id, 'r', str_replace($slot, $wrong, $exchange->invitation($op)));
    }

    public function test_lost_commit_and_read_guard_responses_can_be_recovered_by_the_original_operation(): void
    {
        $this->app->instance(SyncTransport::class, $store = new MemorySyncTransport());
        $exchange = app(ProjectExchange::class);
        $publish = fn () => $exchange->publish($this->user->id, 'sender', $this->source->id, 's3', null)->fresh();
        $store->loseResponse = true;
        $first = $publish();
        $this->assertSame('ready', $first->status);
        $store->loseResponse = true;
        $store->interrupt = 'manifest';
        try {
            $publish();
            $this->fail('Confirmation failed.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('interruption', $error->getMessage());
        }
        $failed = Operation::where('status', 'failed')->sole();
        $this->source->update(['verify' => false]);
        $exchange->retry($failed);
        $this->assertSame(['manifest', 'manifest'], $store->writes);
        $this->assertSame('superseded', $first->fresh()->status);
        $this->assertNull($first->fresh()->options);
        $code = $exchange->invitation($failed->fresh());
        $store->denyReadRelease = true;
        try {
            $exchange->receive($this->user->id, 'r', $code);
            $this->fail('Cannot silently leave a read guard.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('delete access', $error->getMessage());
        }
        $read = Operation::where('status', 'failed')->sole();
        $store->denyReadRelease = false;
        $exchange->retry($read);
        $this->assertSame([], $store->markers);
        $this->assertContains('verify', $read->fresh()->options['public_preview']['objects'][0]['differences']);
    }

    public function test_a_late_manifest_put_fences_the_slot_until_reconciled_even_on_retry(): void
    {
        $this->app->instance(SyncTransport::class, $store = new MemorySyncTransport());
        $exchange = app(ProjectExchange::class);
        $publish = fn () => $exchange->publish($this->user->id, 'sender', $this->source->id, 's3', null)->fresh();
        $first = $publish();
        $store->delayCommit = true;
        try {
            $publish();
            $this->fail('The result of the delayed PUT is unknown.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('write guard', $error->getMessage());
        }
        $pending = Operation::where('status', 'failed')->sole();
        $store->delayCommit = false;
        foreach ([$publish, fn () => $exchange->retry($pending->fresh())] as $attempt) {
            try {
                $attempt();
                $this->fail('Neither a new publication nor a retry may pass the fence.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('retry', strtolower($error->getMessage()));
            }
            $this->assertCount(1, $store->markers);
            $this->assertCount(2, $store->writes);
        }
        $store->records = $store->pending + $store->records;
        $exchange->retry($pending->fresh());
        $this->assertSame('ready', $pending->fresh()->status);
        $this->assertSame('superseded', $first->fresh()->status);
        $this->assertSame([], $store->markers);
        $this->assertCount(2, $store->writes);
    }

    public function test_dependency_edits_after_the_catalog_snapshot_cannot_mix_project_revisions(): void
    {
        $script = Script::create(['name' => 'Setup', 'script_type' => 'postinstall',
            'priority' => 100, 'bg' => false, 'script' => "#!/bin/sh\ntrue\n"]);
        $this->source->scripts()->attach($script);
        $edited = false;
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionCommitted::class,
            function () use (&$edited) {
                if ($edited) return;
                $edited = true;
                $this->source->update(['verify' => false]);
                $this->source->scripts()->detach();
            });
        $snapshot = app(TransferCatalog::class)->export(['projects' => [$this->source->id]], false, true);
        $this->assertTrue($edited);
        $this->assertFalse($this->source->fresh()->verify);
        $this->assertSame(0, $this->source->scripts()->count());
        $project = collect($snapshot['objects'])->firstWhere('type', 'project');
        $this->assertTrue($project['data']['verify']);
        $this->assertCount(1, $project['data']['scripts']);
    }

    public function test_changing_replace_to_copy_updates_the_linked_project_to_point_to_the_new_script(): void
    {
        $this->app->instance(SyncTransport::class, new MemorySyncTransport());
        $script = Script::create(['name' => 'Setup', 'script_type' => 'postinstall',
            'priority' => 100, 'bg' => false, 'script' => "#!/bin/sh\ntrue\n"]);
        $this->source->scripts()->attach($script);
        $exchange = app(ProjectExchange::class);
        $op = $exchange->publish($this->user->id, 'sender', $this->source->id, 's3', null)->fresh();
        $script->update(['script' => "#!/bin/sh\nfalse\n"]);
        $read = $exchange->receive($this->user->id, 'r', $exchange->invitation($op))->fresh();
        $importer = app(TransferImporter::class);
        $ref = $read->options['public_preview']['objects'][0]['ref'];
        $importer->preview($read, ['objects' => [$ref => ['action' => 'replace', 'target' => $script->id]]]);
        $review = $importer->preview($read, ['objects' => [$ref => ['action' => 'copy']]]);
        $this->assertSame(['copy', 'replace'], array_column($review['objects'], 'action'));
        $this->assertTrue($review['can_apply']);
        $importer->apply($read, $review['fingerprint']);
        $this->assertNotSame($script->id, $this->source->scripts()->sole()->id);
        $this->assertSame("#!/bin/sh\ntrue\n", $this->source->scripts()->sole()->script);
        $this->assertSame("#!/bin/sh\nfalse\n", $script->fresh()->script);
    }

    public function test_a_reviewed_local_match_can_reuse_a_remote_file_but_never_upload_under_an_unverified_key(): void
    {
        $this->app->instance(SyncTransport::class, $store = new MemorySyncTransport());
        $exchange = app(ProjectExchange::class);
        $path = public_path('uploads/sync-'.bin2hex(random_bytes(6)).'.gz');
        try {
            $raw = random_bytes(1024);
            $size = file_put_contents($path, gzencode($raw, 1));
            $image = Image::forceCreate(['filename' => 'sample.img.gz', 'filename_on_server' => basename($path),
                'filename_extension' => 'gz', 'sha256' => hash_file('sha256', $path), 'uncompressed_sha256' => hash('sha256', $raw),
                'uncompressed_size' => strlen($raw)]);
            $this->source->update(['image_id' => $image->id]);
            $publish = fn () => $exchange->publish($this->user->id, 'sender', Project::sole()->id, 's3', null)->fresh();
            $first = $publish();
            $original = array_key_first($store->records);
            $code = $exchange->invitation($first);
            DB::table('project_sync_blobs')->delete();
            $this->source->delete();
            Setting::destroy('project_sync_identity');
            $import = $exchange->receive($this->user->id, 'receiver', $code)->fresh();
            $this->assertSame(['manifest'], $store->reads);
            $this->assertSame(0, DB::table('project_sync_blobs')->count());
            app(TransferImporter::class)->apply($import, $import->options['public_preview']['fingerprint']);
            $this->assertSame($size, $publish()->result['reused_bytes']);
            $this->assertSame(['manifest'], $store->reads);
            unset($store->records[$original]);
            $this->assertSame($size, $publish()->result['uploaded_bytes']);
            $this->assertArrayNotHasKey($original, $store->records);
        } finally {
            if (is_file($path)) unlink($path);
        }
    }

    public function test_identical_first_import_only_links_and_pins_master_then_rejects_other_signers(): void
    {
        $this->app->instance(SyncTransport::class, new MemorySyncTransport());
        $exchange = app(ProjectExchange::class);
        $authority = app(ProjectAuthority::class);
        $master = $authority->key();
        $authority->setMaster($this->source->id, $master);
        $op = $exchange->publish($this->user->id, 's', $this->source->id, 's3', null)->fresh();
        $invite = $exchange->invitation($op);
        Setting::destroy('project_sync_identity');
        DB::table('project_sync_links')->delete();
        $receive = $exchange->receive($this->user->id, 'r', $invite)->fresh();
        $preview = $receive->options['public_preview'];
        $this->assertTrue($preview['sync']['link_only']);
        $this->assertTrue($preview['can_apply']);
        $this->assertSame(0, DB::table('project_sync_links')->count());
        app(TransferImporter::class)->apply($receive, $preview['fingerprint']);
        $this->assertSame($master, DB::table('project_sync_links')->sole()->master);
        $this->assertSame(1, Project::count());
        $this->expectExceptionMessage('Only the designated master');
        $exchange->publish($this->user->id, 'r', $this->source->id, 'https', null);
    }

    public function test_changing_local_master_invalidates_an_already_open_preview(): void
    {
        $this->app->instance(SyncTransport::class, new MemorySyncTransport());
        $exchange = app(ProjectExchange::class);
        $op = $exchange->publish($this->user->id, 's', $this->source->id, 's3', null)->fresh();
        $this->source->update(['name' => 'Renamed locally']);
        $receive = $exchange->receive($this->user->id, 'r', $exchange->invitation($op))->fresh();
        $this->assertTrue($receive->options['public_preview']['can_apply']);
        $this->assertSame(['Renamed locally', 'Lab sensor'], $receive->options['public_preview']['objects'][0]['changes']['name']);
        app(ProjectAuthority::class)->setMaster($this->source->id, bin2hex(random_bytes(32)));
        $this->expectExceptionMessage('Only the designated master');
        app(TransferImporter::class)->apply($receive, $receive->options['public_preview']['fingerprint']);
    }

    public function test_conflicting_script_and_project_copies_round_trip_without_more_copies(): void
    {
        $this->app->instance(SyncTransport::class, new MemorySyncTransport());
        $script = Script::create(['name' => 'Setup', 'script_type' => 'postinstall',
            'priority' => 100, 'bg' => false, 'script' => "#!/bin/sh\ntrue\n"]);
        $this->source->scripts()->attach($script);
        $exchange = app(ProjectExchange::class);
        $op = $exchange->publish($this->user->id, 's', $this->source->id, 's3', null)->fresh();
        $code = $exchange->invitation($op);
        $original = DB::table('project_sync_links')->sole();
        $identity = Setting::findOrFail('project_sync_identity')->value;
        Setting::destroy('project_sync_identity');
        DB::table('project_sync_links')->delete();
        $this->source->update(['verify' => false]);
        $script->update(['script' => "#!/bin/sh\nfalse\n"]);
        $op = $exchange->receive($this->user->id, 'r', $code)->fresh();
        $review = $op->options['public_preview'];
        $this->assertSame(['copy', 'copy'], array_column($review['objects'], 'action'));
        $this->assertContains('script', $review['objects'][0]['differences']);
        $this->assertStringNotContainsString('/bin/sh', json_encode($review));
        app(TransferImporter::class)->apply($op, $review['fingerprint']);
        $copy = Project::where('name', 'Lab sensor (2)')->sole();
        $this->assertSame('Setup (2)', $copy->scripts()->sole()->name);
        $again = $exchange->receive($this->user->id, 'r', $code)->fresh();
        $this->assertTrue($again->options['public_preview']['projects_match']);
        $this->assertFalse($again->options['public_preview']['can_apply']);
        $copy->update(['mark_boots' => 8]);
        $sentBack = $exchange->publish($this->user->id, 'r', $copy->id, 's3', null)->fresh();
        $reverse = $exchange->invitation($sentBack);
        $copy->scripts()->detach();
        $copy->delete();
        Script::where('name', 'Setup (2)')->delete();
        $this->source->update(['verify' => true]);
        $script->update(['script' => "#!/bin/sh\ntrue\n"]);
        Setting::whereKey('project_sync_identity')->update(['value' => $identity]);
        DB::table('project_sync_links')->insert((array) $original);
        $update = $exchange->receive($this->user->id, 's', $reverse)->fresh();
        $changes = $update->options['public_preview'];
        $this->assertSame(['reuse', 'replace'], array_column($changes['objects'], 'action'));
        $this->assertSame(['mark_boots'], $changes['objects'][1]['differences']);
        app(TransferImporter::class)->apply($update, $changes['fingerprint']);
        $this->assertSame(8, $this->source->fresh()->mark_boots);
        $this->assertSame(1, Script::count());
    }

    public function test_a_signed_peer_cannot_publish_over_another_master_and_a_running_project_cannot_be_replaced(): void
    {
        $this->app->instance(SyncTransport::class, new MemorySyncTransport());
        $exchange = app(ProjectExchange::class);
        $op = $exchange->publish($this->user->id, 's', $this->source->id, 's3', null)->fresh();
        $code = $exchange->invitation($op);
        $this->source->update(['verify' => false]);
        Setting::create(['key' => 'active_project', 'value' => $this->source->id]);
        $review = $exchange->receive($this->user->id, 'r', $code)->fresh()->options['public_preview'];
        $this->assertFalse($review['can_apply']);
        $this->assertStringContainsString('active project', $review['requirements'][0]['message']);
        Setting::destroy('project_sync_identity');
        $authority = app(ProjectAuthority::class);
        $authority->setMaster($this->source->id, $authority->key());
        $this->expectExceptionMessage('Only the designated master');
        $exchange->receive($this->user->id, 'r', $code);
    }

    public function test_sync_page_keeps_credentials_and_private_codes_out_of_component_state(): void
    {
        $this->get('/projects/sync')->assertRedirect('/login');
        $this->actingAs($this->user)->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/projects')->assertOk()->assertSee('Sync projects');
        $this->get('/projects/sync')->assertOk()->assertSee('Receive a project')->assertSee('Equal peers');
        $data = ['endpoint' => 'https://store.example.org', 'region' => 'garage', 'bucket' => 'lab',
            'access_key' => 'example-access', 'secret_key' => 'example-secret'];
        $page = Livewire::test(ProjectSync::class)->call('saveStore', $data)->assertHasNoErrors();
        $this->assertEquals($data, app(SyncTransport::class)->profile());
        $this->assertStringNotContainsString($data['secret_key'], json_encode($page->snapshot).$page->html().Setting::find('project_sync_s3')->value);
        $page->call('policy', 'local', null, null)->assertHasNoErrors()->assertSee('This station is master');
        $page->call('publish')->assertHasNoErrors()->assertRedirect();
        $op = Operation::sole();
        $this->assertSame('https', $op->project_channel);
        $result = Livewire::test(ConfigurationTransfer::class)->call('openOperation', $op->id)
            ->assertSee('Show private code')->assertDontSee('Download export')
            ->call('revealCode')->assertDispatched('publication-opened');
        $this->assertStringNotContainsString($op->options['key'], json_encode($result->snapshot).$result->html());
    }

    public function test_an_unsigned_configuration_cannot_replace_a_master_controlled_script_or_project(): void
    {
        $script = Script::create(['name' => 'Setup', 'script_type' => 'postinstall',
            'priority' => 100, 'bg' => false, 'script' => "#!/bin/sh\ntrue\n"]);
        $this->source->scripts()->attach($script);
        $authority = app(ProjectAuthority::class);
        $authority->setMaster($this->source->id, $authority->key());
        $manifest = $this->manifest();
        unset($manifest['sync']);
        $import = app(\App\Services\Configuration\TransferRequests::class)->text(
            $this->user->id, 'r', json_encode($manifest), null)->fresh();
        $preview = app(TransferImporter::class)->preview($import, ['objects' => [
            'project-1' => ['target' => $this->source->id, 'action' => 'replace'],
            'script-1' => ['target' => $script->id, 'action' => 'replace'],
        ]]);
        $this->assertFalse($preview['can_apply']);
        $this->assertSame(2, substr_count(json_encode($preview['requirements']), 'master-controlled'));
    }

    public function test_only_confirmed_users_can_unlink_and_they_must_remove_the_master_first(): void
    {
        $this->actingAs($this->user);
        Livewire::test(ProjectSync::class)->call('publish')->assertForbidden();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $page = Livewire::test(ProjectSync::class)->call('policy', 'local', null, null);
        $link = DB::table('project_sync_links')->sole();
        $page->call('forgetLink', $link->sync_id)->assertHasErrors('sync');
        $this->assertSame(1, DB::table('project_sync_links')->count());
        $page->call('policy', 'peer', $link->master, null)->assertHasNoErrors()
            ->call('forgetLink', $link->sync_id)->assertHasNoErrors();
        $this->assertSame(0, DB::table('project_sync_links')->count());
        $this->assertSame(1, Project::count());
    }

    public function test_bad_code_or_altered_ciphertext_cannot_reach_review(): void
    {
        $this->app->instance(SyncTransport::class, $store = new MemorySyncTransport());
        $exchange = app(ProjectExchange::class);
        $op = $exchange->publish($this->user->id, 's', $this->source->id, 's3', null)->fresh();
        $code = $exchange->invitation($op);
        foreach (['http://example.org/project-sync/share', 'https://user@example.org/project-sync/share',
            'https://example.org/other', 'https://example.org/../project-sync/share'] as $prefix) {
            try {
                $store->parse(str_replace('s3://project-sync', $prefix, $code));
                $this->fail('An invalid origin or path must not be used.');
            } catch (RuntimeException $error) {
                $this->assertStringNotContainsString($op->options['key'], $error->getMessage());
            }
        }
        $store->records[$op->options['slot'].'/manifest'] .= 'changed';
        try {
            $exchange->receive($this->user->id, 'r', $code);
            $this->fail('Damaged ciphertext should be rejected.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('damaged', $error->getMessage());
        }
        $this->assertSame('failed', Operation::where('direction', 'import')->sole()->status);
    }

    public function test_loopback_tls_peer_and_s3_use_validated_https_and_pass_binary_payloads(): void
    {
        if (!defined('CURLOPT_AWS_SIGV4') || trim((string) shell_exec('command -v python3')) === '') {
            $this->markTestSkipped('Requires php-curl with SigV4 and Python 3.');
        }
        $cert = TestCertificates::make('sync.example.org', ['127.0.0.1'], null, true);
        file_put_contents($this->dir.'/cert.pem', $cert['cert']);
        file_put_contents($this->dir.'/key.pem', $cert['key']);
        $server = new Process(['python3', base_path('tests/Support/project-sync-store.py'), $this->dir]);
        $server->setTimeout(15);
        $server->start();
        try {
            $this->assertTrue($server->waitUntil(fn ($type, $buffer) => $type === 'out' && trim($buffer) !== ''));
            $endpoint = 'https://127.0.0.1:'.trim($server->getOutput());
            $transport = app(SyncTransport::class);
            $code = $endpoint.'/project-sync/share/'.\Illuminate\Support\Str::uuid().'#'.str_repeat('1', 64);
            $peer = $transport->parse($code);
            config(['cmprovision.project_sync_ca' => null]);
            try {
                $transport->request($peer, 'manifest', 128);
                $this->fail('The untrusted certificate must be rejected.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('HTTPS verification failed', $error->getMessage());
            }
            $this->assertSame('direct response', $transport->request($transport->parse($code, $cert['cert']), 'manifest', 128));
            config(['cmprovision.project_sync_ca' => $this->dir.'/cert.pem']);
            try {
                $transport->request($peer, str_repeat('0', 64).'-1', 128);
                $this->fail('A redirect must not be followed.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('302', $error->getMessage());
            }
            $transport->save(['endpoint' => $endpoint, 'bucket' => 'lab', 'region' => 'garage',
                'access_key' => 'example-access', 'secret_key' => 'example-secret']);
            $channel = ['sync' => 's3', 'publication' => (string) \Illuminate\Support\Str::uuid(), 'scope' => $transport->scope(),
                'blob' => true, 'key' => bin2hex(random_bytes(32))];
            foreach ([0, 1] as $i) {
                $this->assertSame(hash('sha256', 'part'.$i), $transport->request($channel, str_repeat('a', 64).'-'.$i, 128, 'part'.$i));
            }
            $this->assertSame([[5, hash('sha256', 'part0')], [5, hash('sha256', 'part1')]], $transport->inventory($channel, 2));
            $this->assertSame('part1', $transport->request($channel, str_repeat('a', 64).'-1', 128));
            $exchange = app(ProjectExchange::class);
            $op = $exchange->publish($this->user->id, 'sender', $this->source->id, 's3', null)->fresh();
            $this->source->update(['verify' => false]);
            $preview = $exchange->receive($this->user->id, 'receiver', $exchange->invitation($op))->fresh()->options['public_preview'];
            $this->assertTrue($preview['can_apply']);
            $this->assertContains('verify', $preview['objects'][0]['differences']);
            $this->assertFalse($this->source->fresh()->verify);
        } finally {
            $server->stop(1);
        }
    }
}
