<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

final class GeminiService
{
    public const BASE_URL = 'https://generativelanguage.googleapis.com/v1beta/models/';

    public function configured(): bool
    {
        return filled(config('ai-chat.gemini.api_key'));
    }

    /** キー・本文・プロバイダーの生レスポンスをログやエラー表示に含めない。 */
    public function generate(array $contents, string $systemPrompt, bool $title = false): array
    {
        $model = (string) config('ai-chat.gemini.model');
        $started = hrtime(true);
        $status = null;
        $error = null;
        $text = '';
        $usage = [];

        if (! $this->configured()) {
            $error = 'missing_api_key';
        } else {
            try {
                $response = Http::asJson()->acceptJson()
                    ->withHeaders(['x-goog-api-key' => (string) config('ai-chat.gemini.api_key')])
                    ->connectTimeout(5)->timeout($title ? 10 : 30)
                    ->post(self::BASE_URL.rawurlencode($model).':generateContent', [
                        'systemInstruction' => ['parts' => [['text' => $systemPrompt]]],
                        'contents' => $contents,
                        'generationConfig' => ['maxOutputTokens' => $title ? 512 : 2048],
                    ]);
                $status = $response->status();
                if (! $response->successful()) {
                    $error = 'http_'.$status;
                } else {
                    $candidate = $response->json('candidates.0');
                    $parts = is_array($candidate) ? ($candidate['content']['parts'] ?? []) : [];
                    foreach ($parts as $part) {
                        if (is_array($part) && ! ($part['thought'] ?? false) && is_string($part['text'] ?? null)) {
                            $text .= $part['text'];
                        }
                    }
                    $text = trim($text);
                    $usage = $response->json('usageMetadata') ?? [];
                    if ($text === '' || ! in_array($candidate['finishReason'] ?? 'STOP', ['STOP', 'MAX_TOKENS'], true)) {
                        $error = 'empty_or_blocked_response';
                    }
                }
            } catch (Throwable $e) {
                $error = 'request_failed';
            }
        }

        if ($error !== null) {
            Log::warning('Gemini request failed.', ['reason' => $error, 'status' => $status]);
            $text = match (true) {
                $error === 'missing_api_key' => 'AI 相談は現在利用できません（API キーが未設定です）。',
                $status === 429 => 'Gemini API のリクエスト制限に達しました。時間をおいて再試行してください。',
                default => 'AI が応答できませんでした。時間をおいて同じ内容を再送してください。',
            };
        }

        return [
            'content' => $text,
            'model' => $model,
            'input_tokens' => is_numeric($usage['promptTokenCount'] ?? null) ? max(0, (int) $usage['promptTokenCount']) : null,
            'output_tokens' => is_numeric($usage['candidatesTokenCount'] ?? null) ? max(0, (int) $usage['candidatesTokenCount']) : null,
            'response_time_ms' => (int) ((hrtime(true) - $started) / 1000000),
            'error_detail' => $error,
            'upstream_status' => $status,
        ];
    }
}
