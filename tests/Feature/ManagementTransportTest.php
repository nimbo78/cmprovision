<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\StationUpdatesControl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ManagementTransportTest extends TestCase
{
    use RefreshDatabase;

    public static function privateRequests(): array
    {
        return [
            ['GET', '/login'], ['GET', '/setup'], ['GET', '/settings'],
            ['POST', '/login'], ['POST', '/setup'], ['POST', '/livewire/update'],
            ['GET', '/api/projects'], ['GET', '/updates/health'],
        ];
    }

    #[DataProvider('privateRequests')]
    public function test_remote_management_requires_tls(string $method, string $path): void
    {
        $response = $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10',
            'HTTP_X_FORWARDED_PROTO' => 'https'])->call($method, 'http://fixture.invalid'.$path);
        $response->assertForbidden()->assertHeaderMissing('Set-Cookie')->assertHeaderMissing('Location');
        $this->assertGuest();
    }

    public function test_https_login_and_remember_cookies_require_secure_transport(): void
    {
        $user = User::factory()->create();
        $response = $this->post('https://station.example/login', [
            'email' => $user->email, 'password' => 'password', 'remember' => 'on',
        ]);
        $this->assertAuthenticatedAs($user);
        $response->assertRedirect()->assertHeader('Strict-Transport-Security', 'max-age=31536000');
        $cookies = $response->headers->getCookies();
        $this->assertGreaterThanOrEqual(3, count($cookies));
        foreach ($cookies as $cookie) {
            $this->assertTrue($cookie->isSecure(), $cookie->getName());
        }
    }

    public function test_loopback_health_needs_no_session_and_legacy_login_only_works_while_pending(): void
    {
        $this->get('http://127.0.0.1/updates/health')->assertOk()->assertHeaderMissing('Set-Cookie');
        $this->get('http://127.0.0.1/login')->assertForbidden();
        $this->app->instance(StationUpdatesControl::class, new class extends StationUpdatesControl {
            public function pending(): bool { return true; }
        });
        $this->get('http://127.0.0.1/login')->assertOk()->assertSee('name="email"', false)
            ->assertSee('name="password"', false)->assertHeaderMissing('Set-Cookie');
        $this->post('http://127.0.0.1/login')->assertForbidden();
        $this->get('http://127.0.0.1/login?from=browser')->assertForbidden();
        $this->withHeader('Authorization', 'Bearer fixture')->get('http://127.0.0.1/login')->assertForbidden();
    }

    public function test_an_integration_token_is_accepted_only_on_https(): void
    {
        $token = User::factory()->create()->createToken('test-integration', ['read'])->plainTextToken;
        $this->withToken($token)->getJson('https://station.example/api/projects')->assertOk();
        $this->withToken($token)->getJson('http://station.example/api/projects')->assertForbidden()
            ->assertHeaderMissing('Location')->assertHeaderMissing('Set-Cookie');
    }

    public function test_https_cutover_retires_old_browser_sessions_and_preserves_integration_tokens(): void
    {
        $user = User::factory()->create(['remember_token' => 'previous-browser-remember-token']);
        $token = $user->createToken('fixture-integration', ['read'])->plainTextToken;
        $sessionId = str_repeat('a', 40);
        \Illuminate\Support\Facades\DB::table('sessions')->insert(['id' => $sessionId, 'user_id' => $user->id,
            'payload' => '', 'last_activity' => time()]);
        $this->assertStringEndsWith('_tls1', config('session.cookie'));
        $migration = require database_path('migrations/2026_12_07_140000_retire_plaintext_browser_sessions.php');
        $migration->up();
        $this->assertDatabaseMissing('sessions', ['id' => $sessionId]);
        $this->assertDatabaseHas('users', ['id' => $user->id, 'remember_token' => null]);
        $legacy = substr(config('session.cookie'), 0, -strlen('_tls1'));
        $this->withCookie($legacy, $sessionId)->withCookie(auth()->guard('web')->getRecallerName(),
            $user->id.'|previous-browser-remember-token|'.$user->getAuthPassword())
            ->get('https://station.example/settings')->assertRedirect('https://station.example/login');
        $this->withToken($token)->getJson('https://station.example/api/projects')->assertOk();
    }

    public function test_dedicated_module_tls_host_keeps_the_stand_guard_and_cannot_serve_management(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'cms-origin');
        try {
            file_put_contents($file, "https://management.example:9443\n");
            $this->app->instance(\App\Support\ManagementOrigin::class, new \App\Support\ManagementOrigin($file));
            $module = 'https://172.20.0.1:8444';
            $router = $this->app['router'];
            // The module TLS listener is released separately. Exercise its route group on either baseline.
            if (!isset($router->getRoutes()->getRoutesByMethod()['GET']['scriptexecute/secure'])) {
                $router->middleware('stand')->get('/scriptexecute/secure', fn () => response()->noContent());
            }
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10']);
            foreach ([['GET', '/scriptexecute/secure'], ['POST', '/station-setup']] as [$method, $path]) {
                $this->call($method, $module.$path)->assertForbidden()->assertSeeText('stand network')
                    ->assertHeaderMissing('Set-Cookie');
            }
            $this->withServerVariables(['REMOTE_ADDR' => '172.20.1.15']);
            $this->post($module.'/station-setup')->assertForbidden()->assertSeeText('Invalid station setup request.')
                ->assertHeaderMissing('Set-Cookie');
            $this->get('http://172.20.0.1/scriptexecute/secure')->assertForbidden()->assertHeaderMissing('Set-Cookie');
            foreach (['/login', '/api/projects', '/scriptexecute/secure/extra'] as $path) {
                $this->get($module.$path)->assertStatus(421)->assertHeaderMissing('Set-Cookie');
            }
        } finally {
            unlink($file);
        }
    }

    public function test_plain_http_keeps_the_stand_callbacks_sessionless(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '172.20.1.15']);
        $this->post('http://172.20.0.1/station-setup')->assertForbidden()->assertHeaderMissing('Set-Cookie');
        $this->get('http://172.20.0.1/scriptexecute?serial=invalid')->assertHeaderMissing('Set-Cookie');
    }

    public function test_only_the_selected_https_login_returns_the_local_probe_proof(): void
    {
        $directory = sys_get_temp_dir().'/cmprov-proof-'.bin2hex(random_bytes(6));
        mkdir($directory, 0700);
        $id = bin2hex(random_bytes(16));
        $proof = bin2hex(random_bytes(32));
        try {
            file_put_contents($directory.'/origin', "https://management.example:9443\n");
            file_put_contents($directory.'/'.$id, "https://candidate.example:9444\n".$proof."\n");
            $this->app->instance(\App\Support\ManagementOrigin::class,
                new \App\Support\ManagementOrigin($directory.'/origin', $directory));
            $candidate = 'https://candidate.example:9444';
            $this->get($candidate.'/login')->assertStatus(421);
            $this->withHeader('X-Cmprovision-Probe', $id);
            $this->get($candidate.'/login')->assertHeader('X-Cmprovision-Proof', $proof);
            $this->get('http://untrusted.example/setup')->assertRedirect('https://management.example:9443/setup');
            $this->get('https://management.example:9443/login')->assertHeaderMissing('X-Cmprovision-Proof');
            $this->get('https://other.example/login')->assertStatus(421)->assertHeaderMissing('X-Cmprovision-Proof');
            $this->get($candidate.'/setup')->assertStatus(421)->assertHeaderMissing('X-Cmprovision-Proof');
            $this->get($candidate.'/login?from=browser')->assertStatus(421)->assertHeaderMissing('X-Cmprovision-Proof');
            $this->get($candidate.'/api/projects')->assertStatus(421);
            $this->post($candidate.'/login')->assertStatus(421);
            $this->withHeader('Authorization', 'Bearer fixture')->get($candidate.'/login')->assertStatus(421);
        } finally {
            unlink($directory.'/'.$id);
            unlink($directory.'/origin');
            rmdir($directory);
        }
    }

    public function test_safe_navigation_uses_the_advertised_origin_and_drops_no_secrets_in_redirects(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'cms-origin');
        try {
            file_put_contents($file, "https://management.example:9443\n");
            $this->app->instance(\App\Support\ManagementOrigin::class, new \App\Support\ManagementOrigin($file));
            $this->get('http://fixture.invalid/setup')->assertRedirect('https://management.example:9443/setup')
                ->assertHeaderMissing('Set-Cookie');
            foreach (['dashboard', 'ports', 'cms', 'images', 'projects', 'settings', 'console'] as $page) {
                $this->get('http://fixture.invalid/'.$page)->assertRedirect('https://management.example:9443/'.$page)
                    ->assertHeaderMissing('Set-Cookie');
            }
            $this->get('http://fixture.invalid/dashboard?from=browser')->assertForbidden()->assertHeaderMissing('Location');
            $this->post('http://fixture.invalid/dashboard')->assertForbidden()->assertHeaderMissing('Location');
            $this->get('http://fixture.invalid/settings/backup')->assertForbidden()->assertHeaderMissing('Location');
            $this->get('https://fixture.invalid/login')->assertStatus(421)->assertHeaderMissing('Set-Cookie');
            $this->get('http://fixture.invalid/login?from=browser')->assertForbidden()->assertHeaderMissing('Location');
            $this->withHeader('Authorization', 'Bearer fixture')->get('http://fixture.invalid/login')
                ->assertForbidden()->assertHeaderMissing('Location');
        } finally {
            unlink($file);
        }
    }
}
