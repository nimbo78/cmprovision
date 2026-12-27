<?php

namespace Tests\Feature;

use App\Models\Cm;
use App\Models\ProductionAttempt;
use App\Models\Project;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ProductionStatisticsTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['app.display_timezone' => 'Europe/Paris']);
        $this->travelTo(now()->setDate(2026, 12, 15)->setTime(8, 0));
        $this->project = Project::create(['name' => 'Bench A', 'device' => 'cm4', 'storage' => '/dev/mmcblk0', 'label_moment' => 'never']);
        Setting::updateOrCreate(['key' => 'active_project'], ['value' => $this->project->id]);
    }

    private function start(int $sensor = 1): Cm
    {
        $serial = sprintf('10000000abc0%04x', $sensor);
        $this->get('/scriptexecute?'.http_build_query(['serial' => $serial, 'model' => 'CM4',
            'mac' => sprintf('02:00:00:12:34:%02x', $sensor), 'storagesize' => 62500000]))->assertOk();
        return Cm::where('serial', $serial)->firstOrFail();
    }

    public function test_new_claim_retains_the_previous_failure_and_counts_a_resume_only_once(): void
    {
        $first = $this->start();
        $first->markFailed('Missing eMMC/SD card.')->save();
        $second = $this->start();
        $second->resumeWrite('Resume', 4096)->save();
        $this->travel(150)->seconds();
        $second->provisioning_complete_at = now();
        $second->setPhase('done')->save();
        $second->touch();
        $this->assertDatabaseCount('production_attempts', 2);
        $this->assertDatabaseHas('production_attempts', ['outcome' => 'failed', 'cause' => 'eMMC/SD not detected']);
        $this->assertSame(1, Cm::count());
        $this->actingAs(User::factory()->create())->get('/production')->assertOk()
            ->assertSee('Bench A')->assertSee('eMMC/SD not detected')->assertSee('2:30')
            ->assertViewHas('total', fn ($t) => $t->sensors === 1 && $t->attempts === 2 && $t->done === 1
                && $t->failed === 1 && $t->faults === 0);
    }

    public function test_operator_classification_is_reversible_and_bound_to_one_failed_attempt(): void
    {
        $cm = $this->start();
        $cm->markFailed('Missing eMMC/SD card.')->save();
        $id = $cm->production_attempt_id;
        $post = "/production/$id/hardware";
        $this->get('/production')->assertRedirect('/login');
        $this->post($post, ['confirmed' => 1])->assertRedirect('/login');
        $operator = User::factory()->create();
        $this->actingAs($operator)->post($post, ['confirmed' => 1])->assertRedirect();
        $this->assertSame($operator->id, ProductionAttempt::findOrFail($id)->confirmed_by);
        $new = $this->start();
        $this->post('/production/'.$new->production_attempt_id.'/hardware', ['confirmed' => 1])->assertStatus(409);
        $this->get('/production')->assertOk()->assertSee('Clear hardware fault')
            ->assertViewHas('total', fn ($t) => $t->faults === 1 && $t->failed === 0 && $t->unfinished === 1);
        $this->post($post, ['confirmed' => 0])->assertRedirect();
        $this->assertDatabaseHas('production_attempts', ['id' => $id, 'confirmed_by' => null, 'confirmed_at' => null]);
        $this->assertSame($new->phase, $new->fresh()->phase);
    }

    public function test_period_is_local_and_interruptions_are_not_failures(): void
    {
        $this->travelTo(now()->setTime(22, 59, 59));
        $this->start(1)->markFailed('Missing eMMC/SD card.')->save();
        $this->travel(1)->seconds();
        $this->start(2)->markFailed('USB batch write interrupted. The board was disconnected.')->save();
        $this->start(3);
        $this->actingAs(User::factory()->create());
        $this->get('/production?from=2026-12-16&to=2026-12-16&project='.$this->project->id)
            ->assertOk()->assertDontSee('eMMC/SD not detected')
            ->assertViewHas('total', fn ($t) => $t->attempts === 2 && $t->interrupted === 1 && $t->unfinished === 1 && $t->failed === 0);
        $this->get('/production?from=bad')->assertSessionHasErrors('from');
        $this->get('/production?from=2026-12-20&to=2026-12-19')->assertSessionHasErrors('to');
        $this->get('/production?project=12345')->assertOk()->assertSee('No attempts');
    }

    public function test_upgrade_imports_only_known_attempts_and_keeps_card_timestamps_and_state(): void
    {
        $migration = require database_path('migrations/2026_12_27_000000_create_production_attempts.php');
        $migration->down();
        $row = ['project_id' => $this->project->id, 'phase' => 'done', 'provisioning_started_at' => now()->subMinutes(6),
            'provisioning_complete_at' => now()];
        $cm = Cm::create($row + ['serial' => '10000000abc00001', 'mac' => '02:00:00:12:34:01']);
        Cm::create($row + ['serial' => '10000000abc00002', 'mac' => '02:00:00:12:34:02', 'usb_prep_at' => now()]);
        Cm::create(['serial' => '10000000abc00003', 'mac' => '02:00:00:12:34:03']);
        $legacy = Cm::create(['serial' => '10000000abc00004', 'mac' => '02:00:00:12:34:04', 'phase' => null] + $row);
        $this->travel(10)->minutes();
        $migration->up();
        $this->assertDatabaseCount('production_attempts', 2);
        $this->assertDatabaseHas('production_attempts', ['id' => $legacy->fresh()->production_attempt_id, 'imported' => true,
            'outcome' => 'done', 'seconds' => 360]);
        $this->assertNull($legacy->fresh()->phase);
        $this->assertDatabaseHas('production_attempts', ['id' => $cm->fresh()->production_attempt_id, 'imported' => true,
            'seconds' => 360, 'outcome' => 'done', 'project_name' => 'Bench A']);
        $this->assertTrue($cm->updated_at->eq($cm->fresh()->updated_at));
        $this->start()->markFailed('Missing eMMC/SD card.')->save();
        $this->assertDatabaseCount('production_attempts', 3);
        $this->actingAs(User::factory()->create())->get('/production')->assertSee('pre-upgrade');
    }

    public function test_new_start_closes_an_abandoned_write_and_keeps_projects_separate(): void
    {
        $cm = $this->start();
        $cm->setPhase('write')->save();
        $other = Project::create(['name' => 'Bench B', 'device' => 'cm4', 'storage' => '/dev/mmcblk0', 'label_moment' => 'never']);
        Setting::where('key', 'active_project')->update(['value' => $other->id]);
        $this->travel(13)->hours();
        $this->start()->markFailed('Error during preinstall. Return code 1.')->save();
        $this->actingAs(User::factory()->create());
        $this->get('/production')->assertOk()->assertSee('Bench B')->assertViewHas('total',
            fn ($t) => $t->sensors === 1 && $t->attempts === 2 && $t->interrupted === 1 && $t->failed === 1);
        $this->get('/production?project='.$this->project->id)->assertOk()
            ->assertViewHas('total', fn ($t) => $t->attempts === 1 && $t->interrupted === 1);
        $this->assertDatabaseMissing('production_attempts', ['outcome' => 'unfinished']);
    }

    public function test_late_diagnosis_refines_the_cause_but_does_not_confirm_hardware(): void
    {
        $cm = $this->start();
        $cm->markFailed('Error during preinstall. Return code 1.')->save();
        $cm->update(['eeprom_result' => 'failed', 'pre_script_output' => 'No EEPROM/flash device found']);
        $this->assertDatabaseCount('production_attempts', 1);
        $this->assertDatabaseHas('production_attempts', ['cause' => 'EEPROM not detected', 'confirmed_at' => null]);
    }

    public function test_resume_keeps_one_attempt_and_does_not_inherit_a_verdict_for_a_different_failure(): void
    {
        $cm = $this->start();
        $cm->markFailed('Error during dd. Return code 1.')->save();
        $this->actingAs(User::factory()->create())->post('/production/'.$cm->production_attempt_id.'/hardware', ['confirmed' => 1])->assertRedirect();
        $cm->resumeWrite('Resumed', 4096)->save();
        $this->assertDatabaseHas('production_attempts', ['outcome' => 'unfinished', 'confirmed_at' => null, 'confirmed_by' => null]);
        $cm->markFailed(Cm::OS_NO_REPORT)->save();
        $this->assertDatabaseCount('production_attempts', 1);
        $this->assertDatabaseHas('production_attempts', ['outcome' => 'failed', 'confirmed_at' => null, 'cause' => 'No OS report in 15 min']);
    }
}
