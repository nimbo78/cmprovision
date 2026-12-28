<div class="cmp-page" x-data x-on:transfer-opened.window="const url = new URL(window.location.href); if ($event.detail.id) url.searchParams.set('operation', $event.detail.id); else url.searchParams.delete('operation'); history.replaceState({}, '', url); if ($event.detail.id) $nextTick(() => document.getElementById('current-transfer')?.focus())">
    @if ($operation?->project_channel)
    <div class="cmp-title flex-wrap gap-3">
        <h1>Project sync</h1>
        <a href="{{ route('projects.sync') }}" class="cmp-btn cmp-btn-secondary ml-auto">Back to project sync</a>
    </div>
    @else
    <div class="cmp-title flex-wrap gap-3">
        <h1>Configuration transfer</h1>
        <a href="{{ route('settings', ['tab' => 'backup']) }}#backup" class="cmp-btn cmp-btn-secondary ml-auto">Back to Backup</a>
    </div>
    <p class="text-fg-muted mb-4">Move selected projects, scripts, labels and settings to another station. Review dependencies and conflicts before importing.</p>
    @endif
    @if ($notice)<div class="cmp-flash mb-4" role="status">{{ $notice }}</div>@endif
    @if (session('transferError'))<div class="cmp-flash mb-4 text-neg" role="alert">{{ session('transferError') }}</div>@endif
    @if ($errors->any())<div class="cmp-flash mb-4 text-neg" role="alert" tabindex="-1" x-data x-init="$nextTick(() => $el.focus())"><p class="font-bold">Check this transfer</p>@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif

    @if ($operation)
        <section class="cmp-card p-4 mt-4" @if(in_array($status, ['queued', 'preparing', 'reviewing', 'applying'])) wire:poll.3s="refreshOperation" @endif>
            <h2 id="current-transfer" tabindex="-1" class="text-lg font-bold">{{ $status === 'applied' ? 'Import complete' : 'Current transfer' }}</h2>
            <p class="text-sm text-fg-muted my-2">{{ ucfirst($operation->direction) }} · {{ $status }} · expires {{ $operation->expires_at->format('d M H:i') }}</p>
            @if ($operation->error)<p class="text-neg" role="alert">{{ $operation->error }}</p>@endif
            @if (in_array($status, ['queued', 'preparing', 'reviewing', 'applying']))
                <p role="status">{{ match ($status) { 'queued' => 'Waiting for the images worker…', 'reviewing' => 'Checking choices and receiving files…', 'applying' => 'Applying reviewed configuration…', default => 'Preparing and verifying files…' } }}</p>
                <x-progress label="Transfer preparation" class="mt-2" :value="$operation->progress_bytes" :max="$operation->total_bytes" />
            @elseif ($status === 'prepared')
                <button type="button" class="cmp-btn" wire:click="review">Prepare preview again</button>
            @elseif ($status === 'failed' && in_array($operation->options['sync'] ?? '', ['https', 's3'], true))
                <x-confirms-password wire:then="retryProjectSync"><button type="button" class="cmp-btn mt-2" wire:loading.attr="disabled">{{ $operation->direction === 'import' ? 'Resume download' : 'Retry publication' }}</button></x-confirms-password>
            @elseif ($status === 'superseded')
                <p class="text-sm text-fg-muted">This code was replaced. Open the latest publication for this project.</p>
            @elseif ($status === 'ready' && isset($operation->result['channel']))
                <div class="space-y-2" x-data="{ code: '', copied: false }" x-on:publication-opened.window="code = $event.detail.code">
                    <p class="font-bold">Ready to share · {{ strtoupper($operation->result['channel']) }}</p>
                    <p class="text-sm text-fg-muted">On the receiving station, open Projects → Sync projects and paste the complete code. Anyone with the code and access to the files can read this project.</p>
                    @if ($operation->result['channel'] === 's3')
                        @if (isset($operation->result['uploaded_bytes']))
                            @php
                                $fileSize = static fn ($bytes) => match (true) {
                                    $bytes < 1024 => $bytes.' B',
                                    $bytes < 1048576 => number_format($bytes / 1024, 1).' KiB',
                                    default => number_format($bytes / 1048576, 1).' MiB',
                                };
                            @endphp
                            <p class="text-sm text-fg-muted">Project files · Uploaded {{ $fileSize($operation->result['uploaded_bytes']) }} · Reused {{ $fileSize($operation->result['reused_bytes']) }}</p>
                        @endif
                        @if (isset($operation->result['rotation_pending']))
                            <p class="text-sm text-fg-muted">Only the latest S3 publication of this project from this station is kept. Share the new code after each publication. Expiry and cancellation only remove the local transfer.</p>
                            @if (!empty($operation->result['storage_blocked']))
                                <p class="text-sm text-warn">Published. A storage guard may still be active. Check outstanding requests and S3 guards before resuming transfers.</p>
                            @elseif ($operation->result['rotation_pending'])
                                <p class="text-sm text-warn">Published. Cleanup is pending. Check S3 access and running transfers before publishing again.</p>
                            @elseif ($operation->result['removed_parts'])
                                <p class="text-sm text-fg-muted">Unused parts removed · {{ $operation->result['removed_parts'] }}</p>
                            @endif
                        @else
                            <p class="text-sm text-warn">Expiry and cancellation remove this local transfer. The S3 copy remains available until removed from the bucket.</p>
                        @endif
                    @endif
                    <div x-show="!code">
                        <x-confirms-password wire:then="revealCode"><button type="button" class="cmp-btn" wire:loading.attr="disabled">Show private code</button></x-confirms-password>
                    </div>
                    <div x-cloak x-show="code" class="space-y-2">
                        <textarea aria-label="Private sharing code" readonly class="cmp-field w-full font-mono text-sm break-all" rows="3" x-ref="code" x-bind:value="code"></textarea>
                        <button type="button" class="cmp-btn" x-on:click="$refs.code.select(); navigator.clipboard?.writeText(code).then(() => copied = true)">Copy code</button>
                        <button type="button" class="cmp-btn cmp-btn-secondary" x-on:click="code = ''; copied = false">Hide</button>
                        <span class="text-pos text-sm" role="status" x-show="copied">Copied</span>
                    </div>
                </div>
            @elseif ($status === 'ready')
                <div class="flex flex-wrap gap-2">
                    <a href="{{ route('settings.transfer.download', $operationId) }}" class="cmp-btn">Download export</a>
                    @if ($operation->format === 'json')<x-confirms-password wire:then="showText"><button type="button" class="cmp-btn cmp-btn-secondary">Show text to copy</button></x-confirms-password>@endif
                </div>
                @if ($copyText !== '')
                    <div class="mt-3" x-data="{ copied: false }">
                        <textarea readonly rows="10" x-ref="exportText" class="cmp-field w-full font-mono" aria-label="Exported configuration">{{ $copyText }}</textarea>
                        <button type="button" class="cmp-btn cmp-btn-secondary mt-2" x-on:click="if (navigator.clipboard) { navigator.clipboard.writeText($refs.exportText.value).then(() => copied = true) } else { $refs.exportText.select(); copied = document.execCommand('copy') }">Copy text</button>
                        <span x-show="copied" class="text-sm text-pos">Copied</span>
                    </div>
                @endif
            @endif
            @if ($preview && $status === 'previewed')
                <div x-data="{ secrets: {} }">
                    <h3 class="font-bold mt-4">Review import</h3>
                    @if (!empty($preview['sync']))
                        <div class="text-sm my-3 space-y-1">
                            <p class="font-bold">{{ $preview['sync']['master'] ? 'Master publication' : 'Peer publication' }} · Signature verified</p>
                            <p class="break-all">Sender <code class="select-all">{{ $preview['sync']['sender'] }}</code></p>
                            <p class="text-fg-muted">Check this public key on the publishing station. @if($preview['sync']['master'])Applying makes this sender the only publisher for the linked project.@endif Review any scripts before activating the project.</p>
                            <p class="text-xs text-fg-muted break-all">Published {{ $preview['sync']['published'] }} · Project ID {{ $preview['sync']['id'] }}</p>
                        </div>
                    @endif
                    @if (!$previewDirty && !empty($preview['sync']['link_only']))
                        <p class="text-sm text-pos my-2">Content already matches. Apply to save the project link and publishing policy only.</p>
                    @elseif (!$previewDirty && !empty($preview['projects_match']))
                        <p role="status" class="text-sm text-pos my-2">Projects and dependencies already match. No import is needed.</p>
                    @elseif (!empty($preview['sync']))
                        <p class="text-sm text-fg-muted my-2">Review local → incoming values. Links follow the same project across renames. No project will be activated.</p>
                    @else
                        <p class="text-sm text-fg-muted my-2">Identical definitions are reused. Name conflicts create copies. Fixed identities need an explicit choice. Imported projects remain inactive.</p>
                    @endif
                    <div class="space-y-3">
                        @foreach ($preview['objects'] as $item)
                            @php($linkedProject = $item['type'] === 'project' && !empty($preview['sync']['linked']))
                            <div class="border border-pline rounded p-3" wire:key="transfer-{{ $item['ref'] }}">
                                <div class="flex gap-2 items-start">
                                    @unless ($linkedProject)
                                        <x-checkbox aria-label="Select {{ $item['name'] }}" wire:model="choices.objects.{{ $item['ref'] }}.selected" />
                                    @endunless
                                    <div class="min-w-0"><p class="font-bold break-words">{{ $item['name'] }}</p><p class="text-xs text-fg-muted">{{ $item['type'] }} · {{ $item['ref'] }} @if($item['file_status'])· file: {{ $item['file_status'] }}@endif</p></div>
                                </div>
                                @if (!empty($item['changes']))
                                    <dl class="text-sm my-2 space-y-1">
                                        @foreach ($item['changes'] as $label => $change)
                                            <div class="flex flex-wrap gap-x-3 break-all">
                                                <dt class="font-bold">{{ $label }}</dt>
                                                <dd><span class="text-fg-muted">{{ $change[0] }}</span> → {{ $change[1] }}</dd>
                                            </div>
                                        @endforeach
                                    </dl>
                                @endif
                                @if (!empty($item['digest']))<p class="text-xs text-fg-muted break-all">SHA-256 {{ $item['digest'] }}</p>@endif
                                @if ($linkedProject)
                                    <p class="text-sm font-bold mt-2">{{ $item['action'] === 'reuse' ? 'Keep linked project' : 'Update linked project' }} · {{ collect($item['targets'])->firstWhere('id', $item['target'])['name'] ?? '' }}</p>
                                @else
                                <div class="grid gap-2 sm:grid-cols-2 mt-2">
                                    <select class="cmp-field w-full" aria-label="Action for {{ $item['name'] }}" wire:model="choices.objects.{{ $item['ref'] }}.action">
                                        @foreach (['create' => 'Create', 'copy' => 'Create copy', 'reuse' => 'Reuse existing', 'replace' => 'Replace existing', 'skip' => 'Skip'] as $action => $label)<option value="{{ $action }}">{{ $label }}</option>@endforeach
                                    </select>
                                    <select class="cmp-field w-full" aria-label="Receiving object for {{ $item['name'] }}" wire:model="choices.objects.{{ $item['ref'] }}.target">
                                        <option value="">Choose receiving object</option>
                                        @foreach ($item['targets'] as $target)<option value="{{ $target['id'] }}">{{ $target['name'] }} ({{ $target['id'] }})</option>@endforeach
                                    </select>
                                </div>
                                @endif
                                @if (in_array($item['type'], ['project', 'script', 'label']) && (!$linkedProject || collect($preview['requirements'])->contains('field', 'name')))
                                    <label class="block text-sm mt-2">{{ $linkedProject ? 'Local project name' : 'Name for a copy' }}<input type="text" class="cmp-field w-full mt-1" wire:model="choices.objects.{{ $item['ref'] }}.name" placeholder="{{ $item['name'] }}"></label>
                                @endif
                                @if ($item['type'] === 'network')
                                    <div class="grid gap-2 sm:grid-cols-2 mt-2">
                                        <label class="text-sm">Receiving interface<input type="text" class="cmp-field w-full mt-1" wire:model="choices.interfaces.{{ $item['ref'] }}.device" placeholder="eth0.15"></label>
                                        <label class="text-sm">VLAN parent, if applicable<input type="text" class="cmp-field w-full mt-1" wire:model="choices.interfaces.{{ $item['ref'] }}.parent" placeholder="eth0"></label>
                                    </div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                    @if ($preview['requirements'])
                        <div class="bg-warn-bg text-warn rounded p-3 my-3">
                            <p class="font-bold">Resolve before applying</p>
                            @foreach ($preview['requirements'] as $requirement)
                                <div class="mt-2 text-sm"><p>{{ $requirement['ref'] }} · {{ $requirement['field'] }}: {{ $requirement['message'] }}</p>
                                    @if (str_contains($requirement['message'], 'Supply the excluded secret'))
                                        <input type="password" autocomplete="off" class="cmp-field w-full mt-1" aria-label="{{ $requirement['ref'] }} {{ $requirement['field'] }}" x-on:input="secrets[{{ Js::from($requirement['ref']) }}] ??= {}; secrets[{{ Js::from($requirement['ref']) }}][{{ Js::from($requirement['field']) }}] = $event.target.value">
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    @endif
                    <div class="flex flex-wrap gap-2 mt-4">
                        <button type="button" class="cmp-btn cmp-btn-secondary" x-on:click="$wire.review(secrets).then(() => secrets = {})" wire:loading.attr="disabled">Update preview</button>
                        <x-confirms-password wire:then="applyImport"><button type="button" class="cmp-btn" @disabled(!$preview['can_apply'] || $previewDirty) wire:loading.attr="disabled">Apply reviewed import</button></x-confirms-password>
                    </div>
                </div>
            @endif
            @if ($report && $status === 'applied')
                <p class="text-sm my-3">Created {{ $report['counts']['created'] }} · reused {{ $report['counts']['reused'] }} · replaced {{ $report['counts']['replaced'] }} · skipped {{ $report['counts']['skipped'] }}</p>
                @if (!empty($operation->options['retired']))
                    <div class="rounded bg-warn-bg text-warn p-3 my-3">
                        <p class="text-sm">Superseded file cleanup is pending. The imported configuration is saved; old files will be retried on cleanup.</p>
                        <x-confirms-password wire:then="retryFileCleanup"><button type="button" class="cmp-btn cmp-btn-secondary mt-2" wire:loading.attr="disabled">Retry file cleanup</button></x-confirms-password>
                    </div>
                @endif
                <div class="space-y-2">
                    @foreach ($report['objects'] as $ref => $item)
                        <div class="text-sm">{{ $item['name'] ?? $ref }} · {{ $item['action'] }}
                            @if ($item['type'] === 'project')<a class="text-link underline" href="{{ route('projects') }}">Review and activate project</a>@endif
                            @if ($item['type'] === 'network')<button type="button" class="text-link underline" wire:click="openNetworkDraft('{{ $ref }}')">Open network draft</button>@endif
                        </div>
                    @endforeach
                </div>
                @if ($report['followups'])
                    <p class="text-sm text-warn mt-4">Additional actions are pending. Network and display services change only through their normal settings controls.</p>
                    <a class="cmp-btn cmp-btn-secondary mt-2" href="{{ route('settings', ['tab' => 'ethernet']) }}">Ethernet &amp; VLANs</a>
                    <a class="cmp-btn cmp-btn-secondary mt-2" href="{{ route('settings', ['tab' => 'displays']) }}">Displays</a>
                    @if (isset($report['followups']['display']))
                        <div class="mt-3 text-sm">
                            HDMI: {{ $report['followups']['display']['wallboard']['mode'] }} · {{ $report['followups']['display']['wallboard']['palette'] }}.
                            Front panel: {{ $report['followups']['display']['fpms_service']['enabled'] ? 'enabled' : 'disabled' }}.
                            <x-confirms-password wire:then="applyDisplayPreferences"><button type="button" class="cmp-btn cmp-btn-secondary" wire:loading.attr="disabled">Apply imported display preferences</button></x-confirms-password>
                        </div>
                    @endif
                    @if (!empty($report['followups']['usb_prep']))
                        <x-confirms-password wire:then="rebuildUsbPrep"><button type="button" class="cmp-btn cmp-btn-secondary mt-3" wire:loading.attr="disabled">Rebuild imported USB-prep image</button></x-confirms-password>
                    @endif
                    @if (!empty($report['followups']['dhcp']))
                        <p class="text-sm mt-3">DHCP reservations are saved. Apply them when the stand is idle.</p>
                        <x-confirms-password wire:then="applyDhcpReservations"><button type="button" class="cmp-btn cmp-btn-secondary mt-2" wire:loading.attr="disabled">Apply imported DHCP reservations</button></x-confirms-password>
                    @endif
                @endif
            @endif
            @if ($status !== 'applied')<button type="button" class="cmp-btn cmp-btn-secondary mt-4" wire:click="cancelTransfer">Cancel transfer</button>@endif
        </section>
    @endif

    @unless ($operation?->project_channel)
    <section class="cmp-card p-4 mb-4" x-data="{ masterSecret: '' }" x-on:master-password-saved.window="masterSecret = ''">
        <h2 class="text-lg font-bold">Master password</h2>
        <p class="text-sm text-fg-muted my-2">{{ $masterConfigured ? 'A master password is saved on this station.' : 'No master password is saved.' }} Use the same password on another station, or enter a one-time password for a transfer. The password protects exported secrets.</p>
        <div class="flex flex-wrap gap-2 items-end">
            <label class="w-full sm:w-auto sm:flex-1 min-w-0"><span class="block text-sm font-bold mb-1">New master password</span>
                <input id="master-password" type="password" x-model="masterSecret" autocomplete="new-password" class="cmp-field w-full" minlength="12" maxlength="1024" aria-describedby="master-password-help">
            </label>
            <x-confirms-password wire:then="saveMasterPassword(masterSecret)"><button type="button" class="cmp-btn cmp-btn-secondary" wire:loading.attr="disabled">Save password</button></x-confirms-password>
            @if ($masterConfigured)
                <x-confirms-password wire:then="forgetMasterPassword">
                    <button type="button" class="cmp-btn cmp-btn-danger cmp-btn-soft"
                        x-on:click="if (!confirm('Forget the saved master password? You will need it to read secrets exported with it.')) $event.stopPropagation()">Forget</button>
                </x-confirms-password>
            @endif
        </div>
        <p id="master-password-help" class="text-xs text-fg-muted mt-2">12–1024 characters. The saved password is encrypted with this station's application key.</p>
        @error('master_password')<p class="text-sm text-neg mt-1">{{ $message }}</p>@enderror
    </section>

    <div class="grid gap-4 lg:grid-cols-2">
        <section class="cmp-card p-4" x-data="{ exportPassword: '' }" x-on:transfer-queued.window="exportPassword = ''">
            <h2 class="text-lg font-bold">Export</h2>
            <p class="text-sm text-fg-muted mt-1 mb-4">Projects include their required scripts, label, image, packages and EEPROM definitions.</p>
            <div class="grid gap-4 sm:grid-cols-2">
                @foreach (['projects' => 'Projects', 'scripts' => 'Scripts', 'labels' => 'Labels'] as $kind => $title)
                    <fieldset><legend class="font-bold mb-2">{{ $title }}</legend>
                        <div class="max-h-48 overflow-auto space-y-2">
                            @forelse ($catalog[$kind] as $item)
                                <label class="flex gap-2 items-start text-sm"><x-checkbox wire:model="selection.{{ $kind }}" value="{{ $item['id'] }}" /><span class="break-words min-w-0">{{ $item['name'] }}</span></label>
                            @empty<p class="text-sm text-fg-muted">None saved</p>@endforelse
                        </div>
                    </fieldset>
                @endforeach
                <fieldset><legend class="font-bold mb-2">Settings groups</legend>
                    <div class="space-y-2">@foreach ($catalog['groups'] as $key => $label)
                        <label class="flex gap-2 items-start text-sm"><x-checkbox wire:model="selection.groups" value="{{ $key }}" /><span>{{ $label }}</span></label>
                    @endforeach</div>
                </fieldset>
            </div>
            <div class="mt-4">
                <label for="transfer-format" class="block text-sm font-bold mb-1">Format</label>
                <select id="transfer-format" wire:model.live="format" class="cmp-field w-full">
                    <option value="json">JSON — download or copy as text</option><option value="archive">ZIP — optionally include binary files</option>
                </select>
            </div>
            @if ($format === 'archive')
                <fieldset class="mt-3"><legend class="text-sm font-bold">Include binary files</legend>
                    <div class="flex flex-wrap gap-4 mt-2">@foreach (['images' => 'Images', 'packages' => 'Packages', 'firmware' => 'EEPROM'] as $key => $label)
                        <label class="text-sm"><x-checkbox wire:model="selection.binaries" value="{{ $key }}" /> {{ $label }}</label>
                    @endforeach</div>
                </fieldset>
            @endif
            <div class="space-y-2 mt-4">
                <label class="block text-sm"><x-checkbox wire:model.live="includeSecrets" /> Include saved passwords, tokens and recognition key</label>
                <label class="block text-sm"><x-checkbox wire:model.live="protectExport" /> Protect this export with a password</label>
                <p class="text-xs text-fg-muted">Secrets always require protection. Scripts, printer commands and templates may also contain credentials you entered; protect those exports when needed.</p>
            </div>
            @if ($protectExport || $includeSecrets)
                <label class="block mt-3"><span class="block text-sm font-bold mb-1">Transfer password</span>
                    <input type="password" x-model="exportPassword" autocomplete="new-password" class="cmp-field w-full" placeholder="{{ $masterConfigured ? 'Leave empty to use saved master password' : 'At least 12 characters' }}">
                </label>
            @endif
            <div class="mt-4">
                <x-confirms-password wire:then="startExport(exportPassword || null)"><button type="button" class="cmp-btn" wire:loading.attr="disabled"><span wire:loading.remove wire:target="startExport">Prepare export</span><span wire:loading wire:target="startExport" role="status">Preparing export…</span></button></x-confirms-password>
            </div>
        </section>

        <section class="cmp-card p-4" x-data>
            <h2 class="text-lg font-bold">Import</h2>
            <p class="text-sm text-fg-muted mt-1 mb-4">Load a file or paste configuration text. Preparation checks the manifest and verifies included files before preview.</p>
            <form method="POST" action="{{ route('settings.transfer.import') }}" enctype="multipart/form-data">
                @csrf
                <label for="configuration-file" class="block text-sm font-bold mb-1">Configuration file</label>
                <input id="configuration-file" type="file" name="configuration" accept=".json,.zip,.cmp" required class="cmp-field w-full">
                <label for="configuration-password" class="block text-sm font-bold mb-1 mt-3">Password, if different from the saved master password</label>
                <input id="configuration-password" type="password" name="password" autocomplete="off" class="cmp-field w-full">
                <p class="text-xs text-fg-muted mt-2">JSON, ZIP or protected CMP. This server accepts uploads up to 8 GiB; the transfer format supports 64 GiB. Binary files can also be uploaded normally before importing JSON.</p>
                <button type="submit" class="cmp-btn mt-3">Upload and prepare</button>
            </form>
            <div class="border-t border-pline mt-5 pt-4">
                <label for="configuration-text" class="block text-sm font-bold mb-1">Or paste text</label>
                <textarea id="configuration-text" x-ref="importText" rows="7" class="cmp-field w-full font-mono" spellcheck="false"></textarea>
                <label class="block mt-3"><span class="block text-sm font-bold mb-1">Transfer password</span>
                    <input type="password" x-ref="importPassword" autocomplete="off" class="cmp-field w-full">
                </label>
                <button type="button" class="cmp-btn mt-3" x-on:click="$wire.startTextImport($refs.importText.value, $refs.importPassword.value || null).then(() => { $refs.importPassword.value = ''; $refs.importText.value = '' })" wire:loading.attr="disabled">Prepare pasted text</button>
            </div>
        </section>
    </div>
    @endunless
</div>
