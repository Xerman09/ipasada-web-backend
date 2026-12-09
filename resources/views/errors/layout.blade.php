<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>@yield('title') · iTrike</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    @vite(['resources/css/app.css'])
</head>
<body class="flex h-full items-center justify-center bg-brand-canvas px-4 font-sans">
    <main class="w-full max-w-md text-center">
        <span class="mx-auto flex size-14 items-center justify-center rounded-2xl bg-brand-navy text-brand-amber">
            <i class="ph-bold @yield('icon') text-3xl" aria-hidden="true"></i>
        </span>
        <p class="caption-3 mt-6 font-mono uppercase tracking-widest text-slate-500">Error @yield('code')</p>
        <h1 class="heading-4 mt-2 text-brand-navy">@yield('heading')</h1>
        <p class="body-6 mt-2 text-slate-600">@yield('message')</p>
        <div class="mt-8 flex justify-center gap-2">
            @auth
                <a href="{{ route('dashboard') }}" class="btn-primary">Back to the portal</a>
            @else
                <a href="{{ route('login') }}" class="btn-primary">Go to sign in</a>
            @endauth
            {{-- A plain link: the security policy blocks script links. --}}
            @if (url()->previous() !== url()->current())
                <a href="{{ url()->previous() }}" class="btn-ghost">Go back</a>
            @endif
        </div>
    </main>
</body>
</html>
