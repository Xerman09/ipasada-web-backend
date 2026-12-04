{{-- Phase 26: every step of a request. Staff see the internal ones too (reminders, notes). --}}
<section class="card mt-6 p-6">
    <h2 class="heading-6 text-brand-navy">Steps</h2>
    <p class="caption-5 text-slate-500">The passenger sees the steps without a lock in the app.</p>
    <ol class="mt-4 space-y-3 border-l-2 border-slate-100 pl-4">
        @foreach ($ticket->events as $e)
            <li>
                <p class="body-5 text-brand-navy">
                    {{ \App\Models\SupportTicket::STEP_LABELS[$e->kind] ?? $e->kind }}
                    @unless ($e->is_public)<i class="ph ph-lock-simple text-slate-400" aria-label="Staff only"></i>@endunless
                </p>
                <p class="caption-5 text-slate-500">{{ $e->created_at->timezone('Asia/Manila')->format('M j, Y g:i A') }} · {{ ['PASSENGER' => 'Passenger', 'DRIVER' => 'Driver', 'TODA' => 'TODA', 'IPASADA' => 'iPasada', 'SYSTEM' => 'Automatic'][$e->actor_role] ?? $e->actor_role }}{{ ($showActor ?? false) && $e->actor ? ' · '.$e->actor->full_name : '' }}</p>
                @if ($e->note)<p class="body-6 text-slate-700">{{ $e->note }}</p>@endif
            </li>
        @endforeach
    </ol>
    @if ($ticket->rating)
        <p class="body-6 mt-4 rounded-xl bg-amber-50 p-3 text-brand-navy">Passenger rated how it was handled <span class="font-semibold">{{ $ticket->rating }} of 5</span>{{ $ticket->rating_comment ? ': “'.$ticket->rating_comment.'”' : '.' }}</p>
    @endif
</section>
