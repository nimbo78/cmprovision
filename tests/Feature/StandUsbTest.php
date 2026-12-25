<?php

namespace Tests\Feature;

use App\Models\{Cm, Project, User};
use App\Services\Switch\{Poe, Stand, SwitchSnapshot};
use App\Services\UsbDiagnostics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\Support\{SendsModuleReports, UsbBatchFixture};
use Tests\TestCase;

class StandUsbTest extends TestCase
{
    use RefreshDatabase, UsbBatchFixture, SendsModuleReports, \Tests\Support\PoeStand;

    private function token(array $abilities = ['stand:read', 'stand:usb']): void
    {
        Auth::forgetGuards();
        $this->withToken(User::factory()->create()->createToken('fixture', $abilities)->plainTextToken);
    }

    private function rpc(string $tool, array $args = [])
    {
        return $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'cmprovision_'.$tool, 'arguments' => (object) $args]]);
    }

    public function test_usb_control_requires_both_explicit_scopes_and_does_not_grant_reprovision_or_legacy_access(): void
    {
        $this->token(['stand:usb', 'read']);
        $this->getJson('/api/projects')->assertForbidden();
        $this->getJson('/api/v1/usb')->assertForbidden();
        foreach ([['stand:read'], ['stand:read', '*', 'stand:reprovision']] as $scopes) {
            $this->token($scopes);
            $this->getJson('/api/v1/usb')->assertOk()->assertJsonPath('mode', 'off');
            foreach (['start-prep' => 'start_usb_prep', 'start-eth' => 'start_usb_eth', 'stop' => 'stop_usb',
                'mark-interrupted' => 'mark_interrupted', 'flash-again' => 'flash_again'] as $path => $tool) {
                $this->postJson('/api/v1/usb/'.$path, [], [], JSON_FORCE_OBJECT)->assertForbidden();
                $this->rpc($tool)->assertStatus(400);
            }
        }
        $this->token();
        $this->postJson('/api/v1/reprovisions', [], [], JSON_FORCE_OBJECT)->assertForbidden();
        $this->rpc('confirm_reprovision')->assertStatus(400);
        $tools = $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'])
            ->assertOk()->json('result.tools');
        $this->assertCount(13, $tools);
        $this->assertCount(5, array_filter($tools, fn ($tool) => !$tool['annotations']['readOnlyHint']));
        $this->assertFalse($this->prep->active());
        $this->assertSame([], $this->rpibootActions);
    }

    public function test_bootloader_only_starts_in_one_call_and_stop_checks_the_current_timer(): void
    {
        $this->token();
        $this->freezeTime();
        $this->postJson('/api/v1/usb/start-prep', ['project_id' => 1])->assertUnprocessable();
        foreach (['', '[', '[]', 'null', 'true'] as $invalid) {
            $this->call('POST', '/api/v1/usb/start-prep', [], [], [], [
                'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
                'HTTP_AUTHORIZATION' => $this->defaultHeaders['Authorization'],
            ], $invalid)->assertUnprocessable();
        }
        $this->assertSame([], $this->rpibootActions);
        $start = $this->postJson('/api/v1/usb/start-prep', [], [], JSON_FORCE_OBJECT)->assertOk()
            ->assertJsonPath('mode', 'usb_prep')->assertJsonPath('batch_id', null)
            ->assertJsonPath('rpiboot', 'active')->assertJsonPath('until', now()->addHour()->timestamp)->json();
        $this->rpc('start_usb_prep')->assertJsonPath('result.isError', true);
        $this->postJson('/api/v1/usb/start-eth', ['project_id' => $this->project->id])->assertConflict();
        $this->postJson('/api/v1/usb/stop', [], [], JSON_FORCE_OBJECT)->assertUnprocessable();
        $this->postJson('/api/v1/usb/stop', ['until' => $start['until'], 'batch_id' => (string) Str::uuid()])->assertUnprocessable();
        $this->travel(1)->minute();
        $this->prep->touch();
        $this->postJson('/api/v1/usb/stop', ['until' => $start['until']])->assertConflict();
        $this->assertTrue($this->prep->active());
        Cm::create(['serial' => '0000000000000001', 'mac' => '02:00:00:00:00:01',
            'usb_prep_at' => now(), 'phase' => 'done', 'phase_detail' => 'PRIVATE']);
        $this->getJson('/api/v1/usb')->assertOk()->assertJsonPath('recent_prep.0.phase', 'done')
            ->assertJsonPath('recent_prep.0.mac', '02:00:00:00:00:01')
            ->assertJsonPath('recent_prep.0.started_at', now()->timestamp)->assertDontSee('PRIVATE');
        $this->rpc('stop_usb', ['until' => $this->prep->until()])->assertOk()
            ->assertJsonPath('result.structuredContent.mode', 'off')->assertJsonPath('result.structuredContent.rpiboot', 'inactive');
        $this->assertSame(['start', 'stop'], $this->rpibootActions);
    }

    public function test_batch_starts_directly_with_the_selected_project_and_only_retries_the_requested_attempt(): void
    {
        $this->token();
        $this->rpc('start_usb_eth')->assertJsonPath('result.isError', true);
        $this->postJson('/api/v1/usb/start-eth', ['project_id' => $this->project->id + 1])->assertConflict();
        $this->assertFalse($this->prep->active());
        $previous = Project::getActiveId();
        $start = $this->rpc('start_usb_eth', ['project_id' => $this->project->id])->assertOk()
            ->assertJsonPath('result.structuredContent.mode', 'usb_eth')
            ->assertJsonPath('result.structuredContent.project_id', $this->project->id)
            ->assertJsonPath('result.structuredContent.image', 'example.img.gz')
            ->assertDontSee('eeprom_path')->assertDontSee('fingerprint')->json('result.structuredContent');
        $this->assertSame($previous, Project::getActiveId());
        $batch = $this->prep->batch();
        $this->assertSame($batch['id'], $start['batch_id']);
        $board = $this->board($batch, 1, 'done');
        $other = $this->board($batch, 2, 'running');
        $first = $this->getJson('/api/v1/usb?limit=1')->assertOk()->assertJsonCount(1, 'boards')
            ->assertJsonPath('boards.0.mac', $board->mac)
            ->assertJsonPath('boards.0.can_flash_again', true)->assertJsonPath('next_after_serial', $board->serial)
            ->assertDontSee('report_token')->assertDontSee($board->run)->assertDontSee('usb.example.test')->json();
        $this->rpc('get_usb_status', ['after_serial' => $first['next_after_serial']])
            ->assertJsonPath('result.structuredContent.boards.0.mac', $other->mac)
            ->assertJsonPath('result.structuredContent.boards.0.serial', $other->serial)
            ->assertJsonPath('result.structuredContent.next_after_serial', null);
        $args = ['batch_id' => $batch['id'], 'serial' => $board->serial, 'attempt' => 1];
        $this->postJson('/api/v1/usb/flash-again', ['attempt' => 2] + $args)->assertConflict();
        $this->postJson('/api/v1/usb/flash-again', ['batch_id' => (string) Str::uuid()] + $args)->assertConflict();
        $this->postJson('/api/v1/usb/flash-again', ['serial' => $other->serial] + $args)->assertConflict();
        $this->postJson('/api/v1/usb/flash-again', $args)->assertOk()->assertJsonPath('boards.0.state', 'retry');
        $this->rpc('flash_again', $args)->assertJsonPath('result.structuredContent.boards.0.state', 'retry');
        $this->assertSame(1, $board->fresh()->attempt);
        $this->postJson('/api/v1/usb/stop', ['batch_id' => (string) Str::uuid()])->assertConflict();
        $this->postJson('/api/v1/usb/stop', ['until' => now()->timestamp])->assertConflict();
        $this->postJson('/api/v1/usb/stop', ['batch_id' => $batch['id']])->assertOk()->assertJsonPath('mode', 'off')
            ->assertJsonCount(1, 'boards')->assertJsonPath('boards.0.serial', $other->serial);
        $this->assertSame('running', $other->fresh()->state);
        $this->assertSame('cancelled', $board->fresh()->state);
        $this->postJson('/api/v1/usb/flash-again', $args)->assertConflict();
    }

    public function test_only_the_silent_matching_attempt_can_be_closed_even_after_stop(): void
    {
        $this->token();
        $batch = $this->startBatch();
        $board = $this->board($batch, 1, 'running');
        $cm = $board->module;
        $cm->update(['phase' => 'write', 'progress_updated_at' => now(), 'progress_bytes' => 512]);
        $row = $this->getJson('/api/v1/usb')->assertJsonPath('boards.0.can_mark_interrupted', false)
            ->assertDontSee($cm->report_token)->json('boards.0');
        $args = array_intersect_key($row, array_flip(['batch_id', 'serial', 'attempt', 'last_report']));
        $this->postJson('/api/v1/usb/mark-interrupted', $args)->assertConflict();
        $this->prep->stop($batch['id']);
        $this->travel(2)->minutes();
        $this->rpc('get_usb_status')->assertJsonPath('result.structuredContent.boards.0.can_mark_interrupted', true);
        $this->postJson('/api/v1/usb/mark-interrupted', ['attempt' => 2] + $args)->assertConflict();
        $cm->update(['progress_updated_at' => now()]);
        $this->travel(2)->minutes();
        $this->rpc('mark_interrupted', $args)->assertJsonPath('result.isError', true);
        $this->assertSame('running', $board->fresh()->state);
        $args['last_report'] = $cm->progress_updated_at->timestamp;
        $this->rpc('mark_interrupted', $args)->assertJsonPath('result.structuredContent.boards', []);
        $this->assertSame('failed', $board->fresh()->state);
        $this->assertSame('failed', $cm->fresh()->phase);
        $this->postJson('/api/v1/usb/mark-interrupted', $args)->assertConflict();
    }

    public function test_removal_closes_the_writer_and_waits_for_a_new_boot_without_a_button(): void
    {
        $this->stand();
        $this->token();
        $batch = $this->startBatch();
        $serial = '000000000000001f';
        $url = '/scriptexecute?serial='.$serial.'&model=CM4&storagesize=62500000&mac=02:00:00:00:00:1f&bootmode=3&cid='.str_repeat('f', 32);
        $this->get($url)->assertOk()->assertSee('Verifying written image');
        $boot = (string) Str::uuid();
        $begin = '/scriptexecute?serial='.$serial.'&usb_project_begin=1&boot_id=';
        $old = $this->moduleReportHeaders($begin);
        $this->get($begin.$boot, $old)->assertOk();
        $progress = '/scriptexecute?serial='.$serial.'&progress=write&sectors=10';
        $this->get($progress, $old)->assertOk();
        $cm = Cm::where('serial', $serial)->firstOrFail();
        $cm->update(['switch_id' => 1, 'switch_port' => 'GE0/0/1']);
        $receiver = $this->partialMock(UsbDiagnostics::class);
        $receiver->shouldReceive('absent')->with($serial)->andReturn(false, true);
        $hello = ['serial' => $serial, 'descriptor_serial' => $serial, 'boot_id' => $boot,
            'event_id' => '-', 'context' => 'idle', 'age' => 0, 'collected' => 0, 'token' => $cm->diagnostics_token];
        $receiver->status($hello);
        $this->travel(65)->seconds();
        $this->fake->tables[''][SwitchSnapshot::OID_IFOPERSTATUS.'.6'] = 2;
        Stand::current();
        $this->artisan('usb-prep:reconcile')->assertSuccessful(); // cable still present
        $this->assertSame('write', $cm->refresh()->phase);
        $this->travel(40)->seconds();
        $this->artisan('usb-prep:reconcile')->assertSuccessful(); // stale switch snapshot
        $this->assertSame('write', $cm->refresh()->phase);
        $this->fake->tables[''][SwitchSnapshot::OID_IFOPERSTATUS.'.6'] = 1;
        Stand::current();
        $this->artisan('usb-prep:reconcile')->assertSuccessful(); // Ethernet still up
        $this->assertSame('write', $cm->refresh()->phase);
        $this->travel(20)->seconds();
        $this->fake->tables[''][SwitchSnapshot::OID_IFOPERSTATUS.'.6'] = 2;
        $this->fake->tables[''][Poe::OID_HW_POWER_STATUS.'.6'] = 'Powered';
        $this->fake->tables[''][Poe::OID_HW_CONSUMING.'.6'] = 3200;
        Stand::current();
        $this->artisan('usb-prep:reconcile')->assertSuccessful(); // no link, but the board is still powered
        $this->assertSame('write', $cm->refresh()->phase);
        $this->travel(20)->seconds();
        $this->fake->tables[''][Poe::OID_HW_POWER_STATUS.'.6'] = 'Detecting';
        $this->fake->tables[''][Poe::OID_HW_CONSUMING.'.6'] = 0;
        Stand::current();
        $walks = $this->fake->walks;
        $this->artisan('usb-prep:reconcile')->assertSuccessful();
        $this->assertSame($walks, $this->fake->walks);
        $this->assertSame('failed', $cm->refresh()->phase);
        $this->get($progress, $old)->assertConflict();
        $this->rpc('get_usb_status')->assertJsonPath('result.structuredContent.boards.0.state', 'interrupted')
            ->assertJsonPath('result.structuredContent.boards.0.can_mark_interrupted', false)
            ->assertJsonPath('result.structuredContent.boards.0.can_flash_again', true);
        $poll = $url.'&usb_batch='.$batch['id'].'&usb_after=1&usb_boot_id=';
        $this->get($url)->assertSee('usb_boot_id=', false)->assertDontSee('blkdiscard');
        $receiver->status(['token' => '-'] + $hello);
        $this->get($poll.$boot)->assertNoContent();
        $next = (string) Str::uuid();
        $receiver->status(['boot_id' => $next, 'token' => '-'] + $hello);
        $this->get($poll.$next)->assertOk()->assertSee('blkdiscard');
        $this->moduleGet($begin.$next)->assertOk();
        $this->rpc('get_usb_status')->assertJsonPath('result.structuredContent.boards.0.attempt', 2)
            ->assertJsonPath('result.structuredContent.boards.0.state', 'running');
    }

    public function test_interruption_then_flash_again_issues_one_verified_script_on_the_next_board_poll(): void
    {
        $this->token();
        $batch = $this->postJson('/api/v1/usb/start-eth', ['project_id' => $this->project->id])->assertOk()->json('batch_id');
        $serial = '000000000000001a';
        $url = '/scriptexecute?serial='.$serial.'&model=CM4&storagesize=62500000&mac=02:00:00:00:00:1a&bootmode=3&cid='.str_repeat('a', 32);
        $this->get($url)->assertOk()->assertSee('Verifying written image');
        $begin = '/scriptexecute?serial='.$serial.'&usb_project_begin=1&boot_id='.Str::uuid();
        $headers = $this->moduleReportHeaders($begin);
        $this->get($begin, $headers)->assertOk();
        $this->moduleGet('/scriptexecute?serial='.$serial.'&progress=write&sectors=1')->assertOk();
        $this->travel(Cm::STALE_AFTER_STREAMING + 1)->seconds();
        $row = $this->rpc('get_usb_status')->assertJsonPath('result.structuredContent.boards.0.can_mark_interrupted', true)
            ->json('result.structuredContent.boards.0');
        $args = ['batch_id' => $batch, 'serial' => $serial, 'attempt' => 1];
        $this->postJson('/api/v1/usb/mark-interrupted', $args + ['last_report' => $row['last_report']])
            ->assertOk()->assertJsonPath('boards.0.state', 'failed')->assertJsonPath('boards.0.can_flash_again', true);
        $this->get($begin, $headers)->assertConflict();
        $poll = $url.'&usb_batch='.$batch.'&usb_after=1';
        $this->get($poll)->assertNoContent();
        $this->rpc('flash_again', $args)->assertJsonPath('result.structuredContent.boards.0.state', 'retry');
        $script = $this->get($poll)->assertOk()->assertSee('Verifying written image')->getContent();
        $this->assertSame($script, $this->get($poll)->assertOk()->getContent());
        $this->postJson('/api/v1/usb/flash-again', $args)->assertConflict();
        $this->getJson('/api/v1/usb')->assertJsonPath('boards.0.attempt', 2)->assertJsonPath('boards.0.state', 'issued');
    }

    public function test_retries_require_an_unchanged_project_and_usb_start_fails_closed(): void
    {
        $this->token();
        $this->rpibootLoad = 'masked';
        $this->rpc('start_usb_prep')->assertJsonPath('result.isError', true);
        $this->assertFalse($this->prep->active());
        $this->rpibootLoad = 'loaded';
        $batch = $this->startBatch();
        $board = $this->board($batch, 1, 'failed');
        $this->project->update(['name' => 'Changed project', 'verify' => true]);
        $this->getJson('/api/v1/usb')->assertJsonPath('boards.0.can_flash_again', false);
        $this->postJson('/api/v1/usb/flash-again', ['batch_id' => $batch['id'], 'serial' => $board->serial, 'attempt' => 1])
            ->assertConflict()->assertDontSee($this->dir);
        $this->assertSame('failed', $board->fresh()->state);
    }
}
