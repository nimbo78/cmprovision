<div class="cmp-page">
    <div class="contents">
        <div class="cmp-title">
            <h1>Labels</h1>
            <div class="flex flex-wrap items-center gap-2 ml-auto">
                <button type="button" wire:click="createWizard" class="cmp-btn">Create with wizard</button>
                <button wire:click="create()" class="cmp-btn cmp-btn-secondary">Add label</button>
            </div>
        </div>
        <div class="cmp-card px-4 py-3">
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
    </div>
</div>
