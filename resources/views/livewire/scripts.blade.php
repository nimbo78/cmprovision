<div class="cmp-page">
    <div class="contents">
        <div class="cmp-title">
            <h1>Scripts</h1>
            <div class="flex flex-wrap items-center gap-2 ml-auto">
                <button type="button" wire:click="createWizard" class="cmp-btn">Create with wizard</button>
                <button wire:click="create()" class="cmp-btn cmp-btn-secondary">Add script</button>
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
                @include($wizardMode ? 'livewire.script-wizard' : 'livewire.editscript')
            @endif
            <div class="cmp-card-scroll cmp-action-list">
                <table class="cmp-table min-w-full">
                    <thead>
                        <tr>
                            <x-sort-th column="name" :sort="$sortKey" :dir="$sortDir">Name</x-sort-th>
                            <x-sort-th column="type" :sort="$sortKey" :dir="$sortDir">Type</x-sort-th>
                            <x-sort-th column="priority" :sort="$sortKey" :dir="$sortDir">Priority</x-sort-th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($scripts as $s)
                        <tr>
                            <td>{{ $s->name }}</td>
                            <td>{{ $s->script_type === 'firstboot' ? 'first boot' : $s->script_type }}</td>
                            <td data-label="Priority">{{ $s->priority }}</td>
                            <td>
                                <div class="cmp-row-actions">
                                    <x-row-action icon="edit" :label="'Edit script '.$s->name" wire:click="edit({{ $s->id }})" />
                                    <x-row-action icon="copy" :label="'Copy script '.$s->name.' with wizard'" title="Copy with wizard" wire:click="createWizard({{ $s->id }})" />
                                    <x-row-action icon="delete" :label="'Delete script '.$s->name" wire:click="delete({{ $s->id }})" wire:confirm="Delete script {{ $s->name }}?" />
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
        <div class="cmp-card px-4 py-3 mt-4">
            <div class="font-bold">Packages</div>
            <p class="text-sm text-fg-muted mb-2">Installed by the OS check on a module's first boot, before its first-boot scripts. The stand has no internet: what a package depends on must be in the image or uploaded here too.</p>
            <form method="POST" action="{{ route('packages.add') }}" enctype="multipart/form-data" class="flex flex-wrap items-center gap-2 mb-3">
                @csrf
                <input type="file" name="package" accept=".deb" required class="cmp-field min-w-0 max-w-full" aria-label="Debian package">
                <button type="submit" class="cmp-btn">Upload package</button>
            </form>
            <div class="cmp-card-scroll cmp-action-list">
                <table class="cmp-table min-w-full">
                    <thead>
                        <tr>
                            <th>Package</th>
                            <th>Version</th>
                            <th>Architecture</th>
                            <th>File</th>
                            <th>Size</th>
                            <th>SHA256</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($packages as $p)
                        <tr wire:key="package-{{ $p->id }}">
                            <td>{{ $p->deb_package }}</td>
                            <td>{{ $p->deb_version }}</td>
                            <td data-label="Architecture">{{ $p->deb_architecture }}</td>
                            <td class="text-fg-muted">{{ $p->filename }}</td>
                            <td class="tabular-nums">{{ $p->size >= 1048576 ? number_format($p->size / 1048576, 1).' MB' : number_format(max(1, round($p->size / 1024))).' KB' }}</td>
                            <td data-label="SHA256" class="font-mono text-xs" title="{{ $p->sha256 }}">{{ substr($p->sha256, 0, 12) }}…</td>
                            <td><x-row-action icon="delete" :label="'Delete package '.$p->deb_package.' '.$p->deb_version" wire:click="deletePackage({{ $p->id }})"
                                    wire:confirm="Delete package {{ $p->deb_package }} {{ $p->deb_version }}?" /></td>
                        </tr>
                        @empty
                        <tr><td colspan="7">No packages</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
