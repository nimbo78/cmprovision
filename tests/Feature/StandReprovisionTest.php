<?php

namespace Tests\Feature;

use App\Models\{Cm, Image, Project, ReprovisionOperation, Setting, User};
use App\Services\Sensor\{ReprovisionIntent, ReprovisionStation, SensorShell};
use App\Services\SensorAddress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\Support\{FakeReprovisionStation, FakeSensorShell};
use Tests\TestCase;

class StandReprovisionTest extends TestCase
{
    use RefreshDatabase, \Tests\Support\ReprovisionImage;

    private string $leases;
    private FakeSensorShell $shell;
    private Cm $cm;
    private Project $project;
    private User $operator;
    private const SCOPES = ['stand:read', 'stand:reprovision'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->operator = User::factory()->create();
        $this->withToken($this->operator->createToken('test', self::SCOPES)->plainTextToken);
        $image = $this->reprovisionImage('lab.img.gz');
        $this->project = Project::create(['name'=>'Lab', 'device'=>'cm4', 'storage'=>'/dev/mmcblk0',
            'image_id'=>$image->id, 'label_moment'=>'never']);
        Setting::updateOrCreate(['key'=>'active_project'], ['value'=>$this->project->id]);
        $this->app->instance(SensorShell::class, $this->shell = new FakeSensorShell);
        $this->shell->identity['agent'] = '2';
        $this->shell->identity += $this->shell->inspection;
        $this->cm = Cm::create(['serial'=>$this->shell->identity['serial'], 'mac'=>$this->shell->identity['mac'],
            'phase'=>'done', 'storage'=>33554432, 'cid'=>$this->shell->identity['cid'], 'project_id'=>$this->project->id,
            'provisioning_storage'=>'/dev/mmcblk0', 'provisioning_started_at'=>now()->subMinutes(10)]);
        $this->leases = tempnam(sys_get_temp_dir(), 'automation-lease-');
        file_put_contents($this->leases, '0 '.$this->cm->mac.' 172.20.0.10 test-sensor *');
        $this->app->instance(SensorAddress::class, new SensorAddress($this->leases, []));
        $this->app->instance(ReprovisionStation::class, new FakeReprovisionStation);
    }

    protected function tearDown(): void
    {
        if (isset($this->leases)) unlink($this->leases);
        parent::tearDown();
    }

    private function plan(): array
    {
        return ['serial'=>$this->cm->serial, 'project_id'=>$this->project->id];
    }

    private function prepare(): string
    {
        $op = $this->postJson('/api/v1/reprovisions', $this->plan())->assertOk()
            ->assertJsonPath('state','checked')->assertJsonPath('image.filename','lab.img.gz')
            ->assertJsonPath('storage','/dev/mmcblk0')->assertJsonPath('serial',$this->cm->serial)
            ->assertDontSee($this->cm->cid)->assertDontSee($this->project->image->filename_on_server)->json('operation_id');
        $this->assertSame(0, $this->shell->wipes());
        return $op;
    }

    private function approval(): array
    {
        return ['confirm_serial'=>$this->cm->serial, 'project_id'=>$this->project->id];
    }

    public function test_changing_station_setup_after_review_blocks_erase(): void
    {
        $id = $this->prepare();
        $this->project->forceFill(['station_setup' => ['name' => 'example']])->save();
        $this->postJson("/api/v1/reprovisions/$id/confirm", $this->approval())->assertConflict();
        $this->assertSame(0, $this->shell->wipes());
    }

    public function test_reordering_scripts_of_equal_priority_after_review_blocks_erase(): void
    {
        foreach ([1, 2] as $position) {
            $script = \App\Models\Script::create(['name' => 'task-'.$position, 'script_type' => 'postinstall',
                'priority' => 50, 'bg' => false, 'script' => 'true']);
            $this->project->scripts()->attach($script, ['position' => $position]);
        }
        $id = $this->prepare();
        $this->project->scripts()->updateExistingPivot($script->id, ['position' => 0]);
        $this->postJson("/api/v1/reprovisions/$id/confirm", $this->approval())->assertConflict();
        $this->assertSame(0, $this->shell->wipes());
    }

    public function test_incomplete_pieces_copy_blocks_erase(): void
    {
        $image = $this->project->image;
        $image->split_filename = $image->filename_on_server;
        $image->split_offsets = json_encode([0, 10, $image->filesize() + 1]);
        $image->save();
        $this->project->update(['split_image' => true]);
        $this->postJson('/api/v1/reprovisions', $this->plan())->assertConflict();
        $this->assertSame(0, $this->shell->wipes());
    }

    public function test_missing_source_blocks_both_preparation_and_confirmed_erase(): void
    {
        $id = $this->prepare();
        unlink($this->project->image->imagepath());
        $this->postJson("/api/v1/reprovisions/$id/confirm", $this->approval())->assertConflict();
        $this->postJson('/api/v1/reprovisions', $this->plan())->assertConflict();
        $this->assertSame(0, $this->shell->wipes());
    }

    public function test_exact_preview_token_and_confirmation_are_required_and_dispatch_is_idempotent(): void
    {
        $id = $this->prepare();
        $url = "/api/v1/reprovisions/$id";
        $this->postJson("$url/confirm", ['confirm_serial'=>str_repeat('a', 16)] + $this->approval())->assertConflict();
        $this->postJson("$url/confirm", ['project_id'=>999] + $this->approval())->assertConflict();
        $this->postJson("$url/confirm", ['force'=>true] + $this->approval())->assertUnprocessable();
        $this->postJson("$url/confirm", [])->assertUnprocessable();
        $this->assertSame(0, $this->shell->wipes());
        $this->postJson("$url/confirm", $this->approval())->assertOk()->assertJsonPath('state','waiting');
        $this->postJson("$url/confirm", $this->approval())->assertOk()->assertJsonPath('state','waiting');
        $this->assertSame(1, $this->shell->wipes());
        ReprovisionIntent::started($this->cm);
        $this->getJson($url)->assertOk()->assertJsonPath('state','booted')->assertJsonMissingPath('context');
    }

    public function test_another_token_of_the_same_user_cannot_confirm_or_inspect_the_operation(): void
    {
        $id = $this->prepare();
        Auth::forgetGuards();
        $this->withToken($this->operator->createToken('other', self::SCOPES)->plainTextToken);
        $this->getJson("/api/v1/reprovisions/$id")->assertNotFound();
        $this->postJson("/api/v1/reprovisions/$id/confirm", $this->approval())->assertNotFound();
        $this->assertSame(0, $this->shell->wipes());
    }

    public function test_expired_changed_or_unverified_targets_never_dispatch(): void
    {
        $id = $this->prepare();
        $this->travel(121)->seconds();
        $this->postJson("/api/v1/reprovisions/$id/confirm", $this->approval())->assertConflict();
        $id = $this->prepare();
        $this->project->update(['name'=>'Changed']);
        $this->postJson("/api/v1/reprovisions/$id/confirm", $this->approval())->assertConflict();
        $id = $this->prepare();
        $this->shell->identity['cid'] = str_repeat('b', 32);
        $this->postJson("/api/v1/reprovisions/$id/confirm", $this->approval())->assertConflict();
        $this->assertSame(0, $this->shell->wipes());
    }

    public function test_the_api_never_uses_saved_passwords_or_offers_a_boot_override(): void
    {
        $this->postJson('/api/v1/reprovisions', ['project_id'=>true] + $this->plan())->assertUnprocessable();
        $this->postJson('/api/v1/reprovisions', ['project_id'=>999] + $this->plan())->assertConflict();
        $this->postJson('/api/v1/reprovisions', ['password'=>'unused'] + $this->plan())->assertUnprocessable();
        $this->assertEmpty($this->shell->calls);
        $this->shell->keyStatus = 'denied';
        $this->postJson('/api/v1/reprovisions', $this->plan())->assertConflict();
        $this->assertEmpty($this->shell->accountAttempts);
        $this->shell->keyStatus = 'ok';
        foreach (['0xf1','unknown'] as $boot) {
            $this->shell->identity['boot_order'] = $boot;
            $this->postJson('/api/v1/reprovisions', $this->plan())->assertConflict()->assertJsonMissingPath('operation_id');
            $id = ReprovisionOperation::orderByDesc('rowid')->first()->id;
            $this->postJson("/api/v1/reprovisions/$id/confirm", $this->approval())->assertConflict();
        }
        $this->assertSame(0, $this->shell->wipes());
    }

    public function test_cm5_active_runs_and_changed_modules_are_refused(): void
    {
        $this->cm->update(['phase'=>'write']);
        $this->postJson('/api/v1/reprovisions', $this->plan())->assertConflict();
        $this->cm->update(['phase'=>'done','model'=>'Raspberry Pi Compute Module 5 Rev 1.0']);
        $this->postJson('/api/v1/reprovisions', $this->plan())->assertConflict();
        $this->assertEmpty($this->shell->calls);
        $this->cm->update(['model'=>null]);
        $this->shell->identity['serial'] = str_repeat('b', 16);
        $this->postJson('/api/v1/reprovisions', $this->plan())->assertConflict();
        $this->assertSame(0, $this->shell->wipes());
    }

    public function test_mcp_prepare_and_confirm_share_rest_state_and_unknown_dispatch_is_never_repeated(): void
    {
        $invoke = fn ($name, $args) => $this->postJson('/api/mcp', ['jsonrpc'=>'2.0','id'=>1,
            'method'=>'tools/call','params'=>['name'=>'cmprovision_'.$name, 'arguments'=>$args]])->assertOk();
        $tools = $this->postJson('/api/mcp', ['jsonrpc'=>'2.0','id'=>2,'method'=>'tools/list'])->json('result.tools');
        $this->assertTrue(collect($tools)->firstWhere('name', 'cmprovision_confirm_reprovision')['annotations']['destructiveHint']);
        $id = $invoke('prepare_reprovision',$this->plan())->assertJsonPath('result.structuredContent.state','checked')
            ->json('result.structuredContent.operation_id');
        $this->assertSame(0, $this->shell->wipes());
        $this->shell->wipeStatus = 'error';
        $args = ['operation_id'=>$id] + $this->approval();
        $invoke('confirm_reprovision',$args)->assertJsonPath('result.structuredContent.state','unknown');
        $invoke('confirm_reprovision',$args)->assertJsonPath('result.structuredContent.state','unknown');
        $this->travel(61)->seconds();
        $this->postJson('/api/v1/reprovisions', $this->plan())->assertConflict();
        $this->getJson("/api/v1/reprovisions/$id")->assertJsonPath('state','unknown');
        $this->assertSame(1, $this->shell->wipes());
    }
}
