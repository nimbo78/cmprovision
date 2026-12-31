@props(['status'])
<span class="cmp-chip {{ match ($status) {
    'pass' => 'cmp-chip-ok',
    'warning' => 'cmp-chip-stale',
    'critical' => 'cmp-chip-critical',
    'fail' => 'cmp-chip-fail',
    default => 'cmp-chip-idle',
} }}">{{ ucfirst(str_replace('_', ' ', $status)) }}</span>
