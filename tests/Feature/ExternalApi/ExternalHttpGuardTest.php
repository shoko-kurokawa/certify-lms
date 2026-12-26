<?php

declare(strict_types=1);

namespace Tests\Feature\ExternalApi;

use App\Services\GeminiService;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Throwable;

#[Group('external-api')]
class ExternalHttpGuardTest extends TestCase
{
    public function test_unmocked_http_is_rejected_and_recorded_even_if_exception_is_caught(): void
    {
        $rejected = false;
        try {
            Http::get('https://unmocked.example.invalid/resource');
        } catch (Throwable $exception) {
            $rejected = true;
        }

        try {
            $this->assertTrue($rejected);
            $this->assertSame(['GET unmocked.example.invalid'], $this->externalHttpGuard->violations());
        } finally {
            $this->externalHttpGuard->clear();
        }
    }

    public function test_swallowed_external_failure_still_records_a_test_violation(): void
    {
        config([
            'ai-chat.gemini.api_key' => 'fixture-key',
            'ai-chat.gemini.model' => 'fixture-model',
        ]);
        try {
            $result = app(GeminiService::class)->generate([
                ['role' => 'user', 'parts' => [['text' => 'test']]],
            ], 'test');
            $this->assertSame('request_failed', $result['error_detail']);
            $this->assertSame(['POST generativelanguage.googleapis.com'], $this->externalHttpGuard->violations());
        } finally {
            $this->externalHttpGuard->clear();
        }
    }

    public function test_explicit_fake_is_allowed_but_another_url_is_rejected(): void
    {
        Http::fake(['https://allowed.example.invalid/resource' => Http::response(['ok' => true])]);
        $this->assertTrue(Http::get('https://allowed.example.invalid/resource')->json('ok'));
        $this->assertSame([], $this->externalHttpGuard->violations());

        $rejected = false;
        try {
            Http::get('https://unexpected.example.invalid/resource');
        } catch (Throwable $exception) {
            $rejected = true;
        }

        try {
            $this->assertTrue($rejected);
            $this->assertSame(['GET unexpected.example.invalid'], $this->externalHttpGuard->violations());
        } finally {
            $this->externalHttpGuard->clear();
        }
    }
}
