<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Inertia\Inertia;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
            $this->app->bind(
            \App\Services\Signature\SignatureVerifier::class,
            fn () => new \App\Services\Signature\CryptoProSignatureVerifier(
                config('contracts.cryptcp_path'),
                config('contracts.cryptcp_timeout'),
            ),
        );

        $this->app->bind(\App\Services\Sms\SmsSender::class, function () {
            $driver = config('sms.driver');

            // Драйвер "log" пишет код прямо в журнал: любой, кто читает
            // журнал, мог бы подписать чужой договор. На боевом сервере
            // при включённых СМС это недопустимо.
            if ($driver === 'log' && config('sms.enabled') && $this->app->isProduction()) {
                throw new \RuntimeException(
                    'СМС включены, но драйвер "log" не отправляет сообщения. Подключите драйвер провайдера.'
                );
            }

            return match ($driver) {
                'log'   => new \App\Services\Sms\LogSmsSender(),
                default => throw new \InvalidArgumentException("Неизвестный драйвер СМС: {$driver}"),
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot()
    {
        Gate::define('create-tickets', function (User $user) {
            return $user->canCreateTickets();
        });

        Inertia::share([
            'auth' => function () {
                return [
                    'user' => auth()->user()
                        ? auth()->user()->only('id', 'name', 'email', 'role', 'permissions')
                        : null,
                ];
            },
            'hasActiveProperties' => function () {
                $user = auth()->user();

                if (! $user || $user->role !== \App\Enums\UserRole::Client) {
                    return null;
                }

                $client = $user->client;

                return $client
                    ? $client->properties()
                        ->where('status', 'active')
                        ->whereNotNull('account_number')
                        ->where('account_number', '!=', '')
                        ->exists()
                    : false;
            },
        ]);
    }
}