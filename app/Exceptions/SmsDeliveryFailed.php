<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * СМС отправить не удалось: провайдер недоступен, отказал или
 * не ответил вовремя. Драйверы бросают её вместо любых своих ошибок,
 * чтобы остальной код не зависел от того, какой провайдер подключён.
 */
class SmsDeliveryFailed extends RuntimeException
{
}
