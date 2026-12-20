<?php
declare(strict_types=1);

namespace ExPDO;

use Aura\Sql\DecoratedPdo;
use Aura\SqlQuery\QueryFactory;
use Aura\SqlQuery\Common\SelectInterface;
use Aura\SqlQuery\Common\InsertInterface;
use Aura\SqlQuery\Common\UpdateInterface;
use Aura\SqlQuery\Common\DeleteInterface;

/**
 * マルチDB対応・SQLインジェクション対策済みメソッドチェーンDBハンドラー（フルコンプリート版）。
 *
 * 【設計アーキテクチャの要点】
 * 1. PHP 7.1〜8.x 完全互換（strict_types有効・すべての引数/戻り値に厳格な型宣言を適用）。
 * 2. 不変エンジン（DecoratedPdo / QueryFactory / Dialect）は $engine に閉じ込め、初期化後の再代入を物理的に禁止。
 * 3. クエリ単位の動的状態は $state（QUERY_STATE）に集約し、専用アクセサ経由でのみ操作。
 * 4. 【責任境界】構文上の安全性（識別子クォート・演算子検証・プレースホルダバインド）のみを保証し、
 *    業務上の振る舞い（全件更新の可否やページ番号の丸め等）は呼び出し側に委ねる。
 */
class ExPDO extends \PDO {
	/**
	 * PDOドライバ名ごとの方言・仕様定義マップ。
	 * - aura  : Aura.SqlQuery の QueryFactory に渡すドライバ識別名
	 * - quote : 識別子（テーブル名・カラム名）を囲むクォート記号 [開始, 終了]
	 * - ilike : 大文字小文字を区別しない曖昧検索用の演算子（PostgreSQLは ILIKE）
	 */
	private const DRIVER_SPECS = [
		'mysql'  => ['aura' => 'Mysql',  'quote' => ['`', '`'], 'ilike' => 'LIKE'],
		'pgsql'  => ['aura' => 'Pgsql',  'quote' => ['"', '"'], 'ilike' => 'ILIKE'],
		'sqlite' => ['aura' => 'Sqlite', 'quote' => ['"', '"'], 'ilike' => 'LIKE'],
		'sqlsrv' => ['aura' => 'Sqlsrv', 'quote' => ['[', ']'], 'ilike' => 'LIKE'],
		'oci'    => ['aura' => 'Common', 'quote' => ['"', '"'], 'ilike' => 'LIKE'],
	];

	/**
	 * WHERE / HAVING / JOIN のON条件で許可する比較演算子のホワイトリスト。
	 * 演算子はSQL構文そのものになるため、プレースホルダではなく定数リストで厳格に検証する。
	 */
	private const ALLOWED_OPERATORS = [
		'=', '!=', '<>', '<', '>', '<=', '>=', 'LIKE', 'NOT LIKE',
	];

	/**
	 * 1クエリごとにリセットされる組み立て状態の初期テンプレート。
	 * - paramCount   : プレースホルダ名（:p_1, :p_2...）の衝突を防ぐ連番カウンタ
	 * - groupDepth   : whereGroup() のネスト深度（0 = 通常、1以上 = 括弧グループ内）
	 * - groupBuffers : グループ深さごとの条件式一時バッファ
	 * - hasGroupBy   : GROUP BY が指定されたかのフラグ（paginate() の総件数算出分岐に使用）
	 */
	private const QUERY_STATE = [
		'paramCount'   => 0,
		'groupDepth'   => 0,
		'groupBuffers' => [],
		'hasGroupBy'   => false,
	];

	/**
	 * コンストラクタで一度だけ初期化される不変のDBエンジンコンテナ（再代入ロック付き）。
	 * @var array{
	 *     aura: DecoratedPdo,
	 *     factory: QueryFactory,
	 *     dialect: array{driver: string, quotePrefix: string, quoteSuffix: string, ilike: string}
	 * }|null
	 */
	private $engine = null;

	/**
	 * 現在組み立て中の Aura.SqlQuery ビルダーオブジェクト。
	 * @var SelectInterface|InsertInterface|UpdateInterface|DeleteInterface|null
	 */
	private $currentQuery = null;

	/**
	 * クエリ組み立て中の一時状態・フラグを保持する連想配列。
	 * @var array{paramCount: int, groupDepth: int, groupBuffers: array<int, array<int, string>>, hasGroupBy: bool}
	 */
	private $state = self::QUERY_STATE;

	// =========================================================================
	// 1. 初期化 ＆ マルチDB接続ファクトリ
	// =========================================================================

	/**
	 * 標準の \PDO::__construct と完全互換のコンストラクタ。
	 * 受け取った引数をそのまま親の \PDO へパススルーし、接続先ドライバに応じた不変エンジンを構築する。
	 *
	 * @param mixed ...$args ($dsn, $username, $password, $options)
	 */
	public function __construct(...$args) {
		// 親のPDOインスタンスを初期化（これにより $this 自体が有効なPDOオブジェクトになる）
		parent::__construct(...$args);

		// 接続先ドライバ名（mysql, pgsql, sqlite等）を取得し、定義マップから仕様を解決
		$driver = strtolower((string)$this->getAttribute(\PDO::ATTR_DRIVER_NAME));
		$spec = self::DRIVER_SPECS[$driver] ?? ['aura' => 'Common', 'quote' => ['"', '"'], 'ilike' => 'LIKE'];

		// 一度初期化したら二度と書き換えられない不変エンジンコンテナへ格納
		$this->initEngine(
			new DecoratedPdo($this),
			new QueryFactory($spec['aura']),
			[
				'driver'      => $driver,
				'quotePrefix' => $spec['quote'][0],
				'quoteSuffix' => $spec['quote'][1],
				'ilike'       => $spec['ilike'],
			]
		);
	}

    /**
     * 設定配列から各DBプロトコル（DSN）を組み立てて ExPDO インスタンスを生成するファクトリメソッド。
     * PHP 8.4以降の標準 PDO::connect() との名前衝突を避けるため fromConfig() を採用。
     *
     * @param array<string, mixed> $config [driver, host, port, dbname, path, username, password, charset, schema, sslmode, foreign_keys, options]
     */
    public static function fromConfig(array $config): self {
        $driver = strtolower((string)($config['driver'] ?? 'mysql'));
        $username = isset($config['username']) ? (string)$config['username'] : null;
        $password = isset($config['password']) ? (string)$config['password'] : null;
        $options = isset($config['options']) && is_array($config['options']) ? $config['options'] : null;

        $instance = new self(self::buildDsn($driver, $config), $username, $password, $options);
        $instance->applyInitialSessionSettings($driver, $config);
        return $instance;
    }

	/**
	 * ドライバ種別に応じた接続プロトコル文字列（DSN）を構築する。
	 *
	 * @param array<string, mixed> $config
	 */
	private static function buildDsn(string $driver, array $config): string {
		$host = (string)($config['host'] ?? '127.0.0.1');
		$dbname = (string)($config['dbname'] ?? '');

		switch ($driver) {
			case 'mysql':
				$port = (int)($config['port'] ?? 3306);
				$charset = (string)($config['charset'] ?? 'utf8mb4');
				return "mysql:host={$host};port={$port};dbname={$dbname};charset={$charset}";
			case 'pgsql':
				$port = (int)($config['port'] ?? 5432);
				$dsn = "pgsql:host={$host};port={$port};dbname={$dbname}";
				return !empty($config['sslmode']) ? "{$dsn};sslmode=" . (string)$config['sslmode'] : $dsn;
			case 'sqlite':
				$path = isset($config['path']) ? (string)$config['path'] : ($dbname !== '' ? $dbname : ':memory:');
				return "sqlite:{$path}";
			case 'sqlsrv':
				$port = (int)($config['port'] ?? 1433);
				return "sqlsrv:Server={$host},{$port};Database={$dbname}";
			default:
				throw new \InvalidArgumentException("Unsupported database driver: {$driver}");
		}
	}

	/**
	 * 接続直後にDB固有の初期セッション設定（PostgreSQLのスキーマ指定やSQLiteの外部キー制約有効化）を適用する。
	 *
	 * @param array<string, mixed> $config
	 */
	private function applyInitialSessionSettings(string $driver, array $config): void {
		if ($driver === 'pgsql' && !empty($config['schema'])) {
			$schema = $this->quoteIdentifier((string)$config['schema']);
			$this->exec("SET search_path TO {$schema}");
		} elseif ($driver === 'sqlite' && isset($config['foreign_keys'])) {
			$flag = ((bool)$config['foreign_keys']) ? 'ON' : 'OFF';
			$this->exec("PRAGMA foreign_keys = {$flag}");
		}
	}

	// =========================================================================
	// 2. クエリ開始（CRUD ＆ バルクインサート ＆ ロック ＆ UNION）
	// =========================================================================

	/**
	 * SELECTクエリを開始する。
	 *
	 * @param string $table テーブル名（"users AS u" のようなエイリアス指定にも対応）
	 * @param array<int, string> $columns 取得するカラム名の配列（デフォルトは全カラム '*'）
	 */
	public function select(string $table, array $columns = ['*']): self {
		$this->resetBuilder();
		$this->currentQuery = $this->factory()->newSelect()
			->from($this->quoteIdentifier($table))
			->cols($this->quoteColumns($columns));
		return $this;
	}

	/**
	 * 集計関数やSQL式（例: "COUNT(*) AS cnt", "SUM(price) AS total"）をクォートせずにSELECT句へ追加する。
	 * ※識別子クォートを通さないため、外部からのユーザー入力値は絶対に渡さないこと。
	 */
	public function selectRaw(string $expression): self {
		$this->ensureSelectQuery()->cols([$expression]);
		return $this;
	}

	/**
	 * SELECT DISTINCT（重複行の除外）を有効・無効化する。
	 */
	public function distinct(bool $flag = true): self {
		$this->ensureSelectQuery()->distinct($flag);
		return $this;
	}

	/**
	 * 排他ロック（SELECT ... FOR UPDATE）を付与する。
	 * トランザクション内で読み取り行の同時更新を防ぎたい場合に使用する。
	 */
	public function forUpdate(bool $flag = true): self {
		$this->ensureSelectQuery()->forUpdate($flag);
		return $this;
	}

	/**
	 * 別のSELECTクエリを UNION（重複排除して縦結合）で連結する。
	 */
	public function union(callable $callback): self {
		return $this->addUnion(false, $callback);
	}

	/**
	 * 別のSELECTクエリを UNION ALL（重複を保持して縦結合）で連結する。
	 */
	public function unionAll(callable $callback): self {
		return $this->addUnion(true, $callback);
	}

	/**
	 * UNION / UNION ALL の共通組み立て処理。
	 * メインクエリの構築状態とグループ化コンテキストを一時退避し、コールバック内でサブクエリを生成して統合する。
	 */
	private function addUnion(bool $all, callable $callback): self {
		$mainSelect = $this->ensureSelectQuery();

		$savedQuery = $this->currentQuery;
		$savedGroupContext = $this->saveWhereGroupContext();
		$savedParamCount = $this->state['paramCount'];

		$this->currentQuery = null;
		$this->clearWhereGroupContext();

		try {
			$callback($this);
			$subSelect = $this->ensureSelectQuery();
			$subSql = $subSelect->getStatement();
			$subBinds = $subSelect->getBindValues();
		} finally {
			$this->currentQuery = $savedQuery;
			$this->restoreWhereGroupContext($savedGroupContext);
			$this->state['paramCount'] = $savedParamCount;
		}

		// サブクエリ側のプレースホルダ名が一意になるよう、プレフィックスを付けてリネーム（:p_1 → :u1_p_1）
		$unionPrefix = $this->nextParam('u') . '_';
		$renamedBinds = [];
		foreach ($subBinds as $key => $val) {
			$oldKey = (string)$key;
			$newKey = $unionPrefix . $oldKey;
			$subSql = preg_replace('/:' . preg_quote($oldKey, '/') . '\b/', ':' . $newKey, $subSql) ?? $subSql;
			$renamedBinds[$newKey] = $val;
		}

		if ($all) {
			$mainSelect->unionAll();
		} else {
			$mainSelect->union();
		}

		$subAlias = $this->quoteIdentifier('expdo_union_' . rtrim($unionPrefix, '_'));
		$mainSelect->cols(['*'])
				->fromRaw("({$subSql}) AS {$subAlias}");

		foreach ($renamedBinds as $k => $v) {
			$mainSelect->bindValue($k, $v);
		}

		return $this;
	}

	/**
	 * 1行のINSERTクエリを開始する。
	 *
	 * @param string $table 挿入先テーブル名
	 * @param array<string, mixed> $data ['カラム名' => 値] の連想配列（値は自動でプレースホルダ化される）
	 */
	public function insert(string $table, array $data): self {
		$this->resetBuilder();
		$this->currentQuery = $this->factory()->newInsert()
			->into($this->quoteIdentifier($table))
			->cols($this->quoteDataKeys($data));
		return $this;
	}

	/**
	 * 複数行データを1回のSQL（バルクインサート）で一括挿入する。
	 * 全行のキー構成と順序を先頭行を基準に厳格チェックし、SQLカラムと値の対応ズレを防ぐ。
	 *
	 * @param string $table 挿入先テーブル名
	 * @param array<int, array<string, mixed>> $rows 連想配列のリスト
	 */
	public function bulkInsert(string $table, array $rows): self {
		$this->resetBuilder();
		$normalizedRows = array_values($rows);
		if (empty($normalizedRows) || !is_array($normalizedRows[0]) || empty($normalizedRows[0])) {
			throw new \InvalidArgumentException('bulkInsert requires a non-empty list of associative arrays.');
		}

		$baseKeys = array_keys($normalizedRows[0]);
		$quotedRows = [];
		foreach ($normalizedRows as $index => $row) {
			if (!is_array($row) || count($row) !== count($baseKeys)) {
				throw new \InvalidArgumentException("Column count mismatch at row index {$index} in bulkInsert.");
			}
			$orderedRow = [];
			foreach ($baseKeys as $key) {
				if (!array_key_exists($key, $row)) {
					throw new \InvalidArgumentException("Missing required column '{$key}' at row index {$index} in bulkInsert.");
				}
				$orderedRow[$this->quoteIdentifier((string)$key)] = $row[$key];
			}
			$quotedRows[] = $orderedRow;
		}

		$this->currentQuery = $this->factory()->newInsert()
			->into($this->quoteIdentifier($table))
			->addRows($quotedRows);
		return $this;
	}

	/**
	 * UPDATEクエリを開始する。
	 *
	 * @param string $table 更新対象テーブル名
	 * @param array<string, mixed> $data ['カラム名' => 更新値] の連想配列
	 */
	public function update(string $table, array $data): self {
		$this->resetBuilder();
		$this->currentQuery = $this->factory()->newUpdate()
			->table($this->quoteIdentifier($table))
			->cols($this->quoteDataKeys($data));
		return $this;
	}

	/**
	 * DELETEクエリを開始する。
	 */
	public function delete(string $table): self {
		$this->resetBuilder();
		$this->currentQuery = $this->factory()->newDelete()
			->from($this->quoteIdentifier($table));
		return $this;
	}

	// =========================================================================
	// 3. JOIN（テーブル結合）
	// =========================================================================

	/**
	 * INNER JOIN（内部結合）を追加する。
	 */
	public function innerJoin(string $table, string $firstCol, string $operator, string $secondCol): self {
		return $this->addJoin('INNER', $table, $firstCol, $operator, $secondCol);
	}

	/**
	 * LEFT JOIN（左外部結合）を追加する。
	 */
	public function leftJoin(string $table, string $firstCol, string $operator, string $secondCol): self {
		return $this->addJoin('LEFT', $table, $firstCol, $operator, $secondCol);
	}

	/**
	 * RIGHT JOIN（右外部結合）を追加する。
	 */
	public function rightJoin(string $table, string $firstCol, string $operator, string $secondCol): self {
		return $this->addJoin('RIGHT', $table, $firstCol, $operator, $secondCol);
	}

	/**
	 * JOIN句の共通組み立て処理。
	 * テーブル名およびON条件の両辺カラム名を識別子としてクォートし、演算子を検証する。
	 */
	private function addJoin(string $type, string $table, string $firstCol, string $operator, string $secondCol): self {
		$select = $this->ensureSelectQuery();
		$op = $this->validateOperator($operator);

		$select->join(
			$type,
			$this->quoteIdentifier($table),
			$this->quoteIdentifier($firstCol) . " {$op} " . $this->quoteIdentifier($secondCol)
		);
		return $this;
	}

	// =========================================================================
	// 4. WHERE条件（AND / OR / IN / NULL / BETWEEN / 方言LIKE / 括弧グループ）
	// =========================================================================

	/**
	 * AND条件のWHERE句を追加する。
	 *
	 * @param mixed $value
	 */
	public function where(string $column, string $operator, $value): self {
		return $this->addWhere('AND', $column, $operator, $value);
	}

	/**
	 * OR条件のWHERE句を追加する。
	 *
	 * @param mixed $value
	 */
	public function orWhere(string $column, string $operator, $value): self {
		return $this->addWhere('OR', $column, $operator, $value);
	}

	/**
	 * 大文字小文字を区別しない曖昧検索を追加する。
	 * DBドライバごとに異なる方言（MySQL等の LIKE / PostgreSQLの ILIKE）を自動選択する。
	 */
	public function whereLike(string $column, string $pattern): self {
		$query = $this->ensureQueryStarted();
		$param = $this->nextParam('like');
		$ilike = $this->getIlikeOperator();

		$this->appendCondition('AND', $this->quoteIdentifier($column) . " {$ilike} :{$param}");
		$query->bindValue($param, $pattern);
		return $this;
	}

	/**
	 * AND条件の WHERE IN (...) を追加する。
	 *
	 * @param array<int, mixed> $values
	 */
	public function whereIn(string $column, array $values): self {
		return $this->addWhereIn('AND', false, $column, $values);
	}

	/**
	 * AND条件の WHERE NOT IN (...) を追加する。
	 *
	 * @param array<int, mixed> $values
	 */
	public function whereNotIn(string $column, array $values): self {
		return $this->addWhereIn('AND', true, $column, $values);
	}

	/**
	 * OR条件の WHERE IN (...) を追加する。
	 *
	 * @param array<int, mixed> $values
	 */
	public function orWhereIn(string $column, array $values): self {
		return $this->addWhereIn('OR', false, $column, $values);
	}

	/**
	 * AND条件の WHERE column IS NULL を追加する。
	 */
	public function whereNull(string $column): self {
		return $this->addWhereNull('AND', false, $column);
	}

	/**
	 * AND条件の WHERE column IS NOT NULL を追加する。
	 */
	public function whereNotNull(string $column): self {
		return $this->addWhereNull('AND', true, $column);
	}

	/**
	 * OR条件の WHERE column IS NULL を追加する。
	 */
	public function orWhereNull(string $column): self {
		return $this->addWhereNull('OR', false, $column);
	}

	/**
	 * OR条件の WHERE column IS NOT NULL を追加する。
	 */
	public function orWhereNotNull(string $column): self {
		return $this->addWhereNull('OR', true, $column);
	}

	/**
	 * AND条件の WHERE column BETWEEN :min AND :max を追加する。
	 *
	 * @param mixed $min
	 * @param mixed $max
	 */
	public function whereBetween(string $column, $min, $max): self {
		$query = $this->ensureQueryStarted();
		$pMin = $this->nextParam('btw');
		$pMax = $this->nextParam('btw');

		$this->appendCondition('AND', $this->quoteIdentifier($column) . " BETWEEN :{$pMin} AND :{$pMax}");
		$query->bindValue($pMin, $min);
		$query->bindValue($pMax, $max);
		return $this;
	}

	/**
	 * 括弧付きのAND条件グループ: AND ( ... ) を追加する（多段ネストにも対応）。
	 */
	public function whereGroup(callable $callback): self {
		return $this->addWhereGroup('AND', $callback);
	}

	/**
	 * 括弧付きのOR条件グループ: OR ( ... ) を追加する（多段ネストにも対応）。
	 */
	public function orWhereGroup(callable $callback): self {
		return $this->addWhereGroup('OR', $callback);
	}

	/**
	 * 括弧付き条件グループの共通処理。
	 * 文字列パースに頼らず、ネスト深度に応じたバッファ配列へ条件式を直接蓄積してから括弧で囲む。
	 */
	private function addWhereGroup(string $boolean, callable $callback): self {
		$this->ensureQueryStarted();
		$depth = $this->enterWhereGroup();

		try {
			$callback($this);
		} finally {
			$conditions = $this->leaveWhereGroup($depth);
		}

		if (!empty($conditions)) {
			$this->appendCondition($boolean, '(' . implode(' ', $conditions) . ')');
		}
		return $this;
	}

	/**
	 * 通常の比較条件（WHERE / OR WHERE）の共通組み立て処理。
	 *
	 * @param mixed $value
	 */
	private function addWhere(string $boolean, string $column, string $operator, $value): self {
		$query = $this->ensureQueryStarted();
		$op = $this->validateOperator($operator);
		$param = $this->nextParam('p');

		$this->appendCondition($boolean, $this->quoteIdentifier($column) . " {$op} :{$param}");
		$query->bindValue($param, $value);
		return $this;
	}

	/**
	 * IS NULL / IS NOT NULL 条件の共通組み立て処理。
	 */
	private function addWhereNull(string $boolean, bool $not, string $column): self {
		$operator = $not ? 'IS NOT NULL' : 'IS NULL';
		return $this->appendCondition($boolean, $this->quoteIdentifier($column) . " {$operator}");
	}

	/**
	 * IN / NOT IN 条件の共通組み立て処理。
	 * Auraのバージョン差異を避けるため、配列の各要素に対して個別のプレースホルダを展開する。
	 *
	 * @param array<int, mixed> $values
	 */
	private function addWhereIn(string $boolean, bool $not, string $column, array $values): self {
		$query = $this->ensureQueryStarted();
		if (empty($values)) {
			throw new \InvalidArgumentException('whereIn / whereNotIn cannot accept an empty array as it produces invalid SQL syntax.');
		}

		$placeholders = [];
		foreach (array_values($values) as $val) {
			$pName = $this->nextParam('in');
			$placeholders[] = ":{$pName}";
			$query->bindValue($pName, $val);
		}

		$keyword = $not ? 'NOT IN' : 'IN';
		$inClause = implode(', ', $placeholders);
		return $this->appendCondition($boolean, $this->quoteIdentifier($column) . " {$keyword} ({$inClause})");
	}

	/**
	 * 組み立てた条件式を「現在のグループバッファ」または「クエリ本体」へ振り分けて追加する。
	 */
	private function appendCondition(string $boolean, string $condition): self {
		$query = $this->ensureQueryStarted();

		if ($this->isInWhereGroup()) {
			$this->pushGroupCondition($boolean, $condition);
		} elseif ($boolean === 'OR') {
			$query->orWhere($condition);
		} else {
			$query->where($condition);
		}

		return $this;
	}

	// =========================================================================
	// 5. 集計条件（GROUP BY / HAVING）・並び替え・ページネーション
	// =========================================================================

	/**
	 * GROUP BY句を追加し、ページネーション用のグループ化フラグを記録する。
	 *
	 * @param array<int, string> $columns
	 */
	public function groupBy(array $columns): self {
		$this->ensureSelectQuery()->groupBy($this->quoteColumns($columns));
		$this->markGroupBy();
		return $this;
	}

	/**
	 * AND条件のHAVING句を追加する。
	 *
	 * @param mixed $value
	 */
	public function having(string $column, string $operator, $value): self {
		return $this->addHaving('AND', $column, $operator, $value);
	}

	/**
	 * OR条件のHAVING句を追加する。
	 *
	 * @param mixed $value
	 */
	public function orHaving(string $column, string $operator, $value): self {
		return $this->addHaving('OR', $column, $operator, $value);
	}

	/**
	 * HAVING / OR HAVING の共通組み立て処理。
	 *
	 * @param mixed $value
	 */
	private function addHaving(string $boolean, string $column, string $operator, $value): self {
		$select = $this->ensureSelectQuery();
		$op = $this->validateOperator($operator);
		$param = $this->nextParam('hav');
		$condition = $this->quoteIdentifier($column) . " {$op} :{$param}";

		if ($boolean === 'OR') {
			$select->orHaving($condition);
		} else {
			$select->having($condition);
		}
		$select->bindValue($param, $value);
		return $this;
	}

	/**
	 * ORDER BY句を追加する。
	 * 単一カラム指定（orderBy('id', 'DESC')）と複数カラム連想配列（orderBy(['a' => 'ASC', 'b' => 'DESC'])）の両対応。
	 *
	 * @param string|array<string, string> $column
	 */
	public function orderBy($column, string $direction = 'ASC'): self {
		$query = $this->ensureQueryStarted();
		if (!is_string($column) && !is_array($column)) {
			throw new \InvalidArgumentException('The first argument of orderBy must be a string or an associative array.');
		}

		$items = is_array($column) ? $column : [$column => $direction];
		$orders = [];

		foreach ($items as $col => $dir) {
			$upperDir = strtoupper(trim((string)$dir));
			if (!in_array($upperDir, ['ASC', 'DESC'], true)) {
				throw new \InvalidArgumentException("Invalid sort direction: {$dir}");
			}
			$orders[] = $this->quoteIdentifier((string)$col) . " {$upperDir}";
		}

		if (!empty($orders)) {
			$query->orderBy($orders);
		}
		return $this;
	}

	/**
	 * LIMIT句（取得上限件数）を設定する。
	 */
	public function limit(int $limit): self {
		$this->ensureSelectQuery()->limit($limit);
		return $this;
	}

	/**
	 * OFFSET句（取得開始位置）を設定する。
	 */
	public function offset(int $offset): self {
		$this->ensureSelectQuery()->offset($offset);
		return $this;
	}

	// =========================================================================
	// 6. 実行・pluck・chunk・集計・ページング・マルチDB UPSERT・トランザクション・生SQL
	// =========================================================================

	/**
	 * SELECTクエリを実行し、全レコードを連想配列のリストで取得する。
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get(): array {
		$this->ensureSelectQuery();
		[$sql, $binds] = $this->compileAndReset();
		return $this->aura()->fetchAll($sql, $binds);
	}

	/**
	 * SELECTクエリを実行し、先頭の1レコードのみを取得する（該当なしの場合は null）。
	 *
	 * @return array<string, mixed>|null
	 */
	public function first(): ?array {
		$this->ensureSelectQuery();
		[$sql, $binds] = $this->compileAndReset();
		$row = $this->aura()->fetchOne($sql, $binds);
		return is_array($row) ? $row : null;
	}

	/**
	 * 先頭1行の指定カラムの値のみをスカラー値で取得する（"users.name" のようなテーブル修飾にも対応）。
	 *
	 * @return mixed
	 */
	public function value(string $column) {
		$row = $this->first();
		if ($row === null) {
			return null;
		}
		if (array_key_exists($column, $row)) {
			return $row[$column];
		}
		$shortKey = strpos($column, '.') !== false ? substr((string)strrchr($column, '.'), 1) : $column;
		return $row[$shortKey] ?? null;
	}

	/**
	 * 指定した1カラム分の値だけを1次元配列（縦配列）で取得する。
	 *
	 * @return array<int, mixed>
	 */
	public function pluck(string $column): array {
		$select = $this->ensureSelectQuery();
		$select->resetCols();
		$select->cols([$this->quoteIdentifier($column)]);

		[$sql, $binds] = $this->compileAndReset();
		return $this->aura()->fetchCol($sql, $binds);
	}

	/**
	 * 条件に一致するレコードが1件以上存在するかを bool で返す。
	 */
	public function exists(): bool {
		return $this->limit(1)->first() !== null;
	}

	/**
	 * 大量レコードを指定件数（$size）ずつ分割取得してコールバックで処理するバッチ用メソッド。
	 * コールバックが false を返した場合は後続ページの取得を中断する。
	 */
	public function chunk(int $size, callable $callback): bool {
		$baseSelect = $this->ensureSelectQuery();
		$page = 1;

		try {
			while (true) {
				$chunkSelect = clone $baseSelect;
				$chunkSelect->limit($size)->offset(($page - 1) * $size);

				$rows = $this->aura()->fetchAll(
					$chunkSelect->getStatement(),
					$chunkSelect->getBindValues()
				);

				if (empty($rows)) {
					break;
				}

				if ($callback($rows, $page) === false) {
					return false;
				}

				if (count($rows) < $size) {
					break;
				}
				$page++;
			}
		} finally {
			$this->resetBuilder();
		}

		return true;
	}

	/**
	 * 現在のSELECT条件を維持したまま、総件数カウントと対象ページのレコード取得をまとめて行う。
	 * GROUP BY を含むクエリの場合はサブクエリでラップして正確な総行数を算出する。
	 *
	 * @return array{data: array<int, array<string, mixed>>, meta: array{total: int, per_page: int, current_page: int, last_page: int}}
	 */
	public function paginate(int $page = 1, int $perPage = 20): array {
		$select = $this->ensureSelectQuery();

		$countSelect = clone $select;
		$countSelect->resetOrderBy();
		$countSelect->limit(0);
		$countSelect->offset(0);

		$binds = $countSelect->getBindValues();
		if ($this->hasGroupBy()) {
			$subSql = $countSelect->getStatement();
			$totalSql = "SELECT COUNT(*) FROM ({$subSql}) AS expdo_count_sub";
		} else {
			$countSelect->resetCols();
			$countSelect->cols(['COUNT(*) AS total_count']);
			$totalSql = $countSelect->getStatement();
		}

		$total = (int)$this->aura()->fetchValue($totalSql, $binds);
		$data = $this->limit($perPage)->offset(($page - 1) * $perPage)->get();

		return [
			'data' => $data,
			'meta' => [
				'total' => $total,
				'per_page' => $perPage,
				'current_page' => $page,
				'last_page' => (int)ceil($total / $perPage),
			],
		];
	}

	/**
	 * 件数カウント（COUNT）を実行して int で返す。
	 */
	public function count(string $column = '*'): int {
		return (int)$this->aggregate('COUNT', $column);
	}

	/**
	 * 合計値（SUM）を実行して返す。
	 *
	 * @return int|float|null
	 */
	public function sum(string $column) {
		$val = $this->aggregate('SUM', $column);
		return $val === null ? null : (is_int($val) ? $val : (float)$val);
	}

	/**
	 * 平均値（AVG）を実行して返す。
	 *
	 * @return int|float|null
	 */
	public function avg(string $column) {
		$val = $this->aggregate('AVG', $column);
		return $val === null ? null : (float)$val;
	}

	/**
	 * 最大値（MAX）を実行して返す。
	 *
	 * @return mixed
	 */
	public function max(string $column) {
		return $this->aggregate('MAX', $column);
	}

	/**
	 * 最小値（MIN）を実行して返す。
	 *
	 * @return mixed
	 */
	public function min(string $column) {
		return $this->aggregate('MIN', $column);
	}

	/**
	 * 各種集計関数（COUNT / SUM / AVG / MAX / MIN）の共通実行ヘルパー。
	 *
	 * @return mixed
	 */
	private function aggregate(string $func, string $column) {
		$select = $this->ensureSelectQuery();
		$qCol = ($column === '*') ? '*' : $this->quoteIdentifier($column);

		$select->resetCols();
		$select->cols(["{$func}({$qCol}) AS agg_val"]);

		[$sql, $binds] = $this->compileAndReset();
		return $this->aura()->fetchValue($sql, $binds);
	}

	/**
	 * INSERT / UPDATE / DELETE クエリを実行し、影響を受けた行数を返す。
	 * 全件更新や全件削除を行うかどうかの判断は呼び出し側の責任に委ねる。
	 */
	public function execute(): int {
		$this->ensureQueryStarted();
		[$sql, $binds] = $this->compileAndReset();
		return $this->aura()->perform($sql, $binds)->rowCount();
	}

	/**
	 * マルチDB対応 UPSERT（一意キーが衝突すればUPDATE、なければINSERT）。
	 * 更新対象カラムが空になるケースの構文エラーもドライバ別に自動回避する。
	 *
	 * @param string $table テーブル名
	 * @param array<string, mixed> $data 挿入・更新する ['カラム名' => 値]
	 * @param array<int, string> $uniqueColumns 一意キーとなるカラム名の配列（PostgreSQL / SQLiteで必須）
	 * @param array<int, string>|null $updateColumns 更新対象カラム配列（nullの場合は一意キー以外の全カラムを更新）
	 */
	public function upsert(string $table, array $data, array $uniqueColumns = ['id'], ?array $updateColumns = null): int {
		$this->resetBuilder();
		if (empty($data)) {
			throw new \InvalidArgumentException('upsert requires non-empty data.');
		}

		$cols = array_keys($data);
		$binds = [];
		$placeholders = [];
		foreach ($cols as $i => $col) {
			$pName = "ups_{$i}";
			$placeholders[] = ":{$pName}";
			$binds[$pName] = $data[$col];
		}

		$targetUpdateCols = $updateColumns ?? array_values(array_diff($cols, $uniqueColumns));
		$sql = $this->buildUpsertSql($table, $cols, $placeholders, $uniqueColumns, $targetUpdateCols);

		return $this->aura()->perform($sql, $binds)->rowCount();
	}

	/**
	 * ドライバ方言に応じた UPSERT SQL文を構築する。
	 *
	 * @param array<int, string> $cols
	 * @param array<int, string> $placeholders
	 * @param array<int, string> $uniqueColumns
	 * @param array<int, string> $targetUpdateCols
	 */
	private function buildUpsertSql(string $table, array $cols, array $placeholders, array $uniqueColumns, array $targetUpdateCols): string {
		$qTable = $this->quoteIdentifier($table);
		$colList = implode(', ', $this->quoteColumns($cols));
		$valList = implode(', ', $placeholders);
		$driver = $this->getDriver();

		if ($driver === 'mysql') {
			if (empty($targetUpdateCols)) {
				$firstCol = $this->quoteIdentifier((string)$cols[0]);
				$updateClause = "{$firstCol} = {$firstCol}";
			} else {
				$updates = array_map(function (string $col): string {
					$qCol = $this->quoteIdentifier($col);
					return "{$qCol} = VALUES({$qCol})";
				}, $targetUpdateCols);
				$updateClause = implode(', ', $updates);
			}
			return "INSERT INTO {$qTable} ({$colList}) VALUES ({$valList}) ON DUPLICATE KEY UPDATE {$updateClause}";
		}

		if ($driver === 'pgsql' || $driver === 'sqlite') {
			$qUnique = implode(', ', $this->quoteColumns($uniqueColumns));
			if (empty($targetUpdateCols)) {
				return "INSERT INTO {$qTable} ({$colList}) VALUES ({$valList}) ON CONFLICT ({$qUnique}) DO NOTHING";
			}
			$updates = array_map(function (string $col): string {
				$qCol = $this->quoteIdentifier($col);
				return "{$qCol} = EXCLUDED.{$qCol}";
			}, $targetUpdateCols);
			return "INSERT INTO {$qTable} ({$colList}) VALUES ({$valList}) ON CONFLICT ({$qUnique}) DO UPDATE SET " . implode(', ', $updates);
		}

		throw new \LogicException("Database driver '{$driver}' does not support upsert.");
	}

	/**
	 * デバッグ用：SQLを実行せずに、現在組み立てられているSQL文とバインド値配列を返す（内部状態は保持する）。
	 *
	 * @return array{sql: string, binds: array<string, mixed>}
	 */
	public function toSql(): array {
		$query = $this->ensureQueryStarted();
		return [
			'sql' => $query->getStatement(),
			'binds' => $query->getBindValues(),
		];
	}

	/**
	 * トランザクションを安全に実行するラッパー。
	 * コールバック内で例外が発生した場合は自動ロールバックして例外を再スローする。
	 *
	 * @return mixed
	 */
	public function transaction(callable $callback) {
		$this->beginTransaction();
		try {
			$result = $callback($this);
			$this->commit();
			return $result;
		} catch (\Throwable $e) {
			if ($this->inTransaction()) {
				$this->rollBack();
			}
			throw $e;
		}
	}

	/**
	 * 生SQLで複数行を取得する（複雑なサブクエリやウィンドウ関数等の逃げ道）。
	 *
	 * @param array<string, mixed> $binds
	 * @return array<int, array<string, mixed>>
	 */
	public function rawFetchAll(string $sql, array $binds = []): array {
		$this->resetBuilder();
		return $this->aura()->fetchAll($sql, $binds);
	}

	/**
	 * 生SQLで1行のみを取得する。
	 *
	 * @param array<string, mixed> $binds
	 * @return array<string, mixed>|null
	 */
	public function rawFetchOne(string $sql, array $binds = []): ?array {
		$this->resetBuilder();
		$row = $this->aura()->fetchOne($sql, $binds);
		return is_array($row) ? $row : null;
	}

	/**
	 * 生SQLで更新系（INSERT / UPDATE / DELETE / DDL）を実行し、影響行数を返す。
	 *
	 * @param array<string, mixed> $binds
	 */
	public function rawExecute(string $sql, array $binds = []): int {
		$this->resetBuilder();
		return $this->aura()->perform($sql, $binds)->rowCount();
	}

	// =========================================================================
	// 7. 不変Engineコンテナ（再代入ロック付き） ＆ QueryState カプセル化アクセサ
	// =========================================================================

	/**
	 * DBエンジンコンテナを一度だけ初期化する（2回目の呼び出しは例外で物理ブロック）。
	 *
	 * @param array{driver: string, quotePrefix: string, quoteSuffix: string, ilike: string} $dialect
	 */
	private function initEngine(DecoratedPdo $aura, QueryFactory $factory, array $dialect): void {
		if ($this->engine !== null) {
			throw new \LogicException('Database engine is already initialized and cannot be redefined.');
		}
		$this->engine = [
			'aura'    => $aura,
			'factory' => $factory,
			'dialect' => $dialect,
		];
	}

	/**
	 * 初期化済みの不変DBエンジンコンテナを返す。
	 *
	 * @return array{
	 *     aura: DecoratedPdo,
	 *     factory: QueryFactory,
	 *     dialect: array{driver: string, quotePrefix: string, quoteSuffix: string, ilike: string}
	 * }
	 */
	private function engine(): array {
		if ($this->engine === null) {
			throw new \LogicException('Database engine has not been initialized.');
		}
		return $this->engine;
	}

	/** Aura.Sql の DecoratedPdo インスタンスを返す */
	private function aura(): DecoratedPdo {
		return $this->engine()['aura'];
	}

	/** Aura.SqlQuery の QueryFactory インスタンスを返す */
	private function factory(): QueryFactory {
		return $this->engine()['factory'];
	}

	/** 接続中の\PDOドライバ名を返す */
	private function getDriver(): string {
		return $this->engine()['dialect']['driver'];
	}

	/** 識別子クォートの開始記号を返す */
	private function getQuotePrefix(): string {
		return $this->engine()['dialect']['quotePrefix'];
	}

	/** 識別子クォートの終了記号を返す */
	private function getQuoteSuffix(): string {
		return $this->engine()['dialect']['quoteSuffix'];
	}

	/** 大文字小文字区別なしLIKE演算子を返す */
	private function getIlikeOperator(): string {
		return $this->engine()['dialect']['ilike'];
	}

	/** 1クエリ単位の組み立て状態を初期値へリセットする */
	private function resetQueryState(): void {
		$this->state = self::QUERY_STATE;
	}

	/** 一意のプレースホルダ名（例: p_1, in_2）を採番して返す */
	private function nextParam(string $prefix): string {
		return $prefix . '_' . (++$this->state['paramCount']);
	}

	/** GROUP BY が設定されたことを状態に記録する */
	private function markGroupBy(): void {
		$this->state['hasGroupBy'] = true;
	}

	/** 現在のクエリに GROUP BY が含まれるかを返す */
	private function hasGroupBy(): bool {
		return $this->state['hasGroupBy'];
	}

	/** WHEREグループ（括弧ネスト）の階層を1つ深め、バッファを初期化する */
	private function enterWhereGroup(): int {
		$depth = ++$this->state['groupDepth'];
		$this->state['groupBuffers'][$depth] = [];
		return $depth;
	}

	/**
	 * 指定階層のWHEREグループを終了し、蓄積された条件式リストを返す。
	 *
	 * @return array<int, string>
	 */
	private function leaveWhereGroup(int $depth): array {
		$conditions = $this->state['groupBuffers'][$depth] ?? [];
		unset($this->state['groupBuffers'][$depth]);
		$this->state['groupDepth']--;
		return $conditions;
	}

	/** 現在 whereGroup() の内部で条件を組み立て中かを判定する */
	private function isInWhereGroup(): bool {
		return $this->state['groupDepth'] > 0;
	}

	/** 現在のグループバッファに条件式を追加する（2つ目以降は AND/OR を前置） */
	private function pushGroupCondition(string $boolean, string $condition): void {
		$depth = $this->state['groupDepth'];
		$prefix = empty($this->state['groupBuffers'][$depth]) ? '' : "{$boolean} ";
		$this->state['groupBuffers'][$depth][] = $prefix . $condition;
	}

	/**
	 * 現在のWHEREグループコンテキストを一時退避用に取得する（UNIONサブクエリ構築用）。
	 *
	 * @return array{groupDepth: int, groupBuffers: array<int, array<int, string>>}
	 */
	private function saveWhereGroupContext(): array {
		return [
			'groupDepth'   => $this->state['groupDepth'],
			'groupBuffers' => $this->state['groupBuffers'],
		];
	}

	/** WHEREグループコンテキストのみを一時クリアする */
	private function clearWhereGroupContext(): void {
		$this->state['groupDepth'] = 0;
		$this->state['groupBuffers'] = [];
	}

	/**
	 * 退避していたWHEREグループコンテキストを復元する。
	 *
	 * @param array{groupDepth: int, groupBuffers: array<int, array<int, string>>} $context
	 */
	private function restoreWhereGroupContext(array $context): void {
		$this->state['groupDepth'] = $context['groupDepth'];
		$this->state['groupBuffers'] = $context['groupBuffers'];
	}

	// =========================================================================
	// 8. 識別子クォート ＆ 内部ヘルパー
	// =========================================================================

	/**
	 * テーブル名・カラム名などの識別子をDB方言に応じたクォート記号で安全に囲む。
	 * "users", "users.id", "users.name AS user_name" 形式を分解して個別にクォートする。
	 */
	private function quoteIdentifier(string $identifier): string {
		$identifier = trim($identifier);
		if ($identifier === '*') {
			return '*';
		}

		// "カラム名 AS エイリアス" の分解
		$parts = preg_split('/\s+AS\s+/i', $identifier);
		if ($parts !== false && count($parts) === 2) {
			return $this->quoteIdentifier($parts[0]) . ' AS ' . $this->quoteSinglePart($parts[1]);
		}

		// "テーブル名.カラム名" の分解
		if (strpos($identifier, '.') !== false) {
			return implode('.', array_map([$this, 'quoteSinglePart'], explode('.', $identifier)));
		}

		return $this->quoteSinglePart($identifier);
	}

	/**
	 * 単一の識別子パーツをクォートする（内部にクォート終了記号が含まれる場合は二重化して無害化）。
	 */
	private function quoteSinglePart(string $part): string {
		$part = trim($part);
		if ($part === '*') {
			return '*';
		}
		$suffix = $this->getQuoteSuffix();
		$escaped = str_replace($suffix, $suffix . $suffix, $part);
		return $this->getQuotePrefix() . $escaped . $suffix;
	}

	/**
	 * カラム名配列の全要素に quoteIdentifier() を適用する。
	 *
	 * @param array<int, string> $columns
	 * @return array<int, string>
	 */
	private function quoteColumns(array $columns): array {
		return array_map([$this, 'quoteIdentifier'], $columns);
	}

	/**
	 * INSERT / UPDATE 用の連想配列 ['カラム名' => 値] のキー部分のみをクォートする。
	 *
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	private function quoteDataKeys(array $data): array {
		$quoted = [];
		foreach ($data as $col => $val) {
			$quoted[$this->quoteIdentifier((string)$col)] = $val;
		}
		return $quoted;
	}

	/**
	 * 比較演算子がホワイトリスト（ALLOWED_OPERATORS）に含まれているか検証する。
	 */
	private function validateOperator(string $operator): string {
		$upper = strtoupper(trim($operator));
		if (!in_array($upper, self::ALLOWED_OPERATORS, true)) {
			throw new \InvalidArgumentException("Operator not allowed: {$operator}");
		}
		return $upper;
	}

	/**
	 * ビルダーのクエリオブジェクトと動的状態をすべて初期化する。
	 */
	private function resetBuilder(): void {
		$this->currentQuery = null;
		$this->resetQueryState();
	}

	/**
	 * クエリが開始済みであることを検証し、現在のビルダーオブジェクトを返す。
	 *
	 * @return SelectInterface|InsertInterface|UpdateInterface|DeleteInterface
	 */
	private function ensureQueryStarted() {
		if ($this->currentQuery === null) {
			throw new \LogicException('No query has been started.');
		}
		return $this->currentQuery;
	}

	/**
	 * 現在のクエリが SELECT であることを検証し、SelectInterface を返す。
	 */
	private function ensureSelectQuery(): SelectInterface {
		$query = $this->ensureQueryStarted();
		if (!$query instanceof SelectInterface) {
			throw new \LogicException('This method can only be used with SELECT queries.');
		}
		return $query;
	}

	/**
	 * 現在のクエリからSQL文とバインド値配列を取り出し、直後に内部状態をリセットして返す。
	 *
	 * @return array{0: string, 1: array<string, mixed>}
	 */
	private function compileAndReset(): array {
		$query = $this->ensureQueryStarted();
		$sql = $query->getStatement();
		$binds = $query->getBindValues();
		$this->resetBuilder();
		return [$sql, $binds];
	}
}
