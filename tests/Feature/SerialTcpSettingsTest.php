<?php

namespace Tests\Feature;

use App\Models\User;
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
        $this->actingAs($this->account(true))->get('/console/remote-access')->assertRedirect(route('password.confirm'));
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

    public function test_status_page_keeps_existing_raw_adapters_editable(): void
    {
        $this->mock(SerialTcpControl::class)->shouldReceive('request')->once()->with(['action' => 'status'])->andReturn([
            'ok' => true, 'result' => ['active' => true, 'enabled' => false, 'revision' => str_repeat('a', 64), 'addresses' => [],
                'ssh_fingerprint' => null, 'config' => ['address' => '192.0.2.20', 'interface' => 'wlan1',
                    'clients' => ['192.0.2.10'], 'ports' => [['adapter' => 'by-id/test', 'port' => 17701, 'baud' => 9600,
                        'frame' => '8n1', 'has_password' => false]]]],
        ]);
        $this->actingAs($this->account(true))->withSession(['auth.password_confirmed_at' => time()])
            ->get('/console/remote-access')->assertOk()->assertSee('192.0.2.20:17701')->assertSee('Disable access');
    }
}
