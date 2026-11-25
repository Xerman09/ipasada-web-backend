<?php

namespace App\Enums;

enum UserRole: string
{
    case SUPER_ADMIN = 'SUPER_ADMIN';
    case ADMIN = 'ADMIN';
    case TODA_PRESIDENT = 'TODA_PRESIDENT';
    case DRIVER = 'DRIVER';
    case PASSENGER = 'PASSENGER';
}
