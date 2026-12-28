<div class="cmp-page space-y-4">
    <div class="cmp-title flex-wrap gap-3">
        <h1>Project sync</h1>
        <a href="{{ route('projects') }}" class="cmp-btn cmp-btn-secondary ml-auto">Back to projects</a>
    </div>
    <p class="text-fg-muted">Publish from either station. Only the receiving operator can apply a reviewed change.</p>
    @if ($notice)<p class="cmp-flash" role="status">{{ $notice }}</p>@endif
    @if ($errors->any())<div class="cmp-flash text-neg" role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
    @if (!request()->isSecure())
        <p class="cmp-card p-4 text-warn">Open this station over HTTPS to exchange projects.</p>
    @else
        <div class="grid lg:grid-cols-2 gap-4">
            <section class="cmp-card p-4 space-y-3 min-w-0">
                <h2 class="text-lg font-bold">Publish a project</h2>
                @if ($projects->isEmpty())
                    <p class="text-fg-muted text-sm">Create a project or receive one to start publishing.</p>
                @else
                    <label class="block text-sm">Local project
                        <select wire:model.live.number="project" class="cmp-field mt-1 w-full">
                            @foreach ($projects as $row)<option value="{{ $row->id }}">{{ $row->name }}</option>@endforeach
                        </select>
                    </label>
                    @php($follower = $link?->master && $link->master !== $stationKey)
                    <details wire:key="policy-{{ $project }}" class="text-sm border-y border-pline py-3">
                        <summary class="cursor-pointer font-bold">{{ $follower ? 'Receive only · external master' : ($link?->master ? 'This station is master' : 'Equal peers') }}</summary>
                        <p class="text-fg-muted my-2">This policy applies to the selected project. After you designate this station as master, publish a version for the other stations to review and accept.</p>
                        @if ($link)<p class="break-all mb-2">Project ID <code>{{ $link->sync_id }}</code></p>@endif
                        @if ($follower)<p class="break-all mb-2">Master <code>{{ $link->master }}</code></p>@endif
                        @if ($link?->last_sender)<p class="break-all mb-2">Last sender <code>{{ $link->last_sender }}</code></p>@endif
                        <form class="flex flex-wrap gap-2" x-data x-on:submit.prevent="$wire.policy($refs.mode.value, @js($link?->master), @js($link?->last_sender))">
                            <select class="cmp-field flex-1 min-w-0" x-ref="mode" aria-label="Publishing policy">
                                <option value="peer" @selected(!$link?->master)>Equal peers</option>
                                <option value="local" @selected($stationKey === $link?->master)>This station is master</option>
                                @if ($link?->last_sender && $link->last_sender !== $stationKey)
                                    <option value="last" @selected($follower && $link->master === $link->last_sender)>Last sender is master</option>
                                @endif
                            </select>
                            <button class="cmp-btn cmp-btn-secondary" wire:loading.attr="disabled">Save policy</button>
                        </form>
                        @if ($link && !$link->master)
                            <button type="button" class="cmp-btn cmp-btn-danger cmp-btn-soft mt-2"
                                wire:click="forgetLink('{{ $link->sync_id }}')" wire:loading.attr="disabled"
                                wire:confirm="Forget this project link? The project stays here. Existing direct shares stop working.">Forget link</button>
                        @endif
                    </details>
                    @if ($follower)
                        <p class="text-sm text-fg-muted">Only the designated master can publish this project. Receive its next version here to compare changes.</p>
                    @else
                        <form x-data class="space-y-3" x-on:submit.prevent="$wire.publish($refs.password?.value || null)">
                            <label class="block text-sm">Send via
                                <select class="cmp-field mt-1 w-full" wire:model.live="channel">
                                    <option value="https">Direct HTTPS</option>
                                    <option value="file">Encrypted file</option>
                                    <option value="s3">S3</option>
                                </select>
                            </label>
                            @if ($channel === 'file')
                                <label class="block text-sm">Transfer password <span class="text-fg-muted">{{ $savedPassword ? '· leave blank to use the saved password' : '· at least 12 characters' }}</span>
                                    <input type="password" class="cmp-field w-full mt-1" x-ref="password" minlength="12" maxlength="1024" autocomplete="new-password" @required(!$savedPassword)>
                                </label>
                            @elseif ($channel === 's3')
                                <p class="text-sm text-fg-muted">{{ $profile ? 'A successful publication replaces this station’s previous code for the project. Other publishers and shared files are preserved.' : 'Set up project storage below before publishing.' }}</p>
                            @else
                                <p class="text-sm text-fg-muted">Keep this station online. The receiver needs a trusted HTTPS connection to it.</p>
                            @endif
                            <p class="text-sm text-fg-muted">Includes the image, firmware, packages, scripts and label. Saved passwords stay local. Check scripts for embedded secrets.</p>
                            <button class="cmp-btn" wire:loading.attr="disabled" @disabled($channel === 's3' && !$profile)>{{ $channel === 'file' ? 'Prepare file' : 'Create sharing code' }}</button>
                        </form>
                    @endif
                @endif
            </section>
            <section class="cmp-card p-4 space-y-3 min-w-0" x-data="{ file: false }">
                <h2 class="text-lg font-bold">Receive a project</h2>
                <label class="block text-sm">Source
                    <select class="cmp-field w-full mt-1" x-on:change="file = $el.value === 'file'">
                        <option value="code">HTTPS or S3 sharing code</option>
                        <option value="file">Encrypted file</option>
                    </select>
                </label>
                <form x-show="!file" x-on:submit.prevent="$wire.receive($refs.invite.value, $refs.certificate.value)" class="space-y-3">
                    <label class="block text-sm">Private sharing code
                        <input type="password" required x-ref="invite" class="cmp-field block w-full mt-1" maxlength="512" autocomplete="off" placeholder="Paste the full code from the publisher">
                    </label>
                    <p class="text-sm text-fg-muted">The station verifies the signature and downloads only missing files. For S3, configure this station’s bucket access below.</p>
                    <details class="text-sm">
                        <summary class="cursor-pointer">Private CA or self-signed HTTPS certificate</summary>
                        <label class="block text-fg-muted mt-2">Optional public PEM from a trusted source, for this direct transfer only. Check the fingerprint independently.
                            <textarea class="cmp-field w-full font-mono mt-1" rows="3" x-ref="certificate" maxlength="65536" spellcheck="false" placeholder="-----BEGIN CERTIFICATE-----"></textarea>
                        </label>
                    </details>
                    <button class="cmp-btn cmp-btn-secondary" wire:loading.attr="disabled">Compare project</button>
                </form>
                <form x-cloak x-show="file" method="POST" action="{{ route('settings.transfer.import') }}" enctype="multipart/form-data" class="space-y-3">
                    @csrf
                    <input type="hidden" name="project_only" value="1">
                    <label class="block text-sm">Project file
                        <input type="file" class="cmp-field block w-full mt-1" name="configuration" accept=".cmp" required>
                    </label>
                    <label class="block text-sm">Transfer password {{ $savedPassword ? '· optional if saved' : '' }}
                        <input type="password" class="cmp-field block w-full mt-1" name="password" autocomplete="off" @required(!$savedPassword)>
                    </label>
                    <button class="cmp-btn cmp-btn-secondary">Compare file</button>
                </form>
                <div class="text-sm border-t border-pline pt-3">
                    <p class="font-bold">Station public key</p>
                    <code class="block text-xs break-all select-all my-1">{{ $stationKey }}</code>
                    <p class="text-fg-muted">Compare this key with the sender shown on the receiving station before accepting a new master.</p>
                </div>
            </section>
        </div>
        <details class="cmp-card p-4" @if ($channel === 's3' && !$profile) open @endif>
            <summary class="cursor-pointer font-bold">S3 project storage <span class="text-sm font-normal text-fg-muted break-all">· {{ $profile ? $profile['bucket'] : 'Not configured' }}</span></summary>
            <p class="text-sm text-fg-muted my-3">Use a dedicated bucket. Both stations need read, write, list and delete access under project-sync/ to protect files during transfers. Backup and image catalog settings are separate.</p>
            <form x-data class="space-y-3" x-on:submit.prevent="$wire.saveStore(Object.fromEntries(new FormData($el))).then(() => { $refs.access.value = ''; $refs.secret.value = '' })">
                <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-3">
                    <label class="text-sm">Endpoint
                        <input type="url" required name="endpoint" placeholder="https://store.example.org" class="cmp-field w-full mt-1" value="{{ $profile['endpoint'] ?? '' }}">
                    </label>
                    <label class="text-sm">Bucket
                        <input required name="bucket" class="cmp-field w-full mt-1" value="{{ $profile['bucket'] ?? '' }}">
                    </label>
                    <label class="text-sm">Region
                        <input required name="region" class="cmp-field w-full mt-1" value="{{ $profile['region'] ?? 'garage' }}">
                    </label>
                    <label class="text-sm">Access key
                        <input type="password" required x-ref="access" name="access_key" class="cmp-field w-full mt-1" autocomplete="off">
                    </label>
                    <label class="text-sm">Secret key
                        <input type="password" required x-ref="secret" name="secret_key" class="cmp-field w-full mt-1" autocomplete="new-password">
                    </label>
                </div>
                <div class="flex flex-wrap gap-2">
                    <button class="cmp-btn cmp-btn-secondary" wire:loading.attr="disabled">Save S3 settings</button>
                    @if ($profile)<button type="button" class="cmp-btn cmp-btn-danger cmp-btn-soft" wire:click="forgetStore" wire:confirm="Forget local project S3 credentials?" wire:loading.attr="disabled">Forget access</button>@endif
                </div>
            </form>
        </details>
        @if ($recent->isNotEmpty())
            <section class="cmp-card px-4 py-3">
                <h2 class="font-bold mb-2">Recent transfers in this session</h2>
                @foreach ($recent as $op)
                    <a class="flex flex-wrap gap-2 py-2 border-t border-pline text-sm" href="{{ route('settings.transfer', ['operation' => $op->id]) }}">
                        <span class="text-fg-muted">{{ $op->created_at->format('d M H:i') }}</span>
                        <span>{{ $op->direction === 'export' ? 'Publish' : 'Receive' }} · {{ strtoupper($op->project_channel) }}</span>
                        <span class="ml-auto font-bold">{{ ucfirst($op->status) }} →</span>
                    </a>
                @endforeach
            </section>
        @endif
    @endif
</div>
