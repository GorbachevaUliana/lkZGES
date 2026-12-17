<?php

namespace App\Services;

use App\DTO\CodeDestination;
use App\Exceptions\SmsDeliveryFailed;
use App\Services\Sms\PhoneNumber;
use App\Services\Sms\SmsSender;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Доставка одноразовых кодов: выбирает канал и отправляет.
 *
 * Правила:
 *  - СМС — только если включено в настройках и номер подходит;
 *  - иначе письмо, если есть email;
 *  - если СМС не ушла, а email есть — отправляем письмом, а не бросаем клиента без кода.
 */
class CodeDelivery
{
    public function __construct(
        private SmsSender $sms,
    ) {}

    /**
     * Куда отправлять код. null — отправлять некуда.
     */
    public function choose(?string $phone, ?string $email): ?CodeDestination
    {
        if (config('sms.enabled')) {
            $normalized = PhoneNumber::normalize($phone);

            if ($normalized !== null) {
                return new CodeDestination(CodeDestination::SMS, $normalized);
            }
        }

        if ($email) {
            return new CodeDestination(CodeDestination::EMAIL, $email);
        }

        return null;
    }

    /**
     * Отправить код. Возвращает, куда он ушёл НА САМОМ ДЕЛЕ
     * (при сбое СМС это уже письмо).
     *
     * @throws SmsDeliveryFailed  СМС не ушла, а запасного email нет
     */
    public function deliver(
        CodeDestination $to,
        string $smsText,
        Mailable $mail,
        ?string $fallbackEmail,
    ): CodeDestination {
        if ($to->isSms()) {
            try {
                $this->sms->send($to->address, $smsText);

                return $to;
            } catch (SmsDeliveryFailed $e) {
                Log::error('СМС с кодом не отправлена: ' . $e->getMessage());

                if (! $fallbackEmail) {
                    throw $e;
                }

                $to = new CodeDestination(CodeDestination::EMAIL, $fallbackEmail);
            }
        }

        Mail::to($to->address)->send($mail);

        return $to;
    }
}
