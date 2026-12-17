<?php

namespace App\DTO;

/**
 * Куда отправлен (или будет отправлен) код: канал и адрес.
 */
readonly class CodeDestination
{
    public const SMS   = 'sms';
    public const EMAIL = 'email';

    public function __construct(
        public string $channel,
        public string $address,
    ) {}

    public function isSms(): bool
    {
        return $this->channel === self::SMS;
    }

    /**
     * Для показа на экране. Полный адрес хранится в базе как
     * доказательство, а пользователю показываем только часть.
     *
     * +79001234567 → +7 *** ***-**-67
     * ivan@mail.ru → i***@mail.ru
     */
    public function masked(): string
    {
        return self::maskFor($this->channel, $this->address);
    }

    public static function maskFor(string $channel, string $address): string
    {
        if ($channel === self::SMS) {
            return '+7 *** ***-**-' . substr($address, -2);
        }

        [$name, $domain] = array_pad(explode('@', $address, 2), 2, '');

        return mb_substr($name, 0, 1) . '***' . ($domain ? '@' . $domain : '');
    }
}
