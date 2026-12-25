@if ($labelKinds = \App\Support\SensorLabel::kinds($module))
    <x-row-action icon="print" :label="'Print '.($labelKinds[0] === 'fault' ? 'fault ' : '').'label for '.$module->displayName()"
                  wire:click="previewLabel({{ $module->id }}, '{{ \App\Support\SensorLabel::run($module) }}')" wire:loading.attr="disabled" />
@endif
