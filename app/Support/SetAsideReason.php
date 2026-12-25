<?php

namespace App\Support;

/** Sebab duit masuk bukan bayaran invois. */
enum SetAsideReason: string
{
    case Transfer = 'pindahan';
    case Refund = 'pulangan';
    case Interest = 'faedah';
    case Deposit = 'deposit';
    case Other = 'lain';

    public function label(): string
    {
        return match ($this) {
            self::Transfer => 'Pindahan antara akaun sendiri',
            self::Refund => 'Pulangan duit daripada pembekal',
            self::Interest => 'Faedah atau dividen',
            self::Deposit => 'Deposit atau pendahuluan',
            self::Other => 'Lain-lain',
        };
    }
}
