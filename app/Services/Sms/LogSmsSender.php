<?php

namespace App\Services\Sms;

use Illuminate\Support\Facades\Log;

/**
 * Не отправляет СМС, а пишет его в журнал. Только для разработки:
 * в журнале виден сам код, а значит, на боевом сервере драйвер
 * не должен использоваться (AppServiceProvider этого не допустит).
 */
class LogSmsSender implements SmsSender
{
    public function send(string $phone, string $text): void
    {
        Log::info('СМС (режим журнала, не отправлено)', [
            'phone' => $phone,
            'text'  => $text,
        ]);
    }
}
