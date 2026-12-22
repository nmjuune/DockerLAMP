# AGENTS.md — MONSRCH プロジェクト AI 開発・バグ修正ガイドライン（v0.1.12）

このドキュメントは、任意の AI コーディングアシスタント（Gemini / Claude / GPT / Cursor / GitHub Copilot 等）が `MONSRCH.php` のバグ修正・リファクタリング・機能拡張を安全に行うための**絶対遵守ルールと設計仕様書**です。

---

## 1. プロジェクトのアイデンティティと絶対原則

* **完全ゼロベース・単一ファイル完結:**
  * `MONSRCH.php`（現在バージョン: `0.1.12`）は外部フレームワークや Composer パッケージに一切依存しない**純粋 PDO 準拠の単一クラス（`final class MONSRCH`）**です [0.1.13]。
  * **禁止事項:** 外部ライブラリの `use` や `require` を追加してはなりません。PHP 標準拡張（`pdo`, `mysqli`, `pgsql`）のみで完結させてください [0.1.13]。
* **対応 PHP バージョン:**
  * **PHP 7.1 〜 8.x 完全互換**を維持してください [0.1.13]。
  * PHP 8.0 以降専用構文（Union Types `int|string`、名前付き引数、`match` 式、`str_contains()`、`str_starts_with()` 等）は**コード本体では使用禁止**です（PHPDoc コメント内での型表記は可） [0.1.13]。
* **コーディングスタイル:**
  * ファイル先頭は `<?php` + `declare(strict_types=1);` とすること [0.1.13]。
  * インデントは **ハードタブ（1タブ = 4スペース幅）** を使用すること [0.1.13]。
  * クラス・メソッド・関数の開き波括弧 `{` は同じ行の末尾に配置（1TBS / K&R スタイル）すること [0.1.13]。
  * グローバルシンボル（`\PDO`, `\mysqli`, `\PHP_INT_MAX`, `\M_LN2`, `\RuntimeException`, `\InvalidArgumentException`, `\Throwable` 等）は必ず先頭バックスラッシュ付きで完全修飾すること [0.1.13]。

---

## 2. アーキテクチャの不変ルール（壊してはならない設計の柱）

### A. 公開メンバーの厳格カプセル化（定数1個 ＋ メソッド8個のみ）
`public` プロパティは一切公開してはなりません [0.1.13]。公開メンバーは以下の定数とメソッドのみを維持してください [0.1.13]：
* 定数: `MONSRCH::VERSION`（現在値 `'0.1.12'`） [0.1.13]
* メソッド:
  1. `__construct(\PDO \$pdo, string \(tableName, array\)asyncConfig = [], string \(primaryKey = 'id', int\)poolSize = 8)` [0.1.13]
  2. `__destruct()` [0.1.13]
  3. `esc_monsrch(string \(rawSql, array\)params = []): string` [0.1.13]
  4. `exe_monsrch(string \(sql, ?int \)limit = null, int \(scanSliceSize = 0): array` [0.1.13] 5. `exe_monsrch_irow(string \)sql, int \(scanSliceSize = 0): ?array` [0.1.13] 6. `mod_monsrch(string \)sql, int \(scanSliceSize = 0): int` [0.1.13] 7. `sync_monsrch_stats(bool \)asCleanBaseline = false): void` [0.1.13]
  8. `cln_monsrch_void(int \(minGapSize = 0, int\)maxVoids = 20, ?string \(orphanTable = null, ?string \)orphanFkColumn = null, int \(cleanChunkSize = 50000, bool\)reclaimStorage = false): array` [0.1.13]

### B. 探索・更新アルゴリズムの核心（核分裂 × 挟み撃ち × 臨界DIRECT融合 × 空白ワープ）
* 単純な `LIMIT / OFFSET` や単一方向全走査へ書き換えてはなりません [0.1.13]。
* **外側優先キュー順（`buildInitialFissionQueue`）:** 既知の空白区間（`void_map`）を事前除外したうえで、先頭断片と末尾断片の両端挟み撃ち（`ASC` / `DESC`）を最優先でキュー先頭に配置すること [0.1.13]。
* **臨界 `DIRECT` 融合:** 未探索の残り区間が臨界サイズ（`\(criticalSpan`）以下になったら過分裂を打ち切り、キュー末尾へ `DIRECT` モード（`buildDirectFusionSql`）を積んでインデックス範囲スキャン1発で刈り取ること [0.1.13]。  ### C. 正規化3テーブル・4種空間分解カタログ構造 DB全体で共通の正規化3テーブル（`id = table_id` 結合）を維持してください [0.1.13]。 1. **`monsrch_table_stats`（親マスター）:** `id`（PK `table_id`）, `table_name`（`UNIQUE`）, `pk_column`, `row_count`, `min_id`, `max_id`, `cln_void_ratio`（全体空洞率）, `uncleaned_void_ratio`（未清掃VACUUM可能空洞率）, `cln_needs_clean`, `is_alive`, `bloom_blob`, `updated_at` [0.1.13] 2. **`monsrch_void_cln_stats`（未掃除ID空間：清掃待ちキュー）:** `id`, `table_id`, `start_id`, `end_id`, `gap_size`, `cleaned_rows`, `detected_at` [0.1.13] 3. **`monsrch_deleted_spaces`（掃除済みID空間：保護済みワープ地図）:** `id`, `table_id`, `start_id`, `end_id`, `gap_size`, `cleaned_rows`, `cleaned_at` [0.1.13]  * **4種空間分解と分母計算の厳守:** * 論理削除（`state = 0` 等）は実データとして `row_count` に含めます [0.1.13]。 * 掃除推奨フラグ（`cln_needs_clean = 1`）は、全体スパンから「掃除済み保護空間（`monsrch_deleted_spaces`）」を除外したアクティブ母集団に占める未掃除削除割合（`uncleaned_void_ratio >= 0.30`）で判定すること [0.1.13]。 * 新規テーブルの初回登録時（`registerOrLoadTableCatalog`）は `sync_monsrch_stats(true)` を呼び出し、初期スキップ区間を保護済み空間としてベースライン登録すること [0.1.13]。 * 既知の空白区間に新規 `INSERT` が入った場合は、`invalidateOverlappedVoids()` により該当区間を両テーブルから即座に解除すること [0.1.13]。  ---  ## 3. 数学的仕様（7つの核方程式・改変禁止の数理ロジック）  AI がパフォーマンス調整やバグ修正を行う際は、以下の **7つの数理モデル** の定義と境界条件を必ず遵守してください。  1. **最適スキャン幅 $L$ と連鎖核分裂の収束オーダー（`computeOptimalSliceSize`）:** テーブルの生存実データ総数を $N$、非同期並列ソケット数を $W$ としたとき、1端スキャン幅 $L$ と最悪収束ステップ数 $\text{MaxDepth}$ は以下で算出する。  $$L = \min\!\left(2000,\ \max\!\left(50,\ \left\lceil \frac{N}{64 \cdot \max(2, 2W)} \right\rceil\right)\right), \qquad \text{MaxDepth} = \left\lceil \log_2 \left( \frac{N}{2L} \right) \right\rceil = \mathcal{O}(\log N)$$  2. **臨界融合（Critical Fusion）の相転移条件（`\)criticalSpan`）:**
   未探索区間の残り幅 $\Delta_{\text{rem}} = \text{innerHigh} - \text{innerLow} + 1$ が以下の臨界スパン $S_{\text{critical}}$ 以下になった場合、再帰分裂を停止して `DIRECT` モード（単発インデックス範囲スキャン）へ切り替えること。

   $$S_{\text{critical}} = \max(100000,\ 64L)$$

3. **超軽量ブルームフィルタの最適ビット長 $m$ とハッシュ回数 $k$（`initBloomFilter`）:**
   想定件数 $n$、許容誤検知率 $p$ に対して、偽陰性確率（False Negative）を $0$ に保つため以下のビット配列長とダブルハッシュ回数を用いること。

   $$m = \left\lceil -\frac{n \ln p}{(\ln 2)^2} \right\rceil, \qquad k = \max\!\left(1,\ \left\lfloor \frac{m}{n} \ln 2 \right\rceil\right)$$

4. **補集合による 4 種空間直和分解（`subtractKnownVoidsFromRange`）:**
   全体スパン $S = \text{max\_id} - \text{min\_id} + 1$ の領域 $\Omega = [\text{min\_id},\ \text{max\_id}]$ を、生存実データ $A$・未掃除クレーター $U_{\text{crater}}$・バラバラ歯抜け $U_{\text{scatter}}$・掃除済み保護空間 $C$ の 4 領域に分解し、実データ生存島 $I_{\text{active}}$ を補集合として導出すること。

   $$\Omega = A \sqcup U_{\text{crater}} \sqcup U_{\text{scatter}} \sqcup C, \qquad I_{\text{active}} = \Omega \setminus (U_{\text{crater}} \cup C)$$

5. **全体空洞率 $R_{\text{total}}$ と未清掃VACUUM可能空洞率 $R_{\text{uncleaned}}$（`processVoidSpaces` / `executeFissionDelete`）:**
   過去の掃除済み空間 $|C|$ を分母・分子から除外したアクティブ母集団 $S - |C|$ を基準に要清掃フラグを判定すること（閾値 `self::VOID_CLEAN_THRESHOLD = 0.30`）。

   $$R_{\text{total}} = \frac{S - |A|}{S}, \qquad R_{\text{uncleaned}} = \frac{(S - |A|) - |C|}{S - |C|}, \qquad \text{cln\_needs\_clean} = \begin{cases} 1 & (R_{\text{uncleaned}} \ge 0.30) \\ 0 & (R_{\text{uncleaned}} < 0.30) \end{cases}$$

6. **飛び石インデックス跳躍の最小プローブ幅 $G_{\min}$（`processVoidSpaces`）:**
   標準 SQL の `LAG` 全走査（$\mathcal{O}(N)$）を避けるため、最小連続欠番サイズ $G_{\min}$ 単位のインデックスプローブ跳躍で空白区間を特定すること。

   $$G_{\min} = \begin{cases} \max(2,\ \text{minGapSize}) & (\text{minGapSize} > 0) \\ \max(100,\ \lfloor 0.01 \cdot |A| \rfloor) & (\text{minGapSize} \le 0) \end{cases}$$

7. **チャンク分割更新・削除の行ロック上限定理（`computeOptimalChunkSize`）:**
   1チャンクあたりの更新・削除行数を定数上限 $B$ 以下に制限し、残余 ID スパンが $4B$ 以下の場合は事前 `SELECT` を省くダイレクト更新融合へ切り替えること。

   $$B = \min\!\left(5000,\ \max\!\left(200,\ \left\lceil \frac{|A|}{200} \right\rceil\right)\right), \qquad \text{directThreshold} = \max(2000,\ 4B)$$

---

## 4. マルチRDBMS ＆ 非同期ソケットの危険地帯（バグ修正時の最重要チェックポイント）

1. **非同期ソケットの未回収残骸（Commands out of sync 防止）:**
   * `KILL QUERY`（MySQL）や `pg_cancel_query`（PostgreSQL）で早期終了したソケットには必ず `\(this->pool['dirty'][\)idx] = true` を立て、次回クエリ送信前に `drainMysqlSocket()` / `drainPgsqlSocket()` で残骸結果を空読み破棄すること [0.1.13]。
2. **WHERE 句の境界狭小化（`narrowBoundsByWhere`）の論理式安全性:**
   * `OR` や `NOT` が含まれる `WHERE` 句に対しては、部分的な主キー条件だけで全体境界を狭めず、必ず `[\(globalMin,\)globalMax]` をそのまま返すこと [0.1.13]。
3. **5大 RDBMS 方言の互換性維持:**
   * 識別子クォートは必ず `quote_identifier()` を通し、件数制限構文はドライバ別（`LIMIT`, `SELECT TOP`, `FETCH FIRST ... ROWS ONLY`）に分岐すること [0.1.13]。
   * 物理ストレージ回収（`reclaimPhysicalStorage`）はトランザクション内外を確認（PostgreSQL / SQLite の `VACUUM` 制約）して安全に実行すること [0.1.13]。
4. **検証の義務:**
   * 修正後は必ず `php test_vulnerability.php`（またはブラウザから `test_vulnerability.php`）を実行し、**全22テストが `ALL PASSED`（0失敗）** であることを確認してください [0.1.13]。
