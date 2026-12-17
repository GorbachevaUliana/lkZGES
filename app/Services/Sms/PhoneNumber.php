<?php

namespace App\Services\Sms;

/**
 * Приведение телефона к виду, который принимают СМС-провайдеры.
 */
class PhoneNumber
{
    /**
     * Российский мобильный номер в виде +7XXXXXXXXXX или null.
     *
     * Принимает любую запись: «8 (900) 000-00-00», «+7 900 000 00 00»,
     * «9000000000». Городские номера (не начинающиеся с 9 после +7)
     * отклоняются: СМС на них не придёт.
     */
    public static function normalize(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $raw);

        if (strlen($digits) === 11 && ($digits[0] === '8' || $digits[0] === '7')) {
            $digits = substr($digits, 1);
        }

        if (strlen($digits) !== 10 || $digits[0] !== '9') {
            return null;
        }

        return '+7' . $digits;
    }
}
