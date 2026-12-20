# DockerLAMP（MAMP 完全代替・超軽量 Alpine 開発環境）

macOS 上で MAMP に代わる軽量・高速な PHP / Apache / MySQL 開発環境を提供するための Docker Compose 基盤です。
重い GUI 常駐アプリを排除し、Web 窓口（Apache）の単一集約と Alpine ベースイメージの採用により、省メモリ・高速起動と本番 Linux サーバーに限りなく近い環境再現を両立しています。

---

## 1. 基本操作コマンド

ターミナルで `/<your directory>/DockerLAMP` に移動して操作します。

```bash
cd /<your directory>/DockerLAMP
```

| やりたいこと | コマンド | 備考 |
| :--- | :--- | :--- |
| **環境を起動する** | `docker compose up -d` | バックグラウンドで全コンテナを起動します |
| **環境を停止する** | `docker compose down` | コンテナを停止・削除します（`MYSQL_DB_DATA` は消えません） |
| **稼働状況を確認する** | `docker compose ps` | 各コンテナが正常に動いているか確認します |
| **ログを確認する** | `docker compose logs -f` | エラー調査時にリアルタイムでログを表示します |
| **設定変更を反映する** | `docker compose restart` | `config/` 配下の設定ファイルを編集した後に実行します |
| **全イメージを最新版に更新** | `docker compose pull && docker compose up -d --build` | PHP / Apache / MySQL 等を最新バージョンへ一括更新します |

---

## 2. アクセス URL・ポート一覧

| サービス | URL / 接続先 | 用途・ログイン情報 |
| :--- | :--- | :--- |
| **Webサイト（公開画面）** | `http://localhost:8080` | `htdocs/` 内の PHP / HTML を表示 |
| **phpMyAdmin（DB管理）** | `http://localhost:8081` | ユーザー名: `root` / パスワード: `root` |
| **Mailpit（メール確認）** | `http://localhost:8025` | PHP から送信されたメールの受信・確認画面 |
| **MySQL（外部ツール接続）** | `127.0.0.1:3306` | TablePlus 等から接続する場合（ユーザー/パス: `root`） |

---

## 3. ディレクトリ構成（オンサーバー `/etc/` 準拠）

設定ファイルはすべて `config/` 配下に集約され、読み取り専用（`:ro`）で各コンテナにマウントされています。

```text
DockerLAMP/
├── README.md                 # 本取扱説明書
├── compose.yaml              # Docker Compose 構成定義ファイル
├── var.www/
    ├── htdocs/               # Web 公開ディレクトリ（MAMP の htdocs 相当）
├── MYSQL_DB_DATA/            # MySQL 実データ保存領域（down -v でも消えない永続化領域）
└── config/                   # Linux サーバーの /etc/ に相当する設定集約ディレクトリ
    ├── timezone              # タイムゾーン名（Asia/Tokyo）
    ├── localtime             # 東京のローカルタイム定義バイナリ（全コンテナJST統一）
    ├── apache2/
    │   ├── httpd.conf        # Apache 本体設定
    │   └── extra/
    │       └── httpd-vhosts.conf # VirtualHost 設定（8080: サイト / 8081: phpMyAdmin）
    ├── php/
    │   ├── php.ini           # PHP 設定（OPcache最大化・アップロード上限・msmtp連携）
    │   └── www.conf          # PHP-FPM プロセスプール設定（同時処理上限20へ拡張）
    ├── mysql/
    │   └── my.cnf            # MySQL 設定（utf8mb4・JST +09:00・InnoDB最適化）
    ├── phpmyadmin/
    │   └── config.user.inc.php # phpMyAdmin カスタム設定
    └── msmtp/
        └── mmtprc            # Mailpit / 外部SMTP へのメール転送設定
```

---

## 4. PHP からの DB 接続・メール送信の書き方

> **💡 同梱のマルチDB対応ラッパー「ExPDO」について**
> 標準の PDO に加え、SQLインジェクション対策・メソッドチェーン・UPSERT等を実装した独自拡張クラス **`ExPDO`** を同梱しています。
> 👉 **[ExPDO のドキュメント・使い方はこちら](./var.www/htdocs/ExPDO/)**


### ① MySQL 接続（PDO 標準例）
Docker 内部 DNS により、ホスト名 `mysql_server` で DB コンテナへ自動接続されます。

```php
<?php
$host   = getenv('DB_HOST')     ?: 'localhost';
$port   = getenv('DB_PORT')     ?: '3306';
$user   = getenv('DB_USER')     ?: '本番のDBユーザー';
$pass   = getenv('DB_PASSWORD') ?: '本番のDBパスワード';
$dbname = 'あなたのDB名';

$dsn = "mysql:host={$host};port={$port};dbname={$dbname};charset=utf8mb4";

try {
	$pdo = new PDO($dsn, $user, $pass, [
		PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
		PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
		PDO::ATTR_EMULATE_PREPARES   => false,
	]);
} catch (PDOException $e) {
	exit('データベース接続エラー: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'));
}
```

### ② メール送信（`mb_send_mail` / `mail`）
`php.ini` に `msmtp` を設定済みのため、標準関数をそのまま呼ぶだけで外部へ誤送信されることなく `http://localhost:8025`（Mailpit）に届きます。

```php
<?php
mb_language('Japanese');
mb_internal_encoding('UTF-8');

$result = mb_send_mail(
	'test@example.com',
	'テストメール件名',
	"本文テキストです。\nhttp://localhost:8025 で受信を確認できます。",
	'From: dev@localhost'
);
```
※PHPMailer 等の SMTP ライブラリを使う場合は、`getenv('SMTP_HOST')`（`mailpit`）・`getenv('SMTP_PORT')`（`1025`）・認証なし・暗号化なしで接続してください。

---

## 5. PHP 拡張モジュール・Composer パッケージの追加方法

### ① PHP 拡張モジュールの追加（`redis` や `imagick` など）
`compose.yaml` の `php_fpm` 内にある `dockerfile_inline` の `RUN install-php-extensions` に拡張名を行追加して再ビルドします。

1. `compose.yaml` の `RUN install-php-extensions` ブロックに拡張名を1行追加する（前の行末に `\` を忘れずに）：

   ```yaml
   RUN install-php-extensions \
     pdo_mysql \
     mysqli \
     gd \
     mbstring \
     zip \
     intl \
     exif \
     bcmath \
     opcache \
     redis
   ```

2. 以下のコマンドで `php_fpm` コンテナを再ビルドする：

   ```bash
   docker compose up -d --build php_fpm
   ```

### ② Composer パッケージの追加（自動インストール）

`compose.yaml` の `post_start` 内にある `COMPOSER_PACKAGE` にパッケージ名を行追加するだけで、コンテナ起動時に自動でインストールされます（行末の `\` は不要です）。

1. `compose.yaml` の `COMPOSER_PACKAGE` ブロックにパッケージ名を1行追加する：

   ```yaml
   COMPOSER_PACKAGE: >-
     aura/sql
     aura/sqlquery
     monolog/monolog
   ```

2. 以下のコマンドでコンテナを起動（反映）する：

   ```bash
   docker compose up -d
   ```

---

## 6. 従来の MAMP との比較・メリット・デメリット

### 数値・仕様比較（M1 MacBook Air 実測ベース）

| 比較項目 | 従来の MAMP（通常版 / PRO） | 本 DockerLAMP（Alpine分離版） | 変化・改善幅 |
| :--- | :--- | :--- | :--- |
| **ディスク占有容量** | 約 2.5 〜 3.5 GB | **約 1.73 GB**（Web/PHP/PMA層は **592 MB**） | **約 1.1 GB（約 39%）削減** |
| **待機時メモリ消費** | 約 500 〜 800 MB（GUI常駐） | **Web/PHP層 約 80 MB 前後**（`down` 時は **0 MB**） | **約 80〜90% 削減** |
| **PHP 処理スループット** | 約 400 〜 1,200 req/秒（目安） | **4,430.50 req/秒**（実測値・エラー0件） | **約 3.5 〜 10倍 高速化** |
| **DB 連携スループット** | 約 300 〜 800 req/秒（目安） | **3,574.88 req/秒**（実測値・最長応答 29ms） | **約 4 〜 10倍 高速化** |
| **起動・停止スピード** | 起動に約 5〜15秒 | **`docker compose up -d` で約 1〜2秒** | **約 5倍 高速化** |
| **PHP バージョン変更** | 事前同梱された数バージョンのみ | `compose.yaml` のタグ1行変更で**全バージョン対応** | **制限なし** |
| **本番Linuxとの一致度** | 約 50%（macOS独自パス等） | **約 99%**（Linux `/etc/` 構造・`php-fpm`） | **本番トラブルほぼゼロ** |

### メリット
* **ハードウェア負荷・発熱の激減**: 重い GUI 監視アプリが消え、静的配信（`httpd:alpine`）と PHP 実行（`php:fpm-alpine`）を分離したことで、ファンレスの M1 MacBook Air でも発熱せず快適に動作します。
* **本番 Linux サーバーとの完全な整合性**: 本番環境と同じ「Apache ＋ PHP-FPM」構成および `/etc/` 準拠のディレクトリ構造で開発できるため、本番移行時のトラブルを防げます。
* **メール送信テストの安全性と柔軟性**: 普段は `Mailpit` で誤送信を防ぎつつ、`config/msmtp/msmtprc` を書き換えるだけで実際の Gmail 等への実送信テストもワンタッチで切り替えられます。
* **高い再現性**: `compose.yaml` と `config/`、および `MYSQL_DB_DATA/` があれば、PC 買い替え時もコマンド1つで同一環境を即座に復元できます。

### デメリット（注意点）
* **CUI（コマンド）操作が基本**: MAMP のような GUI ボタンはないため、ターミナルで `docker compose up -d` / `down` を実行する必要があります。
* **Docker エンジンの起動が前提**: コンテナを立ち上げるには Docker Desktop（または OrbStack）が起動している必要があります。
* **設定変更時の再起動手順**: `config/` 配下の設定ファイルを編集した際は、`docker compose restart` を実行して反映させる必要があります。

---

## 7. トラブルシューティング

* **設定ファイルを編集したのに反映されない**
  * `docker compose restart` を実行して対象コンテナを再起動してください。
* **ポート競合エラー（`address already in use`）が出る**
  * MAMP や他のローカルサーバーが起動していないか確認し、終了してから再度 `docker compose up -d` を実行してください。
* **古いビルドキャッシュや不要イメージで容量を食っている**
  * `docker image prune -f` を実行すると、稼働中の環境や `MYSQL_DB_DATA` に一切影響を与えずに不要な古いイメージだけを掃除できます。


---

## 8. 同梱ユーティリティ（ExPDO）

`var.www/htdocs/ExPDO/` に、PHP標準の `\PDO` を継承したマルチDB対応・SQLインジェクション対策済みのメソッドチェーンDBハンドラー **ExPDO** を同梱しています。

* **主な機能**: `ExPDO::fromConfig()` による簡単接続、クエリビルダー、バルクインサート、マルチDB対応UPSERT、トランザクション管理など
* **ドキュメント・リファレンス**: [var.www/htdocs/ExPDO/README.md](./var.www/htdocs/ExPDO/)
