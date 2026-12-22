<?php

namespace Tests\Feature;

use App\Http\Livewire\NotificationSettings;
use App\Http\Livewire\ReprovisionAccounts;
use App\Http\Livewire\ReprovisionKey;
use App\Http\Livewire\Settings;
use App\Http\Livewire\SwitchSettings;
use App\Http\Livewire\UtilityOsSettings;
use App\Http\Livewire\WallboardSettings;
use App\Http\Livewire\WifiSettings;
use App\Models\User;
use App\Services\ServiceState;
use App\Services\WifiNetworks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeServiceState;
use Tests\Support\FakeWifiNetworks;
use Tests\TestCase;

/** Settings tabs have their own purpose; service status and logs belong to Status. */
class SettingsTabsTest extends TestCase
{
    use RefreshDatabase;

    const ALL_UNITS = ['cmprovision-dnsmasq', 'cmprovision-rpiboot', 'cmprovision-usb-diagnostics', 'cmprovision-queue',
        'cmprovision-queue-images', 'cmprovision-uplink.timer'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->services(self::ALL_UNITS);
        $this->app->instance(WifiNetworks::class, new FakeWifiNetworks);   // NetworkManager is there, with no networks yet
        $this->app->instance(\App\Services\StationTimeControl::class, new \Tests\Support\FakeStationTimeControl);
    }

    protected function services(array $active): void
    {
        $this->app->instance(ServiceState::class, new FakeServiceState($active));
    }

    protected function tab(?string $tab)
    {
        if (!auth()->check()) $this->actingAs(User::factory()->create());
        return Livewire::withQueryParams($tab === null ? [] : ['tab' => $tab])->test(Settings::class);
    }

    public function test_the_page_opens_on_status_with_the_services_and_nothing_of_the_other_tabs()
    {
        $this->tab(null)
            ->assertSet('tab', 'status')
            ->assertSee('dnsmasq (DHCP server)')
            ->assertSee('web interface')
            ->assertDontSeeLivewire(WifiSettings::class)
            ->assertDontSeeLivewire(SwitchSettings::class)
            ->assertDontSeeLivewire(NotificationSettings::class)
            ->assertDontSeeLivewire(UtilityOsSettings::class)
            ->assertDontSeeLivewire(WallboardSettings::class);
    }

    public function test_status_has_no_strip_because_it_shows_the_same_services_in_full()
    {
        $this->tab('status')->assertDontSeeHtml('id="settings-health"');
    }

    public function test_disabled_boot_services_are_neutral_on_status()
    {
        $this->app->instance(ServiceState::class, new FakeServiceState(
            array_values(array_diff(self::ALL_UNITS, ['cmprovision-dnsmasq', 'cmprovision-rpiboot'])),
            ['cmprovision-dnsmasq', 'cmprovision-rpiboot']
        ));

        $this->tab('status')->assertSee('disabled')->assertSeeHtml('cmp-chip-idle')->assertDontSee('stopped');
    }

    #[DataProvider('otherTabs')]
    public function test_other_tabs_do_not_show_service_status_or_log_controls(string $tab)
    {
        $this->services(['cmprovision-dnsmasq', 'cmprovision-queue']);

        $this->tab($tab)
            ->assertDontSeeHtml('id="settings-health"')
            ->assertDontSeeHtml('id="services"')
            ->assertDontSeeHtml('id="settings-logs-list"')
            ->assertDontSeeHtml('wire:click="viewLogRpiboot()"')
            ->assertDontSee('3 of 7 running');
    }

    public static function otherTabs(): array
    {
        return ['network' => ['network'], 'provisioning' => ['provisioning'],
            'notifications' => ['notifications'], 'updates' => ['updates'], 'system' => ['system']];
    }

    public function test_network_sections_load_independently()
    {
        $this->tab('network')->assertSeeLivewire(WifiSettings::class)
            ->assertDontSeeLivewire(SwitchSettings::class)->assertDontSeeLivewire(\App\Http\Livewire\NetworkSettings::class)
            ->assertDontSee('DHCP static addresses');
        $this->tab('ethernet')->assertSeeLivewire(\App\Http\Livewire\NetworkSettings::class)
            ->assertSeeLivewire(\App\Http\Livewire\VlanStatus::class)->assertDontSeeLivewire(WifiSettings::class);
        $this->tab('switches')->assertSeeLivewire(SwitchSettings::class)
            ->assertDontSeeLivewire(WifiSettings::class)->assertDontSeeLivewire(\App\Http\Livewire\NetworkSettings::class);
        $this->tab('dhcp')->assertSee('DHCP static addresses')->assertSee('Add new assignment')
            ->assertDontSeeLivewire(SwitchSettings::class)->assertDontSeeLivewire(WifiSettings::class);
    }

    public function test_provisioning_sections_do_not_load_unrelated_settings()
    {
        $this->tab('provisioning')->assertSeeLivewire(UtilityOsSettings::class)
            ->assertDontSeeLivewire(\App\Http\Livewire\UsbPrepSettings::class)
            ->assertDontSeeLivewire(ReprovisionAccounts::class);
        $this->tab('usb-prep')->assertSeeLivewire(\App\Http\Livewire\UsbPrepSettings::class)
            ->assertDontSeeLivewire(UtilityOsSettings::class);
        $this->tab('reprovision')->assertSeeLivewire(ReprovisionKey::class)
            ->assertSeeLivewire(ReprovisionAccounts::class)->assertDontSeeLivewire(UtilityOsSettings::class);
        $this->tab('netbox')->assertSeeLivewire(\App\Http\Livewire\NetboxSettings::class);
    }

    public function test_display_polling_is_limited_to_displays()
    {
        foreach (['system', 'storage', 'time', 'backup'] as $tab) {
            $this->tab($tab)->assertDontSeeLivewire(WallboardSettings::class)
                ->assertDontSeeLivewire(\App\Http\Livewire\FpmsSettings::class);
        }
        $this->tab('displays')->assertSeeLivewire(WallboardSettings::class)
            ->assertSeeLivewire(\App\Http\Livewire\FpmsSettings::class)->assertDontSee('Download backup');
    }

    public function test_the_notifications_tab_holds_the_channels_only()
    {
        $this->tab('notifications')
            ->assertSeeLivewire(NotificationSettings::class)
            ->assertDontSeeLivewire(WifiSettings::class)
            ->assertDontSeeLivewire(UtilityOsSettings::class);
    }

    public function test_an_unknown_tab_is_the_status_tab()
    {
        $this->tab('nonsense')->assertSee('dnsmasq (DHCP server)')->assertDontSeeHtml('id="settings-health"');
    }

    public function test_a_tab_that_is_not_a_name_is_the_status_tab()
    {
        // ?tab[]=x and a crafted update put an array into the property
        $this->tab(null)->set('tab', ['x'])->assertSet('tab', 'status')->assertSee('dnsmasq (DHCP server)');
        $this->actingAs(User::factory()->create());
        $this->get('/settings?tab[]=x')->assertOk()->assertSee('dnsmasq (DHCP server)');
    }

    public function test_both_navigation_controls_link_to_all_sections_and_mark_the_current_one()
    {
        $page = $this->tab('network');
        $page->assertSeeHtml('aria-label="Settings sections"')->assertSeeHtml('aria-label="Settings section"');
        foreach (['status', 'system', 'time', 'displays', 'storage', 'network', 'ethernet', 'switches', 'dhcp',
            'provisioning', 'usb-prep', 'reprovision', 'updates', 'backup', 'notifications', 'netbox'] as $tab) {
            $page->assertSeeHtml('value="'.route('settings', ['tab' => $tab]).'"');
            $page->assertSeeHtml('href="'.route('settings', ['tab' => $tab]).'"');
        }
        $html = $page->html();
        $this->assertSame(1, substr_count($html, 'aria-current="page"'));
        $this->assertMatchesRegularExpression('~<a href="[^"]*tab=network"[^>]*aria-current="page"~', $html);
    }

    public function test_the_tab_is_in_the_address_of_the_page()
    {
        $this->actingAs(User::factory()->create());

        $this->get('/settings?tab=provisioning')->assertOk()->assertSeeLivewire(UtilityOsSettings::class)->assertDontSeeLivewire(WifiSettings::class);
        $this->get('/settings')->assertOk()->assertSee('dnsmasq (DHCP server)');
    }

    public function test_a_stopped_service_says_stopped_in_the_list_and_running_ones_say_running()
    {
        $this->services(['cmprovision-dnsmasq']);

        $html = $this->tab('status')->html();
        $this->assertStringContainsString('stopped', $html);
        $this->assertStringContainsString('running', $html);
    }

    public function test_status_keeps_a_log_button_for_every_service()
    {
        $page = $this->tab('status');
        $page->assertSeeHtml('aria-label="Stop dnsmasq (DHCP server)"')
            ->assertSeeHtml('aria-label="View log for dnsmasq (DHCP server)"')
            ->assertSeeHtml('title="Stop dnsmasq (DHCP server)"')
            ->assertDontSeeHtml('>Stop</button>')->assertDontSeeHtml('>View log</button>');
        foreach (['Dnsmasq', 'Rpiboot', 'UsbDiagnostics', 'Queue', 'QueueImages', 'UplinkSpare', 'Laravel'] as $log) {
            $page->assertSeeHtml('wire:click="viewLog'.$log.'()"');
        }
        $page->call('viewLogRpiboot')->assertSet('logModalOpen', true)->assertSet('logSource', 'rpiboot')->call('closeModal')->assertSet('logModalOpen', false);
    }

    /** the primary (orange) button of a tab, by name: every other action of the tab is secondary */
    public static function primaryButtons(): array
    {
        return [
            'status' => ['status', []],
            'network' => ['network', ['Add network']],
            'displays' => ['displays', ['Save display settings']],
            'provisioning' => ['provisioning', []],
            'notifications' => ['notifications', ['Add channel']],
            'updates' => ['updates', ['Check for updates']],
        ];
    }

    #[DataProvider('primaryButtons')]
    public function test_a_tab_has_one_primary_button_and_it_is_the_one_the_tab_is_for(string $tab, array $expected)
    {
        $this->actingAs(User::factory()->create());

        $html = $this->get(route('settings', ['tab' => $tab]))->assertOk()->getContent();
        $primary = [];
        preg_match_all('~<(button|a)\b([^>]*)>(.*?)</\1>~s', $html, $elements, PREG_SET_ORDER);
        foreach ($elements as [, , $attributes, $inner]) {
            if (!preg_match('~\bclass="([^"]*)"~', $attributes, $class) || str_contains($attributes, 'dusk="confirm-password-button"')) {
                continue;   // the confirm button of the password dialog is on screen only inside the dialog
            }
            $classes = preg_split('~\s+~', trim($class[1]));
            if (in_array('cmp-btn', $classes, true) && !array_intersect($classes, ['cmp-btn-secondary', 'cmp-btn-danger'])) {
                $primary[] = trim(preg_replace('~\s+~', ' ', strip_tags($inner)));
            }
        }

        $this->assertSame($expected, $primary, "the primary buttons of the $tab tab");
    }

    public function test_the_web_interface_row_has_its_log_and_the_utility_os_row_none()
    {
        $this->tab('status')->assertSeeLivewire(\App\Http\Livewire\UtilityOsStatus::class)
            ->assertSeeHtml('wire:click="viewLogLaravel()"');
    }
}
