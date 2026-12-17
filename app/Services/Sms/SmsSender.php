<?php

namespace App\Services\Sms;

use App\Exceptions\SmsDeliveryFailed;

/**
 * Отправка одного СМС. Всё, что знает о конкретном провайдере,
 * живёт в реализации этого интерфейса; остальной проект видит только его.
 */
interface SmsSender
{
    /**
     * @param  string  $phone  номер в виде +7XXXXXXXXXX
     *
     * @throws SmsDeliveryFailed
     */
    public function send(string $phone, string $text): void;
}
