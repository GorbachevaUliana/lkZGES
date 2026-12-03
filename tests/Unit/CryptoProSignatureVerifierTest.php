<?php

namespace Tests\Unit;

use App\Exceptions\SignatureVerificationUnavailable;
use App\Services\Signature\CryptoProSignatureVerifier;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class CryptoProSignatureVerifierTest extends TestCase
{
    private string $documentPath;
    private string $signaturePath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->documentPath  = tempnam(sys_get_temp_dir(), 'doc');
        $this->signaturePath = tempnam(sys_get_temp_dir(), 'sig');

        file_put_contents($this->documentPath, 'содержимое договора');
        file_put_contents($this->signaturePath, 'содержимое подписи');
    }

    protected function tearDown(): void
    {
        @unlink($this->documentPath);
        @unlink($this->signaturePath);

        parent::tearDown();
    }

    private function verifier(): CryptoProSignatureVerifier
    {
        return new CryptoProSignatureVerifier('cryptcp.exe', timeoutSeconds: 5);
    }

    public function test_zero_exit_code_means_the_signature_is_valid(): void
    {
        Process::fake(['*' => Process::result(output: '', exitCode: 0)]);

        $result = $this->verifier()->verify($this->documentPath, $this->signaturePath);

        $this->assertTrue($result->isValid);
    }

    public function test_certificate_data_is_taken_from_the_output(): void
    {
        Process::fake(['*' => Process::result(
            output: <<<'OUT'
            Subject: CN=Горохова Е.В., O=ООО Заринская горэлектросеть, ИНН=002201234567
            Serial: 1A2B3C4D5E6F
            Valid from: 01.03.2026 10:00:00
            Valid to: 01.03.2027 10:00:00
            OUT,
            exitCode: 0,
        )]);

        $result = $this->verifier()->verify($this->documentPath, $this->signaturePath);

        $this->assertTrue($result->isValid);
        $this->assertStringContainsString('Горохова', $result->certificateSubject);
        $this->assertSame('1A2B3C4D5E6F', $result->certificateSerial);
        $this->assertSame('002201234567', $result->certificateInn);
        $this->assertNotNull($result->certificateValidFrom);
        $this->assertNotNull($result->certificateValidTo);
    }

    /**
     * Главное свойство всего класса: что бы ни пошло не так, наружу
     * выходит исключение, а не «подпись верна».
     */
    public function test_non_zero_exit_code_is_reported_as_unavailable(): void
    {
        Process::fake(['*' => Process::result(output: 'какая-то ошибка', exitCode: 1)]);

        $this->expectException(SignatureVerificationUnavailable::class);

        $this->verifier()->verify($this->documentPath, $this->signaturePath);
    }

    public function test_missing_document_is_reported_as_unavailable(): void
    {
        Process::fake();

        $this->expectException(SignatureVerificationUnavailable::class);

        $this->verifier()->verify($this->documentPath . '-нет-такого', $this->signaturePath);
    }

    public function test_missing_signature_file_is_reported_as_unavailable(): void
    {
        Process::fake();

        $this->expectException(SignatureVerificationUnavailable::class);

        $this->verifier()->verify($this->documentPath, $this->signaturePath . '-нет-такого');
    }

    /**
     * Если файла нет, утилиту дёргать незачем.
     */
    public function test_utility_is_not_called_when_a_file_is_missing(): void
    {
        Process::fake();

        try {
            $this->verifier()->verify($this->documentPath . '-нет-такого', $this->signaturePath);
        } catch (SignatureVerificationUnavailable) {
            // ожидаемо
        }

        Process::assertNothingRan();
    }
}