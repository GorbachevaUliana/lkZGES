<?php

namespace App\Services\Signature;

use App\DTO\Contract\SignatureVerificationResult;
use App\Exceptions\SignatureVerificationUnavailable;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

/**
 * Проверка открепленной подписи через cryptcp (КриптоПро CSP).
 *
 * Утилита windows-овая и на сервере разработки обычно отсутствует —
 * поэтому класс нигде не создаётся напрямую, а подставляется через
 * интерфейс SignatureVerifier. Тесты используют подставной проверяльщик
 * и от наличия КриптоПро не зависят.
 */
class CryptoProSignatureVerifier implements SignatureVerifier
{
    /** cryptcp вернул 0 — подпись проверена и верна. */
    private const EXIT_OK = 0;

    public function __construct(
        private string $cryptcpPath,
        private int $timeoutSeconds = 30,
    ) {}

    public function verify(string $documentPath, string $signaturePath): SignatureVerificationResult
    {
        foreach ([$documentPath, $signaturePath] as $path) {
            if (! is_readable($path)) {
                throw new SignatureVerificationUnavailable(
                    "Файл недоступен для проверки подписи: {$path}"
                );
            }
        }

        $result = Process::timeout($this->timeoutSeconds)->run([
            $this->cryptcpPath,
            '-verify',
            '-detached',
            '-verall',
            '-f', $signaturePath,
            $documentPath,
        ]);

        return $this->interpret(
            $result->exitCode(),
            $result->output() . "\n" . $result->errorOutput(),
        );
    }

    /**
     * Перевод результата утилиты в вердикт.
     *
     * ВНИМАНИЕ: пока сюда заложено только то, что известно наверняка —
     * код 0 означает успех. Все прочие коды трактуются как «проверить
     * не удалось», то есть подписание отклоняется.
     *
     * Это безопасно, но неточно: неверная подпись сейчас тоже попадёт
     * в эту ветку, и пользователь увидит «сервис недоступен» вместо
     * «подпись не прошла проверку». Договор в обоих случаях не
     * подписывается, так что поведение верное, а вот сообщение — нет.
     *
     * Уточнить ПЕРЕД запуском в работу: прогнать cryptcp на заведомо
     * битой подписи, посмотреть код возврата и вынести его в отдельную
     * ветку, возвращающую SignatureVerificationResult::invalid().
     * Авторитетной таблицы кодов в документации найти не удалось,
     * поэтому выдумывать их здесь я не стала.
     */
    private function interpret(?int $exitCode, string $output): SignatureVerificationResult
    {
        if ($exitCode === self::EXIT_OK) {
            return $this->parseCertificate($output);
        }

        Log::warning('Проверка подписи не выполнена', [
            'exit_code' => $exitCode,
            'output'    => mb_substr($output, 0, 2000),
        ]);

        throw new SignatureVerificationUnavailable(
            "Проверка подписи завершилась с кодом {$exitCode}"
        );
    }

    /**
     * Данные сертификата из вывода cryptcp.
     *
     * Разбор нестрогий намеренно: если формат вывода окажется другим,
     * поля останутся пустыми, но сама подпись при этом уже проверена и
     * признана верной. Пустая графа в протоколе — неприятно, отказ в
     * подписании из-за несовпавшего шаблона вывода — хуже.
     *
     * Уточнить по живому выводу вместе с interpret().
     */
    private function parseCertificate(string $output): SignatureVerificationResult
    {
        return new SignatureVerificationResult(
            isValid: true,
            certificateSubject:   $this->match('/Subject\s*:\s*(.+)/ui', $output),
            certificateSerial:    $this->match('/Serial\s*:\s*(.+)/ui', $output),
            certificateInn:       $this->match('/ИНН\s*=\s*(\d{10,12})/ui', $output),
            certificateValidFrom: $this->matchDate('/Valid\s*from\s*:\s*(.+)/ui', $output),
            certificateValidTo:   $this->matchDate('/Valid\s*to\s*:\s*(.+)/ui', $output),
        );
    }

    private function match(string $pattern, string $output): ?string
    {
        if (preg_match($pattern, $output, $m) === 1) {
            $value = trim($m[1]);

            return $value !== '' ? $value : null;
        }

        return null;
    }

    private function matchDate(string $pattern, string $output): ?Carbon
    {
        $raw = $this->match($pattern, $output);

        if ($raw === null) {
            return null;
        }

        try {
            return Carbon::parse($raw);
        } catch (\Throwable) {
            return null;
        }
    }
}