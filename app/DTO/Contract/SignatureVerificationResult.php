<?php

namespace App\DTO\Contract;

use Carbon\Carbon;

/**
 * Результат криптографической проверки открепленной подписи.
 *
 * Объект создаётся только тогда, когда проверка СОСТОЯЛАСЬ — неважно,
 * с каким вердиктом. Если выполнить её не удалось (нет криптопровайдера,
 * утилита не найдена, таймаут), бросается SignatureVerificationUnavailable,
 * а не результат с isValid = false.
 *
 * Это намеренно разные ситуации: «подпись неверна» и «мы не смогли
 * проверить» требуют разных сообщений пользователю, хотя подписать
 * договор не дают обе.
 */
readonly class SignatureVerificationResult
{
    public function __construct(
        public bool $isValid,
        public ?string $certificateSubject = null,
        public ?string $certificateSerial = null,
        public ?string $certificateInn = null,
        public ?Carbon $certificateValidFrom = null,
        public ?Carbon $certificateValidTo = null,
    ) {}

    public static function invalid(): self
    {
        return new self(isValid: false);
    }
}