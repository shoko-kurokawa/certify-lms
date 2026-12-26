# 外部 API テスト（T-A-04）

Google Calendar / Gemini / Stripe のテストを PHPUnit の `external-api` グループに分類する。

```bash
sail artisan test --group=external-api
sail artisan test --exclude-group=external-api
```

- Google Calendar: OAuth / カレンダー操作の HTTP レスポンスを `Http::fake` で再現し、利用側は `GoogleCalendarService` の操作単位で Mockery の部分モックを使う。
- Gemini: `Http::fake` と response sequence でリクエスト構造、通信エラー、空・拒否応答、一時エラー後の利用者による再送を検証する。自動再送へ変更はしない。
- Stripe: テスト専用 secret と raw body で HMAC 署名を生成し、実際の SDK のローカル署名検証と Webhook の冪等性を確認する。Checkout API は HTTP fake。
- 全 Laravel テストで `Http::preventStrayRequests()` を有効化する。未定義 fake への通信を拒否し、アプリが例外を捕捉した場合もテスト終了時に失敗させる。
- 本チケット対象の外部送信はすべて Laravel HTTP Client 経由。Stripe Webhook の SDK は署名検証のみ（外部通信なし）。HTTP Client を介さない別の SDK・ソケット通信を一般的に禁止するものではない。
- 認証情報は fixture のみを使用する。実アカウント・API キー・Stripe CLI は不要。
