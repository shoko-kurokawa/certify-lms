<?php

declare(strict_types=1);

namespace Tests\Support;

use GuzzleHttp\Promise\Create;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Throwable;

/**
 * Laravel HTTP Client 全体の通信を、明示的な fake がない限り拒否する。
 * Service が例外を握りつぶしてフォールバックする場合も、テスト終了時に違反を検出する。
 */
final class ExternalHttpGuard
{
    /** @var list<string> */
    private array $violations = [];

    public function install(): void
    {
        Http::preventStrayRequests();

        Http::globalMiddleware(fn (callable $handler) => function (RequestInterface $request, array $options) use ($handler) {
            try {
                return $handler($request, $options)->then(null, function ($reason) use ($request) {
                    if ($reason instanceof Throwable) {
                        $this->inspect($request, $reason);
                    }

                    return Create::rejectionFor($reason);
                });
            } catch (Throwable $exception) {
                $this->inspect($request, $exception);

                throw $exception;
            }
        });
    }

    private function inspect(RequestInterface $request, Throwable $exception): void
    {
        // Laravel の未定義 fake / 消費済み sequence の拒否を記録する。
        // 意図的に模擬した接続エラー等は通常の異常系テストなので違反にしない。
        $message = $exception->getMessage();
        if (str_contains($message, 'without a matching fake')
            || str_contains($message, 'response sequence is empty')) {
            // URL の query、パス、認証情報、本文をテストログに残さない。
            $this->violations[] = $request->getMethod().' '.$request->getUri()->getHost();
        }
    }

    /** @return list<string> */
    public function violations(): array
    {
        return $this->violations;
    }

    /** ガード自身を検証するテストだけが、意図的な違反を確認して解除する。 */
    public function clear(): void
    {
        $this->violations = [];
    }
}
