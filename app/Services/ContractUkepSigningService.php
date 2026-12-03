<?php

namespace App\Services;

use App\DTO\Contract\SignatureVerificationResult;
use App\Enums\ContractStatus;
use App\Enums\SignatureMethod;
use App\Enums\SignerType;
use App\Exceptions\SignatureVerificationUnavailable;
use App\Models\Contract;
use App\Models\ContractSignature;
use App\Models\User;
use App\Services\Signature\SignatureVerifier;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class ContractUkepSigningService
{
    public function __construct(
        private ContractService $contracts,
        private ContractProtocolService $protocols,
        private SignatureVerifier $verifier,
    ) {}

    /**
     * Подписание договора клиентом — юрлицом или ИП.
     *
     * Клиент подписывает PDF своей УКЭП у себя (КриптоАРМ, Контур.Крипто,
     * Госключ) и загружает файл открепленной подписи. Подпись проверяется
     * криптографически ДО сохранения: в базу не попадает ни одна подпись,
     * которую не удалось проверить.
     */
    public function sign(
        Contract $contract,
        User $user,
        UploadedFile $signatureFile,
        ?string $ip = null,
        ?string $userAgent = null,
    ): ContractSignature {
        if ($contract->client?->user_id !== $user->id) {
            throw ValidationException::withMessages([
                'file' => 'Это не ваш договор.',
            ]);
        }

        if ($contract->status !== ContractStatus::AwaitingClient->value) {
            throw ValidationException::withMessages([
                'file' => 'Этот договор не ожидает вашей подписи.',
            ]);
        }

        if ($contract->signature_method !== SignatureMethod::Ukep->value) {
            throw ValidationException::withMessages([
                'file' => 'Этот договор подписывается кодом подтверждения, а не электронной подписью.',
            ]);
        }

        if ($contract->clientSignature()->exists()) {
            throw ValidationException::withMessages([
                'file' => 'Договор уже подписан.',
            ]);
        }

        // Подписать можно только тот файл, который клиент скачивал.
        if (! $contract->fileIsIntact()) {
            throw ValidationException::withMessages([
                'file' => 'Файл договора изменился. Обратитесь в службу поддержки.',
            ]);
        }

        // Проверка идёт до транзакции: если она не прошла, сохранять нечего.
        $verification = $this->verify($contract, $signatureFile);

        $signature = DB::transaction(function () use ($contract, $signatureFile, $verification, $ip, $userAgent) {
            $path = $signatureFile->storeAs(
                'contract_signatures',
                Str::random(40) . '.' . $signatureFile->getClientOriginalExtension(),
                'local'
            );

            $signatureHash = hash('sha256', Storage::disk('local')->get($path));

            $signature = ContractSignature::create([
                'contract_id'            => $contract->id,
                'signer'                 => SignerType::Client->value,
                'method'                 => SignatureMethod::Ukep->value,
                'signed_at'              => now(),
                'document_hash'          => $contract->file_hash,
                'signature_file_path'    => $path,
                'signature_file_hash'    => $signatureHash,
                'certificate_subject'    => $verification->certificateSubject,
                'certificate_serial'     => $verification->certificateSerial,
                'certificate_inn'        => $verification->certificateInn,
                'certificate_valid_from' => $verification->certificateValidFrom,
                'certificate_valid_to'   => $verification->certificateValidTo,
                'ip'                     => $ip,
                'user_agent'             => $userAgent,
            ]);

            $contract->update([
                'status'    => ContractStatus::Signed->value,
                'signed_at' => now(),
            ]);

            $this->contracts->activate($contract->fresh());

            return $signature;
        });

        try {
            $this->protocols->generate($contract->fresh());
        } catch (\Throwable $e) {
            Log::error('Не удалось сформировать протокол подписания: ' . $e->getMessage(), [
                'contract_id' => $contract->id,
            ]);
        }

        return $signature;
    }

    /**
     * Криптографическая проверка открепленной подписи.
     */
    private function verify(Contract $contract, UploadedFile $signatureFile): SignatureVerificationResult
    {
        $documentPath  = Storage::disk('local')->path($contract->file_path);
        $signaturePath = $signatureFile->getRealPath();

        try {
            $result = $this->verifier->verify($documentPath, (string) $signaturePath);
        } catch (SignatureVerificationUnavailable $e) {
            Log::error('Проверка подписи не выполнена: ' . $e->getMessage(), [
                'contract_id' => $contract->id,
                'user_id'     => $contract->client?->user_id,
            ]);

            throw ValidationException::withMessages([
                'file' => 'Сейчас не удаётся проверить подпись. Попробуйте позже или обратитесь в службу поддержки.',
            ]);
        }

        if (! $result->isValid) {
            Log::warning('Подпись не прошла проверку', [
                'contract_id' => $contract->id,
                'user_id'     => $contract->client?->user_id,
            ]);

            throw ValidationException::withMessages([
                'file' => 'Подпись не прошла проверку. Убедитесь, что подписан именно этот файл договора.',
            ]);
        }

        $this->ensureCertificateIsActive($contract, $result);
        $this->ensureCertificateInnMatches($contract, $result);

        return $result;
    }

    /**
     * Проверка срока действия сертификата на момент подписания.
     */
    private function ensureCertificateIsActive(Contract $contract, SignatureVerificationResult $result): void
    {
        $now = now();

        $notYetValid = $result->certificateValidFrom !== null && $now->lt($result->certificateValidFrom);
        $expired     = $result->certificateValidTo !== null && $now->gt($result->certificateValidTo);

        if ($notYetValid || $expired) {
            Log::warning('Сертификат подписи недействителен по сроку', [
                'contract_id' => $contract->id,
                'user_id'     => $contract->client?->user_id,
                'valid_from'  => $result->certificateValidFrom?->toIso8601String(),
                'valid_to'    => $result->certificateValidTo?->toIso8601String(),
            ]);

            throw ValidationException::withMessages([
                'file' => 'Срок действия сертификата электронной подписи истёк или ещё не наступил.',
            ]);
        }
    }

    /**
     * Сверка ИНН из сертификата с ИНН клиента (юрлица или ИП).
     */
    private function ensureCertificateInnMatches(Contract $contract, SignatureVerificationResult $result): void
    {
        $certInn   = preg_replace('/\D+/', '', (string) $result->certificateInn);
        $clientInn = preg_replace('/\D+/', '', (string) $contract->client?->inn);

        if ($certInn !== '' && $clientInn !== '' && $certInn !== $clientInn) {
            Log::warning('ИНН в сертификате не совпадает с ИНН клиента', [
                'contract_id' => $contract->id,
                'user_id'     => $contract->client?->user_id,
                'cert_inn'    => $certInn,
                'client_inn'  => $clientInn,
            ]);

            throw ValidationException::withMessages([
                'file' => 'ИНН в сертификате электронной подписи не совпадает с ИНН вашей организации или ИП.',
            ]);
        }
    }
}