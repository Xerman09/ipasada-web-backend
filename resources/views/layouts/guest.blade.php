<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @stack('meta')
    <title>@yield('title', 'iTrike')</title>
    <meta name="description" content="@yield('description', 'iTrike tricycle ride hailing and TODA dispatch.')">
    <meta property="og:title" content="@yield('title', 'iTrike')">
    <meta property="og:description" content="@yield('description', 'iTrike tricycle ride hailing and TODA dispatch.')">
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="h-full bg-brand-canvas font-sans text-slate-900 antialiased">
    <a href="#main" class="sr-only focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-50 btn-primary">Skip to content</a>
    @hasSection('no_site_nav')
    @else
        @include('partials.site-nav')
    @endif
    <main id="main" class="min-h-full">
        @yield('content')
    </main>
</body>
</html>
