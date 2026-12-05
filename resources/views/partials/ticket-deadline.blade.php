{{-- Phase 26: when a request is due, in words. --}}
@if ($t->status === 'RESOLVED')
    <span class="caption-4 text-muted">Resolved {{ $t->resolved_at?->timezone('Asia/Manila')->format('M j, g:i A') }}{{ $t->due_at && $t->resolved_at && $t->resolved_at->gt($t->due_at) ? ' (late)' : '' }}</span>
@elseif (! $t->due_at)
    <span class="caption-4 text-muted">No deadline</span>
@elseif ($t->due_at->isPast())
    <span class="caption-3 rounded-full bg-red-100 dark:bg-red-400/15 px-2 py-0.5 text-red-800 dark:text-red-300">Late by {{ $t->due_at->diffForHumans(null, true) }}</span>
@else
    <span class="caption-4 {{ $t->due_at->lte(now()->addHours(6)) ? 'font-semibold text-amber-700 dark:text-amber-300' : 'text-ink-3' }}">Due in {{ $t->due_at->diffForHumans(null, true) }}</span>
@endif
