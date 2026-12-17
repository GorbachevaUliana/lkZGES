<?php

namespace Tests\Support;

use App\Exceptions\SmsDeliveryFailed;
use App\Services\Sms\SmsSender;

/**
 * Подставной отправитель СМС: запоминает сообщения или имитирует сбой.
 */
class FakeSmsSender implements SmsSender
{
    /** @var array<int, array{phone: string, text: string}> */
    public array $sent = [];

    public function __construct(private bool $fails = false) {}

    public static function failing(): self
    {
        return new self(fails: true);
    }

    public function send(string $phone, string $text): void
    {
        if ($this->fails) {
            throw new SmsDeliveryFailed('Тестовый сбой провайдера');
        }

        $this->sent[] = ['phone' => $phone, 'text' => $text];
    }
}
