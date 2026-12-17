<?php

namespace Tests\Feature\Account;

use App\Mail\AccountLinkCode;
use App\Models\Client;
use App\Models\Property;
use App\Models\User;
use App\Services\Sms\SmsSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Support\FakeSmsSender;
use Tests\TestCase;

class AccountLinkEmailFallbackTest extends TestCase
{
    use RefreshDatabase;

    private function makeMatchingClient(?string $email, ?string $phone = null): void
    {
        $client = Client::create([
            'client_type' => 'individual',
            'last_name'   => 'Иванов',
            'first_name'  => 'Иван',
            'middle_name' => 'Иванович',
            'email'       => $email,
            'phone'       => $phone,
        ]);

        Property::create([
            'client_id'      => $client->id,
            'account_number' => '100500',
            'address'        => 'г. Заринск, ул. Тестовая, д. 1',
            'status'         => 'active',
        ]);
    }

    private array $payload = [
        'account_number' => '100500',
        'last_name'      => 'Иванов',
        'first_name'     => 'Иван',
        'middle_name'    => 'Иванович',
    ];
    public function test_no_code_sent_when_client_has_no_email(): void
    {
        Mail::fake();
        $this->makeMatchingClient(null);

        $user = User::factory()->create(['email' => 'attacker@example.com']);

        $this->actingAs($user)->post(route('account.link'), $this->payload);

        Mail::assertNothingSent();                    // код никому не ушёл
        $this->assertNull($user->fresh()->link_code); // код даже не сгенерирован
    }

    public function test_code_sent_only_to_client_email(): void
    {
        Mail::fake();
        $this->makeMatchingClient('client@example.com');

        $user = User::factory()->create(['email' => 'registrant@example.com']);

        $this->actingAs($user)->post(route('account.link'), $this->payload);

        Mail::assertSent(AccountLinkCode::class, function ($mail) {
            return $mail->hasTo('client@example.com')
                && ! $mail->hasTo('registrant@example.com');
        });
        $this->assertNotNull($user->fresh()->link_code);
    }

    // --- СМС -----------------------------------------------------------------

    private function enableSms(FakeSmsSender $sms): void
    {
        config(['sms.enabled' => true]);
        $this->app->instance(SmsSender::class, $sms);
    }

    public function test_code_goes_by_sms_when_enabled(): void
    {
        Mail::fake();
        $this->enableSms($sms = new FakeSmsSender());
        $this->makeMatchingClient('client@example.com', '8 (900) 123-45-67');
        $user = User::factory()->create(['email' => 'registrant@example.com']);

        $this->actingAs($user)->post(route('account.link'), $this->payload);

        $this->assertCount(1, $sms->sent);
        $this->assertSame('+79001234567', $sms->sent[0]['phone']);
        Mail::assertNothingSent();
        $this->assertNotNull($user->fresh()->link_code);
    }

    public function test_client_without_email_gets_sms(): void
    {
        Mail::fake();
        $this->enableSms($sms = new FakeSmsSender());
        $this->makeMatchingClient(null, '89001234567');
        $user = User::factory()->create(['email' => 'registrant@example.com']);

        $this->actingAs($user)->post(route('account.link'), $this->payload);

        $this->assertCount(1, $sms->sent);
        $this->assertNotNull($user->fresh()->link_code);
    }

    public function test_phone_is_ignored_while_sms_is_disabled(): void
    {
        Mail::fake();
        $this->app->instance(SmsSender::class, $sms = new FakeSmsSender());
        $this->makeMatchingClient(null, '89001234567');
        $user = User::factory()->create(['email' => 'registrant@example.com']);

        $this->actingAs($user)->post(route('account.link'), $this->payload);

        $this->assertSame([], $sms->sent);
        Mail::assertNothingSent();
        $this->assertNull($user->fresh()->link_code);
    }

    public function test_second_request_within_a_minute_sends_nothing_new(): void
    {
        Mail::fake();
        $this->enableSms($sms = new FakeSmsSender());
        $this->makeMatchingClient(null, '89001234567');
        $user = User::factory()->create(['email' => 'registrant@example.com']);

        $this->actingAs($user)->post(route('account.link'), $this->payload);
        $first = $user->fresh()->link_code;
        $this->actingAs($user)->post(route('account.link'), $this->payload);

        $this->assertCount(1, $sms->sent);
        $this->assertSame($first, $user->fresh()->link_code);
    }

    public function test_failed_sms_without_email_leaves_no_code(): void
    {
        Mail::fake();
        $this->enableSms(FakeSmsSender::failing());
        $this->makeMatchingClient(null, '89001234567');
        $user = User::factory()->create(['email' => 'registrant@example.com']);

        $this->actingAs($user)->post(route('account.link'), $this->payload);

        $this->assertNull($user->fresh()->link_code);
    }

    public function test_failed_sms_falls_back_to_client_email(): void
    {
        Mail::fake();
        $this->enableSms(FakeSmsSender::failing());
        $this->makeMatchingClient('client@example.com', '89001234567');
        $user = User::factory()->create(['email' => 'registrant@example.com']);

        $this->actingAs($user)->post(route('account.link'), $this->payload);

        Mail::assertSent(AccountLinkCode::class, fn ($mail) => $mail->hasTo('client@example.com'));
        $this->assertNotNull($user->fresh()->link_code);
    }
}
