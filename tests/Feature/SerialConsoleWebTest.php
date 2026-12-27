<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SerialConsoleBinding;
use App\Services\SerialConsoleBroker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class SerialConsoleWebTest extends TestCase
{
    use RefreshDatabase;

    private const PORT = 'by-id/usb-FTDI_A1-if00-port0';
    private const GENERATION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const LEASE = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private function operator(): User
    {
        $user = User::factory()->create();
        $this->artisan('auth:serial-console', ['email' => $user->email, '--grant' => true])->assertSuccessful();
        return $user->refresh();
    }

    private function inventory(): array
    {
        return ['ok' => true, 'ports' => [['id' => self::PORT, 'generation' => self::GENERATION,
            'wake_scope' => str_repeat('c', 64),
            'driver' => 'ftdi_sio', 'usb' => '1-2', 'busy' => true, 'hostname' => '', 'seen_at' => null]]];
    }

    public function test_guest_and_unprivileged_user_cannot_list_or_open_a_cable(): void
    {
        $broker = Mockery::mock(SerialConsoleBroker::class)->makePartial();
        $this->app->instance(SerialConsoleBroker::class, $broker);
        $broker->shouldNotReceive('request');
        $this->get('/console')->assertRedirect(route('login'));
        $this->getJson('/console/ports')->assertUnauthorized();
        $this->postJson('/console/session/open')->assertUnauthorized();
        $this->actingAs(User::factory()->create());
        $this->get('/console')->assertForbidden();
        $this->getJson('/console/ports')->assertForbidden();
        $this->postJson('/console/session/open')->assertForbidden();
        $this->get('/dashboard')->assertOk()->assertDontSee('href="'.url('/console').'"', false);
    }

    public function test_revoke_takes_effect_on_the_next_request_and_api_tokens_cannot_open_a_line(): void
    {
        $user = $this->operator();
        $token = $user->createToken('inventory')->plainTextToken;
        $this->withToken($token)->getJson('/console/ports')->assertUnauthorized();
        $this->actingAs($user);
        $this->artisan('auth:serial-console', ['email' => $user->email, '--revoke' => true])->assertSuccessful();
        $this->actingAs($user->fresh());
        $this->postJson('/console/session/poll', ['session' => self::LEASE, 'cursor' => 0])->assertForbidden();
    }

    public function test_upgrade_only_grants_the_identifiable_station_administrator(): void
    {
        $migration = require database_path('migrations/2026_11_24_120000_add_serial_console_access.php');
        $first = User::factory()->create();
        $migration->down();
        $migration->up();
        $this->assertTrue($first->fresh()->serial_console_access);

        $admin = User::factory()->create();
        $migration->down();
        $migration->up();
        $this->assertFalse($first->fresh()->serial_console_access);
        $this->assertFalse($admin->fresh()->serial_console_access);

        DB::table('first_admin_receipts')->insert(['id' => 1, 'user_id' => $admin->id]);
        $migration->down();
        $migration->up();
        $this->assertTrue($admin->fresh()->serial_console_access);
        $this->assertFalse($first->fresh()->serial_console_access);
    }

    public function test_both_menus_follow_passive_inventory_including_a_busy_cable(): void
    {
        $broker = Mockery::mock(SerialConsoleBroker::class)->makePartial();
        $this->app->instance(SerialConsoleBroker::class, $broker);
        $broker->shouldReceive('request')->with(['op' => 'ports'])->andReturn(['ok' => true, 'ports' => []], $this->inventory());
        $this->actingAs($this->operator());
        $link = 'href="'.url('/console').'"';
        $this->get('/dashboard')->assertOk()->assertDontSee($link, false);
        $this->travel(20)->seconds();
        $this->assertEquals(2, substr_count($this->get('/dashboard')->assertOk()->getContent(), $link));
    }

    public function test_section_navigation_is_above_the_terminal_and_respects_management_access(): void
    {
        $user = $this->operator();
        $this->actingAs($user);
        $this->get('/console')->assertOk()
            ->assertSeeInOrder(['class="sc-section-nav"', 'aria-current="page"', 'id="sc-screen"'], false)
            ->assertDontSee('href="'.secure_url('/console/device-accounts').'"', false)
            ->assertDontSee('href="'.route('serial-console.remote-access').'"', false);

        $this->mock(SerialConsoleBinding::class)->shouldReceive('status')->once()->andReturn(['ok' => false]);
        $user->forceFill(['serial_console_manage' => true])->save();
        $this->get('/console')->assertOk()->assertSeeInOrder([
            'class="sc-section-nav"', 'aria-current="page"', 'href="'.route('serial-console.remote-access').'"',
            'href="'.secure_url('/console/device-accounts').'"', 'id="sc-screen"',
        ], false);
    }

    public function test_only_console_managers_can_reset_a_specific_usb_connection(): void
    {
        $url = '/console/ports/reset';
        $body = ['port' => self::PORT, 'generation' => self::GENERATION];
        $broker = $this->mock(SerialConsoleBroker::class);
        $broker->shouldReceive('hasPorts')->andReturn(true);
        $this->getJson($url)->assertMethodNotAllowed();
        $this->postJson($url, $body)->assertUnauthorized();
        $user = $this->operator();
        $this->actingAs($user);
        $this->get('/console')->assertDontSee('data-reset-usb="1"', false);
        $this->postJson($url, $body)->assertForbidden();
        $user->forceFill(['serial_console_manage' => true])->save();
        $this->mock(SerialConsoleBinding::class)->shouldReceive('status')->andReturn(['ok' => false]);
        $this->get('/console')->assertSee('data-reset-usb="1"', false)->assertSee('Reset USB adapter');
        $this->postJson($url, $body, ['Sec-Fetch-Site' => 'cross-site'])->assertForbidden();
        $this->postJson($url, ['port' => self::PORT])->assertUnprocessable();
        $this->postJson($url, $body + ['path' => '/dev/ttyUSB0'])->assertUnprocessable();
        $this->postJson($url, ['port' => 'telnet/line'] + $body)->assertUnprocessable();
        $this->travel(61)->seconds();
        $broker->shouldReceive('request')->twice()->withArgs(fn ($req) =>
            $req['op'] === 'reset' && $req['port'] === self::PORT && $req['generation'] === self::GENERATION
            && strlen($req['owner']) === 64)->andReturn(['ok' => false, 'error' => 'busy'], ['ok' => true]);
        $this->postJson($url, $body)->assertConflict();
        $this->postJson($url, $body)->assertOk()->assertJson(['ok' => true]);
    }

    public function test_operator_can_open_and_use_the_terminal_without_reentering_the_web_password(): void
    {
        $this->actingAs($this->operator());
        $broker = Mockery::mock(SerialConsoleBroker::class);
        $this->app->instance(SerialConsoleBroker::class, $broker);
        $broker->shouldReceive('hasPorts')->andReturn(true);
        $this->get('/console')->assertOk()->assertSee('id="sc-screen"', false)
            ->assertDontSee('confirm your password');
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
        $owner = null;
        $broker->shouldReceive('request')->once()->withArgs(function (array $request) use (&$owner) {
            $owner = $request['owner'];
            return preg_match('/^[0-9a-f]{64}$/D', $owner)
                && $request['op'] === 'open' && $request['port'] === self::PORT
                && $request['generation'] === self::GENERATION && $request['baud'] === 'auto';
        })->andReturn(['ok' => true, 'session' => self::LEASE]);
        $this->postJson('/console/session/open', ['port' => self::PORT, 'generation' => self::GENERATION,
            'mode' => 'connect', 'baud' => 'auto', 'frame' => 'auto'])->assertOk()->assertJsonPath('session', self::LEASE);
        $broker->shouldReceive('request')->once()->withArgs(fn (array $r) => $r['owner'] === $owner
            && $r['op'] === 'poll' && $r['session'] === self::LEASE)->andReturn(['ok' => true]);
        $this->postJson('/console/session/poll', ['session' => self::LEASE, 'cursor' => 0])->assertOk();
        $broker->shouldReceive('request')->once()->withArgs(fn (array $r) => $r['owner'] === $owner
            && $r['op'] === 'write' && $r['session'] === self::LEASE)->andReturn(['ok' => true]);
        $this->postJson('/console/session/write', ['session' => self::LEASE, 'seq' => 1, 'data' => base64_encode('show')])->assertOk();
        $file = "\r\n system-view  \r\n display clock\r\n";
        $broker->shouldReceive('request')->once()->withArgs(fn (array $r) => $r['owner'] === $owner
            && $r['op'] === 'file_preview' && $r['text'] === $file && $r['seq'] === 2 && $r['session'] === self::LEASE)
            ->andReturn(['ok' => true]);
        $this->postJson('/console/session/file_preview', ['session' => self::LEASE, 'seq' => 2,
            'filename' => 'test.cfg', 'text' => $file])->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $broker->shouldReceive('request')->once()->withArgs(fn (array $r) => $r['owner'] === $owner
            && $r['op'] === 'file_action' && $r['action'] === 'start' && $r['mode'] === 'bulk')
            ->andReturn(['ok' => true]);
        $this->postJson('/console/session/file_action', ['session' => self::LEASE, 'seq' => 3,
            'action' => 'start', 'mode' => 'bulk'])->assertOk();
        $this->getJson('/console/session/write?session='.self::LEASE)->assertStatus(405);
    }

    public function test_reverse_telnet_opens_named_lines_without_accepting_network_destinations(): void
    {
        $this->actingAs($this->operator());
        $broker = Mockery::mock(SerialConsoleBroker::class);
        $this->app->instance(SerialConsoleBroker::class, $broker);
        $broker->shouldReceive('request')->once()->withArgs(fn (array $request) =>
            $request['op'] === 'open' && $request['port'] === 'telnet/rack-a'
            && $request['generation'] === self::GENERATION && !isset($request['address']))
            ->andReturn(['ok' => true, 'session' => self::LEASE]);
        $body = ['port' => 'telnet/rack-a', 'generation' => self::GENERATION,
            'mode' => 'connect', 'baud' => 'auto', 'frame' => 'auto'];
        $this->postJson('/console/session/open', $body)->assertOk()->assertJsonPath('session', self::LEASE);
        foreach (['telnet/192.0.2.9:2033', 'telnet/../other', 'telnet/'] as $name) {
            $this->postJson('/console/session/open', ['port' => $name] + $body)->assertJsonPath('error', 'invalid');
        }
        $this->postJson('/console/session/open', $body + ['address' => '192.0.2.9'])->assertJsonPath('error', 'invalid');
    }

    public function test_wrong_shape_raw_path_or_cross_origin_never_reaches_the_broker(): void
    {
        $this->actingAs($this->operator());
        $broker = Mockery::mock(SerialConsoleBroker::class);
        $this->app->instance(SerialConsoleBroker::class, $broker);
        $broker->shouldNotReceive('request');
        $this->postJson('/console/session/open', ['port' => '/dev/tty1', 'generation' => self::GENERATION,
            'baud' => 9600, 'frame' => '8n1', 'mode' => 'connect'])->assertUnprocessable();
        $this->postJson('/console/session/file_preview', ['session' => self::LEASE, 'seq' => 1,
            'filename' => 'secret.cfg', 'text' => str_repeat('a', 1048577)])->assertUnprocessable()->assertJsonPath('seq_consumed', false);
        $this->postJson('/console/session/write', ['session' => self::LEASE, 'seq' => 1,
            'data' => base64_encode('hello')], ['Origin' => 'https://another.example'])->assertForbidden();
        $this->postJson('/console/session/write', ['session' => self::LEASE, 'seq' => '1',
            'data' => base64_encode('hello')])->assertUnprocessable()->assertJsonPath('seq_consumed', false);
        $this->postJson('/console/session/close', ['session' => self::LEASE, 'owner' => self::GENERATION])->assertUnprocessable();
    }

    public function test_labels_are_cable_specific_and_require_the_current_generation(): void
    {
        $this->actingAs($this->operator());
        $broker = Mockery::mock(SerialConsoleBroker::class)->makePartial();
        $this->app->instance(SerialConsoleBroker::class, $broker);
        $broker->shouldReceive('request')->with(['op' => 'ports'])->andReturn($this->inventory());
        $this->postJson('/console/ports/label', ['port' => self::PORT, 'generation' => self::LEASE, 'label' => 'Old'])->assertConflict();
        $this->postJson('/console/ports/label', ['port' => self::PORT, 'generation' => self::GENERATION, 'label' => 'Rack 2'])->assertOk();
        $this->getJson('/console/ports')->assertOk()->assertJsonPath('ports.0.label', 'Rack 2');
        $this->postJson('/console/ports/label', ['port' => self::PORT, 'generation' => self::GENERATION, 'label' => ''])->assertOk();
        $this->getJson('/console/ports')->assertJsonPath('ports.0.label', '');
    }

    public function test_wake_is_opt_in_per_cable_and_path_only_permission_expires_on_replug(): void
    {
        $this->actingAs($this->operator());
        $broker = Mockery::mock(SerialConsoleBroker::class)->makePartial();
        $this->app->instance(SerialConsoleBroker::class, $broker);
        $inventory = $this->inventory();
        $inventory['ports'][] = array_replace($inventory['ports'][0], ['id' => 'by-path/rack-usb', 'wake_scope' => self::GENERATION]);
        $broker->shouldReceive('request')->with(['op' => 'ports'])->andReturnUsing(function () use (&$inventory) {
            return $inventory;
        });
        $write = '/console/ports/label';
        $this->getJson('/console/ports')->assertJsonPath('ports.0.wake_on_connect', false);
        foreach ($inventory['ports'] as $port) {
            $this->postJson($write, ['port' => $port['id'], 'generation' => self::GENERATION, 'wake_on_connect' => true])
                ->assertOk();
        }
        $this->getJson('/console/ports')->assertJsonPath('ports.0.wake_on_connect', true)->assertJsonPath('ports.1.wake_on_connect', true);
        foreach ($inventory['ports'] as &$port) $port['generation'] = self::LEASE;
        unset($port);
        $inventory['ports'][1]['wake_scope'] = self::LEASE;
        $this->getJson('/console/ports')->assertJsonPath('ports.0.wake_on_connect', true)->assertJsonPath('ports.1.wake_on_connect', false);
        $inventory['ports'][0]['wake_scope'] = str_repeat('d', 64);
        $this->getJson('/console/ports')->assertJsonPath('ports.0.wake_on_connect', false);
        $this->postJson($write, ['port' => self::PORT, 'generation' => self::GENERATION, 'wake_on_connect' => false])->assertConflict();
    }

    public function test_open_checks_saved_wake_permission_and_identify_is_passive(): void
    {
        $this->actingAs($this->operator());
        $broker = Mockery::mock(SerialConsoleBroker::class)->makePartial();
        $this->app->instance(SerialConsoleBroker::class, $broker);
        $broker->shouldReceive('request')->with(['op' => 'ports'])->andReturn($this->inventory());
        $open = ['port' => self::PORT, 'generation' => self::GENERATION, 'baud' => 'auto', 'frame' => 'auto', 'wake' => true];
        $broker->shouldReceive('request')->once()->withArgs(fn ($r) => $r['op'] === 'open' && $r['wake'] === false)
            ->andReturn(['ok' => true, 'session' => self::LEASE]);
        $this->postJson('/console/session/open', $open + ['mode' => 'connect'])->assertOk();
        $this->postJson('/console/ports/label', ['port' => self::PORT, 'generation' => self::GENERATION, 'wake_on_connect' => true])->assertOk();
        $broker->shouldReceive('request')->once()->withArgs(fn ($r) => $r['op'] === 'open' && $r['wake'] === true)
            ->andReturn(['ok' => true, 'session' => self::LEASE]);
        $this->postJson('/console/session/open', $open + ['mode' => 'connect'])->assertOk();
        $this->postJson('/console/session/open', $open + ['mode' => 'identify'])->assertUnprocessable();
    }

    public function test_logout_releases_that_login_and_broker_failure_does_not_prevent_sign_out(): void
    {
        $this->actingAs($this->operator());
        $broker = Mockery::mock(SerialConsoleBroker::class);
        $this->app->instance(SerialConsoleBroker::class, $broker);
        $broker->shouldReceive('request')->once()->withArgs(fn (array $r) => $r['op'] === 'close_owner'
            && preg_match('/^[0-9a-f]{64}$/D', $r['owner']))->andReturn(['ok' => false, 'error' => 'unavailable']);
        $this->post('/logout')->assertRedirect();
        $this->assertGuest();
    }
}
