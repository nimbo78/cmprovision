<x-app-layout title="Production statistics">
    @php($duration = fn ($row) => $row->average === null ? '—' : \App\Http\Livewire\ProvisioningStatus::duration(round($row->average)))
    <div class="cmp-page">
        <div class="cmp-title">
            <h1>Production statistics</h1>
            <a class="text-link hover:underline" href="{{ route('cms') }}">CMs</a>
        </div>
        <form action="{{ route('production') }}" method="get" class="cmp-card px-4 py-3 grid grid-cols-2 sm:grid-cols-[1fr_1fr_1.5fr_auto_auto] items-end gap-3 text-sm">
            <label class="min-w-0">From
                <input type="date" name="from" class="cmp-field block w-full" value="{{ $from }}" required>
            </label>
            <label class="min-w-0">Through
                <input type="date" name="to" class="cmp-field block w-full" value="{{ $to }}" required>
            </label>
            <label class="min-w-0 col-span-2 sm:col-span-1">Project
                <select name="project" class="cmp-field block pr-8 w-full">
                    <option value="0">All projects</option>
                    @foreach ($projects as $id => $name)
                        <option value="{{ $id }}" @selected($project === $id)>{{ $name }}</option>
                    @endforeach
                </select>
            </label>
            <button type="submit" class="cmp-btn">Apply</button>
            <a href="{{ route('production') }}" class="cmp-btn cmp-btn-secondary">Last 7 days</a>
        </form>
        @if ($errors->any())<p role="alert" class="text-neg">{{ $errors->first() }}</p>@endif
        @if (session('message'))<p role="status" class="cmp-flash">{{ session('message') }}</p>@endif
        <p class="text-sm text-fg-muted">Start date in {{ $zone }}. Repeats count additional starts for the same sensor in this selection. Resuming a write counts once.</p>
        @if (!$total->attempts)
            <div class="cmp-card p-4 text-fg-muted">No attempts in this period. Try a different date range or project.</div>
        @else
            <section class="grid grid-cols-3 min-[1280px]:grid-cols-9 gap-[var(--gap)]" aria-label="Production totals">
                @foreach ([
                    ['Sensors', $total->sensors, ''], ['Attempts', $total->attempts, ''],
                    ['Repeats', $total->attempts - $total->sensors, ''], ['Done', $total->done, 'text-pos'],
                    ['Avg. to Done', $duration($total), ''], ['Unfinished', $total->unfinished, 'text-info'],
                    ['Interrupted', $total->interrupted, 'text-warn'], ['Failed', $total->failed, 'text-neg'],
                    ['Hardware faults', $total->faults, 'text-neg'],
                ] as [$label, $value, $color])
                    <div class="cmp-tile min-w-0 max-sm:!px-2"><div class="num {{ $color }} max-sm:!text-lg">{{ $value }}</div><div class="label max-sm:!text-[10px] max-sm:!tracking-normal">{{ $label }}</div></div>
                @endforeach
            </section>
            <section class="cmp-card">
                <h2 class="px-4 py-3 font-bold">By project</h2>
                <div class="overflow-x-auto hidden lg:block">
                    <table class="cmp-table in-scroll tabular-nums">
                        <thead><tr>
                            <th>Project</th><th>Sensors</th><th>Attempts</th><th>Repeats</th><th>Done</th><th>Avg. to Done</th>
                            <th>Unfinished</th><th>Interrupted</th><th>Failed</th><th>Hardware faults</th>
                        </tr></thead>
                        <tbody>
                            @foreach ($groups as $group)
                                <tr>
                                    <td class="font-semibold">{{ $projects[$group->project_id] ?? 'No project' }}</td>
                                    <td>{{ $group->sensors }}</td><td>{{ $group->attempts }}</td><td>{{ $group->attempts - $group->sensors }}</td>
                                    <td class="text-pos">{{ $group->done }}</td><td>{{ $duration($group) }}</td>
                                    <td>{{ $group->unfinished }}</td><td>{{ $group->interrupted }}</td>
                                    <td>{{ $group->failed }}</td><td>{{ $group->faults }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @foreach ($groups as $group)
                    <details class="lg:hidden border-t border-line px-4 py-3 text-sm">
                        <summary class="cursor-pointer font-bold break-words">{{ $projects[$group->project_id] ?? 'No project' }}
                            <span class="text-fg-muted font-normal">· {{ $group->done }} of {{ $group->attempts }} done</span>
                        </summary>
                        <dl class="grid grid-cols-2 gap-2 mt-3 tabular-nums">
                            @foreach (['Sensors' => $group->sensors, 'Repeats' => $group->attempts - $group->sensors,
                                'Avg. to Done' => $duration($group), 'Unfinished' => $group->unfinished, 'Interrupted' => $group->interrupted,
                                'Failed' => $group->failed, 'Hardware faults' => $group->faults] as $metric => $count)
                                <div><dt class="text-fg-muted">{{ $metric }}</dt><dd class="font-bold">{{ $count }}</dd></div>
                            @endforeach
                        </dl>
                    </details>
                @endforeach
                @if ($total->imported)
                    <p class="text-sm text-fg-muted px-4 py-3">Includes {{ $total->imported }} pre-upgrade results. Only the last recorded attempt per sensor was available at upgrade.</p>
                @endif
            </section>
            <div class="grid gap-[var(--gap)] items-start lg:grid-cols-3">
                <section class="cmp-card min-w-0">
                    <h2 class="px-4 py-3 font-bold">Failure causes</h2>
                    <p class="px-4 pb-3 text-sm text-fg-muted">Confirmed hardware faults are counted separately from failed attempts.</p>
                    <div class="overflow-x-auto">
                        <table class="cmp-table in-scroll tabular-nums">
                            <thead><tr><th>Cause</th><th>Failed</th><th>Hardware</th></tr></thead>
                            <tbody>
                                @foreach ($causes as $cause)
                                    <tr><td class="break-words">{{ $cause->cause }}</td><td>{{ $cause->attempts - $cause->faults }}</td><td>{{ $cause->faults }}</td></tr>
                                @endforeach
                                <tr class="font-bold"><td>Total</td><td>{{ $total->failed }}</td><td>{{ $total->faults }}</td></tr>
                            </tbody>
                        </table>
                    </div>
                </section>
                <section class="cmp-card min-w-0 lg:col-span-2">
                    <h2 class="px-4 py-3 font-bold">Hardware review</h2>
                    <p class="px-4 pb-3 text-sm text-fg-muted">Confirm a fault only after checking the sensor. This changes the classification of one attempt.</p>
                    @forelse ($review as $attempt)
                        <div class="border-t border-line px-4 py-3 flex gap-3 flex-wrap items-center">
                            <div class="min-w-0 flex-auto">
                                <p class="font-semibold break-words">{{ $attempt->cause }}</p>
                                <p class="text-sm break-words"><span class="mono">{{ $attempt->mac ?: $attempt->serial }}</span>
                                    · {{ $attempt->project_name ?? 'No project' }} · {{ $attempt->started_at->local()->format('d.m.Y H:i:s') }}</p>
                                @if ($attempt->confirmed_at)
                                    <p class="text-sm text-neg">Hardware fault confirmed · {{ $attempt->confirmed_at->local()->format('d.m.Y H:i') }}</p>
                                @endif
                            </div>
                            <form method="post" action="{{ route('production.hardware', $attempt) }}" aria-label="Review attempt {{ $attempt->id }}">
                                @csrf
                                <button name="confirmed" value="{{ $attempt->confirmed_at ? 0 : 1 }}" class="cmp-btn cmp-btn-secondary cmp-btn-small max-sm:min-h-[40px]">
                                    {{ $attempt->confirmed_at ? 'Clear hardware fault' : 'Confirm hardware fault' }}
                                </button>
                            </form>
                        </div>
                    @empty
                        <p class="px-4 pb-4 text-sm text-fg-muted">No failures to review.</p>
                    @endforelse
                    @if ($review->hasPages())<div class="p-3">{{ $review->links() }}</div>@endif
                </section>
            </div>
        @endif
    </div>
</x-app-layout>
