<div class="cmp-page cmp-labels" x-data="{ labelTab: 'layouts' }" @label-queued="labelTab = 'jobs'">
    <div class="cmp-title"><h1>Labels</h1></div>
    <nav aria-label="Labels" class="flex gap-5 border-b border-line">
        @foreach (['layouts' => 'Layouts', 'projects' => 'Projects', 'jobs' => 'Print jobs'] as $tab => $title)
            <button type="button" class="cmp-label-tab" :aria-pressed="labelTab === '{{ $tab }}'"
                    @click="labelTab = '{{ $tab }}'; $dispatch('label-tab', { tab: labelTab })">{{ $title }}</button>
        @endforeach
    </nav>
    <livewire:sensor-printer />
    <details class="cmp-card px-4" x-show="labelTab === 'projects'" x-cloak x-data="{ expanded: false }"
             :open="expanded" @toggle="expanded = $el.open">
        <summary class="cursor-pointer py-4 font-semibold">Older integrations · FTP and commands ({{ count($labels) }})</summary>
        <div class="pb-4">
            <p class="text-sm text-fg-muted">Existing project templates stay in use until their print rule is replaced. Use Projects to assign a template and its print stage.</p>
            <div class="flex flex-wrap items-center gap-2 my-3">
                <button type="button" wire:click="createWizard" class="cmp-btn">Create with wizard</button>
                <button type="button" wire:click="create()" class="cmp-btn cmp-btn-secondary">Add label</button>
            </div>
            @if (session()->has('message') && !$isOpen)
                <div class="cmp-flash my-3" role="alert">
                  <div class="flex">
                    <div>
                      <p class="text-sm">{{ session('message') }}</p>
                    </div>
                  </div>
                </div>
            @endif
            @if($isOpen)
                @include($wizardMode ? 'livewire.label-wizard' : 'livewire.editlabel')
            @endif
            <div class="cmp-card-scroll cmp-action-list">
                <table class="cmp-table min-w-full">
                    <thead>
                        <tr>
                            <x-sort-th column="name" :sort="$sortKey" :dir="$sortDir">Name</x-sort-th>
                            <x-sort-th column="type" :sort="$sortKey" :dir="$sortDir">Type</x-sort-th>
                            <x-sort-th column="host" :sort="$sortKey" :dir="$sortDir">Printer FTP hostname</x-sort-th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($labels as $l)
                        <tr>
                            <td>{{ $l->name }}</td>
                            <td>{{ $l->printer_type }}</td>
                            <td>@if ($l->printer_type == "ftp"){{ $l->ftp_hostname }}@else N/A @endif</td>
                            <td>
                                <div class="cmp-row-actions">
                                    <x-row-action icon="edit" :label="'Edit label '.$l->name" wire:click="edit({{ $l->id }})" />
                                    <x-row-action icon="copy" :label="'Copy label '.$l->name.' with wizard'" title="Copy with wizard" wire:click="createWizard({{ $l->id }})" />
                                    <x-row-action icon="delete" :label="'Delete label '.$l->name" wire:click="delete({{ $l->id }})" wire:confirm="Delete label {{ $l->name }}?" />
                                </div>
                            </td>
                        </tr>
                        @empty
                        <tr><td colspan="4">No entries</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </details>
</div>
