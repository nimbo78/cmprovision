<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\EthernetSwitch;
use App\Services\DeviceVault;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class DeviceVaultPageTest extends TestCase
{
    use RefreshDatabase;

    private function manager(bool $manage = true): User
    {
        return User::factory()->create(['serial_console_access' => true, 'serial_console_manage' => $manage,
            'password' => Hash::make('only-for-this-test')]);
    }

    private function confirmManagement(): void
    {
        $this->actingAs($this->manager())->withHeader('Origin', 'https://localhost');
        $confirmation = $this->post('https://localhost/console/device-accounts/confirm', ['password' => 'only-for-this-test']);
        $sessionCookie = config('session.cookie');
        $this->withCookie($sessionCookie, $confirmation->getCookie($sessionCookie)->getValue());
        $this->withCookie(DeviceVault::COOKIE, $confirmation->getCookie(DeviceVault::COOKIE)->getValue());
    }

    private function vaultPage(array $status): TestResponse
    {
        $this->confirmManagement();
        $vault = $this->mock(DeviceVault::class);
        $vault->shouldReceive('request')->once()->with(['op' => 'status'])->andReturn(['ok' => true] + $status);
        $vault->shouldReceive('request')->once()->withArgs(fn ($payload) => $payload['op'] === 'form'
            && strlen($payload['owner']) === 64)->andReturn(['ok' => true, 'nonce' => str_repeat('b', 64), 'spki' => 'test-key']);
        return $this->get('https://localhost/console/device-accounts')->assertOk();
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
        $this->confirmManagement();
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

    #[\PHPUnit\Framework\Attributes\TestWith(['locked', 'unlock', 'Locked'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['uninitialized', 'initialize', 'Not set up'])]
    public function test_vault_state_selects_the_sealed_form_without_exposing_account_actions(string $state, string $action, string $badge): void
    {
        $page = $this->vaultPage(['state' => $state, 'profiles' => [], 'targets' => []]);
        $page->assertSeeText($badge)->assertSee('data-seal="'.$action.'"', false)
            ->assertDontSee('vault-account-form')->assertDontSee('vault-enrol-form');
        $document = new \DOMDocument();
        $document->loadHTML($page->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $this->assertCount($action === 'initialize' ? 2 : 1, $xpath->query('//form[@id="vault-access-form"]//input[@type="password" and not(@name)]'));
        $this->assertCount(1, $xpath->query('//button[@form="vault-access-form" and @disabled and @data-seal-submit]'));
    }

    public function test_unlocked_page_keeps_enrolment_and_recovery_actions_with_the_correct_switch(): void
    {
        $first = EthernetSwitch::create(['host' => '172.20.1.1', 'sys_name' => 'sw-one']);
        $second = EthernetSwitch::create(['host' => '172.20.1.2', 'sys_name' => 'sw-two']);
        $third = EthernetSwitch::create(['host' => '172.20.1.3', 'sys_name' => 'sw-new']);
        $pa = str_repeat('a', 32);
        $pb = str_repeat('b', 32);
        $pin = 'SHA256:'.str_repeat('C', 43);
        $page = $this->vaultPage(['state' => 'unlocked', 'default' => $pb, 'profiles' => [
            ['id' => $pa, 'label' => 'Main', 'username' => 'operator', 'paused' => true],
            ['id' => $pb, 'label' => 'Spare', 'username' => '', 'paused' => false],
        ], 'targets' => [
            ['id' => (string) $first->id, 'address' => $first->host, 'approved' => false, 'pin' => $pin,
                'port' => 2222, 'username' => 'ops-a', 'profile' => $pa, 'result' => 'key_changed', 'observation' => null],
            ['id' => (string) $second->id, 'address' => $second->host, 'approved' => true, 'pin' => $pin,
                'port' => 22, 'username' => '', 'profile' => $pb, 'result' => 'partial',
                'partial' => ['hostname' => 'sw-two', 'model' => 'partial-model', 'observed_at' => time()],
                'observation' => ['hostname' => 'sw-two', 'device_serial' => 'previous-serial', 'observed_at' => time() - 1800]],
        ]]);
        $page->assertSeeTextInOrder(['Device vault', 'Unlocked', 'Saved accounts', 'SSH inventory'])
            ->assertSeeText('Password only')->assertSeeText('Host key changed');
        $document = new \DOMDocument();
        $document->loadHTML($page->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $firstSheet = '//dialog[@id="vault-switch-'.$first->id.'"]';
        $secondSheet = '//dialog[@id="vault-switch-'.$second->id.'"]';
        $this->assertCount(1, $xpath->query($firstSheet.'//button[@data-vault-open="vault-enrol" and @data-id="'.$first->id.'" and @data-port="2222" and @data-profile="'.$pa.'"]'));
        $this->assertCount(1, $xpath->query($firstSheet.'//form[contains(@action, "/resume")]//input[@name="id" and @value="'.$pa.'"]'));
        $this->assertCount(0, $xpath->query($secondSheet.'//form[contains(@action, "/resume")]'));
        $this->assertStringContainsString('partial-model', $xpath->query($secondSheet)->item(0)->textContent);
        $this->assertStringContainsString('previous-serial', $xpath->query($secondSheet)->item(0)->textContent);
        $available = $xpath->query('//form[@id="vault-enrol-form"]//select[@name="id"]/option');
        $this->assertCount(1, $available);
        $this->assertSame((string) $third->id, $available->item(0)->getAttribute('value'));
        $this->assertCount(1, $xpath->query('//form[@id="vault-enrol-form"]//input[@name="pin" and not(@value) and @required]'));
        $this->assertCount(1, $xpath->query('//dialog[@id="vault-account"]//button[@type="button" and @data-vault-open="vault-remove"]'));
        $this->assertCount(1, $xpath->query('//dialog[@id="vault-remove"]//button[@type="submit" and @form="vault-remove-form"]'));
        $this->assertCount(0, $xpath->query('//*[@id="switch-accounts"]//input[@type="password" and @name]'));
    }
}
