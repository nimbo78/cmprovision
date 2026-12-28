<div class="{{ $embedded ? 'space-y-4' : 'cmp-page' }}" data-wizard-form data-wizard-editor="{{ $isOpen ? 'open' : 'closed' }}" wire:loading.attr="data-wizard-saving">
    <div class="contents">
        <div class="cmp-title">
            @if ($embedded)<h2 class="font-bold">Provisioning projects</h2>@else<h1>Projects</h1>@endif
            <div class="flex flex-wrap items-center gap-2 ml-auto">
                @unless($embedded)<a href="{{ route('projects.sync') }}" class="cmp-btn cmp-btn-secondary">Sync projects</a>@endunless
                <button type="button" wire:click="createWizard" class="cmp-btn">Create with wizard</button>
                <button wire:click="create()" class="cmp-btn cmp-btn-secondary">Add project</button>
            </div>
        </div>
        <div class="cmp-card px-4 py-3">
            @if (session()->has('message'))
                <div class="cmp-flash my-3" role="alert">
                  <div class="flex">
                    <div>
                      <p class="text-sm">{{ session('message') }}</p>
                    </div>
                  </div>
                </div>
            @endif
            @if($isOpen)
                @include($wizardMode ? 'livewire.project-wizard' : 'livewire.editproject')
            @endif
            <div class="cmp-card-scroll cmp-action-list">
                <table class="cmp-table w-full">
                    <thead>
                        <tr>
                            <x-sort-th column="name" :sort="$sortKey" :dir="$sortDir">Project name</x-sort-th>
                            <x-sort-th column="image" :sort="$sortKey" :dir="$sortDir">Uses image</x-sort-th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($projects as $p)
                        <tr>
                            <td>
                                @if ($activeProject == $p->id) <b>{{ $p->name }}</b> (active project) @else {{ $p->name }} @endif
                                <x-project-boot-warning :resumable="$p->split_image && $p->image_id" :firmware="$p->eeprom_firmware" :settings="$p->eeprom_settings" />
                            </td>
                            <td>@if ($p->image) {{ $p->image->projectLabel() }} @else - @endif</td>
                            <td>
                                <div class="cmp-row-actions">
                                    <button type="button" wire:click="setActive({{ $p->id }})" class="cmp-btn cmp-btn-small cmp-set-active mr-1">Set active</button>
                                    <x-row-action icon="edit" :label="'Edit project '.$p->name" wire:click="edit({{ $p->id }})" />
                                    <x-row-action icon="copy" :label="'Copy project '.$p->name.' with wizard'" title="Copy with wizard" wire:click="createWizard({{ $p->id }})" />
                                    <x-row-action icon="delete" :label="'Delete project '.$p->name" wire:click="delete({{ $p->id }})" wire:confirm="Delete project {{ $p->name }}?" />
                                </div>
                            </td>
                        </tr>
                        @empty
                        <tr><td colspan="3">No entries</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
