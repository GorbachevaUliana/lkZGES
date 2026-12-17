<?php

namespace Tests\Feature\Contract;

use App\Enums\ApplicationStatus;
use App\Enums\ContractStatus;
use App\Enums\SignatureMethod;
use App\Enums\SignerType;
use App\Enums\UserRole;
use App\Models\Application;
use App\Models\ApplicationTemplate;
use App\Models\Client;
use App\Models\Contract;
use App\Models\User;
use App\Services\ContractService;
use App\Services\ContractUkepSigningService;
use App\Services\Signature\SignatureVerifier;
use Database\Seeders\ApplicationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Support\FakeSignatureVerifier;
use Tests\TestCase;

class ContractUkepSigningTest extends TestCase
{
    use RefreshDatabase;

    private ContractUkepSigningService $ukep;
    private ContractService $contracts;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ApplicationTemplateSeeder::class);
        Storage::fake('local');
        config(['contracts.signing_power_threshold_kw' => 670]);

        // По умолчанию подпись считается верной: этот файл проверяет
        // логику подписания, а не криптографию. Тесты на сбои проверки
        // подменяют проверяльщик у себя через withVerifier().
        $this->withVerifier(FakeSignatureVerifier::valid());

        $this->contracts = app(ContractService::class);
    }

    /**
     * Подменить проверяльщик и пересобрать сервис подписания.
     * Порядок важен: сервис берёт проверяльщик при создании.
     */
    private function withVerifier(SignatureVerifier $verifier): void
    {
        $this->app->instance(SignatureVerifier::class, $verifier);

        $this->ukep = app(ContractUkepSigningService::class);
    }

    /**
     * Договор, доведённый до ожидания подписи клиента.
     * Тип лица решает, каким способом клиент будет подписывать.
     */
    private function awaitingContract(string $clientType = 'legal'): Contract
    {
        $this->user = User::factory()->create(['role' => UserRole::Applicant]);

        $client = Client::create([
            'user_id'     => $this->user->id,
            'client_type' => $clientType,
            'last_name'   => 'Иванов',
            'first_name'  => 'Иван',
            'phone'       => '89000000000',
            'inn'         => '220112345678',
            'email'       => 'ivan@example.test',
        ]);

        $slug = $clientType === 'legal' ? 'application-legal' : 'application-individual';

        $application = Application::create([
            'user_id'      => $this->user->id,
            'client_id'    => $client->id,
            'template_id'  => ApplicationTemplate::where('slug', $slug)->firstOrFail()->id,
            'client_type'  => $clientType,
            'data'         => [],
            'status'       => ApplicationStatus::Approved->value,
            'max_power_kw' => 700.0,
        ]);

        $contract = $this->contracts->createFromUpload(
            $application,
            UploadedFile::fake()->create('dogovor.pdf', 50, 'application/pdf')
        );

        $this->contracts->attachOrganizationSignature(
            $contract,
            UploadedFile::fake()->create('dogovor.pdf.sig', 2),
            User::factory()->create(['role' => UserRole::Staff]),
        );

        return $this->contracts->publish($contract->fresh());
    }

    private function sig(string $name = 'client.sig'): UploadedFile
    {
        return UploadedFile::fake()->create($name, 2);
    }

    public function test_signature_signs_and_activates_contract(): void
    {
        $contract = $this->awaitingContract();

        $signature = $this->ukep->sign($contract, $this->user, $this->sig(), '10.0.0.1', 'TestBrowser');

        $this->assertSame(SignerType::Client->value, $signature->signer);
        $this->assertSame(SignatureMethod::Ukep->value, $signature->method);
        $this->assertSame($contract->file_hash, $signature->document_hash);
        $this->assertSame('10.0.0.1', $signature->ip);
        $this->assertTrue(Storage::disk('local')->exists($signature->signature_file_path));

        $fresh = $contract->fresh();
        $this->assertSame(ContractStatus::Active->value, $fresh->status);
        $this->assertNotNull($fresh->signed_at);
    }

    public function test_organization_signature_survives_client_signing(): void
    {
        $contract = $this->awaitingContract();

        $this->ukep->sign($contract, $this->user, $this->sig());

        $fresh = $contract->fresh();
        $this->assertNotNull($fresh->organizationSignature()->first());
        $this->assertNotNull($fresh->clientSignature()->first());
    }

    public function test_stranger_cannot_sign(): void
    {
        $contract = $this->awaitingContract();
        $stranger = User::factory()->create(['role' => UserRole::Applicant]);

        $this->expectException(ValidationException::class);
        $this->ukep->sign($contract, $stranger, $this->sig());
    }

    public function test_contract_cannot_be_signed_twice(): void
    {
        $contract = $this->awaitingContract();
        $this->ukep->sign($contract, $this->user, $this->sig());

        $this->expectException(ValidationException::class);
        $this->ukep->sign($contract->fresh(), $this->user, $this->sig('again.sig'));
    }

    public function test_individual_contract_cannot_be_signed_with_ukep(): void
    {
        $contract = $this->awaitingContract('individual');

        $this->expectException(ValidationException::class);
        $this->ukep->sign($contract, $this->user, $this->sig());
    }

    public function test_tampered_file_cannot_be_signed(): void
    {
        $contract = $this->awaitingContract();

        Storage::disk('local')->put($contract->file_path, 'подменённый договор');

        $this->expectException(ValidationException::class);
        $this->ukep->sign($contract, $this->user, $this->sig());
    }

    // --- Криптографическая проверка подписи -------------------------------

    public function test_certificate_data_is_saved_with_the_signature(): void
    {
        $contract = $this->awaitingContract();

        $signature = $this->ukep->sign($contract, $this->user, $this->sig());

        $this->assertStringContainsString('Иванов', $signature->certificate_subject);
        $this->assertSame('1A2B3C4D5E6F', $signature->certificate_serial);
        $this->assertSame('220112345678', $signature->certificate_inn);
        $this->assertNotNull($signature->certificate_valid_from);
        $this->assertNotNull($signature->certificate_valid_to);
    }

    public function test_invalid_signature_is_rejected(): void
    {
        $this->withVerifier(FakeSignatureVerifier::invalid());
        $contract = $this->awaitingContract();

        $this->expectException(ValidationException::class);
        $this->ukep->sign($contract, $this->user, $this->sig());
    }

    public function test_invalid_signature_leaves_the_contract_untouched(): void
    {
        $this->withVerifier(FakeSignatureVerifier::invalid());
        $contract = $this->awaitingContract();

        try {
            $this->ukep->sign($contract, $this->user, $this->sig());
        } catch (ValidationException) {
            // ожидаемо
        }

        $fresh = $contract->fresh();
        $this->assertSame(ContractStatus::AwaitingClient->value, $fresh->status);
        $this->assertNull($fresh->clientSignature()->first());
    }

    /**
     * Ключевое требование: непроверенная подпись в базу не попадает.
     * Если проверку выполнить не удалось — отказываем так же, как при
     * неверной подписи.
     */
    public function test_unavailable_verifier_blocks_signing(): void
    {
        $this->withVerifier(FakeSignatureVerifier::unavailable());
        $contract = $this->awaitingContract();

        try {
            $this->ukep->sign($contract, $this->user, $this->sig());
            $this->fail('Подписание должно было быть отклонено');
        } catch (ValidationException) {
            // ожидаемо
        }

        $fresh = $contract->fresh();
        $this->assertSame(ContractStatus::AwaitingClient->value, $fresh->status);
        $this->assertNull($fresh->clientSignature()->first());
    }

    public function test_representative_with_another_inn_can_sign(): void
    {
        $this->withVerifier(FakeSignatureVerifier::valid(certificateInn: '9999999999'));
        $contract = $this->awaitingContract();

        $signature = $this->ukep->sign($contract, $this->user, $this->sig());

        $this->assertSame('9999999999', $signature->certificate_inn);
    }

    public function test_expired_certificate_is_rejected(): void
    {
        $this->withVerifier(FakeSignatureVerifier::valid(
            certificateValidFrom: now()->subYear(),
            certificateValidTo: now()->subDay(),
        ));
        $contract = $this->awaitingContract();

        $this->expectException(ValidationException::class);
        $this->ukep->sign($contract, $this->user, $this->sig());
    }

    public function test_not_yet_valid_certificate_is_rejected(): void
    {
        $this->withVerifier(FakeSignatureVerifier::valid(
            certificateValidFrom: now()->addDay(),
            certificateValidTo: now()->addYear(),
        ));
        $contract = $this->awaitingContract();

        $this->expectException(ValidationException::class);
        $this->ukep->sign($contract, $this->user, $this->sig());
    }
}