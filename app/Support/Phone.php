<?php

namespace App\Support;

final class Phone
{
    /** Digits with the country code, as WhatsApp links need them. 012-345 6789 is taken as Malaysian. Null when it is no phone number. */
    public static function parse(string $text): ?string
    {
        $text = preg_replace('/[\s().-]+/', '', $text);
        $digits = match (true) {
            str_starts_with($text, '+') => substr($text, 1),
            str_starts_with($text, '00') => substr($text, 2),
            str_starts_with($text, '0') => '6'.$text,
            str_starts_with($text, '60') => $text,
            default => '',
        };

        // Malaysian numbers have 8 to 10 digits after 60, and never start with 0 there.
        return preg_match('/^(60[1-9]\d{7,9}|(?!60)[1-9]\d{7,14})$/D', $digits) ? $digits : null;
    }
}
