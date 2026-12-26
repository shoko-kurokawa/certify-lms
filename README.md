# Certify LMS

マルチ資格対応の資格学習プラットフォームです。受講生は資格ごとの教材で学習し、演習問題・模擬試験で理解度を確かめながら、コーチの面談サポートを受けて資格取得を目指せます。

> プロジェクト構造・ドメインモデル・コードの読み進め方は [ONBOARDING.md](./ONBOARDING.md) を参照してください。

## 主な機能

| ロール | 機能 |
|---|---|
| 受講生（student） | 教材閲覧 / 演習問題・苦手分野ドリル / 模擬試験（分野別ヒートマップ・合格可能性スコア）/ 面談予約 / チャット / 学習時間・進捗・ストリーク管理 / 修了証の受領 |
| コーチ（coach） | 教材・演習問題・模試の管理 / 担当受講生の進捗フォロー / 面談対応・面談メモ / チャット |
| 管理者（admin） | ユーザー招待・管理 / 資格・資格分類マスタ管理 / 資格へのコーチ割当 / 面談回数の付与 / 全体ダッシュボード |

## 動作環境

- Docker Desktop / Docker Compose
- 開発環境は Laravel Sail で構築します（PHP コンテナ・MySQL・Mailpit・phpMyAdmin を起動）

## 環境構築手順

### 1. リポジトリの clone

```bash
git clone <このリポジトリの URL>
cd <リポジトリ名>
```

### 2. 環境変数ファイルの作成

```bash
cp .env.example .env
```

`.env.example` は Sail 向けに設定済みのため、コピーするだけでローカル開発を始められます（外部サービス連携のキーは後述）。

### 3. 依存パッケージのインストール（初回のみ）

`vendor/` がまだ無いため、初回のみ Docker 経由で Composer を実行します。

```bash
docker run --rm \
    -u "$(id -u):$(id -g)" \
    -v "$(pwd):/var/www/html" \
    -w /var/www/html \
    laravelsail/php84-composer:latest \
    composer install --ignore-platform-reqs
```

### 4. Sail エイリアスの設定（推奨）

```bash
alias sail='./vendor/bin/sail'
```

以降のコマンドはこのエイリアス前提で記載します（未設定の場合は `./vendor/bin/sail` に読み替えてください）。

### 5. コンテナの起動

```bash
sail up -d
```

### 6. アプリケーションの初期化

```bash
sail artisan key:generate
sail artisan storage:link
sail artisan migrate:fresh --seed
```

`storage:link` は教材画像・プロフィール画像の配信に必要です。`migrate:fresh --seed` でテーブル作成とデモデータ投入が行われます（いつでも再実行してデータを初期状態に戻せます）。

### 7. フロントエンドのビルド

```bash
sail npm install
sail npm run build
```

Blade / CSS / JS を編集しながら開発する場合は、`build` の代わりに `sail npm run dev` を起動したままにしてください（Vite のホットリロードが効きます）。

### 8. 動作確認

http://localhost:8000 にアクセスし、下記の[ログインアカウント](#ログインアカウント)でログインできればセットアップ完了です。

## 開発環境 URL

| 用途 | URL |
|---|---|
| アプリケーション | http://localhost:8000 |
| phpMyAdmin（DB 確認） | http://localhost:8080 |
| Mailpit（メール確認） | http://localhost:8025 |

アプリケーションが送信するメール（招待メールなど）はすべて Mailpit に届きます。実際のメールは送信されません。

## ログインアカウント

`migrate:fresh --seed` 後、以下の固定アカウントが使えます（パスワードはすべて `password`）。

| ロール | メールアドレス | 備考 |
|---|---|---|
| 管理者 | admin@certify-lms.test | 全機能にアクセス可能 |
| コーチ | coach@certify-lms.test | IT 系資格の担当 |
| コーチ | coach2@certify-lms.test | ビジネス系資格の担当 |
| 受講生 | student@certify-lms.test | 受講中の資格・学習履歴・面談などのデモデータ付き |

このほか、ライフサイクル（招待中 / 受講中 / 卒業 / 退会）を網羅したデモユーザーが投入されます。

> 本サービスは**招待制**です。公開の会員登録画面はありません。新規ユーザーを作るには、管理者でログイン → ユーザー管理から招待 → Mailpit で招待メールの URL を開く → オンボーディング登録、という流れになります。

## テスト

```bash
sail artisan test                  # 全テスト実行
sail artisan test --filter=Xxx    # クラス名・メソッド名で絞り込み
```

## コード整形

Laravel Pint を使用しています。コミット前に実行してください。

```bash
sail bin pint --dirty    # 変更ファイルのみ整形
sail bin pint --test     # 整形漏れの確認（CI 相当のチェック）
```

## 使用技術

- PHP 8.5 / Laravel 10
- MySQL 8.4
- Laravel Fortify（認証）/ Laravel Sanctum（API 認証）
- Blade + Tailwind CSS + Vite（JavaScript は素の JS、フレームワーク不使用）
- PHPUnit / Laravel Pint
- league/commonmark（教材本文の Markdown レンダリング）
- Pusher（チャットのリアルタイム配信）
- Docker（Laravel Sail）

## 環境変数

`.env.example` をコピーするだけで、すべての機能がローカルで動作します（メールは Mailpit に配信されます）。

- `PUSHER_*` — チャットのリアルタイム配信に使用します。有効にする場合は Pusher のキーを取得して設定し、`BROADCAST_DRIVER=pusher` に変更してください。未設定（既定の `BROADCAST_DRIVER=log`）でもメッセージの送受信自体は動作し、相手画面へのリアルタイム反映のみ行われません

新しい環境変数やセットアップ手順を追加した場合は、`.env.example` と本 README に追記し、チームの誰でも環境を再現できる状態を保ってください。

## Google Calendar 連携（S-A-01、任意）

### 実アカウントでの設定（開発用・テスト環境のみ）

1. [Google Cloud Console](https://console.cloud.google.com/) で開発用プロジェクトを作成し、Google Calendar API を有効化する。
2. Google Auth Platform の OAuth 同意画面（Branding / Audience）を設定し、外部・Testing の場合は接続する自分の Google アカウントをテストユーザーに追加する。
3. OAuth クライアントを Web アプリケーションとして作成し、承認済みリダイレクト URI に `http://localhost:8000/settings/google-calendar/callback` を登録する。実際の APP_URL が異なる場合は両方で一致させる。
4. **.env のみに** 次の値を設定する。CLIENT_SECRET や token は Git に含めない。

```dotenv
GOOGLE_CALENDAR_CLIENT_ID=
GOOGLE_CALENDAR_CLIENT_SECRET=
GOOGLE_CALENDAR_REDIRECT_URI=http://localhost:8000/settings/google-calendar/callback
```

5. `sail artisan config:clear` を実行し、コーチでログイン → 設定 → 面談設定 → Google カレンダーと連携する。必要な権限（空き時間照会、所有カレンダーの予定編集、カレンダー情報取得）を許可する。

認証情報は Laravel の encrypted cast で暗号化し、モデルのシリアライズから除外する。本番では APP_KEY と OAuth シークレットの厳格な管理、鍵のローテーションおよび暗号化・アクセス制御を含めた運用を推奨する。Testing の OAuth アプリでは refresh token が期限切れになることがあるため、その場合は再連携する。

Google API 未設定・通信失敗時も LMS の面談機能は使用可能。未連携コーチは従来通り。連携解除は LMS 内の認証情報を削除し、Google の既存イベントを残す。Google 側のアプリ許可の取り消しは Google アカウント設定から行える。登録済みのイベント識別子は保持し、別のカレンダーに再連携しても旧予定には触れない。既存面談の遡及同期は行わない。

### デモ・モック確認

`sail artisan db:seed --class=GoogleCalendarCredentialSeeder` で coach2@certify-lms.test に明示的なデモ連携レコードを追加する（既存の連携は上書きしない、local/testing のみ）。coach@certify-lms.test は未連携のまま。デモ連携は認証情報を持たず Google API とは通信しない。外部 API の振る舞いは HTTP モックテストで確認する。

```bash
sail artisan test tests/Feature/Http/Settings/GoogleCalendarTest.php
sail artisan test tests/Feature/Http/Meeting/GoogleCalendarMeetingTest.php
```

## Gemini AI 相談（S-A-02）

受講中の受講生のみ利用可能。Google AI Studio で開発用の API キーを発行し、利用可能な無料枠・テスト環境を確認して、**.env のみ**に記載する（キーを Git に含めない）。

```dotenv
AI_CHAT_ENABLED=true
AI_CHAT_DAILY_LIMIT=50
AI_CHAT_AUTO_TITLE=true
GEMINI_API_KEY=
GEMINI_MODEL=gemini-2.5-flash-lite
```

- 既定モデルはヒアリングの指定に合わせる。新規プロジェクトで利用できない場合は [Gemini モデル一覧](https://ai.google.dev/gemini-api/docs/models) を確認し、利用可能な同等モデルへ `GEMINI_MODEL` を変更する。設定変更後は `sail artisan config:clear`。
- `AI_CHAT_ENABLED=false` で UI とルートを無効化。API キーが空の状態では案内が表示され、送信を試した場合も質問とエラー応答は履歴に残る。
- 日次上限は JST の日付単位。失敗した送信も 1 回とし、相談を削除しても当日の回数は減らない。タイトル生成は別の送信としてカウントしない。
- Section 由来の相談では公開状態・受講権限を送信ごとに再確認し、Part/Chapter/Section の番号・タイトル、資格名だけを送る。本文やシステム側の個人情報・内部 ID は追加送信しない。
- 教材以外の相談には開始時のデフォルト受講資格（現在の閲覧権限がある場合のみ）を付与する。既存の会話の文脈は保持し、現在のアクセス権限を失った Section への追加送信は拒否する。
- AI 応答は同期型。外部 API の失敗は質問を保持したままエラー応答を記録する。自動再試行はせず、受講生が新しい送信として再質問する。タイトル生成失敗時は旧タイトルを維持する。
- モックでの確認: `sail artisan test tests/Feature/Http/AiChat`（実キー不要）。`sail artisan db:seed --class=AiChatDemoSeeder` を実行すると固定受講生に明示的なデモ会話・エラー履歴を追加する。デモ Seeder は local/testing 限定で外部 API を呼び出さない。

## Stripe 追加面談購入（S-A-03）

### ローカル環境での確認（実課金なし）

`sail artisan migrate` で payments テーブルと購入台帳の一意制約を追加する。
`sail artisan db:seed --class=PaymentDemoSeeder` で固定受講生とデモ受講生 1 名に
「決済完了・保留中・失敗・期限切れ」の各履歴を追加する（local/testing 限定、再実行しても二重付与なし）。
デモの完了分のみ面談回数に加算される。実カード・実 API は使わず、残数ゼロの確認用
student-noquota@certify-lms.test は変更しない。デモのパック名には [デモ] を付け、実際の決済通知とは区別する。

```bash
sail artisan test tests/Feature/Http/MeetingQuota
```

### Stripe Sandbox で実際の Checkout / Webhook を確認する（任意）

1. Stripe の Sandbox / テスト環境で API シークレットキーを取得する。**実課金用キーは使用しない。**
2. [Stripe CLI](https://docs.stripe.com/stripe-cli) を開発 PC に導入し、`stripe login` で同じテスト環境に接続する。
3. Sail を起動し、別ターミナルで次を実行して通知転送を開始する。CLI が表示する Webhook 署名シークレットを使用する。

```bash
stripe listen --events checkout.session.completed,checkout.session.async_payment_succeeded,checkout.session.async_payment_failed,checkout.session.expired --forward-to http://localhost:8000/webhooks/stripe
```

4. **.env のみ** に設定する。キーや CLI の署名シークレット、実際のカード情報は Git / PR に含めない。

```dotenv
STRIPE_SECRET=
STRIPE_WEBHOOK_SECRET=
```

実行: `sail artisan config:clear`。APP_URL とブラウザの URL は同じホスト・ポートにする。
Checkout と Webhook の両方の設定がなければ新規購入は開始しない。

5. 受講中の受講生でログイン → ダッシュボードの「面談回数を購入」→ 公開パックを選択する。
   Stripe Checkout が開いたら [Stripe テストカード](https://docs.stripe.com/testing) の情報だけでテスト決済する。
   CLI で checkout.session.completed などの受信と HTTP 200 を確認する。
   購入履歴とダッシュボードの残数を再表示し、決済完了分だけ増えることを確認する。
   戻る/離脱や失敗では増えない。0 円のパックは無料 Checkout の完了通知を確認する。
   CLI の汎用 `stripe trigger` は LMS の購入 ID と関連付かないため、それだけでは回数を付与しない。
6. 外部環境に設置する際は HTTPS の Webhook URL と上記 4 種類の snapshot イベントを Stripe 側に登録する。
   Webhook 署名用 secret は CLI と公開エンドポイントで別の値になるため混同しない。

### 設計と運用上の注意

- Checkout は JPY・都度購入・マスタのスナップショットから動的 price_data を作る。Stripe 側の支払方法設定に従う。
- success URL は表示専用。署名検証した Stripe 通知と金額・通貨・購入 ID・Session ID が合致した場合だけ面談回数を付与する。
- 完了更新と台帳 INSERT は同じ DB トランザクションで行い、決済行ロックと一意制約によって再送時の二重付与を防止する。
- 非同期決済が未払いなら保留、失敗・期限切れは付与しない。完了した購入は後続通知で取り消さない。購入を始めた後の卒業・退会でも、確定済みの支払いは台帳に記録する。
- 0 円は `checkout.session.completed` の `no_payment_required` と金額 0 の合致を確認する。
- 通信障害で Checkout の成否が不明な場合は保留を保持する。未解決の保留や失敗通知は Stripe Dashboard とログを照合し、再送を確認する。自動照合バッチ・返金処理はスコープ外。

## 修了証 PDF（S-A-04）

- 既存の `mpdf/mpdf`（composer.lock 固定）と提供済み `resources/views/certificates/pdf.blade.php` を使用する。A4 横向き・日本語 Unicode フォント埋め込みの PDF を発行する。
- PDF は `storage/app/private/certificates/` に格納する。公開ディスクや `public/storage` には置かない。mPDF の専用一時領域は `storage/app/mpdf-certificates/`。
- 受講生本人（受講中・卒業）、現役の担当コーチ、管理者だけが `GET /certificates/{certificate}/download` から添付ファイル形式で取得できる。ファイル名は `certificate-{修了証ID}.pdf`。
- 発行済み PDF は氏名・資格名変更後も再生成しない。実体のない既存修了証は 404 とし、自動再発行や一括生成はしない。
- PDF の生成・保存に失敗した場合は DB トランザクションをロールバックし、今回の不完全なファイルを削除する。既存の模試の合格実績は変更しない。プロセス強制終了やファイルシステム自体の異常が発生した場合は DB とファイルの照合、ログ確認が必要となる。

### フォント

既定では mPDF 同梱の CJK フォント Sun-ExtA を使用する。PDF にフォントを埋め込むため、閲覧端末に専用フォントパックを導入する必要はない。日本語固有の字形を優先する場合は、任意で IPA ゴシックなどの Unicode TrueType (.ttf) をコンテナ内に用意して `.env` の `CERTIFICATE_FONT_PATH` を設定する。

例（Ubuntu ベースの Sail コンテナ、任意）：

```bash
docker compose exec -u root laravel.test bash -lc 'apt-get update && apt-get install -y --no-install-recommends fonts-ipafont-gothic'
docker compose exec laravel.test find /usr/share/fonts -name ipag.ttf
```

表示されたコンテナ内のパスを `CERTIFICATE_FONT_PATH` に指定し、`sail artisan config:clear` を実行する。フォントを追加したコンテナを再作成した場合は再導入する。環境変数が空なら同梱フォントで動作する。既発行 PDF への変更はない。

### ローカルのデモと自動テスト

```bash
sail artisan db:seed --class=CertificatePdfDemoSeeder
sail artisan test tests/Feature/UseCases/Certificate/IssueActionTest.php
sail artisan test tests/Feature/UseCases/Enrollment/ReceiveCertificateActionTest.php
sail artisan test tests/Feature/Http/Certificate/CertificateDownloadTest.php
```

デモ Seeder は local/testing 限定で、既存の固定受講生 student@certify-lms.test に「修了証PDFデモ（コーチ太郎）」「修了証PDFデモ（コーチ花子）」の PDF 付き修了証を作成する。卒業生がいる場合は卒業生用も追加する。新規受領用の「修了証PDFデモ（受領確認）」は公開模試合格済みの学習中受講登録として用意する。表示された URL から受領操作とダウンロードを確認する。再実行しても既発行 PDF は再生成せず、過去の修了証レコードには触れない。

コーチ太郎は太郎の担当資格、コーチ花子は花子の担当資格の PDF が取得できる。相互の担当外 URL は 403。管理者は両方取得できる。受講生本人で実際に PDF を開き、氏名・資格名・発行日の日本語表記と A4 横向きを確認する。

### 通知ポップオーバー（S-A-05）

既存の Web セッションでログイン済みの受講生（卒業済みを含む）とコーチが、ヘッダのベルから通知を閲覧・既読化できる。
API は `auth:sanctum` と stateful な Web セッションで保護し、管理者・招待中・退会済みには提供しない。通知一覧（`/notifications`）は従来どおり。配信処理は下記の T-A-05 を参照。

- `GET /api/v1/notifications?tab=all|unread`：本人の作成日時降順の最新20件、未読全件数（`unread_count`）。
- `POST /api/v1/notifications/{notification}/read`：本人の通知を既読化し、未読件数と現在の権限で決定した遷移先を返す。
- `POST /api/v1/notifications/read-all?tab=all|unread`：本人の全未読を既読化し、更新後の一覧と件数を返す。
- 既読化の前に `GET /sanctum/csrf-cookie` を実行し、`XSRF-TOKEN` Cookie を URL デコードして `X-XSRF-TOKEN` ヘッダで送る。API トークンは使用しない。
- API クライアントは `Accept: application/json` と同一オリジンの Cookie、Origin または Referer を用いる。認証失敗は401、担当外・他人宛の通知は403、存在しない通知は404、CSRF不一致は419。stateful な POST では CSRF 検証が認証より先になる場合がある。
- 同一オリジンの `http://localhost:8000` では追加設定不要。将来別オリジン（同一サイトのサブドメイン等）から Cookie 認証を使う際は、`SANCTUM_STATEFUL_DOMAINS`（ホスト:ポート）、`CORS_ALLOWED_ORIGINS`（スキーム込みの許可オリジン）、必要に応じて `SESSION_DOMAIN` と HTTPS 用の Cookie 設定を明示する。現在の JS は同一オリジン専用。

開発時の確認：`sail artisan test tests/Feature/Http/Notification/NotificationApiTest.php` と `sail node --test tests/JavaScript/notification-client.test.js`。

### 通知・メールの非同期処理（T-A-05）

チャット新着、Q&A 回答、面談予約・キャンセル・リマインダー、管理者お知らせの
アプリ内通知とメールは DB キューの `notifications` で処理する。
配信元の業務処理を確定してからジョブを投入し、受付と実際の配信を分離する。
既存の招待メール、チャットの broadcast、担当コーチ変更 listener 等は本チケットの対象外のため、
一般キュー接続 `QUEUE_CONNECTION` は変更しない。通知専用の接続は `NOTIFICATION_QUEUE_CONNECTION=database`
（未設定時も database、テストのみ sync）とする。

#### 起動手順（Sail）

1. `sail artisan migrate`（既存 DB を初期化せず、必要なテーブルを追加）。
2. `sail artisan config:clear`。
3. アプリ起動とは別のターミナルで、次の worker を起動し続ける。

```bash
sail artisan queue:work database --queue=notifications --sleep=1 --tries=3 --timeout=60 -v
```

worker の停止は Ctrl+C。コードを変更・デプロイした場合は worker を再起動する。
一時的な確認で待機ジョブだけを処理する場合は `--stop-when-empty` を追加できる
（遅延中の再試行ジョブがある場合は終了してしまうため、再試行の確認では追加しない）。
リマインダーのスケジュールは変更していない。定期処理には従来どおり別途 scheduler を稼働させる。

#### 失敗・再試行

初回を含め最大3回、5秒・15秒の待機を挟んで再試行する。上限に達したジョブは
`failed_jobs` へ記録される。原因を復旧してから対象 UUID を指定して再投入する。

```bash
sail artisan queue:failed
sail artisan queue:retry <失敗ジョブのUUID>
```

お知らせの配信件数はアプリ内通知の保存成功数であり、受付直後は0件、worker の処理に伴い増加する。
配信対象を発火時に固定し、worker で未送信分の対象条件を再確認する。
DB 通知成功と実績・配信件数更新は同一トランザクション、メール成功の実績は別に確定する。
メール障害で確定済み通知を取り消さず、再試行でも同じ配信記録の DB 通知・件数を重複させない。
SMTP が受理した直後に worker が停止する等、外部 SMTP と DB の確定が不確定な場合の
メールの厳密な exactly-once は保証しない。

キュー投入そのものが DB 障害等で失敗した場合はログを確認する。
業務確定後・キュー投入前のプロセス停止までは自動復旧しない
（完全な transactional outbox は本チケットの範囲外）。

#### ローカルで失敗を再現する場合

Mailpit は稼働させたまま、worker プロセスだけ SMTP の接続先を意図的に不正にして起動する。
テスト用の単一ユーザー宛てお知らせなどで確認すること。

```bash
sail exec -e MAIL_MAILER=smtp -e MAIL_HOST=127.0.0.1 -e MAIL_PORT=1 -e MAIL_ENCRYPTION=null laravel.test php artisan queue:work database --queue=notifications --sleep=1 --tries=3 --timeout=60 -v
```

3回失敗し `queue:failed` に記録されたら Ctrl+C で停止し、失敗ジョブを UUID 指定で再投入する。
正常な worker 起動コマンドに戻し、メールが届き、アプリ内通知・配信件数が重複しないことを確認する。

### 管理者ダッシュボード集計のキャッシュ（T-A-06）

管理者の全体 KPI（受講中・合格・不合格、資格別内訳）と資格別修了率を
既定のキャッシュストア（通常は file、テストでは array）へ別々のキーで保存する。
集計クエリや集計対象、受講生・コーチダッシュボードの動作は変更しない。

- 保存時間は通常300秒（5分）。`DASHBOARD_ADMIN_CACHE_TTL_SECONDS` を .env で調整可能。
  0以下の場合は保存しない。設定変更後は `sail artisan config:clear` を実行する。
- 新規受講登録、修了、学習中止（手動・試験日超過）、再挑戦の状態遷移ログ記録時、
  受講解除および受講生退会時は、DB の commit 後に両方のキャッシュを無効化する。
  ロールバック時には無効化しない。他の用途のキャッシュは削除しない。
- 資格名・公開状態などの状態遷移を伴わない変更は、TTL 経過後の反映とする。
  退会時の既存受講登録の扱い等も集計クエリを変更せず、現行仕様に従う。
- キャッシュミス時の計算と無効化には共通のロックを使う。
  ロック待ちが長い場合は DB から直接取得し保存しない。
  無効化処理でキャッシュ障害が発生した場合はログに記録し、業務処理の commit 自体は取り消さない。
  キャッシュストアの障害やロック期限を超える長時間処理による競合までは厳密に保証しない。

確認手順：

```bash
sail artisan test tests/Feature/UseCases/Dashboard/AdminDashboardCacheTest.php
```

テスト中の集計 SQL 発行数は、キャッシュ未保存時3本・ヒット時0本を期待する
（画面全体のクエリ数ではなく Action が実行する集計クエリ数）。
テストで両キャッシュのTTL・状態遷移・初回受講登録・受講解除・退会・ロールバックを確認する。

ローカルで管理者用の2キーだけを手動無効化する場合：

```bash
sail artisan tinker --execute='\App\Services\EnrollmentStatsService::invalidateAdminDashboardCacheAfterCommit();'
```
