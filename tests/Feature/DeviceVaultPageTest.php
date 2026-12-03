<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\EthernetSwitch;
use App\Services\DeviceVault;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DeviceVaultPageTest extends TestCase
{
    use RefreshDatabase;

    private function manager(bool $manage = true): User
    {
        return User::factory()->create(['serial_console_access' => true, 'serial_console_manage' => $manage,
            'password' => Hash::make('only-for-this-test')]);
    }

    public function test_insecure_connection_cannot_use_saved_credentials(): void
    {
        $this->actingAs($this->manager())->get('http://localhost/console/device-accounts')->assertForbidden();
    }

    public function test_ordinary_console_operator_cannot_use_saved_credentials(): void
    {
        $this->actingAs($this->manager(false))->get('https://localhost/console/device-accounts')->assertForbidden();
    }

    public function test_secure_confirmation_required_and_password_never_flashed(): void
    {
        $this->mock(DeviceVault::class)->shouldNotReceive('request');
        $this->actingAs($this->manager())->get('https://localhost/console/device-accounts')
            ->assertOk()->assertHeader('Referrer-Policy', 'same-origin')->assertSee('Confirm your web password');
        $this->withHeader('Origin', 'https://localhost')->post('https://localhost/console/device-accounts/unlock',
            ['password' => 'dummy-device-master'])->assertForbidden()->assertSessionMissing('_old_input.password');
        $this->withHeader('Origin', 'https://bad.example')->post('https://localhost/console/device-accounts/confirm',
            ['password' => 'only-for-this-test'])->assertForbidden();
        $this->withHeader('Origin', 'https://localhost')->post('https://localhost/console/device-accounts/confirm',
            ['password' => 'only-for-this-test'])->assertRedirect()->assertCookie(DeviceVault::COOKIE);
    }

    public function test_authorized_form_resolves_switch_address_and_never_returns_secrets(): void
    {
        $sw = EthernetSwitch::create(['host' => '172.20.1.1']);
        $this->actingAs($this->manager())->withHeader('Origin', 'https://localhost');
        $confirmation = $this->post('https://localhost/console/device-accounts/confirm', ['password' => 'only-for-this-test']);
        $sessionCookie = config('session.cookie');
        $this->withCookie($sessionCookie, $confirmation->getCookie($sessionCookie)->getValue());
        $this->withCookie(DeviceVault::COOKIE, $confirmation->getCookie(DeviceVault::COOKIE)->getValue());
        $vault = $this->mock(DeviceVault::class);
        $profile = str_repeat('a', 32);
        $pin = 'SHA256:'.str_repeat('A', 43);
        $vault->shouldReceive('request')->once()->with(['op' => 'enroll', 'id' => (string) $sw->id,
            'profile' => $profile, 'port' => 22, 'pin' => $pin, 'address' => '172.20.1.1'])->andReturn(['ok' => true]);
        $this->post('https://localhost/console/device-accounts/enroll', ['id' => $sw->id, 'profile' => $profile,
            'port' => 22, 'pin' => $pin, 'address' => '172.20.1.2'])->assertRedirect()->assertSessionHas('vaultNotice');
        $this->post('https://localhost/console/device-accounts/profile', ['label' => 'Lab', 'password' => 'demo switch pass', 'default' => '1'])
            ->assertUnprocessable()->assertDontSee('demo switch pass')->assertSessionMissing('_old_input.password');
        $sealed = ['nonce' => str_repeat('b', 64), 'iv' => 'iv', 'box' => 'ciphertext', 'key' => 'wrapped'];
        $vault->shouldReceive('request')->once()->withArgs(fn ($payload) => $payload['op'] === 'profile'
            && $payload['envelope'] === $sealed && strlen($payload['owner']) === 64 && !isset($payload['password']))
            ->andReturn(['ok' => true]);
        $this->post('https://localhost/console/device-accounts/profile', ['label' => 'Lab', 'envelope' => json_encode($sealed)])
            ->assertRedirect()->assertDontSee('demo switch pass')->assertSessionMissing('_old_input.password');
    }
}
