{{-- Phase 32.3: dispatch numbers by town and by hour of the day. --}}
@php
    $secs = fn ($s) => $s === null ? '—' : ($s < 90 ? $s.' s' : round($s / 60, 1).' min');
    $pct = fn ($r) => $r['requests'] ? $r['no_driver_rate'].'%' : '—';
@endphp
<section class="card mb-6 overflow-hidden" id="dispatch">
    <div class="p-6">
        <h2 class="heading-6 text-ink">Dispatch, last {{ $dispatchDays }} days</h2>
        <p class="caption-5 text-muted">
            {{ number_format($dispatchTotals['requests']) }} rides asked for ·
            {{ number_format($dispatchTotals['no_driver']) }} found no driver ({{ $dispatchTotals['no_driver_rate'] }}%) ·
            {{ number_format($dispatchTotals['timed_out']) }} of {{ number_format($dispatchTotals['offers']) }} offers timed out.
            "No driver" counts rides refused because nobody was waiting, and rides nobody accepted.
        </p>
    </div>
    @if ($dispatchByTown->isEmpty())
        <x-empty-state icon="ph-steering-wheel" title="No rides in this period" />
    @else
        <div class="grid gap-6 border-t border-line-soft lg:grid-cols-2">
            <div class="overflow-x-auto">
                <table class="w-full text-left">
                    <caption class="caption-4 px-6 pt-4 text-left text-muted">By town</caption>
                    <thead class="caption-4 text-muted"><tr>
                        <th class="px-6 py-2">Town</th><th class="px-3 py-2 text-right">Rides</th><th class="px-3 py-2 text-right">No driver</th>
                        <th class="px-3 py-2 text-right">First offer</th><th class="px-3 py-2 text-right">Accepted in</th><th class="px-6 py-2 text-right">Timed out</th>
                    </tr></thead>
                    <tbody class="body-6 divide-y divide-line-soft text-ink">
                        @foreach ($dispatchByTown as $r)
                            <tr>
                                <td class="px-6 py-2"><a class="underline" href="{{ route('admin.health.index', ['town' => $r['key']]) }}#dispatch">{{ $r['key'] }}</a></td>
                                <td class="px-3 py-2 text-right">{{ number_format($r['requests']) }}</td>
                                <td class="px-3 py-2 text-right {{ $r['no_driver_rate'] >= 10 ? 'text-brand-crimson' : '' }}">{{ number_format($r['no_driver']) }} <span class="text-muted">({{ $pct($r) }})</span></td>
                                <td class="px-3 py-2 text-right">{{ $secs($r['first_offer_s']) }}</td>
                                <td class="px-3 py-2 text-right">{{ $secs($r['accept_s']) }}</td>
                                <td class="px-6 py-2 text-right">{{ number_format($r['timed_out']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="overflow-x-auto">
                <form method="GET" action="{{ route('admin.health.index') }}#dispatch" class="flex items-center gap-2 px-6 pt-3">
                    <label for="dispatch-town" class="caption-4 text-muted">By hour of the day in</label>
                    <select id="dispatch-town" name="town" class="input w-48" data-autosubmit>
                        <option value="">every town</option>
                        @foreach ($dispatchTowns as $t)
                            <option value="{{ $t }}" @selected($dispatchTown === $t)>{{ $t }}</option>
                        @endforeach
                    </select>
                    <noscript><button class="btn-ghost">Show</button></noscript>
                </form>
                <table class="w-full text-left">
                    <thead class="caption-4 text-muted"><tr>
                        <th class="px-6 py-2">Hour</th><th class="px-3 py-2 text-right">Rides</th><th class="px-3 py-2 text-right">No driver</th>
                        <th class="px-3 py-2 text-right">Accepted in</th><th class="px-6 py-2 text-right">Timed out</th>
                    </tr></thead>
                    <tbody class="body-6 divide-y divide-line-soft text-ink">
                        @forelse ($dispatchByHour as $r)
                            <tr>
                                <td class="px-6 py-2">{{ \Illuminate\Support\Carbon::today()->setHour($r['key'])->format('g A') }}</td>
                                <td class="px-3 py-2 text-right">{{ number_format($r['requests']) }}</td>
                                <td class="px-3 py-2 text-right {{ $r['no_driver_rate'] >= 10 ? 'text-brand-crimson' : '' }}">{{ number_format($r['no_driver']) }} <span class="text-muted">({{ $pct($r) }})</span></td>
                                <td class="px-3 py-2 text-right">{{ $secs($r['accept_s']) }}</td>
                                <td class="px-6 py-2 text-right">{{ number_format($r['timed_out']) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-6 py-4 text-muted">No rides in {{ $dispatchTown }} in this period.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</section>
