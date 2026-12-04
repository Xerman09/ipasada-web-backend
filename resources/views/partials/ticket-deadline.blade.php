{{-- Phase 26: when a request is due, in words. --}}
@if ($t->status === 'RESOLVED')
    <span class="caption-4 text-slate-500">Resolved {{ $t->resolved_at?->timezone('Asia/Manila')->format('M j, g:i A') }}{{ $t->due_at && $t->resolved_at && $t->resolved_at->gt($t->due_at) ? ' (late)' : '' }}</span>
@elseif (! $t->due_at)
    <span class="caption-4 text-slate-500">No deadline</span>
@elseif ($t->due_at->isPast())
    <span class="caption-3 rounded-full bg-red-100 px-2 py-0.5 text-red-800">Late by {{ $t->due_at->diffForHumans(null, true) }}</span>
@else
    <span class="caption-4 {{ $t->due_at->lte(now()->addHours(6)) ? 'font-semibold text-amber-700' : 'text-slate-600' }}">Due in {{ $t->due_at->diffForHumans(null, true) }}</span>
@endif
