<?php

namespace Tests\Feature;

use App\Http\Livewire\Projects;
use App\Models\{Cm, Image, Project, Setting, StationSetupRun, User};
use App\Services\{StationSetup, StationSetupSsh};
use App\Services\Sensor\ProvisionerKey;
use App\Support\StationSetupInput;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class StationSetupTest extends TestCase
{
    use RefreshDatabase;
    const SERIAL = '10000000e611110c';
    const CID = '150100424a5444345203b3f2c00e7800';
    const DIAGNOSTICS = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    const NONCE = '6aed69d15ddb97daa1cf80d8c1faa5be8a509e8a';

    private function input(): array
    {
        return array_replace(StationSetupInput::form(), ['username' => 'operator', 'password' => 'Initial-test-password',
            'wifi' => true, 'ssid' => ' Test;WiFi ', 'wifi_password' => ' Test\\password ', 'country' => 'IL']);
    }

    private function key(): string
    {
        return 'ssh-ed25519 '.base64_encode(pack('N', 11).'ssh-ed25519'.pack('N', 32).str_repeat('k', 32));
    }

    private function project(): Project
    {
        $image = new Image;
        $image->forceFill(['filename' => 'station.img.gz', 'filename_extension' => 'gz', 'filename_on_server' => 'station-test.gz',
            'sha256' => str_repeat('a', 64), 'uncompressed_sha256' => str_repeat('b', 64), 'uncompressed_size' => 8388608])->save();
        $project = Project::create(['name' => 'Station', 'device' => 'cm4', 'storage' => '/dev/mmcblk0',
            'image_id' => $image->id, 'label_moment' => 'never', 'verify' => true, 'os_check' => true]);
        $project->station_setup = StationSetupInput::normalize($this->input());
        $project->save();
        return $project;
    }

    private function fixtureRun(): array
    {
        $project = $this->project();
        $cm = Cm::create(['serial' => self::SERIAL, 'mac' => 'e4:5f:01:62:9f:d3', 'cid' => self::CID,
            'project_id' => $project->id, 'phase' => 'postinstall', 'diagnostics_token' => self::DIAGNOSTICS, 'station_setup_required' => true]);
        $run = StationSetupRun::create(['cm_id' => $cm->id, 'run' => self::NONCE,
            'target_serial' => $cm->serial, 'target_cid' => $cm->cid, 'target_mac' => $cm->mac, 'target_project_id' => $project->id,
            'settings' => $project->station_setup, 'expires_at' => now()->addHour()]);
        return [$cm, $run, $project];
    }

    private function deliver(array $overrides = [])
    {
        return $this->withServerVariables(['REMOTE_ADDR' => '172.20.100.25'])->post('/station-setup', $overrides + [
            'serial' => self::SERIAL, 'run' => self::NONCE, 'host_key' => $this->key()]);
    }

    private function authorize(Cm $cm): void
    {
        $this->assertTrue(app(StationSetup::class)->authorize($cm, $cm->stationSetupGeneration(), ProvisionerKey::fingerprint($this->key())));
    }

    public function test_an_unapproved_recipient_waits_without_storing_a_lan_key(): void
    {
        [, $run] = $this->fixtureRun();
        $this->app->instance(StationSetupSsh::class, $this->createStub(StationSetupSsh::class));

        $this->deliver()->assertStatus(202);

        $this->assertNull($run->fresh()->host_key);
        $this->assertNotNull($run->fresh()->settings);
    }

    public function test_enrolled_setup_uses_https_until_the_confirmed_target_is_configured(): void
    {
        [$cm, $run, $project] = $this->fixtureRun();
        $cm->update(['pinned_transport' => true]);
        $ssh = $this->createMock(StationSetupSsh::class);
        $ssh->expects($this->once())->method('deliver');
        $this->app->instance(StationSetupSsh::class, $ssh);

        $script = app(StationSetup::class)->prepare($cm, $project, \App\Support\ModuleTransport::ENROLLED);
        $this->assertStringContainsString('status=$(cmprovision-request -sS', $script);
        $this->assertStringContainsString(escapeshellarg('/station-setup'), $script);

        $origin = tmpfile();
        fwrite($origin, "https://management.example:9443\n");
        $this->app->instance(\App\Support\ManagementOrigin::class,
            new \App\Support\ManagementOrigin(stream_get_meta_data($origin)['uri']));

        $data = ['serial' => $cm->serial, 'run' => $run->run, 'host_key' => $this->key()];
        $this->withServerVariables(['REMOTE_ADDR' => '172.20.100.25']);
        $this->post('http://stand.test:8444/station-setup', $data)->assertForbidden();
        $this->post('https://stand.test:8444/station-setup', $data)->assertStatus(202);
        $this->authorize($cm);
        $this->post('https://stand.test:8444/station-setup', $data)->assertOk()->assertSee('applied');
        $this->assertSame('applied', $run->fresh()->state);
    }

    public function test_public_enrollment_generation_cannot_authorize_diagnostics(): void
    {
        [$cm, , $project] = $this->fixtureRun();
        $setup = app(StationSetup::class);
        $setup->begin($cm, $project);
        $generation = StationSetupRun::sole()->run;
        $script = $setup->prepare($cm, $project, '172.20.0.1');
        $this->assertStringContainsString('run='.$generation, $script);

        $diagnostics = '/scriptexecute?serial='.$cm->serial.'&diagnostics=1';
        $this->withServerVariables(['REMOTE_ADDR' => '172.20.100.25']);
        $this->post($diagnostics, ['diagnostics_token' => $generation])->assertForbidden();
        // A genuine diagnostics credential reaches the missing-file check. Neither request writes a diagnostic.
        $this->post($diagnostics, ['diagnostics_token' => $cm->diagnostics_token])->assertUnprocessable();
        $this->assertStringNotContainsString($cm->diagnostics_token, $script);
        $this->assertNull($cm->fresh()->storage_diagnostics);
        $this->assertNull($setup->target($cm->diagnostics_token));
        $this->deliver(['run' => $cm->diagnostics_token])->assertStatus(409);
        $this->artisan('station-setup:cancel')->expectsTable(['Serial', 'MAC', 'Project', 'Phase', 'Generation'],
            [[$cm->serial, $cm->mac, $cm->project_id, 'postinstall', $generation]])->assertSuccessful();
    }

    public function test_credentials_are_encrypted_hidden_and_never_redisplayed(): void
    {
        $project = $this->project();
        $raw = DB::table('projects')->where('id', $project->id)->value('station_setup');
        $this->assertStringNotContainsString('Test\\password', $raw);
        $this->assertStringNotContainsString('$6$', $raw);
        $this->assertArrayNotHasKey('station_setup', $project->toArray());
        $config = $project->fresh()->station_setup;
        $this->assertSame($config['password_hash'], crypt('Initial-test-password', $config['password_hash']));
        $this->assertArrayNotHasKey('password', $config);
        $form = StationSetupInput::form($config);
        $this->assertSame('', $form['password']);
        $this->assertSame('', $form['wifi_password']);
        $this->assertSame($config, StationSetupInput::normalize($form, $config));
        $html = Livewire::test(Projects::class)->call('edit', $project->id)->html();
        $this->assertStringNotContainsString('Initial-test-password', $html);
        $this->assertStringNotContainsString('Test\\password', $html);
        $this->assertStringNotContainsString($config['password_hash'], $html);
    }

    public function test_local_operator_confirms_an_independently_supplied_full_fingerprint(): void
    {
        [$cm, $run] = $this->fixtureRun();
        $fingerprint = ProvisionerKey::fingerprint($this->key());
        $arguments = ['generation' => self::NONCE, 'fingerprint' => $fingerprint];
        $this->artisan('station-setup:authorize', $arguments)
            ->expectsConfirmation('Authorize this physical target for this generation?', 'no')->assertFailed();
        $this->assertNull($run->fresh()->approved_fingerprint);
        $this->artisan('station-setup:authorize', $arguments)
            ->expectsOutputToContain('Project #'.$cm->project_id)->expectsOutputToContain($cm->serial)
            ->expectsConfirmation('Authorize this physical target for this generation?', 'yes')->assertSuccessful();
        $this->assertSame($fingerprint, $run->fresh()->approved_fingerprint);
        $this->artisan('station-setup:authorize', ['generation' => str_repeat('b', 40), 'fingerprint' => $fingerprint])->assertFailed();
    }

    public function test_upgrade_retires_legacy_grants_and_preserves_a_completed_history(): void
    {
        [$finished, , $project] = $this->fixtureRun();
        $finished->update(['phase' => 'done']);
        $migration = require database_path('migrations/2026_12_07_120000_bind_station_setup_recipients.php');
        $migration->down();
        $unfinished = Cm::create(['serial' => str_repeat('b', 16), 'mac' => '02:00:00:00:00:12', 'cid' => str_repeat('b', 32),
            'project_id' => $project->id, 'phase' => 'postinstall', 'diagnostics_token' => str_repeat('b', 40)]);
        $ordinary = Cm::create(['serial' => str_repeat('c', 16), 'mac' => '02:00:00:00:00:13',
            'phase' => 'write', 'diagnostics_token' => str_repeat('c', 40), 'provisioning_started_at' => now()]);
        $completedWithoutGrant = Cm::create(['serial' => str_repeat('d', 16), 'mac' => '02:00:00:00:00:14',
            'phase' => 'done', 'diagnostics_token' => str_repeat('d', 40), 'provisioning_started_at' => now()->subHour()]);
        $expiredWithoutGrant = Cm::create(['serial' => str_repeat('e', 16), 'mac' => '02:00:00:00:00:15',
            'phase' => 'postinstall', 'diagnostics_token' => str_repeat('e', 40), 'provisioning_started_at' => now()->subHours(13)]);
        foreach ([$finished, $unfinished] as $cm) {
            DB::table('station_setup_runs')->insert(['cm_id' => $cm->id, 'run' => $cm->diagnostics_token, 'host_key' => $this->key(),
                'web_setup_code' => 'fixture', 'state' => $cm->is($finished) ? 'applied' : 'pending', 'expires_at' => now()->addHour()]);
        }
        $migration->up();
        $history = StationSetupRun::sole();
        $this->assertSame('legacy_applied', $history->state);
        $this->assertSame('', $history->run);
        $this->assertNull($finished->fresh()->diagnostics_token);
        $this->assertNull($unfinished->fresh()->diagnostics_token);
        $this->assertNull($completedWithoutGrant->fresh()->diagnostics_token);
        $this->assertNull($expiredWithoutGrant->fresh()->diagnostics_token);
        $this->assertSame(str_repeat('c', 40), $ordinary->fresh()->diagnostics_token);
        $this->assertSame('write', $ordinary->fresh()->phase);
        $this->assertNull($history->approved_fingerprint);
        $this->assertNull($history->host_key);
        $this->assertNull($history->web_setup_code);
        $this->assertSame('done', $finished->fresh()->phase);
        $this->assertSame('failed', $unfinished->fresh()->phase);
        $this->assertFalse(StationSetupRun::availableCode($finished->fresh())->exists());
    }

    public function test_operator_can_retire_a_disconnected_run_without_deleting_its_device_history(): void
    {
        [$cm, $run] = $this->fixtureRun();
        $this->authorize($cm);
        $this->artisan('station-setup:cancel')->assertSuccessful();
        $this->assertNotNull($run->fresh()->approved_fingerprint);
        $this->artisan('station-setup:cancel', ['generation' => self::NONCE])
            ->expectsConfirmation('Retire this generation on the source station?', 'yes')->assertSuccessful();
        $this->assertSame('failed', $cm->fresh()->phase);
        $this->assertNull($run->fresh());
        $this->deliver()->assertStatus(409);
        $this->assertFalse(app(StationSetup::class)->authorize($cm, self::NONCE, ProvisionerKey::fingerprint($this->key())));
    }

    public function test_authorization_remains_with_the_same_live_target_and_generation(): void
    {
        [$cm, $run] = $this->fixtureRun();
        $grant = app(StationSetup::class);
        $key = ProvisionerKey::fingerprint($this->key());
        $other = ProvisionerKey::fingerprint('ssh-ed25519 '.base64_encode(str_repeat('b', 51)));
        $this->assertFalse($grant->authorize($cm, str_repeat('b', 40), $key));
        $this->assertFalse($grant->authorize($cm, self::NONCE, 'SHA256:short'));
        $this->authorize($cm);
        $this->authorize($cm);
        $this->assertFalse($grant->authorize($cm, self::NONCE, $other));
        $this->assertSame($key, $run->fresh()->approved_fingerprint);
        $this->app->instance(StationSetupSsh::class, $this->createStub(StationSetupSsh::class));
        $cm->update(['cid' => str_repeat('b', 32)]);
        $this->deliver()->assertStatus(409);
        $this->assertNull($run->fresh());
        $this->assertFalse($grant->authorize($cm, self::NONCE, $key));
        $cm->update(['cid' => self::CID]);
        $this->assertFalse($grant->authorize($cm, self::NONCE, $key));
        $this->deliver()->assertStatus(409);
    }

    public function test_required_completion_waits_even_if_project_is_edited_or_snapshot_is_missing(): void
    {
        [$cm, $run, $project] = $this->fixtureRun();
        $project->station_setup = null;
        $project->save();
        $run->delete();
        $url = '/scriptexecute?serial='.self::SERIAL;
        $this->get($url.'&progress=write')->assertOk();
        $this->assertSame('postinstall', $cm->fresh()->phase);
        $this->get($url.'&alldone=1')->assertStatus(409);
        $this->assertNull($cm->fresh()->provisioning_complete_at);
        $cm->update(['phase' => 'firstboot', 'os_check' => 'waiting']);
        $this->get($url.'&firstboot=1&retcode=0')->assertStatus(409);
        $this->assertSame('waiting', $cm->fresh()->os_check);
    }

    public function test_approving_one_board_keeps_another_board_in_the_same_project_waiting(): void
    {
        [$first, , $project] = $this->fixtureRun();
        $second = Cm::create(['serial' => str_repeat('b', 16), 'mac' => '02:00:00:00:00:02', 'cid' => str_repeat('b', 32),
            'project_id' => $project->id, 'phase' => 'postinstall', 'station_setup_required' => true,
            'diagnostics_token' => str_repeat('b', 40), 'provisioning_started_at' => now()]);
        $setup = app(StationSetup::class);
        $setup->begin($second, $project);
        $this->authorize($first);
        $this->assertFalse($setup->authorize($second, $first->stationSetupGeneration(), ProvisionerKey::fingerprint($this->key())));
        $this->app->instance(StationSetupSsh::class, $this->createStub(StationSetupSsh::class));
        $this->deliver(['serial' => $second->serial, 'run' => $second->stationSetupGeneration()])->assertStatus(202);
        $this->deliver()->assertOk()->assertContent('applied');
        $this->assertNull(StationSetupRun::forTarget($second)->sole()->approved_fingerprint);
    }

    public function test_late_progress_cannot_rewind_a_sensitive_phase_or_its_bytes(): void
    {
        [$cm] = $this->fixtureRun();
        $cm->update(['phase' => 'write']);
        $url = '/scriptexecute?serial='.self::SERIAL;
        $this->get($url.'&progress=write&sectors=10')->assertOk();
        $this->get($url.'&progress=write&sectors=5')->assertOk();
        $this->assertSame(5120, $cm->fresh()->progress_bytes);
        $this->get($url.'&progress=verify&sectors=2')->assertOk();
        $this->get($url.'&progress=write&sectors=20')->assertOk();
        $this->assertSame('verify', $cm->fresh()->phase);
        $this->assertSame(1024, $cm->fresh()->progress_bytes);
    }

    public function test_required_setup_defers_a_preinstall_label_until_confirmed_completion_once(): void
    {
        if (PHP_OS_FAMILY === 'Windows') $this->markTestSkipped('POSIX print command required');
        $project = $this->project();
        $label = \App\Models\Label::create(['name' => 'approved', 'printer_type' => 'command',
            'print_command' => 'printf enrolled', 'template' => '$serial', 'file_extension' => 'txt']);
        $project->update(['label_id' => $label->id, 'label_moment' => 'preinstall', 'os_check' => false]);
        Setting::updateOrCreate(['key' => 'active_project'], ['value' => $project->id]);
        $public = $this->createStub(ProvisionerKey::class);
        $public->method('ensure')->willReturn($this->key());
        $this->app->instance(ProvisionerKey::class, $public);
        $this->app->instance(StationSetupSsh::class, $this->createStub(StationSetupSsh::class));
        $labels = fn () => \App\Models\Cmlog::where('msg', 'Label command output: enrolled')->count();
        $this->get(OsCheckModuleScriptTest::START.'&cid='.self::CID.'&uos=2026.10.2')->assertOk();
        $cm = Cm::where('serial', self::SERIAL)->firstOrFail();
        $this->assertSame(0, $labels());
        $url = '/scriptexecute?serial='.self::SERIAL;
        $this->withHeader('X-Cmprovision-Run', $cm->report_token)->get($url.'&progress=postinstall')->assertOk();
        $this->get($url.'&alldone=1')->assertStatus(409);
        $this->assertSame(0, $labels());
        $this->authorize($cm->fresh());
        $this->deliver(['run' => $cm->stationSetupGeneration()])->assertOk();
        $this->get($url.'&alldone=1')->assertOk();
        $this->get($url.'&alldone=1')->assertOk();
        $this->assertSame('done', $cm->fresh()->phase);
        $this->assertSame(1, $labels());
    }

    public function test_finished_ssh_cannot_confirm_a_superseded_generation(): void
    {
        [$cm, $run] = $this->fixtureRun();
        $this->authorize($cm);
        $ssh = $this->createStub(StationSetupSsh::class);
        $ssh->method('deliver')->willReturnCallback(fn () => $cm->update(['diagnostics_token' => str_repeat('b', 40)]));
        $this->app->instance(StationSetupSsh::class, $ssh);
        $this->deliver()->assertStatus(409);
        $this->assertNull($run->fresh());
    }

    public function test_active_sensitive_identity_cannot_be_replaced_by_another_start(): void
    {
        [$cm, $run, $project] = $this->fixtureRun();
        $cm->update(['provisioning_started_at' => now()]);
        $this->authorize($cm);
        Setting::updateOrCreate(['key' => 'active_project'], ['value' => $project->id]);
        foreach ([$cm->mac, 'e4:5f:01:00:00:02'] as $mac) {
            $this->get('/scriptexecute?serial='.self::SERIAL.'&mac='.$mac.'&cid='.self::CID)->assertOk();
            $this->assertSame(self::DIAGNOSTICS, $cm->fresh()->diagnostics_token);
            $this->assertSame('postinstall', $cm->fresh()->phase);
            $this->assertSame($cm->mac, $cm->fresh()->mac);
        }
        $this->assertNotNull($run->fresh()->approved_fingerprint);
    }

    public function test_restoring_a_database_revokes_its_live_grant(): void
    {
        [$cm] = $this->fixtureRun();
        $this->authorize($cm);
        $this->artisan('backups:restore-finalize')->assertSuccessful();
        $this->assertDatabaseCount('station_setup_runs', 0);
        $this->assertSame('failed', $cm->fresh()->phase);
        $this->deliver()->assertStatus(409);
    }

    public function test_headless_code_is_private_per_run_and_only_available_after_delivery_until_expiry(): void
    {
        [$cm, $oldRun, $project] = $this->fixtureRun();
        $oldRun->delete();
        $settings = StationSetupInput::normalize(['web_setup' => true] + $this->input());
        $this->assertSame(3, $settings['schema']);
        $this->assertSame($settings, StationSetupInput::saved($settings));
        $project->station_setup = $settings;
        $project->save();
        $key = $this->createStub(ProvisionerKey::class);
        $key->method('ensure')->willReturn($this->key());
        $this->app->instance(ProvisionerKey::class, $key);
        app(StationSetup::class)->begin($cm, $project);
        $script = app(StationSetup::class)->prepare($cm, $project, '172.20.0.1');
        $run = StationSetupRun::sole();
        $code = $run->web_setup_code;
        $this->assertMatchesRegularExpression('/^[A-NP-Z2-7]{16}$/D', $code);
        $this->assertStringNotContainsString($code, $script);
        $this->assertNotSame($code, $run->getRawOriginal('web_setup_code'));
        $this->assertArrayNotHasKey('web_setup_code', $run->toArray());
        $url = route('cm.setup-code', $cm->mac);
        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->get($url)->assertRedirect(route('cm.setup-code.confirm', $cm->mac));
        $this->withSession(['auth.password_confirmed_at' => now()->timestamp])->get($url)->assertNotFound();
        $ssh = $this->createMock(StationSetupSsh::class);
        $ssh->expects($this->once())->method('deliver')->with($this->anything(), $this->anything(), $this->anything(),
            $this->callback(fn ($s) => $s['web_setup_code'] === $code && !isset($s['web_setup'])));
        $this->app->instance(StationSetupSsh::class, $ssh);
        $this->authorize($cm);
        $this->deliver()->assertOk()->assertDontSee($code);
        $response = $this->get($url)->assertOk()->assertSee(implode(' ', str_split($code, 4)));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $cm->update(['diagnostics_token' => str_repeat('b', 40)]);
        $this->get($url)->assertNotFound();
        app(StationSetup::class)->begin($cm, $project);
        $replacement = StationSetupRun::sole();
        $this->assertNotSame($code, $replacement->web_setup_code);
        $replacement->update(['state' => 'applied', 'expires_at' => now()->subMinute()]);
        $this->get($url)->assertNotFound();
    }

    public function test_key_only_setup_requires_valid_keys_and_ssh(): void
    {
        $input = array_replace($this->input(), ['password_login' => false, 'keys' => $this->key()]);
        $settings = StationSetupInput::normalize($input);
        $this->assertNull($settings['password_hash']);
        $this->assertSame([$this->key()], $settings['keys']);
        $this->expectException(ValidationException::class);
        StationSetupInput::normalize(array_replace($input, ['ssh' => false]));
    }

    public function test_password_confirmation_returns_to_this_device_code_when_the_card_poll_loses_the_intended_url(): void
    {
        [$cm, $run] = $this->fixtureRun();
        $this->authorize($cm);
        $run->update(['state' => 'applied', 'target_serial' => $cm->serial, 'target_cid' => $cm->cid,
            'web_setup_code' => 'ABCDEFGHIJKLMNOP']);
        $url = route('cm.setup-code', $cm->mac);
        $this->actingAs(User::factory()->create());
        $this->getJson($url)->assertStatus(423);
        $challenge = $this->get($url)->assertRedirect()->headers->get('Location');
        $this->get($challenge)->assertOk()->assertDontSee('ABCD EFGH IJKL MNOP')
            ->assertSeeHtml('action="'.$challenge.'"')->assertSee('Back to device');
        $this->from($challenge)->post($challenge, ['password' => 'incorrect'])
            ->assertRedirect($challenge)->assertSessionHasErrors('password');
        $this->get($url)->assertRedirect($challenge);

        // A card poll that started before the link was clicked can save its older session here.
        session()->forget('url.intended');
        session()->save();
        $this->post($challenge, ['password' => 'password'])->assertRedirect($url);
        $this->get($url)->assertOk()->assertSee('ABCD EFGH IJKL MNOP');
    }

    public function test_device_confirmation_keeps_another_tabs_backup_destination(): void
    {
        [$cm] = $this->fixtureRun();
        $url = route('cm.setup-code', $cm->mac);
        $this->actingAs(User::factory()->create());
        $challenge = $this->get($url)->assertRedirect()->headers->get('Location');

        $backup = route('settings.backup');
        $this->get($backup)->assertRedirect(route('password.confirm'));
        $this->get($challenge)->assertOk()->assertDontSee('Back to Backup');
        $this->post($challenge, ['password' => 'password'])->assertRedirect($url)
            ->assertSessionHas('url.intended', $backup);
        $this->post(route('password.confirm'), ['password' => 'password'])->assertRedirect($backup);
    }

    public function test_new_wifi_network_does_not_inherit_another_network_password(): void
    {
        $saved = StationSetupInput::normalize($this->input());
        $form = StationSetupInput::form($saved);
        $form['ssid'] = 'Different';
        $this->expectException(ValidationException::class);
        StationSetupInput::normalize($form, $saved);
    }

    public function test_station_settings_need_password_confirmation_and_verification(): void
    {
        $project = $this->project();
        $this->actingAs(User::factory()->create());
        Livewire::test(Projects::class)->call('edit', $project->id)->call('store')->assertForbidden();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        Livewire::test(Projects::class)->call('edit', $project->id)->set('verify', false)->call('store')->assertHasErrors('stationEnabled');
        $this->assertTrue($project->fresh()->verify);
    }

    public function test_only_ssh_receives_settings_and_success_erases_the_run_copy(): void
    {
        [$cm, $run, $project] = $this->fixtureRun();
        $this->authorize($cm);
        $ssh = $this->createMock(StationSetupSsh::class);
        $ssh->expects($this->once())->method('deliver')->with('172.20.100.25', $this->key(),
            ['schema' => 1, 'serial' => self::SERIAL, 'cid' => self::CID, 'run' => self::NONCE], $project->station_setup);
        $this->app->instance(StationSetupSsh::class, $ssh);
        $this->deliver(['host_key' => $this->key()."\n"])->assertOk()->assertContent('applied');
        $this->assertNull($run->fresh()->settings);
        $this->assertSame('applied', $run->fresh()->state);
        $this->deliver()->assertOk()->assertContent('applied'); // lost response: no second application
    }

    public function test_stale_run_wrong_phase_expiry_and_changed_host_key_are_refused(): void
    {
        [$cm, $run] = $this->fixtureRun();
        $ssh = $this->createMock(StationSetupSsh::class);
        $ssh->expects($this->never())->method('deliver');
        $this->app->instance(StationSetupSsh::class, $ssh);
        $this->deliver(['run' => str_repeat('b', 40)])->assertStatus(409);
        $cm->update(['phase' => 'verify']);
        $this->deliver()->assertStatus(409);
        $cm->update(['phase' => 'postinstall']);
        $run->update(['expires_at' => now()->subMinute()]);
        $this->deliver()->assertStatus(409);
        $run->update(['expires_at' => now()->addHour(), 'approved_fingerprint' => 'different']);
        $this->deliver()->assertStatus(409);
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])->post('/station-setup', [])->assertForbidden();
    }

    public function test_transport_failure_does_not_leak_its_input_and_can_be_retried(): void
    {
        [$cm, $run] = $this->fixtureRun();
        $this->authorize($cm);
        $ssh = $this->createMock(StationSetupSsh::class);
        $ssh->expects($this->once())->method('deliver')->willThrowException(new \RuntimeException('secret-password-from-process'));
        $this->app->instance(StationSetupSsh::class, $ssh);
        $this->deliver()->assertStatus(502)->assertDontSee('secret-password-from-process');
        $this->assertNotNull($run->fresh()->settings);
        $this->assertSame(ProvisionerKey::fingerprint($this->key()), $run->fresh()->approved_fingerprint);
    }

    public function test_script_has_no_secrets_and_setup_runs_after_verification(): void
    {
        $project = $this->project();
        Setting::updateOrCreate(['key' => 'active_project'], ['value' => $project->id]);
        $key = $this->createStub(ProvisionerKey::class);
        $key->method('ensure')->willReturn($this->key());
        $this->app->instance(ProvisionerKey::class, $key);
        $script = $this->get(OsCheckModuleScriptTest::START.'&cid='.self::CID.'&uos=2026.10.2')->assertOk()->getContent();
        $this->assertStringContainsString('Configuring the station', $script);
        $this->assertStringNotContainsString('Initial-test-password', $script);
        $this->assertStringNotContainsString('Test\\password', $script);
        $this->assertStringNotContainsString($project->station_setup['password_hash'], $script);
        $this->assertLessThan(strpos($script, 'sh -v /tmp/post--2.sh'), strpos($script, 'sh -v /tmp/post-0.sh'));
        $this->assertSame(1, StationSetupRun::count());
    }

    public function test_legacy_utility_os_is_refused_before_writing(): void
    {
        $project = $this->project();
        Setting::updateOrCreate(['key' => 'active_project'], ['value' => $project->id]);
        $this->get(OsCheckModuleScriptTest::START.'&cid='.self::CID)->assertOk()
            ->assertSee('Station setup requires the 64-bit utility OS');
        $this->assertSame('failed', Cm::where('serial', self::SERIAL)->firstOrFail()->phase);
        $this->assertSame(0, StationSetupRun::count());
    }

    public function test_settings_snapshot_survives_project_edits_and_old_expiry_jobs(): void
    {
        [$cm, $run, $project] = $this->fixtureRun();
        $snapshot = $run->settings;
        $settings = $project->station_setup;
        $settings['hostname'] = 'changed-later';
        $project->station_setup = $settings;
        $project->save();
        $key = $this->createStub(ProvisionerKey::class);
        $key->method('ensure')->willReturn($this->key());
        $this->app->instance(ProvisionerKey::class, $key);
        app(StationSetup::class)->prepare($cm, $project, '172.20.0.1');
        $this->assertSame($snapshot, $run->fresh()->settings);
        $expiry = new \App\Jobs\ExpireStationSetup($run->id);
        $expiry->handle();
        $this->assertNotNull($run->fresh());
        $this->travel(2)->hours();
        $expiry->handle();
        $this->assertNull($run->fresh());
    }
}
