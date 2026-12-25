<?php

namespace App\Support;

enum Role: string
{
    case Staff = 'staff';
    case Supervisor = 'supervisor';
    case Admin = 'admin';

    public function label(): string
    {
        return match ($this) {
            self::Staff => 'Staff',
            self::Supervisor => 'Supervisor',
            self::Admin => 'Admin',
        };
    }

    /** Approves other people's large payments, undoes them, and sets them aside. */
    public function canApprove(): bool
    {
        return $this !== self::Staff;
    }
}
