<?php

namespace Tests\Unit;

use App\DTO\CodeDestination;
use App\Services\Sms\PhoneNumber;
use PHPUnit\Framework\TestCase;

class PhoneNumberTest extends TestCase
{
    public function test_different_notations_give_one_format(): void
    {
        foreach ([
            '89001234567',
            '8 (900) 123-45-67',
            '+7 900 123 45 67',
            '+7(900)123-45-67',
            '79001234567',
            '9001234567',
        ] as $raw) {
            $this->assertSame('+79001234567', PhoneNumber::normalize($raw), $raw);
        }
    }

    public function test_unsuitable_numbers_are_rejected(): void
    {
        foreach ([
            null,
            '',
            '123',
            '88001234567',      // городской/служебный: не 9 после кода страны
            '83952123456',      // городской Иркутск
            '+380501234567',    // не российский
            '9001234567 доб 5', // лишние цифры
            'не указан',
        ] as $raw) {
            $this->assertNull(PhoneNumber::normalize($raw), (string) $raw);
        }
    }

    public function test_destination_is_masked_for_display(): void
    {
        $this->assertSame(
            '+7 *** ***-**-67',
            (new CodeDestination(CodeDestination::SMS, '+79001234567'))->masked(),
        );
        $this->assertSame(
            'i***@mail.ru',
            (new CodeDestination(CodeDestination::EMAIL, 'ivan@mail.ru'))->masked(),
        );
    }
}
