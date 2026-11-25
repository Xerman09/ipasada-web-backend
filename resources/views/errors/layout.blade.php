<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>@yield('title') · iTrike</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <link href="https://fonts.googleapis.com/css2?family=Geist:wght@400;500;600&family=Geist+Mono:wght@600&display=swap" rel="stylesheet">
    <script src="https://unpkg.com/@phosphor-icons/web@2.1.1"></script>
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
            <a href="javascript:history.back()" class="btn-ghost">Go back</a>
        </div>
    </main>
</body>
</html>
