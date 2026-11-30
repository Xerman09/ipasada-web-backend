{{--
    Navigation bar for the public website pages (sign in, TODA registration and its status).
    A page can leave it out with @section('no_site_nav', true), e.g. the full-screen live trip map.
--}}
@php
    $links = [
        ['toda-application.create', 'toda-application.create', 'Register your TODA', 'ph-buildings'],
        ['toda-application.status', 'toda-application.status|toda-application.lookup|toda-application.submitted', 'Check application status', 'ph-magnifying-glass'],
    ];
    $isActive = fn (string $patterns) => collect(explode('|', $patterns))->contains(fn ($p) => request()->routeIs($p));
@endphp
<header x-data="{ open: false }" class="sticky top-0 z-40 border-b border-slate-200 bg-white/90 backdrop-blur" @keydown.escape.window="open = false">
    <nav class="mx-auto flex h-16 max-w-6xl items-center justify-between gap-4 px-4 sm:px-6" aria-label="Main">
        <a href="{{ url('/') }}" class="flex items-center gap-2.5 rounded-lg focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-brand-amber">
            <span class="flex size-9 items-center justify-center rounded-xl bg-brand-amber text-brand-navy">
                <i class="ph-bold ph-moped text-xl" aria-hidden="true"></i>
            </span>
            <span class="title-3 text-brand-navy">iPasada</span>
        </a>

        {{-- Desktop links --}}
        <div class="hidden items-center gap-1 md:flex">
            @foreach ($links as [$route, $patterns, $label, $icon])
                @php $active = $isActive($patterns); @endphp
                <a href="{{ route($route) }}" @if ($active) aria-current="page" @endif
                   class="body-6 rounded-lg px-3 py-2 font-medium transition-colors {{ $active ? 'bg-brand-amber/15 text-brand-navy' : 'text-slate-600 hover:bg-slate-100 hover:text-brand-navy' }}">
                    {{ $label }}
                </a>
            @endforeach
            <span class="mx-2 h-6 w-px bg-slate-200" aria-hidden="true"></span>
            @auth
                <a href="{{ route('dashboard') }}" class="btn-primary"><i class="ph ph-squares-four" aria-hidden="true"></i> Go to portal</a>
            @else
                <a href="{{ route('login') }}" @if (request()->routeIs('login')) aria-current="page" @endif class="btn-primary">
                    <i class="ph ph-sign-in" aria-hidden="true"></i> Sign in
                </a>
            @endauth
        </div>

        {{-- Phone menu button --}}
        <button type="button" class="btn-ghost md:hidden" @click="open = !open" :aria-expanded="open.toString()" aria-controls="site-nav-menu">
            <i class="ph text-2xl" :class="open ? 'ph-x' : 'ph-list'" aria-hidden="true"></i>
            <span class="sr-only" x-text="open ? 'Close menu' : 'Open menu'">Open menu</span>
        </button>
    </nav>

    {{-- Phone menu --}}
    <div id="site-nav-menu" x-cloak x-show="open" x-collapse class="border-t border-slate-200 bg-white md:hidden">
        <div class="mx-auto flex max-w-6xl flex-col gap-1 px-4 py-3">
            @foreach ($links as [$route, $patterns, $label, $icon])
                @php $active = $isActive($patterns); @endphp
                <a href="{{ route($route) }}" @if ($active) aria-current="page" @endif
                   class="body-5 flex items-center gap-3 rounded-lg px-3 py-3 font-medium {{ $active ? 'bg-brand-amber/15 text-brand-navy' : 'text-slate-700 hover:bg-slate-100' }}">
                    <i class="ph {{ $icon }} text-xl text-slate-500" aria-hidden="true"></i> {{ $label }}
                </a>
            @endforeach
            @auth
                <a href="{{ route('dashboard') }}" class="btn-primary mt-2 justify-center"><i class="ph ph-squares-four" aria-hidden="true"></i> Go to portal</a>
            @else
                <a href="{{ route('login') }}" class="btn-primary mt-2 justify-center"><i class="ph ph-sign-in" aria-hidden="true"></i> Sign in</a>
            @endauth
        </div>
    </div>
</header>
