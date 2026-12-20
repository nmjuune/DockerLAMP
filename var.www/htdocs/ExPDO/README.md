# ExPDO

**ExPDO** は、PHP標準の `\PDO` を継承し、[Aura.Sql](https://github.com)（`DecoratedPdo`）と [Aura.SqlQuery](https://github.com) を内包した、**マルチDB対応・SQLインジェクション対策済みのメソッドチェーンDBハンドラー**です。

既存の `PDO` と100%同じ使用感を保ちながら、直感的で安全なクエリビルディングを提供します。

---

## 主な特徴

- **既存の `PDO` と完全互換**: `\PDO` を継承しているため、`new ExPDO($dsn, $user, $pass, $options)` や `prepare()`、`exec()`、`setAttribute()` などの標準メソッドがそのまま使えます。
- **構造的なSQLインジェクション対策**:
  - すべてのバインド値は自動でプレースホルダ化（プリペアドステートメント実行）。
  - テーブル名・カラム名は接続先DBの方言に合わせて自動クォート（識別子内のクォート記号も二重化してエスケープ）。
  - 比較演算子およびソート順はホワイトリストで厳格に検証。
- **マルチDB方言の吸収**: MySQL / PostgreSQL / SQLite / SQL Server に対応。接続プロトコル（DSN）の自動生成や、`LIKE` / `ILIKE` の方言差、`UPSERT` 構文の違いを自動吸収します。
- **不変エンジンと厳格な型定義**: `declare(strict_types=1);` の下、DBエンジンコンポーネントは初期化後に再代入不可（ロック付き）として保護されています。

---

## 動作要件

- **PHP**: `7.1` 〜 `8.x`（全バージョン互換）
- **依存ライブラリ**:
  - `aura/sql`（`2.x` / `3.x` / `5.x` 等）
  - `aura/sqlquery`（`2.x` / `3.x`）

```bash
composer require aura/sql aura/sqlquery
```

---

## 設計思想と責任境界（重要）

ExPDO は、**「DBハンドラーが負うべき責任」**と**「呼び出し側（アプリケーション層）に委ねる責任」**の境界線を明確に定めています。

1. **ハンドラーの責任（構文上の安全性と方言の橋渡し）**
   - 識別子（テーブル名・カラム名）のクォートとエスケープ
   - 比較演算子・ソート方向のホワイトリスト検証
   - すべての検索値・挿入値のプレースホルダ化
   - クエリ未開始や対象外メソッド呼び出しに対する構文エラー防止
2. **呼び出し側の責任（業務上の振る舞い・データ制御）**
   - **`WHERE` 句のない `UPDATE` / `DELETE` の実行可否**: 全件更新・全件削除を禁止するおせっかいガードは設けていません。意図した全件操作かどうかの判断は呼び出し側で行います。
   - **値の範囲検証**: `limit()` や `offset()`、`paginate()` に渡す数値の妥当性チェックや丸め処理は呼び出し側で行います。
   - **生のSQL式の安全性**: `selectRaw()` や `rawFetchAll()` などの `raw*` 系メソッドを使用する場合、SQL式自体に外部入力を直接連結しないことは呼び出し側の責任となります。

---

## 接続方法

### 1. 設定配列から接続する（推奨：`ExPDO::connect()`）
DBドライバごとのDSN書式を覚える必要はありません。

```php
<?php
require_once 'vendor/autoload.php';
require_once 'ExPDO.php';

// MySQL
\$db = ExPDO::connect([
    'driver'   => 'mysql',
    'host'     => '127.0.0.1',
    'port'     => 3306,
    'dbname'   => 'app_db',
    'username' => 'root',
    'password' => 'secret',
    'charset'  => 'utf8mb4',
    'options'  => [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ],
]);

// PostgreSQL（スキーマ指定・SSLモード対応）
\$pg = ExPDO::connect([
    'driver'   => 'pgsql',
    'host'     => '127.0.0.1',
    'dbname'   => 'app_db',
    'username' => 'postgres',
    'password' => 'secret',
    'schema'   => 'public',
    'sslmode'  => 'prefer',
]);

// SQLite（インメモリ または ファイルパス）
\$sqlite = ExPDO::connect([
    'driver'       => 'sqlite',
    'path'         => ':memory:', // または '/path/to/database.sqlite'
    'foreign_keys' => true,
]);
```

### 2. 標準の `PDO` と同じ引数で接続する
```php
\$db = new ExPDO('mysql:host=127.0.0.1;dbname=app_db;charset=utf8mb4', 'root', 'secret', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
```

---

## クイックリファレンス（チートシート）

### SELECT（取得系）
```php
// 全件取得（配列のリスト）
\(users =\)db->select('users', ['id', 'name', 'email'])
    ->where('status', '=', 'active')
    ->orderBy('created_at', 'DESC')
    ->limit(20)
    ->offset(0)
    ->get();

// 先頭1件のみ取得（該当なしは null）
\(user =\)db->select('users')
    ->where('id', '=', 10)
    ->first();

// 1カラムのスカラー値のみ取得（テーブル修飾付きキーにも対応）
\(name =\)db->select('users', ['users.name'])
    ->where('id', '=', 10)
    ->value('users.name');

// 1カラム分の縦配列（1次元配列）を取得: [1, 2, 3, ...]
\(ids =\)db->select('users')
    ->where('status', '=', 'active')
    ->pluck('id');

// 存在チェック（bool）
\(exists =\)db->select('users')->where('email', '=', 'test@example.com')->exists();

// 重複除外（DISTINCT）
\(roles =\)db->select('users', ['role'])->distinct()->get();
```

### WHERE条件（検索・絞り込み）
```php
// 基本比較（許可演算子: =, !=, <>, <, >, <=, >=, LIKE, NOT LIKE）
\$db->select('items')
    ->where('price', '>=', 1000)
    ->orWhere('is_sale', '=', 1)
    ->get();

// 大文字小文字を区別しない曖昧検索（PostgreSQLでは自動で ILIKE に変換）
\$db->select('users')->whereLike('name', '%tanaka%')->get();

// IN / NOT IN / OR IN（空配列は構文エラー防止のため InvalidArgumentException）
\$db->select('users')
    ->whereIn('id', [1, 2, 3])
    ->whereNotIn('role', ['banned', 'guest'])
    ->get();

// NULL 判定
\$db->select('users')
    ->whereNull('deleted_at')
    ->whereNotNull('verified_at')
    ->get();

// 範囲検索（BETWEEN）
\$db->select('orders')->whereBetween('created_at', '2026-01-01', '2026-12-31')->get();

// 括弧付きの条件グループ（多段ネスト対応）
// SQL: WHERE `status` = :p_1 AND (`name` LIKE :like_2 OR `email` LIKE :like_3)
\$db->select('users')
    ->where('status', '=', 'active')
    ->whereGroup(function (ExPDO \(q) {\)q->whereLike('name', '%suzuki%')
          ->orWhereLike('email', '%suzuki%');
    })
    ->get();
```

### JOIN・集計・ソート・ページネーション
```php
// テーブル結合（innerJoin / leftJoin / rightJoin）とエイリアス
\(rows =\)db->select('orders AS o', ['o.id', 'u.name AS user_name', 'o.total'])
    ->innerJoin('users AS u', 'o.user_id', '=', 'u.id')
    ->leftJoin('coupons AS c', 'o.coupon_id', '=', 'c.id')
    ->get();

// GROUP BY + 集計式（selectRaw）+ HAVING
\(stats =\)db->select('orders', ['user_id'])
    ->selectRaw('COUNT(*) AS order_count')
    ->selectRaw('SUM(total) AS total_amount')
    ->groupBy(['user_id'])
    ->having('total_amount', '>=', 10000)
    ->orderBy(['total_amount' => 'DESC', 'user_id' => 'ASC']) // 複数カラムソート
    ->get();

// 集計ショートカット（count / sum / avg / max / min）
\(count =\)db->select('users')->where('status', '=', 'active')->count();
\(total =\)db->select('orders')->sum('total');

// ページネーション（GROUP BY を含むクエリでも正確に総件数を算出）
\(result =\)db->select('users')
    ->where('status', '=', 'active')
    ->orderBy('id', 'DESC')
    ->paginate(1, 20);
// \$result['data'] => レコード配列
// \$result['meta'] => ['total' => 120, 'per_page' => 20, 'current_page' => 1, 'last_page' => 6]
```

### INSERT / BULK INSERT / UPDATE / DELETE / UPSERT
```php
// 1件挿入（戻り値は影響行数）
\(affected =\)db->insert('users', [
    'name'  => 'Tanaka',
    'email' => 'tanaka@example.com',
])->execute();

// 一括挿入（先頭行のキー構成を基準に全行の整合性を検証）
\$db->bulkInsert('users', [
    ['name' => 'User A', 'email' => 'a@example.com'],
    ['name' => 'User B', 'email' => 'b@example.com'],
])->execute();

// 更新
\$db->update('users', ['status' => 'inactive'])
    ->where('id', '=', 5)
    ->execute();

// 削除
\$db->delete('users')
    ->where('id', '=', 5)
    ->execute();

// マルチDB対応 UPSERT（MySQLは ON DUPLICATE KEY UPDATE、PostgreSQL/SQLiteは ON CONFLICT）
\$db->upsert(
    'users',
    ['id' => 1, 'name' => 'Updated Name', 'email' => 'new@example.com'],
    ['id'],               // 一意キーカラム（PostgreSQL / SQLiteで必須）
    ['name', 'email']     // 衝突時に更新するカラム（省略時は一意キー以外の全カラム）
);
```

### トランザクション・排他ロック・バッチ処理・デバッグ
```php
// トランザクション（例外発生時は自動ロールバック）
\(db->transaction(function (ExPDO\)tx) {
    // 排他ロック（SELECT ... FOR UPDATE）
    \(account =\)tx->select('accounts')
        ->where('id', '=', 1)
        ->forUpdate()
        ->first();

    \(tx->update('accounts', ['balance' =>\)account['balance'] - 1000])
        ->where('id', '=', 1)
        ->execute();
});

// 大量データの分割バッチ処理（コールバックが false を返すと中断）
\$db->select('logs')->orderBy('id', 'ASC')->chunk(1000, function (array \(rows, int\)page) {
    foreach (\(rows as\)row) {
        // 処理...
    }
    // return false; // 途中中断したい場合
});

// UNION / UNION ALL
\(allUsers =\)db->select('active_users', ['id', 'name'])
    ->unionAll(function (ExPDO \(q) {\)q->select('archived_users', ['id', 'name']);
    })
    ->get();

// デバッグ用：実行せずに生成されたSQLとバインド値を確認
\(debug =\)db->select('users')->where('id', '=', 1)->toSql();
// ['sql' => 'SELECT * FROM `users` WHERE `id` = :p_1', 'binds' => ['p_1' => 1]]

// 複雑な生SQLの安全実行（プレースホルダ必須）
\(rows =\)db->rawFetchAll('SELECT * FROM users WHERE created_at > :date', ['date' => '2026-01-01']);
\(one  =\)db->rawFetchOne('SELECT * FROM users WHERE id = :id', ['id' => 1]);
\(cnt  =\)db->rawExecute('DELETE FROM logs WHERE created_at < :date', ['date' => '2025-01-01']);
```

---

## 注意事項 ＆ 技術ノート

### 1. 1インスタンス＝1クエリずつ順番に実行する仕様
`ExPDO` はインスタンス内部で組み立て中のクエリ状態（`$currentQuery`）を保持しています。
`get()` / `first()` / `execute()` 等を呼び出した瞬間に状態は自動リセットされますが、**`select()` でクエリを組み立てている途中に、同じ `$db` インスタンスで別の `select()` や `insert()` を割り込ませないでください**（後から呼んだクエリで上書きされます）。

### 2. `selectRaw()` 等の `raw*` 系メソッドの取り扱い
`selectRaw()`、`rawFetchAll()`、`rawFetchOne()`、`rawExecute()` は識別子クォートや構文変換を行いません。**外部からのユーザー入力値をこれらのメソッドのSQL文字列へ直接連結することは厳禁**です（値は必ずバインド配列経由で渡してください）。

### 3. `union()` / `unionAll()` と Aura.SqlQuery のバージョン互換性について
`addUnion()` メソッド内の `$mainSelect->fromRaw('(' . $subSelect->getStatement() . ')')` は、お使いの **Aura.SqlQuery のバージョンによっては `UNION` 句の後ろに余分な `FROM` キーワードを出力し、SQL構文エラーになるケース**があります。

実環境で `union()` / `unionAll()` を使用する際は、事前に `toSql()` で生成されるSQLを確認してください。もし構文エラーが発生する場合は、以下のように `where()` 句を利用した生UNION連結方式へ差し替えることで、全DB・全Auraバージョンで確実に動作します。

```php
    private function addUnion(bool \(all, callable\)callback): self {
        \(mainSelect =\)this->ensureSelectQuery();

        \(savedQuery =\)this->currentQuery;
        \(savedGroupContext =\)this->saveWhereGroupContext();

        \$this->currentQuery = null;
        \$this->clearWhereGroupContext();

        try {
            \(callback(\)this);
            \(subSelect =\)this->ensureSelectQuery();
            \(subSql =\)subSelect->getStatement();
            \(subBinds =\)subSelect->getBindValues();
        } finally {
            \(this->currentQuery =\)savedQuery;
            \(this->restoreWhereGroupContext(\)savedGroupContext);
        }

        // Aura.SqlQueryの仕様差異を回避し、生のUNION句として安全に連結
        \(keyword =\)all ? 'UNION ALL' : 'UNION';
        \$mainSelect->where("1=1) {\(keyword} ({\)subSql} AND (1=1");
        foreach (\(subBinds as\)k => \(v) {\)mainSelect->bindValue((string)\(k,\)v);
        }

        return \$this;
    }
```

---

## ライセンス

MIT License
