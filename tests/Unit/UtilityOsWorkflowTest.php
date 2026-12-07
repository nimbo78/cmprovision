<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Triggers, runner permissions, and routing for Utility OS pull requests. */
class UtilityOsWorkflowTest extends TestCase
{
    protected function workflow(): string
    {
        return file_get_contents(dirname(__DIR__, 2).'/.github/workflows/utility-os.yml');
    }

    private function job(string $workflow, string $name): string
    {
        $pattern = '/^  '.preg_quote($name, '/').':\n(.*?)(?=^  [\w-]+:\n|\z)/ms';
        $this->assertSame(1, preg_match($pattern, $workflow, $match), "Expected a separate $name job");

        return $match[1];
    }

    public function test_it_runs_on_demand_monthly_and_on_pull_requests_that_change_the_os()
    {
        $w = $this->workflow();
        foreach (["  workflow_dispatch:\n", "    - cron: '17 3 1 * *'\n", "      - 'utility-os/**'\n", "      - 'tools/utility-os/**'\n"] as $line)
            $this->assertStringContainsString($line, $w);
        $this->assertMatchesRegularExpression('/^permissions:\n  contents: read\n(?!  )/m', $w);
        $this->assertStringContainsString('runs-on: ubuntu-24.04', $w, 'x86_64: the Bootlin toolchain is built for it');
        $this->assertStringContainsString('timeout-minutes: 300', $w);
    }

    public function test_the_monthly_run_builds_only_when_something_moved_and_proposes_it_to_main()
    {
        $w = $this->workflow();
        $pins = $this->job($w, 'pins');
        $build = $this->job($w, 'build');
        $writer = $this->job($w, 'pull-request');

        $this->assertStringContainsString('sh tools/utility-os/update.sh', $pins);
        $this->assertStringContainsString("github.event_name == 'schedule'", $pins);
        $this->assertStringContainsString("needs.pins.outputs.changed == 'yes'", $build);
        foreach (['tools/utility-os/build.sh', 'tools/utility-os/test.sh'] as $script) {
            $this->assertStringContainsString($script, $build);
            $this->assertStringNotContainsString($script, $writer);
        }
        foreach ([$pins, $build] as $reader) {
            $this->assertStringContainsString('persist-credentials: false', $reader);
            $this->assertStringNotContainsString(': write', $reader);
        }
        $this->assertStringContainsString("github.event_name == 'schedule'", $writer);
        $this->assertStringContainsString('refs/heads/main', $writer);
        $this->assertStringContainsString("needs.pins.outputs.changed == 'yes'", $writer);
        $this->assertStringContainsString('contents: write', $writer);
        $this->assertStringContainsString('pull-requests: write', $writer);
        $this->assertStringContainsString('artifact-ids:', $writer);
    }

    #[DataProvider('changedFiles')]
    public function test_changed_files_select_the_required_workflows(array $files, array $expected): void
    {
        $selected = [];
        foreach (['utility-os', 'fpms'] as $workflow) {
            $yaml = file_get_contents(dirname(__DIR__, 2).'/.github/workflows/'.$workflow.'.yml');
            $this->assertMatchesRegularExpression('/^  pull_request:\s*\n(.*?)(?=^  \w|^[^\s])/ms', $yaml);
            preg_match('/^  pull_request:\s*\n(.*?)(?=^  \w|^[^\s])/ms', $yaml, $block);
            preg_match_all("/'([^']+)'/", $block[1], $patterns);
            $this->assertNotEmpty($patterns[1], 'Read the real pull-request filters, not a test copy.');
            foreach ($files as $file) {
                $matched = false;
                foreach ($patterns[1] as $pattern) {
                    $exclude = str_starts_with($pattern, '!');
                    if (fnmatch($exclude ? substr($pattern, 1) : $pattern, $file)) $matched = !$exclude;
                }
                if ($matched) { $selected[] = $workflow; break; }
            }
        }
        $this->assertSame($expected, $selected, implode(', ', $files));
    }

    public static function changedFiles(): array
    {
        return [
            'HDMI test' => [['tests/tools/test_hdmi_wallboard.py'], ['fpms']],
            'HDMI graphics test' => [['tests/tools/test_hdmi_graphics.py'], ['fpms']],
            'FPMS test' => [['tests/tools/test_fpms_control.py'], ['fpms']],
            'future FPMS test' => [['tests/tools/test_fpms_touch.py'], ['fpms']],
            'display units' => [['tests/tools/check_display_systemd.py'], ['fpms']],
            'display source' => [['tools/hdmi-wallboard.py'], ['fpms']],
            'HDMI output module' => [['tools/hdmi_output.py'], ['fpms']],
            'HDMI brand image' => [['public/apple-touch-icon.png'], ['fpms']],
            'HDMI font' => [['public/fonts/nunito-v16-latin-700.woff'], ['fpms']],
            'display packaging rules' => [['debian/rules'], ['fpms']],
            'image access owns its checks' => [['tests/tools/test_image_access.py'], []],
            'wizard PHP test' => [['tests/Feature/StationSetupWizardTest.php'], []],
            'docs' => [['docs/rescue-wifi.md'], []],
            'OS configuration' => [['utility-os/board/cmprovision/linux.config'], ['utility-os']],
            'collector' => [['resources/shell/module-diagnostics.sh'], ['utility-os']],
            'USB protocol test' => [['tests/tools/test_usb_diagnostics.py'], ['utility-os']],
            'future USB protocol test' => [['tests/tools/test_usb_diagnostics_v2.py'], ['utility-os']],
            'USB receiver' => [['tools/usb-diagnostics.py'], ['utility-os']],
            'USB boot builder' => [['tools/utility-os/usb_image.py'], ['utility-os']],
            'network boot asset' => [['scriptexecute64/config.txt'], ['utility-os']],
            'legacy USB boot asset' => [['scriptexecute/usb/config.txt'], ['utility-os']],
            'diagnostic fixture' => [['tests/fixtures/utility-os/messages.txt'], ['utility-os']],
            'kernel workflow' => [['.github/workflows/utility-os.yml'], ['utility-os']],
            'monthly artifact validation' => [['image/ci/monthly_utility.py'], ['utility-os']],
            'release input validation' => [['image/ci/prepare_utility_release.py'], ['utility-os']],
            'release packaging' => [['image/ci/package_utility_tree.py'], ['utility-os']],
            'signed release metadata' => [['image/ci/update_release.py'], ['utility-os']],
            'independent OS release workflow' => [['.github/workflows/utility-os-release.yml'], ['utility-os']],
            'display workflow' => [['.github/workflows/fpms.yml'], ['fpms']],
            'mixed' => [['tests/tools/test_hdmi_wallboard.py', 'utility-os/versions.env'], ['utility-os', 'fpms']],
        ];
    }
}
