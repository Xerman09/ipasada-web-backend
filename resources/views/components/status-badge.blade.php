@props(['status'])
@php
    $map = [
        // verification
        'DRAFT' => 'bg-slate-100 text-slate-700', 'SUBMITTED' => 'bg-sky-100 text-sky-800',
        'ENDORSED_BY_TODA' => 'bg-amber-100 text-amber-800', 'APPROVED' => 'bg-emerald-100 text-emerald-800',
        'REJECTED' => 'bg-red-100 text-red-800', 'SUSPENDED' => 'bg-red-100 text-red-800', 'EXPIRED' => 'bg-red-100 text-red-800',
        // queue
        'WAITING' => 'bg-emerald-100 text-emerald-800', 'OFFERED' => 'bg-amber-100 text-amber-800',
        'ON_TRIP' => 'bg-sky-100 text-sky-800', 'OFFLINE' => 'bg-slate-100 text-slate-700',
        // sos
        'TRIGGERED' => 'bg-brand-crimson text-white', 'RESPONDED' => 'bg-amber-100 text-amber-800',
        'RESOLVED' => 'bg-emerald-100 text-emerald-800', 'FALSE_ALARM' => 'bg-slate-100 text-slate-700',
        // trip types / roles
        'IRIDE' => 'bg-brand-amber text-brand-navy', 'WERIDE' => 'bg-brand-sky text-white', 'WERIDE_SHARED' => 'bg-brand-sky text-white', 'PABILI' => 'bg-emerald-100 text-emerald-800', 'PADALA' => 'bg-emerald-100 text-emerald-800',
        'SUPER_ADMIN' => 'bg-brand-navy text-white', 'ADMIN' => 'bg-brand-slate text-white',
        'TODA_PRESIDENT' => 'bg-amber-100 text-amber-800', 'DRIVER' => 'bg-emerald-100 text-emerald-800',
        'PASSENGER' => 'bg-sky-100 text-sky-800', 'LGU' => 'bg-violet-100 text-violet-800',
        // applications
        'PENDING' => 'bg-amber-100 text-amber-800',
        // bookings
        'COMPLETED' => 'bg-emerald-100 text-emerald-800', 'CANCELLED' => 'bg-slate-100 text-slate-700',
        'NO_SHOW' => 'bg-red-100 text-red-800', 'BOARDED' => 'bg-sky-100 text-sky-800', 'ACCEPTED' => 'bg-sky-100 text-sky-800',
        // support tickets
        'OPEN' => 'bg-amber-100 text-amber-800', 'IN_PROGRESS' => 'bg-sky-100 text-sky-800',
        'ACTIVE' => 'bg-emerald-100 text-emerald-800', 'INACTIVE' => 'bg-slate-100 text-slate-700',
    ];
    $labels = ['IRIDE' => 'iRide', 'WERIDE' => 'weRide', 'WERIDE_SHARED' => 'weRide shared', 'NO_SHOW' => 'Missed pickup', 'ENDORSED_BY_TODA' => 'Endorsed by TODA', 'FALSE_ALARM' => 'False alarm', 'TODA_PRESIDENT' => 'TODA president', 'SUPER_ADMIN' => 'Super admin', 'ON_TRIP' => 'On trip', 'LGU' => 'LGU'];
    $label = $labels[$status] ?? ucfirst(strtolower(str_replace('_', ' ', $status)));
@endphp
<span {{ $attributes->merge(['class' => 'caption-3 inline-flex items-center rounded-full px-2 py-0.5 whitespace-nowrap '.($map[$status] ?? 'bg-slate-100 text-slate-700')]) }}>{{ $label }}</span>
