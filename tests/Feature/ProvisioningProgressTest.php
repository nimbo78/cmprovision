<?php

namespace Tests\Feature;

use App\Models\Cm;
use App\Models\Cmlog;
use App\Models\Image;
use App\Models\Project;
use App\Models\Script;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Each module tells the server which phase it is in and, while the image is written or verified,
 * how many sectors have gone to (or come from) the storage device. The web interface turns that
 * into a progress bar with speed and remaining time.
 */
class ProvisioningProgressTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\SendsModuleReports;

    const SERIAL = '10000000feedf00d';
    const START = '/scriptexecute?serial='.self::SERIAL.'&model=CM4&storagesize=62500000&mac=e4:5f:01:00:00:03';

    protected function activeProject($withPreScript = true, $verify = false)
    {
        $image = new Image;
        $image->filename = 'os.img.gz';
        $image->filename_extension = 'gz';
        $image->filename_on_server = 'img.gz';
        $image->sha256 = str_repeat('a', 64);
        $image->uncompressed_sha256 = str_repeat('b', 64);
        $image->uncompressed_size = 8 * 1024 * 1024;
        $image->save();

        $project = Project::create([
            'name' => 'p', 'device' => 'cm4', 'storage' => '/dev/mmcblk0',
            'image_id' => $image->id, 'label_moment' => 'never', 'verify' => $verify,
        ]);
        if ($withPreScript) {
            $script = Script::create(['name' => "Set 'serial' file", 'script_type' => 'preinstall', 'priority' => 50,
                                      'bg' => false, 'script' => "#!/bin/sh\necho hi\n"]);
            $project->scripts()->sync([$script->id]);
        }
        Setting::updateOrCreate(['key' => 'active_project'], ['value' => $project->id]);
        return $project;
    }

    protected function cm()
    {
        return Cm::where('serial', self::SERIAL)->firstOrFail();
    }

    protected function progress($query)
    {
        return $this->moduleGet('/scriptexecute?serial='.self::SERIAL.'&'.$query);
    }

    public function test_start_records_the_first_phase_and_the_amount_to_write()
    {
        $this->activeProject(true);
        $this->get(self::START)->assertOk();

        $cm = $this->cm();
        $this->assertSame('preinstall', $cm->phase);
        $this->assertEquals(8 * 1024 * 1024, $cm->progress_total);
        $this->assertNull($cm->progress_bytes);
        $this->assertNotNull($cm->phase_started_at);
    }

    public function test_run_plan_uses_the_previous_success_but_only_schedules_the_selected_steps(): void
    {
        $project = $this->activeProject(true, true);
        $project->update(['os_check' => true]);
        $this->get(self::START)->assertOk();
        $cm = $this->cm();
        $timeline = [];
        foreach (['preinstall', 'write', 'write', 'verify', 'postinstall', 'firstboot', 'done'] as $i => $phase)
            $timeline[] = ['phase' => $phase, 'at' => [10, 14, 16, 54, 84, 89, 200][$i], 'detail' => null];
        $cm->update(['timeline' => $timeline, 'phase' => 'done', 'os_check' => 'passed']);

        $this->get(self::START)->assertOk();
        $this->assertSame(['preinstall' => 4, 'write' => 40, 'verify' => 30, 'postinstall' => 5, 'firstboot' => 111],
            $this->cm()->progress_plan);
        $project->update(['verify' => false]);
        $this->get(self::START.'&bootmode=3')->assertOk();
        $this->assertSame(['preinstall', 'write'], array_keys($this->cm()->progress_plan));
    }

    public function test_one_percent_and_eta_cover_write_verify_scripts_and_os_report(): void
    {
        $this->freezeTime();
        $this->activeProject(false, true)->update(['os_check' => true]);
        $this->get(self::START)->assertOk();
        $cm = $this->cm();
        $this->assertSame(['write', 'verify', 'postinstall', 'firstboot'], array_keys($cm->progress_plan));
        $cm->update(['progress_plan' => ['write' => 100, 'verify' => 60, 'postinstall' => 5, 'firstboot' => 35]]);
        $this->travel(40)->seconds();
        $this->progress('progress=write&sectors=8192')->assertOk();
        $progress = $cm->refresh()->runProgress();
        $this->assertSame(25, $progress->percent);
        $this->assertSame(140, $progress->eta);
        $this->assertSame(140, \App\Support\BatchSummary::current()->leftSeconds);
        $this->progress('progress=verify&sectors=0')->assertOk();
        $this->assertSame(50, $cm->refresh()->runProgress()->percent);
        $this->assertSame(100, $cm->runProgress()->eta);
        $this->travel(20)->seconds();
        $this->progress('progress=verify&sectors=8192')->assertOk();
        $this->assertSame(65, $cm->refresh()->runProgress()->percent);
        $this->assertSame(60, $cm->runProgress()->eta);
        $cm->setPhase('postinstall', 'One');
        $this->travel(2)->seconds();
        $cm->setPhase('postinstall', 'Two');
        $this->assertSame(81, $cm->runProgress()->percent);
        $this->assertSame(38, $cm->runProgress()->eta);
        $cm->setPhase('firstboot');
        $this->travel(40)->seconds();
        $this->assertSame(99, $cm->runProgress()->percent);
        $this->assertNull($cm->runProgress()->eta);
        $this->assertSame(100, $cm->setPhase('done')->runProgress()->percent);
    }

    public function test_without_pre_install_scripts_the_module_starts_with_the_image()
    {
        $this->activeProject(false);
        $this->get(self::START)->assertOk();

        $this->assertSame('write', $this->cm()->phase);
    }

    public function test_resume_counts_durable_bytes_and_reestimates_only_the_rest_of_the_write(): void
    {
        $this->freezeTime();
        $this->activeProject(false, true);
        $this->get(self::START)->assertOk();
        $cm = $this->cm();
        $cm->progress_plan = ['write' => 100, 'verify' => 100];
        $cm->resumeWrite('Resumed', 4 * 1048576);
        $this->assertSame(150, $cm->runProgress()->eta);
        $this->travel(15)->seconds();
        $cm->progress_bytes = 6 * 1048576;
        $cm->progress_updated_at = now();
        $this->assertSame(115, $cm->runProgress()->eta);
        $this->assertSame(37, $cm->runProgress()->percent);
        $cm->markFailed('Stopped');
        $this->assertNull($cm->runProgress()->eta);
        $this->assertSame(37, $cm->runProgress()->percent);
    }

    public function test_progress_report_updates_phase_and_bytes_without_filling_the_log()
    {
        $this->activeProject();
        $this->get(self::START);
        $logRows = Cmlog::count();

        $this->progress('progress=write&sectors=4096')->assertOk()->assertSee('', false);

        $cm = $this->cm();
        $this->assertSame('write', $cm->phase);
        $this->assertEquals(4096 * 512, $cm->progress_bytes);
        $this->assertNotNull($cm->progress_updated_at);
        $this->assertSame($logRows, Cmlog::count(), 'progress reports must not go to the web log');
    }

    public function test_a_new_phase_or_script_restarts_the_phase_clock()
    {
        $this->activeProject();
        $this->get(self::START);
        Carbon::setTestNow(now()->addMinutes(3));
        $this->progress('progress=write&sectors=100');
        $writeStarted = $this->cm()->phase_started_at;

        Carbon::setTestNow(now()->addMinutes(2));
        $this->progress('progress=write&sectors=900');
        $this->assertEquals($writeStarted, $this->cm()->phase_started_at, 'same phase keeps its clock');

        $this->progress('progress=verify&sectors=0');
        $cm = $this->cm();
        $this->assertSame('verify', $cm->phase);
        $this->assertTrue($cm->phase_started_at->gt($writeStarted));
        $this->assertEquals(0, $cm->progress_bytes);

        $this->progress('progress=postinstall&detail='.rawurlencode('Resize ext4 partition'));
        $this->assertSame('Resize ext4 partition', $this->cm()->phase_detail);
        Carbon::setTestNow();
    }

    public function test_unknown_phases_and_unknown_modules_are_ignored()
    {
        $this->activeProject();
        $this->get(self::START);

        $this->progress('progress=rm-rf&sectors=1')->assertOk();
        $this->assertSame('preinstall', $this->cm()->phase);

        $this->moduleGet('/scriptexecute?serial=1000000000000bad&progress=write&sectors=1')->assertNotFound();
        $this->assertSame(0, Cm::where('serial', '1000000000000bad')->count());
    }

    public function test_a_failed_write_marks_the_module_failed_with_the_diagnosis()
    {
        $this->activeProject();
        $this->get(self::START);
        $this->progress('progress=write&sectors=2048');

        $log = UploadedFile::fake()->createWithContent('dd.log', "curl: (18) transfer closed\ncurl exit code 18\n");
        $this->modulePost('/scriptexecute?serial='.self::SERIAL.'&retcode=1&phase=dd', ['log' => $log])->assertOk();

        $cm = $this->cm();
        $this->assertSame('failed', $cm->phase);
        $this->assertStringContainsString('connection to the provisioning server was closed', $cm->phase_detail);
        $this->assertEquals(2048 * 512, $cm->progress_bytes, 'how far it got stays visible');

        $this->progress('progress=write&sectors=4096');
        $this->assertSame('failed', $this->cm()->phase, 'a late progress report does not revive a failed module');
    }

    public function test_pre_install_success_moves_on_to_the_image_and_completion_marks_done()
    {
        $this->activeProject();
        $this->get(self::START);

        $log = UploadedFile::fake()->createWithContent('pre.log', "ok\n");
        $this->modulePost('/scriptexecute?serial='.self::SERIAL.'&retcode=0&phase=preinstall', ['log' => $log]);
        $this->assertSame('write', $this->cm()->phase);

        $this->moduleGet('/scriptexecute?serial='.self::SERIAL.'&alldone=1&temp=50.0C&verify=0')->assertOk();
        $cm = $this->cm();
        $this->assertSame('done', $cm->phase);
        $this->assertEquals($cm->progress_total, $cm->progress_bytes);
    }

    public function test_refusing_to_provision_marks_the_module_failed()
    {
        $this->activeProject();
        $this->moduleGet('/scriptexecute?serial='.self::SERIAL.'&model=CM4&mac=e4:5f:01:00:00:03')->assertOk();   // no eMMC

        $cm = $this->cm();
        $this->assertSame('failed', $cm->phase);
        $this->assertStringContainsString('Missing eMMC', $cm->phase_detail);
    }

    public function test_hdmi_uses_the_run_plan_and_never_treats_a_durable_checkpoint_as_zero_sectors()
    {
        $this->activeProject(true, true);
        $script = $this->get(self::START)->assertOk()->getContent();
        $plan = $this->cm()->progress_plan;
        $this->assertStringContainsString("'".implode(' ', array_replace(
            array_fill_keys(['preinstall', 'write', 'verify', 'postinstall', 'firstboot'], 0), $plan
        ))."'", $script);

        $shell = <<<'SH'
screen_progress() { echo "screen $1 $2 $3"; }
curl() { echo "report $*"; }
SH;
        $shell .= "\nprogress_mark() {\n".$this->extractFunction($script, 'progress_mark')."\n}\n";
        $shell .= <<<'SH'
progress_mark write '' 1048576 ''
progress_mark write '' '' 513
progress_mark write '' 2097152 '513'
progress_mark verify ''
SH;
        $run = new \Symfony\Component\Process\Process(['sh', '-c', $shell]);
        $run->mustRun();
        preg_match_all('/^screen .*$/m', $run->getOutput(), $frames);
        $this->assertSame(['screen write 1048576 8388608', 'screen write 2097152 8388608',
            'screen verify 0 8388608'], $frames[0]);
        $this->assertSame(4, substr_count($run->getOutput(), 'report '));
        $this->assertSame(2, substr_count($run->getOutput(), 'durable_mb=513'));
    }

    public function test_the_module_script_reports_phases_and_counts_sectors_while_writing_and_verifying()
    {
        $this->activeProject(true, true);
        $script = $this->get(self::START)->assertOk()->getContent();

        $this->assertStringContainsString('progress_mark()', $script);
        $this->assertStringContainsString("progress_mark preinstall 'Set '\\''serial'\\'' file'", $script, 'script names are shell-quoted');
        $this->assertMatchesRegularExpression('/progress_start write 7 "\$PROGRESS_DETAIL" "\$PROGRESS_BASE_SECTORS"\n.*\| write_plain/s', $script);
        $this->assertMatchesRegularExpression('/progress_start verify 3\n.*post-0\.sh.*\nRETCODE=\$\?\nprogress_stop/s', $script);
        $this->assertStringContainsString('/sys/block/$(basename $STORAGE)/stat', $script);
        $this->assertStringNotContainsString('--retry', $this->extractFunction($script, 'progress_mark'),
            'progress reports are best effort: no retries that could hold up provisioning');
    }

    public function test_every_script_run_is_followed_by_its_own_return_code_check()
    {
        // A Blade directive at the end of a line swallows the newline, which once glued
        // "RETCODE=$?" onto the script command line.
        $project = $this->activeProject(true, true);
        $bg = Script::create(['name' => 'Background job', 'script_type' => 'postinstall', 'priority' => 90,
                              'bg' => true, 'script' => "#!/bin/sh\nsleep 1\n"]);
        $project->scripts()->attach($bg->id);

        $script = $this->get(self::START)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#sh -v /tmp/pre-\d+\.sh >>/tmp/pre\.log 2>&1\nRETCODE=\$\?\n#', $script);
        $this->assertMatchesRegularExpression('#sh -v /tmp/post-0\.sh >>/tmp/post\.log 2>&1\nRETCODE=\$\?\n#', $script);
        $this->assertMatchesRegularExpression('#sh -v /tmp/post-'.$bg->id.'\.sh >>/tmp/post\.log 2>&1 &\nRETCODE=\$\?\n#', $script);
    }

    private function extractFunction($script, $name)
    {
        $this->assertMatchesRegularExpression('/^'.$name.'\(\) \{\n(.*?)\n\}/ms', $script);
        preg_match('/^'.$name.'\(\) \{\n(.*?)\n\}/ms', $script, $m);
        return $m[1];
    }
}
