<?php

namespace App\Enums;

/** The three roles of Kasir Latansa (COMMON-STANDARD §4, contracts/permissions.json). */
enum Role: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Cashier = 'cashier';

    public function label(): string
    {
        return match ($this) {
            self::Owner => 'Owner',
            self::Admin => 'Admin Operasional',
            self::Cashier => 'Kasir',
        };
    }
}
