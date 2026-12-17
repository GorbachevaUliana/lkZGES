<?php

namespace App\Services\Signature;

use App\DTO\Contract\SignatureVerificationResult;
use App\Exceptions\SignatureVerificationUnavailable;
use App\Models\Contract;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Общие правила приёма подписи под договором — и клиента, и организации.
 *
 * Подпись принимается, только если проверка состоялась, подпись верна
 * и сертификат действует. Во всех остальных случаях — отказ.
 *
 * ИНН из сертификата с ИНН подписанта НЕ сверяется: подписать может
 * представитель по доверенности, и несовпадение тогда законно.
 */
class SignatureCheck
{
    public function __construct(
        private SignatureVerifier $verifier,
    ) {}

    /**
     * @param  string  $errorKey  поле формы, под которым показать ошибку
     *
     * @throws ValidationException
     */
    public function check(Contract $contract, UploadedFile $signatureFile, string $errorKey): SignatureVerificationResult
    {
        try {
            $result = $this->verifier->verify(
                Storage::disk('local')->path($contract->file_path),
                (string) $signatureFile->getRealPath(),
            );
        } catch (SignatureVerificationUnavailable $e) {
            Log::error('Проверка подписи не выполнена: ' . $e->getMessage(), [
                'contract_id' => $contract->id,
            ]);

            throw ValidationException::withMessages([
                $errorKey => 'Сейчас не удаётся проверить подпись. Попробуйте позже или обратитесь в службу поддержки.',
            ]);
        }

        if (! $result->isValid) {
            Log::warning('Подпись не прошла проверку', ['contract_id' => $contract->id]);

            throw ValidationException::withMessages([
                $errorKey => 'Подпись не прошла проверку. Убедитесь, что подписан именно этот файл договора.',
            ]);
        }

        $notYetValid = $result->certificateValidFrom !== null && now()->lt($result->certificateValidFrom);
        $expired     = $result->certificateValidTo !== null && now()->gt($result->certificateValidTo);

        if ($notYetValid || $expired) {
            Log::warning('Сертификат подписи недействителен по сроку', ['contract_id' => $contract->id]);

            throw ValidationException::withMessages([
                $errorKey => 'Срок действия сертификата электронной подписи истёк или ещё не наступил.',
            ]);
        }

        return $result;
    }
}