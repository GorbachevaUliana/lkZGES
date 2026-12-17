<?php

namespace Tests;

use App\Services\Signature\SignatureVerifier;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\FakeSignatureVerifier;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Настоящий проверяльщик запускает cryptcp. В тестах он по умолчанию
        // подменён; тесты на сбои подставляют нужный вариант сами.
        $this->app->instance(SignatureVerifier::class, FakeSignatureVerifier::valid());
    }
}