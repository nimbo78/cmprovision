@unless (\App\Services\StationWizardState::completed())
    <x-settings-card title="Station setup" id="station-setup" description="Guided network, switch, access, project and stand-role configuration.">
        <a href="{{ route('settings.setup') }}" class="cmp-btn cmp-btn-secondary">{{ session('station_wizard_step') ? 'Resume station setup' : 'Open setup wizard' }}</a>
    </x-settings-card>
@endunless

<livewire:station-access-settings />

@can('manage-serial-console')
    <x-settings-card title="Remote console access" id="remote-console">
        <a class="cmp-btn cmp-btn-secondary" href="{{ route('serial-console.remote-access') }}">Configure remote console access</a>
    </x-settings-card>
@endcan
