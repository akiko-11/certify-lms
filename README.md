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
