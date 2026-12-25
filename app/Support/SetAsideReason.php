<?php

namespace App\Support;

/** Why money in is not payment for an invoice. */
enum SetAsideReason: string
{
    case Transfer = 'transfer';
    case Refund = 'refund';
    case Interest = 'interest';
    case Deposit = 'deposit';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Transfer => 'Transfer between own accounts',
            self::Refund => 'Refund from a supplier',
            self::Interest => 'Interest or dividend',
            self::Deposit => 'Deposit or advance',
            self::Other => 'Other',
        };
    }
}
