<?php

namespace Tests\Feature;

use App\Models\{Cm, EthernetSwitch, Image, Project, Setting, User};
use App\Services\Switch\Stand;
use App\Support\ModuleDiagnostics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Laravel\Jetstream\Http\Livewire\ApiTokenManager;
use Livewire\Livewire;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\PoeStand;
use Tests\TestCase;

class StandApiTest extends TestCase
{
    use RefreshDatabase, PoeStand;

    private function token(array $scopes = ['stand:read']): void
    {
        Auth::forgetGuards();
        $this->withToken(User::factory()->create()->createToken('test', $scopes)->plainTextToken);
    }

    private function rpc(string $method, array $params = [])
    {
        return $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params]);
    }

    public function test_bearer_tokens_cannot_open_browser_pages(): void
    {
        $this->token();
        foreach (['/dashboard', '/settings', '/scripts', '/diagnostics', '/user/api-tokens'] as $page) {
            $this->getJson($page)->assertUnauthorized();
        }
    }

    public function test_bearer_only_and_stand_tokens_are_isolated_from_legacy_data_and_mutations(): void
    {
        $this->getJson('/api/v1/station')->assertUnauthorized();
        $this->rpc('tools/list')->assertUnauthorized();
        $this->token(['*']);
        $this->getJson('/api/projects')->assertOk();
        $this->getJson('/api/v1/station')->assertForbidden();
        $this->token([]);
        $this->getJson('/api/scripts')->assertForbidden();
        $this->token(['update']);
        $this->getJson('/api/projects')->assertForbidden();
        $this->token(['read', 'update']);
        $this->rpc('tools/list')->assertForbidden();
        $this->token(['stand:reprovision']);
        $this->getJson('/api/v1/station')->assertForbidden();
        $this->token(['stand:read', 'read', 'update']);
        $this->getJson('/api/scripts')->assertForbidden();
        $this->getJson('/api/cms')->assertForbidden();
        $this->patchJson('/api/projects/1', ['name' => 'changed'])->assertForbidden();
        $this->getJson('/api/v1/station')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson('/api/v1/reprovisions/'.str_repeat('a',32))->assertForbidden();
        $this->postJson('/api/v1/reprovisions', [], [], JSON_FORCE_OBJECT)->assertForbidden();
    }

    public function test_token_manager_grants_only_the_permissions_selected_and_browser_sessions_are_rejected(): void
    {
        $this->actingAs($user = User::factory()->create());
        Livewire::test(ApiTokenManager::class)
            ->assertSee('stand:read')->assertSee('stand:usb')->assertSee('stand:reprovision')->assertSee('/api/mcp')
            ->set('createApiTokenForm', ['name'=>'Lab reader', 'permissions'=>['stand:read']])
            ->call('createApiToken')->assertHasNoErrors();
        $this->assertSame(['stand:read'], $user->tokens()->first()->abilities);
        $this->getJson('/api/v1/station')->assertForbidden();
        $this->rpc('tools/list')->assertForbidden();
    }

    public function test_transport_validation_and_revocation_apply_to_both_protocols(): void
    {
        $token = User::factory()->create()->createToken('test', ['stand:read']);
        $this->withToken($token->plainTextToken);
        $this->getJson('http://localhost/api/v1/station')->assertForbidden();
        $this->postJson('http://localhost/api/mcp', [])->assertForbidden();
        $this->post('https://localhost/api/mcp', ['method'=>'tools/list'])->assertStatus(415);
        $this->postJson('/api/mcp?token=bogus', [])->assertUnprocessable();
        $this->getJson('/api/v1/modules/10000000abcdef01?serial=10000000abcdef02')->assertUnprocessable();
        $this->withHeader('Origin', 'https://other.example.test')->getJson('/api/v1/station')->assertForbidden();
        $this->withoutHeader('Origin')->getJson('/api/v1/station')->assertOk();
        $token->accessToken->delete();
        Auth::forgetGuards();
        $this->getJson('/api/v1/station')->assertUnauthorized();
        $this->rpc('tools/list')->assertUnauthorized();
    }

    public function test_modules_are_paginated_filtered_and_redacted_with_shared_progress(): void
    {
        $this->token();
        $cm = $this->stand();
        $diagnostics = ModuleDiagnostics::parse("CMPROVISION_DIAGNOSTICS_V1\ncontext=failure\nserial=$cm->serial\n"
            ."target=/dev/mmcblk0\ncard_type=MMC\nblock=present\nlife_time=0x09 0x02\n[kernel]\nSECRET", $cm);
        $cm->update(['eeprom_result' => 'failed', 'phase_detail' => 'Error during preinstall. Return code 1.',
            'storage_diagnostics' => $diagnostics,
            'pre_script_output' => 'No EEPROM/flash device found SECRET', 'report_token' => 'SECRET',
            'hostname' => 'sensor-lab', 'post_script_output' => 'SECRET', 'diagnostics_token' => 'SECRET']);
        $active = Cm::create(['serial' => '10000000abcdef02', 'mac' => '02:00:00:00:00:02', 'phase' => 'verify',
            'progress_bytes' => 6000, 'progress_total' => 12000, 'phase_started_at' => now()->subSeconds(3),
            'provisioning_started_at' => now()->subMinute(), 'progress_updated_at' => now(), 'usb_fallback' => true]);
        $this->getJson('/api/v1/modules?limit=1')->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('next_after', $cm->id)->assertJsonMissingPath('items.0.pre_script_output');
        $this->getJson('/api/v1/modules?after='.$cm->id)->assertOk()->assertJsonPath('next_after', null)
            ->assertJsonPath('items.0.serial', $active->serial)->assertJsonPath('items.0.progress.bytes_per_second', 2000)
            ->assertJsonPath('items.0.progress.percent', $active->runProgress()->percent)
            ->assertJsonPath('items.0.usb_fallback', true);
        $this->getJson('/api/v1/modules?phase=failed&q=LAB')->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.cause', 'SPI flash not detected (flashrom)')->assertDontSee('SECRET');
        $this->getJson('/api/v1/modules?limit=2000')->assertUnprocessable();
        $this->getJson('/api/v1/modules?phase=typo')->assertUnprocessable();
        $this->getJson('/api/v1/modules?unrecognized=1')->assertUnprocessable();
        $this->getJson('/api/v1/modules/10000000abcdef03')->assertNotFound();
        $this->getJson('/api/v1/modules/'.$cm->serial)->assertOk()->assertJsonStructure(['hardware', 'issues'])
            ->assertJsonPath('hardware.wear', '80-90%')->assertJsonPath('issues.0.code', 'emmc_wear')
            ->assertDontSee('SECRET')->assertJsonMissingPath('storage_diagnostics');
    }

    public function test_usb_preparation_is_distinct_from_a_completed_image_and_writer_details_remain_private(): void
    {
        $this->token();
        $cm = $this->stand();
        $cm->update(['phase'=>'done', 'usb_prep_at'=>now()]);
        $url = '/api/v1/modules/'.$cm->serial;
        $this->getJson($url)->assertJsonPath('outcome','prepared');
        $cm->update(['usb_prep_at'=>null]);
        $this->getJson($url)->assertJsonPath('outcome','done');
        $cm->update(['phase'=>'failed', 'phase_detail'=>'Error during dd. Diagnosis: the decompressor stopped accepting data. Codes: SECRET.']);
        $this->getJson($url)->assertJsonPath('outcome','failed')->assertJsonPath('cause','Decompressor stopped')->assertDontSee('SECRET');
    }

    public function test_shared_request_limit_includes_mcp(): void
    {
        $this->token();
        $remaining = $this->getJson('/api/v1/images')->assertOk()->headers->get('X-RateLimit-Remaining');
        $this->assertSame('59', $remaining);
        $this->rpc('tools/list')->assertOk()->assertHeader('X-RateLimit-Remaining', '58');
    }

    public function test_active_project_and_image_metadata_never_return_scripts_urls_or_setup(): void
    {
        $this->token();
        $image = Image::forceCreate(['filename'=>'test.img.gz','filename_extension'=>'gz','filename_on_server'=>'SECRET.gz',
            'download_url' => 'https://storage.example.test/SECRET','sha256'=>str_repeat('a',64),'uncompressed_size'=>123]);
        $project = Project::forceCreate(['name'=>'Lab','device'=>'cm4','storage'=>'/dev/mmcblk0','image_id'=>$image->id,
            'label_moment'=>'never', 'station_setup' => ['SECRET'], 'eeprom_settings' => 'SECRET']);
        Setting::updateOrCreate(['key'=>'active_project'], ['value'=>$project->id]);
        $this->getJson('/api/v1/projects')->assertOk()->assertJsonPath('items.0.active', true)
            ->assertJsonPath('items.0.image_id', $image->id)->assertDontSee('SECRET');
        $this->getJson('/api/v1/images')->assertOk()->assertJsonPath('items.0.ready', false)->assertDontSee('SECRET');
        $image->filename_on_server = uniqid('stand-').'.gz';
        $image->save();
        file_put_contents($image->imagepath(), gzencode('sample'));
        try {
            $this->getJson('/api/v1/images')->assertOk()->assertJsonPath('items.0.ready', true)->assertDontSee('SECRET');
        } finally {
            unlink($image->imagepath());
        }
        $this->getJson('/api/v1/station')->assertOk()->assertJsonPath('active_project.id', $project->id)
            ->assertJsonPath('usb_mode', 'off')->assertDontSee('SECRET');
    }

    public function test_switch_ports_share_the_cache_and_do_not_reveal_configuration_or_revive_disabled_switches(): void
    {
        $this->token();
        $cm = $this->stand(['snmp_write_community'=>'SECRET']);
        $id = EthernetSwitch::first()->id;
        $this->getJson('/api/v1/switches')->assertOk()->assertJsonPath('items.0.poll','waiting');
        $this->assertEmpty($this->fake->walks);
        Stand::current();
        $walks = $this->fake->walks;
        $this->getJson('/api/v1/switches')->assertOk()->assertJsonPath('items.0.name','sw01')
            ->assertJsonPath('items.0.poll', 'ok')->assertDontSee('SECRET');
        $this->getJson("/api/v1/switches/$id/ports")->assertOk()->assertDontSee('SECRET')
            ->assertJsonFragment(['name'=>'GE0/0/3','serials'=>[$cm->serial],'watts'=>6.9,'link_up'=>true]);
        $key = 'switch-snapshot:'.EthernetSwitch::find($id)->host;
        $snapshot = cache($key);
        $snapshot['error'] = ['message'=>'SECRET', 'since'=>time()];
        cache([$key => $snapshot], 60);
        $this->getJson("/api/v1/switches/$id/ports")->assertJsonPath('switch.poll','offline')
            ->assertJsonCount(0, 'items')->assertDontSee('SECRET');
        EthernetSwitch::whereKey($id)->update(['enabled'=>false]);
        $this->getJson("/api/v1/switches/$id/ports")->assertOk()->assertJsonPath('switch.poll','disabled')->assertJsonCount(0,'items');
        $this->assertSame($walks, $this->fake->walks);
    }

    public function test_mcp_handshake_discovery_and_tool_calls_follow_the_same_contract(): void
    {
        $this->token();
        $this->rpc('initialize', ['protocolVersion'=>'2025-11-25','capabilities'=>(object)[],
            'clientInfo'=>['name'=>'test','version'=>'1']])->assertOk()->assertJsonPath('result.serverInfo.name','cmprovision');
        $this->postJson('/api/mcp', ['jsonrpc'=>'2.0','method'=>'notifications/initialized'])->assertStatus(202);
        $tools = $this->rpc('tools/list')->assertOk()->json('result.tools');
        $this->assertCount(8, $tools);
        foreach ($tools as $tool) {
            $this->assertTrue($tool['annotations']['readOnlyHint']);
            $this->assertFalse($tool['annotations']['destructiveHint']);
        }
        $this->assertNotContains('cmprovision_confirm_reprovision', array_column($tools, 'name'));
        $this->rpc('tools/call', ['name'=>'cmprovision_confirm_reprovision'])->assertStatus(400);
        $cm = $this->stand();
        $args = ['name'=>'cmprovision_get_module','arguments'=>['serial'=>$cm->serial]];
        $this->assertSame($this->getJson('/api/v1/modules/'.$cm->serial)->json(),
            $this->rpc('tools/call', $args)->assertOk()->json('result.structuredContent'));
        $this->rpc('tools/call', ['name'=>'cmprovision_list_modules','arguments'=>['phase'=>'bogus']])
            ->assertOk()->assertJsonPath('result.isError', true);
        $this->withHeader('Origin', 'https://untrusted.example.test')->rpc('tools/list')->assertForbidden();
    }

    public function test_openapi_paths_inputs_and_names_match_laravel_and_mcp(): void
    {
        $this->token(['stand:read', 'stand:usb', 'stand:reprovision']);
        $spec = Yaml::parseFile(base_path('docs/openapi.yaml'));
        $routes = collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with($route->uri(), 'api/v1/'))->keyBy('uri');
        $tools = collect($this->rpc('tools/list')->assertOk()->json('result.tools'))->keyBy('name');
        $this->assertCount(count($spec['paths']), $routes);
        $this->assertCount(count($spec['paths']), $tools);
        foreach ($spec['paths'] as $path => $methods) {
            $route = $routes[ltrim($path, '/')];
            $verb = array_key_first($methods);
            $endpoint = $methods[$verb];
            $this->assertContains(strtoupper($verb), $route->methods());
            $this->assertSame($route->defaults['action']->value, $endpoint['operationId']);
            $schema = $tools['cmprovision_'.$endpoint['operationId']]['inputSchema'];
            $body = $endpoint['requestBody']['content']['application/json']['schema'] ?? [];
            $fields = array_keys($body['properties'] ?? []);
            $required = $body['required'] ?? [];
            foreach ($endpoint['parameters'] ?? [] as $param) {
                if (isset($param['$ref']))
                    $param = $spec['components']['parameters'][basename($param['$ref'])];
                $fields[] = $param['name'];
                if ($param['required'] ?? false)
                    $required[] = $param['name'];
            }
            $this->assertEqualsCanonicalizing($fields, array_keys($schema['properties'] ?? []), $path);
            $this->assertEqualsCanonicalizing($required, $schema['required'] ?? [], $path);
        }
    }
}
