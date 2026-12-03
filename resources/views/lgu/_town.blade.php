{{-- Phase 25: admins pick which town to view; an LGU account always sees its own. --}}
@if (auth()->user()->isAdmin() && $towns->count() > 1)
    <form method="GET" class="flex items-center gap-2">
        @foreach (request()->except(['town', 'page']) as $k => $v)
            @if (is_string($v))<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endif
        @endforeach
        <label for="town" class="caption-4 text-slate-500">Town</label>
        <select id="town" name="town" class="input py-2" onchange="this.form.submit()">
            @foreach ($towns as $t)<option value="{{ $t }}" @selected($t === $currentTown)>{{ $t }}</option>@endforeach
        </select>
    </form>
@endif
