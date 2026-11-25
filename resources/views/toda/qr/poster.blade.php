<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $qr->landmark_name }} · QR poster</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <link href="https://fonts.googleapis.com/css2?family=Geist:wght@400;500;600;700&display=swap" rel="stylesheet">
    @vite(['resources/css/app.css'])
    <style>@page { size: A4; margin: 16mm; } @media print { .no-print { display: none; } body { background: #fff; } }</style>
</head>
<body class="bg-brand-canvas font-sans">
    <div class="no-print flex justify-center gap-2 p-4">
        <button onclick="window.print()" class="btn-primary">Print poster</button>
        <a href="{{ route('toda.qr.index') }}" class="btn-ghost">Back to QR codes</a>
    </div>
    <main class="mx-auto flex max-w-[680px] flex-col items-center rounded-3xl bg-white p-12 text-center">
        <p class="caption-3 uppercase tracking-widest text-slate-500">{{ $qr->toda->name }} · {{ $qr->toda->code }}</p>
        <h1 class="heading-3 mt-4 text-brand-navy">{{ $qr->landmark_name }}</h1>
        <p class="body-3 mt-2 text-slate-600">
            {{ $qr->qr_type === 'TERMINAL_CHECKIN' ? 'Drivers: scan to check in to the terminal queue' : 'Scan with the iTrike app to book a tricycle here' }}
        </p>
        <div class="mt-8 rounded-2xl bg-white p-4 ring-4 ring-brand-amber">{!! $svg !!}</div>
        @if ($qr->fixed_fare)
            <p class="heading-5 mt-8 text-brand-navy">Fixed fare ₱{{ number_format($qr->fixed_fare, 2) }}</p>
        @endif
        <p class="caption-5 mt-8 font-mono text-slate-400">{{ substr($qr->qr_hash, 0, 12) }}</p>
        <p class="caption-5 mt-2 text-slate-500">iTrike · Seniors, PWDs and students get 20% off</p>
    </main>
</body>
</html>
