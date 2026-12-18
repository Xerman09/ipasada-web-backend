<?php

namespace App\Enums;

enum UserRole: string
{
    case SUPER_ADMIN = 'SUPER_ADMIN';
    case ADMIN = 'ADMIN';
    case TODA_PRESIDENT = 'TODA_PRESIDENT';
    case DRIVER = 'DRIVER';
    case PASSENGER = 'PASSENGER';
    /** Phase 25: a town official who reads every TODA in one municipality and changes nothing. */
    case LGU = 'LGU';
    /** Phase 39.3: terminal staff of one TODA who only book rides for walk-ins and callers. */
    case TODA_DISPATCHER = 'TODA_DISPATCHER';
}
