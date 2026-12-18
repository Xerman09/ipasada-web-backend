@props(['status'])
@php
    $map = [
        // verification
        'DRAFT' => 'tone-slate', 'SUBMITTED' => 'tone-sky',
        'ENDORSED_BY_TODA' => 'tone-amber', 'APPROVED' => 'tone-emerald',
        'REJECTED' => 'tone-red', 'SUSPENDED' => 'tone-red', 'EXPIRED' => 'tone-red',
        // queue
        'WAITING' => 'tone-emerald', 'OFFERED' => 'tone-amber',
        'ON_TRIP' => 'tone-sky', 'OFFLINE' => 'tone-slate',
        // sos
        'TRIGGERED' => 'bg-brand-crimson text-white', 'RESPONDED' => 'tone-amber',
        'RESOLVED' => 'tone-emerald', 'FALSE_ALARM' => 'tone-slate',
        // trip types / roles
        'IRIDE' => 'bg-brand-amber text-brand-navy', 'WERIDE' => 'bg-brand-sky text-white', 'WERIDE_SHARED' => 'bg-brand-sky text-white', 'PABILI' => 'tone-emerald', 'PADALA' => 'tone-emerald',
        'SUPER_ADMIN' => 'bg-brand-navy text-white dark:bg-slate-100 dark:text-brand-navy', 'ADMIN' => 'bg-brand-slate text-white dark:bg-slate-300 dark:text-brand-navy',
        'TODA_PRESIDENT' => 'tone-amber', 'TODA_DISPATCHER' => 'tone-amber', 'DRIVER' => 'tone-emerald',
        'PASSENGER' => 'tone-sky', 'LGU' => 'tone-violet',
        // applications
        'PENDING' => 'tone-amber',
        // bookings
        'COMPLETED' => 'tone-emerald', 'CANCELLED' => 'tone-slate',
        'NO_SHOW' => 'tone-red', 'BOARDED' => 'tone-sky', 'ACCEPTED' => 'tone-sky',
        // support tickets
        'OPEN' => 'tone-amber', 'IN_PROGRESS' => 'tone-sky',
        'ACTIVE' => 'tone-emerald', 'INACTIVE' => 'tone-slate',
    ];
    $labels = ['IRIDE' => 'iRide', 'WERIDE' => 'weRide', 'WERIDE_SHARED' => 'weRide shared', 'NO_SHOW' => 'Missed pickup', 'ENDORSED_BY_TODA' => 'Endorsed by TODA', 'FALSE_ALARM' => 'False alarm', 'TODA_PRESIDENT' => 'TODA president', 'TODA_DISPATCHER' => 'TODA dispatcher', 'SUPER_ADMIN' => 'Super admin', 'ON_TRIP' => 'On trip', 'LGU' => 'LGU'];
    $label = $labels[$status] ?? ucfirst(strtolower(str_replace('_', ' ', $status)));
@endphp
<span {{ $attributes->merge(['class' => 'caption-3 inline-flex items-center rounded-full px-2 py-0.5 whitespace-nowrap '.($map[$status] ?? 'tone-slate')]) }}>{{ $label }}</span>
