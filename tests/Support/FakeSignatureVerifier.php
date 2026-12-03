<?php

namespace Tests\Support;

use App\DTO\Contract\SignatureVerificationResult;
use App\Exceptions\SignatureVerificationUnavailable;
use App\Services\Signature\SignatureVerifier;
use Carbon\Carbon;

/**
 * Подставной проверяльщик подписи для тестов.
 *
 * Настоящий ходит в cryptcp, которого на машине разработчика нет.
 * Позволяет задать исход проверки и при необходимости подменить
 * данные сертификата (ИНН, срок действия) для сценариев отклонения.
 */
class FakeSignatureVerifier implements SignatureVerifier
{
    public function __construct(
        private bool $valid,
        private bool $available,
        private ?string $certificateSubject = 'CN=Иванов Иван Иванович, O=ООО «Ромашка»',
        private ?string $certificateSerial = '1A2B3C4D5E6F',
        private ?string $certificateInn = '220112345678',
        private ?Carbon $certificateValidFrom = null,
        private ?Carbon $certificateValidTo = null,
    ) {}

    public static function valid(
        ?string $certificateInn = '220112345678',
        ?Carbon $certificateValidFrom = null,
        ?Carbon $certificateValidTo = null,
    ): self {
        return new self(
            valid: true,
            available: true,
            certificateInn: $certificateInn,
            certificateValidFrom: $certificateValidFrom ?? Carbon::parse('2026-01-01 00:00:00'),
            certificateValidTo: $certificateValidTo ?? Carbon::parse('2027-01-01 00:00:00'),
        );
    }

    public static function invalid(): self
    {
        return new self(
            valid: false,
            available: true,
            certificateSubject: null,
            certificateSerial: null,
            certificateInn: null,
            certificateValidFrom: null,
            certificateValidTo: null,
        );
    }

    public static function unavailable(): self
    {
        return new self(
            valid: false,
            available: false,
            certificateSubject: null,
            certificateSerial: null,
            certificateInn: null,
            certificateValidFrom: null,
            certificateValidTo: null,
        );
    }

    public function verify(string $documentPath, string $signaturePath): SignatureVerificationResult
    {
        if (! $this->available) {
            throw new SignatureVerificationUnavailable('Подставной проверяльщик: проверка недоступна');
        }

        if (! $this->valid) {
            return SignatureVerificationResult::invalid();
        }

        return new SignatureVerificationResult(
            isValid: true,
            certificateSubject: $this->certificateSubject,
            certificateSerial: $this->certificateSerial,
            certificateInn: $this->certificateInn,
            certificateValidFrom: $this->certificateValidFrom,
            certificateValidTo: $this->certificateValidTo,
        );
    }
}