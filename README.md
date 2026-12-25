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

### 初回セットアップ

既存環境・新規環境とも、SailのMySQL起動後に一度だけ管理者接続で次のSQLを実行します。
新規環境の初回起動ではSailが `testing` を作成します。既存環境では同じスキーマとボリュームを使用します。

```sql
CREATE USER 'certify_lms_test'@'%' IDENTIFIED BY '<新規ランダムパスワード>';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, REFERENCES, INDEX, ALTER
    ON testing.* TO 'certify_lms_test'@'%';
SHOW GRANTS FOR 'certify_lms_test'@'%';
```

`SHOW GRANTS` でグローバルの `USAGE` と `testing.*` の権限だけを確認し、作成時のパスワードをGit管理外の `.env` に `TEST_DB_PASSWORD` として保存します。アカウントが既にある場合は、そのアカウントと権限を確認します。テストは `testing` 内のテーブルを作り直すため、初回実行前に保存すべきデータがないことを確認してください。

### 実行方法

```bash
./vendor/bin/sail artisan test
./vendor/bin/sail artisan test --filter=Xxx
```

開発用 `certify_lms` とテスト用 `testing` は同じMySQL内の別スキーマです。テストは専用アカウントを使い、Bladeの出力、fakeディスク、ローカルディスクを実行ごとの一時ストレージに置きます。子プロセスは親の一時領域を引き継ぎ、実行終了時に親が削除します。rootで実行すると通常のSailユーザーが扱えないファイルを残すため、Sail既定のユーザーで実行してください。

設定キャッシュで停止したときは `./vendor/bin/sail artisan config:clear` の後に再実行します。DB設定で停止したときは、ローカルの `.env` にあるDBホスト、専用パスワード、専用アカウントの権限を確認します。共有する `testing` を使う実行がある場合は終了を待って再実行します。テストは1実行ずつ起動し、`--parallel` は使いません。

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

`.env.example` をコピーすると、基本機能がローカルで動作します（メールは Mailpit に配信されます）。Google カレンダー連携を使う場合は、次の手順で OAuth を設定します。

- `PUSHER_*` — チャットのリアルタイム配信に使用します。有効にする場合は Pusher のキーを取得して設定し、`BROADCAST_DRIVER=pusher` に変更してください。未設定（既定の `BROADCAST_DRIVER=log`）でもメッセージの送受信自体は動作し、相手画面へのリアルタイム反映のみ行われません

- `ADMIN_DASHBOARD_CACHE_TTL` — 管理者ダッシュボード集計のキャッシュ保持時間（秒）です。未設定時は300秒です。

新しい環境変数やセットアップ手順を追加した場合は、`.env.example` と本 README に追記し、チームの誰でも環境を再現できる状態を保ってください。

## Google カレンダー連携の設定

### Google Cloud 側の設定

1. Google Cloud Console でプロジェクトを作成し、API ライブラリで **Google Calendar API** を有効にします。 [Google 公式手順](https://developers.google.com/workspace/guides/enable-apis?hl=ja)
2. **Google Auth Platform** の Branding でアプリ名、サポートメール、開発者の連絡先を設定します。ローカルの検証では、Audience で「外部」「テスト」を選び、実際に同意画面で使用する Google アカウントをテストユーザーに登録します。 [同意画面とテストユーザー](https://support.google.com/cloud/answer/15549945?hl=ja)
3. Data Access で以下のスコープを設定します。 [Google Calendar API のスコープ](https://developers.google.com/workspace/calendar/api/auth?hl=ja)
   - `openid` — Google アカウントの識別
   - `https://www.googleapis.com/auth/calendar.freebusy` — コーチ自身の空き時間の確認
   - `https://www.googleapis.com/auth/calendar.events.owned` — コーチが所有するカレンダーの予定作成・削除
4. Clients で種類が「ウェブ アプリケーション」の OAuth クライアントを作成し、承認済みリダイレクト URI に `http://localhost:8000/settings/google-calendar/callback` を登録します。実際の LMS の URL が異なる場合は、そのスキーム・ホスト・ポートとコールバックパスを合わせます。 [.env で使う OAuth クライアントの作成](https://developers.google.com/identity/protocols/oauth2/web-server?hl=ja)

### LMS 側の設定と連携

`.env` に作成したクライアントの情報を設定します。リダイレクト URI は Google Cloud に登録した値と完全に一致させます。

```dotenv
GOOGLE_CALENDAR_CLIENT_ID=
GOOGLE_CALENDAR_CLIENT_SECRET=
GOOGLE_CALENDAR_REDIRECT_URI=http://localhost:8000/settings/google-calendar/callback
```

既存の開発 DB に連携用テーブルを追加します。

```bash
sail artisan migrate
```

コーチとしてログインし、面談設定（`/settings/availability`）で「Googleカレンダーと連携する」を選択します。同意後に面談設定へ戻り、状態が「連携中」と表示されれば完了です。連携済み・未連携を実APIで比較する場合は、開発用コーチの一方だけを画面から連携します。自動テストでは Google の応答をモックします。

外部アプリがテストモードの間は、登録されたテストユーザーだけが連携でき、テストユーザーの上限は100人です。この連携の認可とリフレッシュトークンは同意から7日で失効するため、継続して検証する場合は再連携します。 [テストモードの制約](https://support.google.com/cloud/answer/15549945?hl=ja)

クライアントシークレットとトークンは Git に含めないでください。本番環境では、Google のアクセストークンとリフレッシュトークンを暗号化して保存することを推奨します。

## Gemini AI 相談の設定

ローカルで質問送信を確認する場合は、Git管理外の `.env` に `GEMINI_API_KEY` を設定してください。設定キャッシュを使っている場合は、設定更新後に `./vendor/bin/sail artisan config:clear` を実行してください。

| 環境変数 | 既定値 | 用途 |
| --- | --- | --- |
| `GEMINI_API_KEY` | 未設定 | Gemini APIキー。未設定時はAI相談に専用の利用不可画面（HTTP 500）を表示 |
| `AI_CHAT_ENABLED` | `true` | AI相談全体の有効化。無効時も既存履歴は保持 |
| `GEMINI_MODEL` | `gemini-3.5-flash-lite` | 送信先モデル |
| `GEMINI_CONNECT_TIMEOUT` | `5` | 接続タイムアウト（秒） |
| `GEMINI_TIMEOUT` | `30` | リクエスト全体のタイムアウト（秒） |
| `AI_CHAT_DAILY_LIMIT` | `50` | 受講生ごとの日次送信上限。日本時間の0時に切り替え |
| `AI_CHAT_AUTO_TITLE` | `true` | 初回の正常応答後のタイトル自動生成 |
| `AI_CHAT_SYSTEM_PROMPT` | 資格学習支援用の既定プロンプト | 上書きする場合は `{user_name}` を含める。空値・不正値では質問を受け付けない |

マイグレーションと既存のユーザー・資格・教材データの準備後、ローカル環境でAI相談のサンプルだけを追加できます。SeederはGeminiに接続しません。

```bash
./vendor/bin/sail artisan db:seed --class=AiChatSeeder
```

既存の動作確認用受講生でログインし、サイドバーの「AI 相談」で正常応答・失敗履歴・空会話を確認します。教材の詳細画面では右下のウィジェットを開き、同じ教材の会話履歴が復元されることと、専用画面への遷移を確認します。空会話からの質問送信や、同一教材にまだ会話がない場合の初回送信にはGeminiへの接続が必要です。

期限切れの処理中応答は `ai-chat:expire-responses` が失敗状態へ移行します。既存Schedulerで毎分実行されます。登録は `./vendor/bin/sail artisan schedule:list` で確認できます。

## 通知キューの起動と障害対応

対象はチャット、Q&A 返信、面談予約・キャンセル・リマインダー、管理者お知らせです。
この6経路は DB キューを明示して使います。アプリ全体の `QUEUE_CONNECTION` は `sync` のままです。
Scheduler の起動は既存どおり維持してください。

既存 Sail で Migration を適用した環境では、別端末で次の Worker を起動します。

```bash
sail artisan queue:work database --queue=meeting-reminders,notifications --tries=4 --timeout=60
sail artisan queue:work database --queue=announcement-fanout,announcement-mail --tries=4 --timeout=120
```

通常通知とリマインダーをお知らせとは別の Worker で処理します。本番では新規 Migration を
適用し、新コードの Worker をプロセス管理下で起動してから発火元を切り替えます。
PHP CLI の `pcntl` を有効にし、停止猶予は親 Job の上限120秒より長く設定してください。
前景 Worker の停止は Ctrl-C、本番はプロセス管理から停止します。デプロイ時は
`php artisan queue:restart` で処理中の Job の完了後に終了させ、プロセス管理側で再起動します。
このシグナルを読む Worker と再起動コマンドは同じキャッシュを使います。

- 自動試行は初回を含め4回です。再試行可能な障害には10秒、30秒、60秒の待機が入ります。
- `sail artisan queue:failed` で失敗ジョブのキューと UUID を確認し、原因解消後に
  `sail artisan queue:retry <UUID>` で個別に再投入します。成功済みチャネルは再送しません。
- 送達不明のメールは `notification_mail_claims` と失敗一覧に記録します。
  `queue:retry` で送信権は解除されません。必要な場合は輸送側の受理記録と照合してください。
- 業務 COMMIT 後の初期投入失敗は `failed_jobs` に現れません。ログにある配信依頼 ID を使って
  `sail artisan notifications:enqueue-pending --id=<ID>`、または未投入分を
  `sail artisan notifications:enqueue-pending --limit=100` で回収します。
  チャット展開Jobと失敗記録が失われた場合は、配信依頼IDを指定する `--id` で未完了の展開を再投入できます。
- お知らせの画面内通知は展開の対象記録を兼ねます。親 Job と個別メール Job が完了するまで、
  運用操作で当該通知を削除しないでください。件数・確定時刻は画面内通知の登録結果です。

対象通知の Worker は、既定 mailer が直接 SMTP の環境およびテスト用の
`array` に対応します。本番では `MAIL_MAILER=smtp` と既存の SMTP 接続設定を
使用してください。`failover` や `roundrobin` などの複合輸送が選ばれている場合は、
通知 Worker が送信前に失敗を記録します。認証メールの輸送設定には影響しません。

### 招待メールの配信

招待の発行・再送は、招待と配信依頼の保存が成功した時点で受け付けます。配信依頼は commit 後に
DB キューへ投入されます。既存の通知 Worker に加えて、招待メール用 Worker を起動します。

```bash
sail artisan queue:work database --queue=invitation-mail --tries=4 --timeout=60
```

- commit 後の初期投入失敗は `failed_jobs` には入りません。ログの招待 ID を指定し、
  `sail artisan invitations:enqueue-pending --id=<招待ID>` で未投入分を回収します。
- 一時障害は初回を含む最大4試行で、待機は10秒、30秒、60秒です。安全に再試行できる上限超過は、
  原因を解消してから `sail artisan queue:retry <UUID>` で再投入します。
- 送達不明、送信済み、取消・期限切れ等によるスキップの状態では、通常の再投入で送信しません。
  送達不明時はSMTP側の受理記録を確認してください。再送操作は新しい招待を発行します。
- ロールバック前に招待メールの発火を止め、未投入依頼、キュー残件、失敗 Job、
  送達不明の状態を確認してください。必要な配信記録を退避し、招待 Worker を停止してから
  招待メールの migration を戻します。

### 通知 Migration のロールバック

1. HTTP と Scheduler からの新規配信の発火を停止します。
2. 未投入依頼を確認し、旧スキーマに戻す前に回収します。
3. DB キューの残件を処理します。
4. 失敗 Job と送達不明の状態を輸送側の結果と照合します。
5. 配信依頼、通知履歴、送信状態、必要な失敗記録を退避し、未解決事項を確認します。
6. Worker を停止します。
7. 再度、未処理 Job、未投入依頼、未完了のお知らせ、失敗 Job、未解決の送信状態がないことを確認します。
8. 適用履歴を確認し、通知 Migration を新しい順にロールバックします。個別の Migration でも同じ残件チェックが動作します。

リマインダーの依頼保存失敗でコマンドが非ゼロ終了した場合は、障害解消後、
対象窓内に `sail artisan notifications:send-meeting-reminders --window=eve`
または `--window=one_hour_before` を付けて再実行します。前日分は再実行した時点の翌日
（JST 00:00以上、翌々日00:00未満）に始まる面談が対象です。1時間前分は各面談の開始65分前から
55分前まで（両端を含む）に再実行できます。対象窓を過ぎた面談は
既存の抽出条件から外れるため、ログと履歴を照合して運用で対応します。

キュー投入済みのリマインダーは、前日分も1時間前分も、面談開始前まで配信します。
面談開始時刻ちょうど以降は配信しません。期限は DB 更新の COMMIT 後、
輸送への引き渡し直前にも確認します。
確認と外部輸送の受理を同一の操作にすることはできません。

チャット・Q&Aの既読記録は、サーバーで対象画面の描画が成功した時点で確定します。
ブラウザへの到達や利用者が実際に読んだ時刻は計測しません。

## 追加面談購入のStripeテスト手順

1. Stripeのテスト環境で、Checkoutに使うアカウントとWebhook送信元が同じであることを確認します。受取通貨はJPY、購入画面の最低決済額は50円です。本番キーはこの手順に使用しません。
2. ローカルの `.env` に `STRIPE_MODE=test` とテスト用の `STRIPE_SECRET_KEY` を設定します。 `APP_URL` は、テストに使うブラウザからアクセスできるLMSのURLに設定します。
3. ローカル検証では同じStripeテスト環境でStripe CLIにログインし、LMSの公開ポートへ転送します。CLIが表示する署名用Secretをローカルの `STRIPE_WEBHOOK_SECRET` に設定し、設定を再読込します。CLIリスナーと登録済みWebhook送信先は署名用Secretが異なります。CLI転送だけの構成では、Workbenchからローカル受信口を直接再送先に選べません。

   ```bash
   stripe listen --events checkout.session.completed,checkout.session.expired \
     --forward-to http://localhost:8000/webhooks/stripe
   ```

4. 学習中の資格と有効な受講期間がある受講生でログインし、 `/meeting-quota/checkout` からパックを選びます。[Stripeテストカード](https://docs.stripe.com/testing#cards) の成功カードを使用して支払います。中断した場合は、購入一覧の購入状況リンクから元の操作を確認できます。
5. 戻り画面が「決済確認中」の場合は、Webhook処理の後に「購入状態を更新」を選びます。完了後に購入時のパック名・回数・金額を確認し、ダッシュボードの残面談回数と面談回数履歴を確認します。同じ購入に対し `meeting_quota_transactions.related_payment_id` の `purchased` 台帳が1件あり、 `amount` が `payments.quantity` と一致することを確認します。 `paid_at` はStripe完了イベントの生成時刻で、UTC保存・管理画面はJST表示です。

### 登録済みWebhook送信先

実際のWebhook送信先にはCheckout Sessionのスナップショット形式で対象2イベントを登録します。その送信先専用の署名用Secretを `STRIPE_WEBHOOK_SECRET` に設定します。Checkout APIキーとWebhook送信元は同一アカウント・モードで管理し、保留中の購入がある間のアカウント切替は、既存操作の照合を完了してから行います。

Stripe PHP SDK 20.1.0 の既定API版は `2026-04-22.dahlia` です。今回のテストで受信したWebhookイベントの版は `2026-12-16.endive` でした。実際のCheckout作成リクエストに適用された版は `2026-04-22.dahlia` であることをStripe Workbenchで確認しました。異なるAPI版間での正常決済、Webhook受信、ローカル署名付き再処理による二重付与防止も確認済みです。Checkoutのリクエスト版とWebhookのスナップショット版は、それぞれStripe側の記録で確認します。

### Checkout作成結果が不明な保留中の購入

旧実装や通信障害などにより、Checkout Session IDが保存されていない `pending` の購入が残る場合があります。Session IDやPaymentIntent IDが未保存であることだけでは、Stripe側でCheckout Sessionが作成されていないとは判断できません。

1. 購入時と同一のStripeアカウント・モードで、LMSの購入ID、購入者、金額、通貨、作成日時、保存済みCheckoutパラメータを確認します。
2. Stripe Workbenchで、購入ID、metadata、冪等性キー、リクエストIDなどを使用し、対象購入に対するすべてのCheckout作成試行とその結果を照合します。
3. 対応するCheckout Sessionが存在する場合は、新規Sessionを作成せず、既存Sessionの支払い状態を追跡します。支払い済みの場合は、後述の未反映時の調査・復旧手順に従います。
4. 記録不足などにより、すべての試行でSessionが未作成だったことを確定できない場合は、`pending` を維持します。
5. すべての試行でSessionが未作成であることを確認できた場合に限り、別途承認を得た運用対応として `failed` への状態変更を検討します。その際は購入履歴と冪等性キーを保持し、排他制御のもとで最新の購入状態を再確認します。

既存の保留中購入を復旧する専用機能は今回の実装対象外です。調査結果が不明な状態での直接的なDB更新・削除や、冪等性キーの変更による新規決済の作成は行わないでください。

### 支払い済みなのに反映されない場合

Stripeのテスト環境でCheckout SessionのID、支払い状態、イベントIDを確認し、LMSの購入IDと運用ログを照合します。購入状態・購入回数・台帳参照先と、イベントの購入者、通貨、金額、Session ID、PaymentIntent IDを確認します。カード情報・Secret・Webhook本文は調査記録へ貼り付けないでください。

- `503` は一時障害として再送対象です。ログ記録失敗も含まれます。登録済み送信先の場合は、原因を解消したらStripe Workbenchのイベント送信履歴から**同じイベント**を対象の送信先へ再送し、完了状態と台帳が1件であることを確認します。CLIからの転送と、登録済み送信先への再送では署名用Secretが異なります。
- `200` の中には、恒久的不一致や購入記録なしを運用ログに記録した結果も含まれます。この場合Stripeは正常応答として扱うため、ログに記載された不一致を調査し、解消後に必要なら同じイベントを再送します。署名不正・不正な本文は `400` です。
- STEP 6では、保存済みのテストイベントをローカルで署名し、同じイベントをLMSへ再送して二重付与がないことを確認しました。Stripe自身による登録済み送信先への配信・再送は別の検証です。
- Stripe側の手動返金結果と面談残数の自動調整は対象外です。ローカルSeederの返金済みサンプルは状態表示用で、付与台帳を持たせていません。

参照先は [StripeのWebhook検証と再送](https://docs.stripe.com/webhooks#event-delivery-behaviors) と [Stripeの決済最低額](https://docs.stripe.com/currencies#minimum-and-maximum-charge-amounts) です。
