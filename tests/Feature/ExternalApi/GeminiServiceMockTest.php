<?php

declare(strict_types=1);

namespace Tests\Feature\ExternalApi;

use App\Services\GeminiService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('external-api')]
class GeminiServiceMockTest extends TestCase
{
    private const URL = GeminiService::BASE_URL.'fixture-model:generateContent';

    private const CONTENTS = [
        ['role' => 'user', 'parts' => [['text' => '最初の質問']]],
        ['role' => 'model', 'parts' => [['text' => '最初の回答']]],
        ['role' => 'user', 'parts' => [['text' => '続けて質問']]],
    ];

    private const PROMPT = '学習を支援する日本語の回答を返してください。';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'ai-chat.gemini.api_key' => 'fixture-key',
            'ai-chat.gemini.model' => 'fixture-model',
        ]);
    }

    private function responseFixture(string $text): array
    {
        return [
            'candidates' => [['content' => ['parts' => [['text' => $text]]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 23, 'candidatesTokenCount' => 7],
        ];
    }

    public function test_request_contains_system_instruction_role_history_and_generation_configuration(): void
    {
        Http::fake([self::URL => Http::response($this->responseFixture('回答です'))]);
        $service = app(GeminiService::class);
        $result = $service->generate(self::CONTENTS, self::PROMPT);
        $this->assertSame('回答です', $result['content']);
        $this->assertNull($result['error_detail']);
        $this->assertSame(23, $result['input_tokens']);
        $this->assertSame(7, $result['output_tokens']);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === self::URL
            && $request->hasHeader('x-goog-api-key', 'fixture-key')
            && $request['systemInstruction'] === ['parts' => [['text' => self::PROMPT]]]
            && $request['contents'] === self::CONTENTS
            && $request['generationConfig'] === ['maxOutputTokens' => 2048]);

        $service->generate(self::CONTENTS, self::PROMPT, title: true);
        Http::assertSent(fn (Request $request) => $request['generationConfig'] === ['maxOutputTokens' => 512]);
        Http::assertSentCount(2);
    }

    public function test_connection_failure_returns_safe_error_instead_of_leaking_response(): void
    {
        Http::fake([self::URL => function () {
            throw new ConnectionException('fixture private exception');
        }]);

        $result = app(GeminiService::class)->generate(self::CONTENTS, self::PROMPT);
        $this->assertSame('request_failed', $result['error_detail']);
        $this->assertNull($result['upstream_status']);
        $this->assertStringNotContainsString('fixture private exception', $result['content']);
        $this->assertStringContainsString('再送', $result['content']);
    }

    public function test_empty_and_blocked_responses_are_errors(): void
    {
        $blocked = $this->responseFixture('表示してはいけない応答');
        $blocked['candidates'][0]['finishReason'] = 'SAFETY';
        Http::fake([self::URL => Http::sequence()->push(['candidates' => []])->push($blocked)]);
        $service = app(GeminiService::class);

        $this->assertSame('empty_or_blocked_response', $service->generate(self::CONTENTS, self::PROMPT)['error_detail']);
        $result = $service->generate(self::CONTENTS, self::PROMPT);
        $this->assertSame('empty_or_blocked_response', $result['error_detail']);
        $this->assertStringNotContainsString('表示してはいけない応答', $result['content']);
        Http::assertSentCount(2);
    }

    public function test_transient_error_is_not_automatically_resent_but_explicit_resend_succeeds(): void
    {
        Http::fake([self::URL => Http::sequence()->pushStatus(503)->push($this->responseFixture('再送成功'))]);
        $service = app(GeminiService::class);

        $first = $service->generate(self::CONTENTS, self::PROMPT);
        $this->assertSame('http_503', $first['error_detail']);
        Http::assertSentCount(1);

        $second = $service->generate(self::CONTENTS, self::PROMPT);
        $this->assertNull($second['error_detail']);
        $this->assertSame('再送成功', $second['content']);
        Http::assertSentCount(2);
    }

    public function test_thought_parts_are_not_included_in_answer_and_token_limit_response_is_accepted(): void
    {
        Http::fake([self::URL => Http::response([
            'candidates' => [[
                'content' => ['parts' => [
                    ['thought' => true, 'text' => '内部処理内容'],
                    ['text' => '公開回答'],
                    ['text' => 'です'],
                ]],
                'finishReason' => 'MAX_TOKENS',
            ]],
        ])]);

        $result = app(GeminiService::class)->generate(self::CONTENTS, self::PROMPT);
        $this->assertSame('公開回答です', $result['content']);
        $this->assertNull($result['error_detail']);
        Http::assertSentCount(1);
    }
}
