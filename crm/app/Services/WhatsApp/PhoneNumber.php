<?php

namespace App\Services\WhatsApp;

/**
 * Phone numbers the way WhatsApp takes them: country code and number, digits only.
 */
final class PhoneNumber
{
    private const COLOMBIA = '57';

    public static function digits(?string $phone): ?string
    {
        $phone = trim((string) $phone);
        $digits = preg_replace('/\D/', '', $phone);
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        } elseif (! str_starts_with($phone, '+') && strlen($digits) === 10 && $digits[0] === '3') {
            // A Colombian mobile typed without its country code.
            $digits = self::COLOMBIA.$digits;
        }

        return strlen($digits) >= 10 && strlen($digits) <= 15 ? $digits : null;
    }
}
