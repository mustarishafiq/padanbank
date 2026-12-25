<?php

namespace App\Support;

enum Role: string
{
    case Staff = 'staff';
    case Supervisor = 'penyelia';
    case Admin = 'admin';

    public function label(): string
    {
        return match ($this) {
            self::Staff => 'Staff',
            self::Supervisor => 'Penyelia',
            self::Admin => 'Admin',
        };
    }

    /** Meluluskan bayaran besar orang lain, membatalkannya, dan mengasingkannya. */
    public function canApprove(): bool
    {
        return $this !== self::Staff;
    }
}
