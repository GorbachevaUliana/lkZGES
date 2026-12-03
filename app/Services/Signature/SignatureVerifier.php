<?php

namespace App\Services\Signature;

use App\DTO\Contract\SignatureVerificationResult;

interface SignatureVerifier
{
    /**
     * Проверить открепленную подпись для файла.
     *
     * @param  string  $documentPath   абсолютный путь к подписанному файлу
     * @param  string  $signaturePath  абсолютный путь к файлу подписи (.sig/.p7s)
     *
     * @throws \App\Exceptions\SignatureVerificationUnavailable
     *         если проверку не удалось выполнить
     */
    public function verify(string $documentPath, string $signaturePath): SignatureVerificationResult;
}