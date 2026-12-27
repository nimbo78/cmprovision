<?php

namespace App\Http\Controllers;

use App\Models\ProductionAttempt;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class ProductionController extends Controller
{
    public function index(Request $request)
    {
        $zone = config('app.display_timezone');
        $today = now($zone);
        $range = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', ...($request->filled('from') ? ['after_or_equal:from'] : [])],
            'project' => ['nullable', 'integer', 'min:0'],
        ]);
        $to = $range['to'] ?? $today->toDateString();
        $end = Carbon::createFromFormat('!Y-m-d', $to, $zone);
        $from = $range['from'] ?? $end->copy()->subDays(6)->toDateString();
        $project = (int) ($range['project'] ?? 0);
        $query = ProductionAttempt::where('started_at', '>=', Carbon::createFromFormat('!Y-m-d', $from, $zone)->utc())
            ->where('started_at', '<', $end->addDay()->utc())
            ->when($project, fn ($q) => $q->where('project_id', $project));

        $latest = ProductionAttempt::whereNotNull('project_id')->selectRaw('max(id)')->groupBy('project_id');
        $projects = ProductionAttempt::whereIn('id', $latest)->orderBy('project_name')->pluck('project_name', 'project_id');
        $summary = (clone $query)->selectRaw("count(*) as attempts, count(distinct serial) as sensors,
            count(case when outcome = 'done' then 1 end) as done,
            count(case when outcome = 'unfinished' then 1 end) as unfinished,
            count(case when outcome = 'interrupted' then 1 end) as interrupted,
            count(case when outcome = 'failed' and confirmed_at is null then 1 end) as failed,
            count(case when outcome = 'failed' and confirmed_at is not null then 1 end) as faults,
            avg(case when outcome = 'done' then seconds end) as average, count(case when imported then 1 end) as imported");
        $total = (clone $summary)->first();
        $groups = $summary->addSelect('project_id')->groupBy('project_id')->orderByDesc('attempts')->get();
        $failures = $query->where('outcome', 'failed');
        $causes = (clone $failures)->selectRaw('cause, count(*) as attempts, count(confirmed_at) as faults')
            ->groupBy('cause')->orderByDesc('attempts')->orderBy('cause')->get();
        $review = $failures->orderByDesc('started_at')->orderByDesc('id')->simplePaginate(20)->withQueryString();

        return view('production', compact('from', 'to', 'zone', 'project', 'projects', 'total', 'groups', 'causes', 'review'));
    }

    public function hardware(Request $request, ProductionAttempt $attempt)
    {
        $request->validate(['confirmed' => ['required', 'boolean']]);
        $confirm = $request->boolean('confirmed');
        $failed = ProductionAttempt::whereKey($attempt->id)->where('outcome', 'failed');
        $confirm ? $failed->whereNull('confirmed_at') : $failed->whereNotNull('confirmed_at');
        $changed = $failed->update(['confirmed_by' => $confirm ? $request->user()->id : null,
            'confirmed_at' => $confirm ? now() : null]);
        abort_unless($changed, 409, 'This attempt has changed. Reload the report.');
        return back()->with('message', $confirm ? 'Hardware fault confirmed.' : 'Hardware fault cleared.');
    }
}
