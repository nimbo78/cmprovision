<button type="button" class="cmp-btn cmp-btn-secondary" wire:loading.attr="disabled"
    wire:click="markInterrupted(@js($silent->batch_id), @js($silent->serial), {{ $silent->attempt }}, {{ $silent->module->progress_updated_at->timestamp }})"
    wire:confirm="Was {{ $silent->mac }} powered off during this write? Confirm only if the write stopped. This closes the attempt without starting another one."
    aria-label="Mark interrupted for {{ $silent->mac }}">Mark interrupted</button>
