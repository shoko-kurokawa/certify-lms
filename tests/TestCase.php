<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\ExternalHttpGuard;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    protected ?ExternalHttpGuard $externalHttpGuard = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->externalHttpGuard = new ExternalHttpGuard;
        $this->externalHttpGuard->install();
    }

    protected function tearDown(): void
    {
        try {
            $violations = $this->externalHttpGuard?->violations() ?? [];
            if ($violations !== []) {
                $this->fail('Unmocked external HTTP requests: '.implode(', ', $violations));
            }
        } finally {
            parent::tearDown();
        }
    }
}
