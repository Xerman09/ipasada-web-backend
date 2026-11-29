{{-- Header for the public TODA application pages. --}}
<header class="border-b border-slate-200 bg-white">
    <div class="mx-auto flex max-w-6xl items-center justify-between gap-4 px-4 py-4 sm:px-6">
        <a href="{{ route('toda-application.create') }}" class="flex items-center gap-3">
            <span class="flex size-9 items-center justify-center rounded-xl bg-brand-amber text-brand-navy">
                <i class="ph-bold ph-moped text-xl" aria-hidden="true"></i>
            </span>
            <span class="title-3 text-brand-navy">iPasada <span class="text-slate-400">for TODAs</span></span>
        </a>
        <nav class="flex items-center gap-1">
            <a href="{{ route('toda-application.status') }}" class="btn-ghost">Check status</a>
            <a href="{{ route('login') }}" class="btn-ghost">Portal sign in</a>
        </nav>
    </div>
</header>
