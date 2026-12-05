{{-- Phase 26: every step of a request. Staff see the internal ones too (reminders, notes). --}}
<section class="card mt-6 p-6">
    <h2 class="heading-6 text-ink">Steps</h2>
    <p class="caption-5 text-muted">The passenger sees the steps without a lock in the app.</p>
    <ol class="mt-4 space-y-3 border-l-2 border-line-soft pl-4">
        @foreach ($ticket->events as $e)
            <li>
                <p class="body-5 text-ink">
                    {{ \App\Models\SupportTicket::STEP_LABELS[$e->kind] ?? $e->kind }}
                    @unless ($e->is_public)<i class="ph ph-lock-simple text-faint" aria-label="Staff only"></i>@endunless
                </p>
                <p class="caption-5 text-muted">{{ $e->created_at->timezone('Asia/Manila')->format('M j, Y g:i A') }} · {{ ['PASSENGER' => 'Passenger', 'DRIVER' => 'Driver', 'TODA' => 'TODA', 'IPASADA' => 'iPasada', 'SYSTEM' => 'Automatic'][$e->actor_role] ?? $e->actor_role }}{{ ($showActor ?? false) && $e->actor ? ' · '.$e->actor->full_name : '' }}</p>
                @if ($e->note)<p class="body-6 text-ink-2">{{ $e->note }}</p>@endif
            </li>
        @endforeach
    </ol>
    @if ($ticket->rating)
        <p class="body-6 mt-4 rounded-xl bg-amber-50 dark:bg-amber-400/10 p-3 text-ink">Passenger rated how it was handled <span class="font-semibold">{{ $ticket->rating }} of 5</span>{{ $ticket->rating_comment ? ': “'.$ticket->rating_comment.'”' : '.' }}</p>
    @endif
</section>
