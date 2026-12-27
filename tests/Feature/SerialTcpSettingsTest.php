<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\NetworkStatus;
use App\Services\SerialConsoleBinding;
use App\Services\SerialConsoleBroker;
use App\Services\SerialTcpControl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SerialTcpSettingsTest extends TestCase
{
    use RefreshDatabase;

    private function account(bool $manager): User
    {
        $user = User::factory()->create();
        $user->forceFill(['serial_console_access' => true, 'serial_console_manage' => $manager])->save();
        return $user;
    }

    private function form(): array
    {
        return ['revision' => str_repeat('a', 64), 'enabled' => '1', 'bind' => 'wlan1|192.0.2.20',
            'clients' => '192.0.2.10, 192.0.2.11',
            'ports' => [['adapter' => 'by-id/test', 'port' => '17701', 'baud' => '9600', 'frame' => '8n1',
                'protocol' => 'ssh', 'password' => '  Example secret  ']]];
    }

    public function test_the_operator_cannot_delegate_remote_access_and_manager_must_confirm_password(): void
    {
        $this->mock(SerialTcpControl::class)->shouldNotReceive('request');
        $this->actingAs($this->account(false))->post('/console/remote-access', $this->form())->assertForbidden();
        $this->post('/console/remote-access/binding', ['revision' => str_repeat('a', 64), 'choice' => 'web_only'])
            ->assertForbidden();
        $this->actingAs($this->account(true))->get('/console/remote-access')->assertRedirect(route('password.confirm'));
    }

    public function test_unconfirmed_manager_can_use_the_terminal_but_must_confirm_before_setting_up_remote_access(): void
    {
        $this->mock(SerialConsoleBinding::class)->shouldReceive('status')->once()
            ->andReturn(['ok' => true, 'result' => ['binding' => ['state' => 'unset'],
                'addresses' => [['address' => '192.0.2.20', 'interface' => 'wlan1']]]]);
        $this->actingAs($this->account(true))->get('/console')->assertOk()
            ->assertSee('id="sc-screen"', false)->assertDontSee('Use web terminal only')
            ->assertSee(route('serial-console.remote-access', ['edit' => 'network']), false);
        $this->get('/console/remote-access?edit=network')->assertRedirect(route('password.confirm'));
        $this->postJson('/console/remote-access/binding', ['choice' => 'web_only'])->assertStatus(423);
    }

    public function test_first_console_visit_offers_binding_until_web_only_is_saved(): void
    {
        $network = $this->mock(NetworkStatus::class);
        $network->shouldReceive('read')->once()->andReturn(null);
        $network->shouldReceive('current')->andReturn(null);
        $revision = str_repeat('a', 64);
        $result = ['revision' => $revision, 'addresses' => [['address' => '192.0.2.20', 'interface' => 'wlan1']]];
        $control = $this->mock(SerialTcpControl::class);
        $control->shouldReceive('request')->once()->with(['action' => 'status'])
            ->andReturn(['ok' => true, 'result' => $result + ['binding' => ['state' => 'unset', 'pair' => null]]]);
        $control->shouldReceive('request')->once()->with(['action' => 'set-binding', 'revision' => $revision, 'choice' => 'web_only'])
            ->andReturn(['ok' => true]);
        $control->shouldReceive('request')->once()->with(['action' => 'status'])
            ->andReturn(['ok' => true, 'result' => $result + ['binding' => ['state' => 'web_only', 'pair' => null]]]);

        $this->actingAs($this->account(true))->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/console')->assertOk()->assertSee('Use web terminal only')->assertSee('wlan1|192.0.2.20');
        $this->post('/console/remote-access/binding', ['revision' => $revision, 'choice' => 'web_only', 'return_to' => 'console'])
            ->assertRedirect(route('serial-console.index'));
        $this->get('/console')->assertOk()->assertDontSee('Use web terminal only');
    }

    public function test_first_console_visit_skips_setup_for_one_unambiguous_management_uplink(): void
    {
        $network = $this->mock(NetworkStatus::class);
        $network->shouldReceive('current')->andReturn(null);
        $network->shouldReceive('read')->once()->andReturn([
            'uplink' => ['name' => 'wlan1'], 'backups' => [], 'preferred_down' => null,
        ]);
        $this->mock(SerialTcpControl::class)->shouldReceive('request')->once()->with(['action' => 'status'])
            ->andReturn(['ok' => true, 'result' => [
                'binding' => ['state' => 'unset', 'pair' => null],
                'addresses' => [['address' => '192.0.2.20', 'interface' => 'wlan1']],
            ]]);
        $this->actingAs($this->account(true))->withSession(['auth.password_confirmed_at' => time()])
            ->get('/console')->assertOk()->assertDontSee('Use web terminal only');
    }

    public function test_manager_saves_and_disables_without_flashing_ssh_passwords(): void
    {
        $control = $this->mock(SerialTcpControl::class);
        $control->shouldReceive('request')->once()->withArgs(function (array $input) {
            $config = $input['config'];
            return $input['action'] === 'save' && $input['enabled'] && $config['interface'] === 'wlan1'
                && $config['clients'] === ['192.0.2.10', '192.0.2.11']
                && $config['ports'][0]['port'] === 17701
                && $config['ports'][0]['password'] === '  Example secret  ';
        })->andReturn(['ok' => false, 'error' => 'Port already in use.']);
        $control->shouldReceive('request')->once()->with(['action' => 'disable', 'revision' => str_repeat('a', 64)])
            ->andReturn(['ok' => true]);
        $this->actingAs($this->account(true))->withSession(['auth.password_confirmed_at' => time()]);
        $this->post('/console/remote-access', $this->form())->assertRedirect()
            ->assertSessionHasErrors(['console' => 'Port already in use.'])->assertSessionMissing('_old_input');
        $this->post('/console/remote-access/disable', ['revision' => str_repeat('a', 64)])
            ->assertRedirect()->assertSessionHas('status');
    }

    public function test_manager_can_save_different_idle_timeouts_for_ssh_and_raw_ports(): void
    {
        $form = $this->form();
        $form['ports'][0]['idle_timeout_minutes'] = '12';
        $form['ports'][] = [
            'adapter' => 'by-id/raw', 'port' => '17702', 'baud' => '9600', 'frame' => '8n1',
            'protocol' => 'raw', 'idle_timeout_minutes' => '45',
        ];
        $this->mock(SerialTcpControl::class)->shouldReceive('request')->once()->withArgs(function (array $input) {
            $ports = $input['config']['ports'];

            return array_column($ports, 'protocol') === ['ssh', 'raw']
                && array_column($ports, 'idle_timeout_minutes') === [12, 45];
        })->andReturn(['ok' => true]);
        $this->actingAs($this->account(true))->withSession(['auth.password_confirmed_at' => time()])
            ->post('/console/remote-access', $form)->assertRedirect()->assertSessionHas('status');
    }

    public function test_manager_can_submit_up_to_32_mixed_ipv4_rules(): void
    {
        $rules = ['192.0.2.10', '192.0.2.0/24'];
        for ($i = 1; $i <= 30; $i++) {
            $rules[] = "198.51.$i.100-198.51.$i.110";
        }
        $form = $this->form();
        $form['clients'] = str_replace('-', ' - ', implode(",\n", $rules));
        $this->mock(SerialTcpControl::class)->shouldReceive('request')->once()
            ->withArgs(fn (array $input) => $input['config']['clients'] === $rules)
            ->andReturn(['ok' => true]);
        $this->actingAs($this->account(true))->withSession(['auth.password_confirmed_at' => time()]);
        $this->post('/console/remote-access', $form)->assertRedirect()->assertSessionHas('status');
        $form['clients'] .= ', 203.0.113.1';
        $this->post('/console/remote-access', $form)->assertSessionHasErrors('clients');
    }

    public function test_idle_timeout_must_be_a_positive_whole_number_of_minutes(): void
    {
        $this->mock(SerialTcpControl::class)->shouldNotReceive('request');
        $this->actingAs($this->account(true))->withSession(['auth.password_confirmed_at' => time()]);
        foreach (['0', '-1', '1.5', ''] as $invalid) {
            $form = $this->form();
            $form['ports'][0]['idle_timeout_minutes'] = $invalid;

            $this->post('/console/remote-access', $form)->assertRedirect()
                ->assertSessionHasErrors(['ports.0.idle_timeout_minutes'])->assertSessionMissing('_old_input');
        }
    }

    public function test_status_page_keeps_existing_raw_adapters_editable(): void
    {
        $this->mock(SerialTcpControl::class)->shouldReceive('request')->once()->with(['action' => 'status'])->andReturn([
            'ok' => true, 'result' => ['active' => true, 'enabled' => false, 'revision' => str_repeat('a', 64), 'addresses' => [],
                'ssh_fingerprint' => null, 'config' => ['address' => '192.0.2.20', 'interface' => 'wlan1',
                    'clients' => ['192.0.2.10'], 'ports' => [['adapter' => 'by-id/test', 'port' => 17701, 'baud' => 9600,
                        'frame' => '8n1', 'has_password' => false]]]],
        ]);
        $page = $this->actingAs($this->account(true))->withSession(['auth.password_confirmed_at' => time()])
            ->get('/console/remote-access')->assertOk()->assertSee('192.0.2.20:17701')->assertSee('Disable access')
            ->assertSee('Idle timeout (min)');
        $this->assertSame(1, substr_count($page->getContent(), 'id="sc-network-title"'));
    }

    public function test_network_editor_preserves_disconnected_ports_and_their_ssh_credentials(): void
    {
        $revision = str_repeat('a', 64);
        $state = ['revision' => $revision, 'active' => false, 'enabled' => false, 'addresses' => [],
            'binding' => ['state' => 'unavailable', 'pair' => null], 'ssh_fingerprint' => null,
            'config' => ['address' => '192.0.2.20', 'interface' => 'wlan1', 'clients' => ['192.0.2.10'],
                'ports' => [['adapter' => 'by-id/offline', 'port' => 17701, 'baud' => 19200, 'frame' => '8n2',
                    'protocol' => 'ssh', 'ssh_keys' => ['ssh-ed25519 test-key'], 'has_password' => true,
                    'idle_timeout_minutes' => 17]]]];
        $control = $this->mock(SerialTcpControl::class);
        $control->shouldReceive('request')->twice()->with(['action' => 'status'])->andReturn(['ok' => true, 'result' => $state]);
        $control->shouldReceive('request')->once()->withArgs(function (array $input) {
            $config = $input['config'];
            return $input['action'] === 'save' && !$input['enabled'] && $config['clients'] === ['192.0.2.12']
                && $config['ports'] === [['adapter' => 'by-id/offline', 'port' => 17701, 'baud' => 19200,
                    'frame' => '8n2', 'protocol' => 'ssh', 'idle_timeout_minutes' => 17,
                    'ssh_keys' => ['ssh-ed25519 test-key'], 'password' => '', 'keep_password' => true]];
        })->andReturn(['ok' => true]);
        $this->actingAs($this->account(true))->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/console/remote-access')->assertOk()->assertSee('ssh -p 17701 console@192.0.2.20');
        $this->post('/console/remote-access', ['action' => 'save-network', 'revision' => $revision,
            'bind' => 'wlan1|192.0.2.20', 'clients' => '192.0.2.12'])
            ->assertRedirect()->assertSessionHas('status')->assertSessionHasNoErrors();
    }

    public function test_listener_saved_by_path_uses_the_attached_cable_only_once(): void
    {
        $this->partialMock(SerialConsoleBroker::class)->shouldReceive('request')->with(['op' => 'ports'])->andReturn(['ok' => true, 'ports' => [[
            'id' => 'telnet/rack-a', 'hostname' => 'console-server',
        ], [
            'id' => 'by-id/huawei', 'aliases' => ['by-id/huawei', 'by-path/rack'], 'hostname' => 'test-switch',
        ]]]);
        $this->mock(SerialTcpControl::class)->shouldReceive('request')->once()->with(['action' => 'status'])->andReturn([
            'ok' => true, 'result' => ['active' => true, 'enabled' => false, 'revision' => str_repeat('a', 64), 'addresses' => [],
                'ssh_fingerprint' => null, 'config' => ['address' => '192.0.2.20', 'interface' => 'wlan1',
                    'clients' => ['192.0.2.10'], 'ports' => [['adapter' => 'by-path/rack', 'port' => 7711, 'baud' => 9600,
                        'frame' => '8n1']]]],
        ]);
        $this->actingAs($this->account(true))->withSession(['auth.password_confirmed_at' => time()])
            ->get('/console/remote-access')->assertOk()->assertSee('<strong>test-switch</strong>', false)
            ->assertDontSee('Disconnected')->assertSee('<option value="by-path/rack">test-switch · by-path/rack</option>', false)
            ->assertDontSee('telnet/rack-a')->assertDontSee('<option value="by-id/huawei">', false)->assertSee('Connect an unassigned USB cable to add a port.');
    }

    public function test_existing_port_edits_and_removals_submit_only_port_mappings(): void
    {
        $revision = str_repeat('a', 64);
        $port = ['adapter' => 'by-id/a', 'port' => 17701, 'baud' => 9600, 'frame' => '8n1', 'protocol' => 'raw'];
        $second = array_replace($port, ['adapter' => 'by-id/b', 'port' => 17702]);
        $state = ['revision' => $revision, 'enabled' => false, 'active' => true,
            'binding' => ['state' => 'selected', 'pair' => null],
            'config' => ['interface' => 'wlan1', 'address' => '192.0.2.20', 'clients' => ['192.0.2.10'], 'ports' => [$port, $second]]];
        $control = $this->mock(SerialTcpControl::class);
        $control->shouldReceive('request')->twice()->with(['action' => 'status'])->andReturn(['ok' => true, 'result' => $state]);
        foreach ([[17900, 17702], [17702]] as $numbers) {
            $control->shouldReceive('request')->once()->withArgs(fn (array $input) =>
                array_keys($input) === ['action', 'revision', 'ports'] && $input['action'] === 'save-ports'
                && $input['revision'] === $revision && array_column($input['ports'], 'port') === $numbers
            )->andReturn(['ok' => true]);
        }
        $this->actingAs($this->account(true))->withSession(['auth.password_confirmed_at' => time()]);
        $base = ['revision' => $revision, 'saved_adapter' => 'by-id/a'];
        $this->post('/console/remote-access', $base + ['action' => 'save-port', 'port' => 17900] + $port)
            ->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->post('/console/remote-access', $base + ['action' => 'remove-port'])
            ->assertSessionHasNoErrors()->assertSessionHas('status');
    }
}
