@use('App\Services\SensorLabelPrinter')
<section x-show="labelTab === 'projects'" x-cloak aria-label="Project print rules">
    <p class="mb-3 text-fg-muted">Choose what prints after Done. Fault labels are always printed manually.</p>
    @if ($saved['mode'] === 'off')
        <p class="mb-3 text-sm text-fg-muted">Station printer off. Automatic B1 rules are paused.</p>
    @endif
    @error('rule')<p role="alert" class="mb-3 text-neg">{{ $message }}</p>@enderror
    <div class="cmp-card divide-y divide-line">
        @forelse ($projects as $project)
            @php
                $rule = SensorLabelPrinter::rule($project, $saved);
                $legacy = str_starts_with($rule, 'legacy-');
            @endphp
            <div class="px-4 py-3 md:px-5 md:py-4" wire:key="project-{{ $project->id }}-{{ $rule }}"
                 x-data="{ output: @js($rule) }">
                <div class="grid md:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] items-center gap-2 md:gap-4">
                    <div class="min-w-0 break-words">
                        <span class="font-bold">{{ $project->name }}</span>
                        @if ($active === $project->id)<span class="block text-pos text-sm">Active project</span>@endif
                    </div>
                    <div class="text-fg-muted text-sm break-words">
                        @if ($legacy)
                            {{ $project->label->name }} · {{ ['preinstall' => 'Before installation', 'postinstall' => 'After installation', 'firstboot' => 'After OS check'][$project->label_moment] ?? 'Existing integration' }}
                        @elseif ($rule !== 'off')
                            {{ SensorLabelPrinter::description($saved) }}
                        @else
                            After Done
                        @endif
                    </div>
                    <select class="cmp-field w-full md:w-56" aria-label="Print rule for {{ $project->name }}" x-model="output">
                        @if ($legacy)
                            <option value="{{ $rule }}" selected>Existing {{ $project->label->printer_type === 'ftp' ? 'FTP' : 'command' }}</option>
                        @endif
                        @foreach (SensorLabelPrinter::OUTPUTS as $key => $title)
                            <option value="{{ $key }}" @selected($rule === $key)>{{ $title }}</option>
                        @endforeach
                    </select>
                </div>
                <div x-cloak x-show="output !== @js($rule)" class="flex flex-wrap gap-2 mt-3 justify-end items-center">
                    @if ($legacy)<span class="text-sm text-warn mr-auto">Saving unlinks the old integration from this project. The template is kept.</span>@endif
                    <button class="cmp-btn cmp-btn-secondary" type="button" @click="output = @js($rule)">Cancel</button>
                    <button class="cmp-btn" type="button" @click="$wire.saveRule({{ $project->id }}, output, @js($rule))" wire:loading.attr="disabled">Save rule</button>
                </div>
                @if ($savedProject === $project->id)
                    <p x-show="output === @js($rule)" role="status" class="text-right text-sm text-pos mt-1">Rule saved.</p>
                @endif
            </div>
        @empty
            <p class="p-4 text-fg-muted">Create a project to configure automatic printing.</p>
        @endforelse
    </div>
</section>
