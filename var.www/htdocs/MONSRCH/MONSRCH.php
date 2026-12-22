<?php
declare(strict_types=1);

/**
 * MONSRCH (Middle-Out Nucleus SeaRCH)
 *
 * @version 0.1.12
 *
 * 既存のPDOインスタンスのドライバ・セッション環境をそのまま継承し、
 * あらゆるRDBMS（MySQL / PostgreSQL / SQLite / SQL Server / Oracle）において
 * 「核分裂（1/2^n 連鎖分割）＋ 核融合（上下爆縮挟み撃ち）＋ 空白ワープ ＋ 超空洞ボイド清掃」による
 * 超高速検索・更新・メンテナンスを提供する純粋PDO準拠の単一クラスヘルパーエンジン。
 *
 * ============================================================================
 * 【グローバル・システムカタログ構造（正規化3テーブル・2空間分離管理）】
 * ============================================================================
 * 1. monsrch_table_stats (親マスター: テーブルごとに自動採番 table_id を発行)
 *    [id (PK), table_name (UNIQUE), pk_column, row_count, min_id, max_id,
 *     cln_void_ratio (全体空洞率), uncleaned_void_ratio (未清掃VACUUM可能空洞率),
 *     cln_needs_clean (未清掃30%以上で1), is_alive, bloom_blob (生存空間マスター地図), updated_at]
 *       │
 *       ├── 1 : N  ──► 2. monsrch_void_cln_stats (未掃除ID空間：清掃待ちキュー)
 *       │                 [id (PK), table_id (FK), start_id, end_id, gap_size, detected_at]
 *       │
 *       └── 1 : N  ──► 3. monsrch_deleted_spaces (掃除済みID空間：孤児清掃・最適化済み保護地図)
 *                         [id (PK), table_id (FK), start_id, end_id, gap_size, cleaned_rows, cleaned_at]
 *
 * ============================================================================
 * 【設計要件・責任境界】
 * ============================================================================
 * - PHP 7.1 ~ 8.x 完全互換（strict_types=1 / 厳格型宣言）
 * - フレームワーク・外部ライブラリ完全非依存（純粋PDO準拠）
 * - 責任境界: 本クラスは構文上の安全性（esc_monsrch・識別子クォート・演算子検証）のみを保証し、
 *   業務上の振る舞いや直書きSQLの安全性は呼び出し側に委ねる。
 */
final class MONSRCH {
	/**
	 * ライブラリバージョン（セマンティックバージョニング）
	 */
	public const VERSION = '0.1.12';

	/**
	 * PDOドライバ名ごとの識別子クォート記号および大文字小文字無視LIKE（ILIKE）の方言定義。
	 */
	private const DRIVER_SPECS = [
		'mysql'  => ['quote' => ['`', '`'], 'ilike' => 'LIKE'],
		'pgsql'  => ['quote' => ['"', '"'], 'ilike' => 'ILIKE'],
		'sqlite' => ['quote' => ['"', '"'], 'ilike' => 'LIKE'],
		'sqlsrv' => ['quote' => ['[', ']'], 'ilike' => 'LIKE'],
		'oci'    => ['quote' => ['"', '"'], 'ilike' => 'LIKE'],
	];

	/**
	 * 比較演算子の厳格ホワイトリスト。
	 */
	private const ALLOWED_OPERATORS = [
		'=', '!=', '<>', '<', '>', '<=', '>=', 'LIKE', 'NOT LIKE',
	];

	/**
	 * 掃除推奨（cln_needs_clean = 1）を自動セットする「未清掃VACUUM可能空洞率」の閾値（30%）。
	 * ※論理削除（state=0等）は実データとして row_count に含まれ、未清掃の物理欠番のみが対象となる。
	 */
	private const VOID_CLEAN_THRESHOLD = 0.30;

	/** @var \PDO 呼び出し側から渡された基準PDOハンドラー */
	private $pdo;

	/**
	 * DB環境・グローバルカタログ3テーブル・不変の対象テーブル名・初期化状態の統合コンテキスト。
	 *
	 * @var array<string, mixed>
	 */
	private $context = [
		'driver'        => 'mysql',
		'spec'          => [],
		'db'            => '',
		'table'         => '',
		'table_id'      => 0,
		'stats_table'   => 'monsrch_table_stats',
		'void_table'    => 'monsrch_void_cln_stats', // 未掃除ID空間（清掃待ち）
		'deleted_table' => 'monsrch_deleted_spaces', // 掃除済みID空間（保護済み）
		'void_map'      => [],                       // 未掃除＋掃除済みを統合したメモリ上の高速ワープ地図
		'pk'            => 'id',
		'error_mode'    => \PDO::ERRMODE_EXCEPTION,
		'initialized'   => false,
	];

	/**
	 * 非同期並列ソケットプール管理（MySQL: mysqli / PostgreSQL: pg_connect）。
	 *
	 * @var array<string, mixed>
	 */
	private $pool = [
		'sockets'     => [],
		'backend_ids' => [],
		'dirty'       => [],
		'config'      => [],
	];

	/**
	 * メモリ上の超軽量ブルームフィルタ設定・状態（デフォルト: 100万件・誤検知率1% ≒ 約1.14MB）。
	 *
	 * @var array<string, mixed>
	 */
	private $bloom = [
		'expected_items'      => 1000000,
		'false_positive_rate' => 0.01,
		'bits'                => '',
		'size'                => 0,
		'hashes'              => 0,
		'reliable'            => true,
	];

	/**
	 * MONSRCH インスタンスを初期化し、PDO環境の継承・グローバルカタログ登録・ブルーム復元を行う。
	 *
	 * @param \PDO $pdo 既存のPDOハンドラーインスタンス
	 * @param string $tableName 検索・管理対象となる元テーブル名
	 * @param array<string, mixed> $asyncConfig 【任意】非同期ソケット用の接続情報
	 * @param string $primaryKey 分裂基準となる数値型主キーカラム名（デフォルト: 'id'）
	 * @param int $poolSize 核分裂並列ソケット数（デフォルト: 8、最小: 2）
	 */
	public function __construct(
		\PDO $pdo,
		string $tableName,
		array $asyncConfig = [],
		string $primaryKey = 'id',
		int $poolSize = 8
	) {
		$this->pdo = $pdo;
		$this->context['error_mode'] = (int)$pdo->getAttribute(\PDO::ATTR_ERRMODE);
		$this->context['table'] = trim($tableName);
		$this->context['pk'] = trim($primaryKey);
		$this->pool['config'] = $asyncConfig;

		$detectedDriver = strtolower((string)$pdo->getAttribute(\PDO::ATTR_DRIVER_NAME));
		if (!isset(self::DRIVER_SPECS[$detectedDriver])) {
			$this->handleError("Unsupported PDO driver: {$detectedDriver}");
			return;
		}
		$this->context['driver'] = $detectedDriver;
		$this->context['spec'] = self::DRIVER_SPECS[$detectedDriver];

		$sessionInfo = $this->inspectPdoSession();
		if ($sessionInfo === null) {
			return;
		}
		$this->context['db'] = (string)$sessionInfo['db_name'];

		if (!empty($asyncConfig)) {
			if (!$this->initAsyncPool($sessionInfo, max(2, $poolSize))) {
				return;
			}
		}

		// グローバル管理3テーブル (monsrch_table_stats / monsrch_void_cln_stats / monsrch_deleted_spaces) の存在保証
		if (!$this->ensureGlobalCatalogTables()) {
			return;
		}

		if (!$this->assertTargetTableExists()) {
			return;
		}

		$this->initBloomFilter(
			(int)$this->bloom['expected_items'],
			(float)$this->bloom['false_positive_rate']
		);

		$this->context['initialized'] = true;
		if (!$this->registerOrLoadTableCatalog()) {
			$this->context['initialized'] = false;
			return;
		}
	}

	/**
	 * デストラクタ：確保した非同期並列ソケットプールを確実にクローズしてリソースを解放する。
	 */
	public function __destruct() {
		foreach ($this->pool['sockets'] as $conn) {
			if ($this->context['driver'] === 'mysql' && $conn instanceof \mysqli) {
				@$conn->close();
			} elseif ($this->context['driver'] === 'pgsql' && (is_resource($conn) || is_object($conn))) {
				@pg_close($conn);
			}
		}
		$this->pool['sockets'] = [];
		$this->pool['backend_ids'] = [];
		$this->pool['dirty'] = [];
	}

	private function quote_identifier(string $identifier): string {
		if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*(\.[a-zA-Z_][a-zA-Z0-9_]*)?$/', $identifier)) {
			$this->handleError("Invalid SQL identifier: {$identifier}", \InvalidArgumentException::class);
			return '';
		}

		$open = $this->context['spec']['quote'][0];
		$close = $this->context['spec']['quote'][1];

		$parts = explode('.', $identifier);
		$quoted = array_map(static function (string $part) use ($open, $close): string {
			$escaped = str_replace($close, $close . $close, $part);
			return $open . $escaped . $close;
		}, $parts);

		return implode('.', $quoted);
	}

	private function validate_operator(string $operator): string {
		$upper = strtoupper(trim($operator));
		if ($upper === 'ILIKE') {
			return (string)$this->context['spec']['ilike'];
		}
		if (!in_array($upper, self::ALLOWED_OPERATORS, true)) {
			$this->handleError("Disallowed SQL operator: {$operator}", \InvalidArgumentException::class);
			return '';
		}
		return $upper;
	}

	private function buildDirectFusionSql(
		string $selectClause,
		string $whereClause,
		int $low,
		int $high,
		int $targetLimit
	): string {
		$qTable = $this->quote_identifier($this->context['table']);
		$qPk = $this->quote_identifier($this->context['pk']);
		$projectedSelect = $this->ensurePkInSelectClause($selectClause, $qTable, $qPk);
		$limitClause = ($targetLimit < \PHP_INT_MAX) ? $targetLimit : 0;

		if ($this->context['driver'] === 'sqlsrv') {
			$top = ($limitClause > 0) ? "TOP {$limitClause} " : '';
			return "SELECT {$top}{$projectedSelect}, 1 AS __monsrch_matched FROM {$qTable} "
				 . "WHERE {$qPk} BETWEEN {$low} AND {$high} AND ({$whereClause})";
		}
		if ($this->context['driver'] === 'oci') {
			$fetch = ($limitClause > 0) ? " FETCH FIRST {$limitClause} ROWS ONLY" : '';
			return "SELECT {$projectedSelect}, 1 AS __monsrch_matched FROM {$qTable} "
				 . "WHERE {$qPk} BETWEEN {$low} AND {$high} AND ({$whereClause}){$fetch}";
		}
		$lim = ($limitClause > 0) ? " LIMIT {$limitClause}" : '';
		return "SELECT {$projectedSelect}, 1 AS __monsrch_matched FROM {$qTable} "
			 . "WHERE {$qPk} BETWEEN {$low} AND {$high} AND ({$whereClause}){$lim}";
	}

	// =========================================================================
	// クラスの公開メソッド（利用者が直接呼び出すメソッド群：すべて *_monsrch* で統一）
	// =========================================================================

	public function esc_monsrch(string $rawSql, array $params = []): string {
		if (trim($rawSql) === '') {
			$this->handleError('SQL query string cannot be empty.', \InvalidArgumentException::class);
			return '';
		}

		$trimmed = rtrim($rawSql, " \t\n\r\0\x0B;");
		if (strpos($trimmed, ';') !== false) {
			$this->handleError('Multiple SQL statements (semicolon) are strictly prohibited.', \InvalidArgumentException::class);
			return '';
		}

		if ($this->context['driver'] !== 'pgsql') {
			$replaced = preg_replace('/\bILIKE\b/i', (string)$this->context['spec']['ilike'], $trimmed);
			if ($replaced !== null) {
				$trimmed = $replaced;
			}
		}

		$pattern = "/('(?:\\\\.|[^'\\\\])*'|\"(?:\\\\.|[^\"\\\\])*\"|\?|:[a-zA-Z_][a-zA-Z0-9_]*)/";
		$positionalIndex = 0;
		$hasError = false;

		$compiled = preg_replace_callback($pattern, function (array $matches) use ($params, &$positionalIndex, &$hasError): string {
			$token = $matches[0];

			if ($token[0] === "'" || $token[0] === '"') {
				return $token;
			}

			if ($token === '?') {
				if (!array_key_exists($positionalIndex, $params)) {
					$hasError = true;
					$this->handleError("Missing positional parameter at index {$positionalIndex}.", \InvalidArgumentException::class);
					return '';
				}
				$val = $params[$positionalIndex];
				$positionalIndex++;
				return $this->quoteValue($val, $hasError);
			}

			$keyWithColon = $token;
			$keyWithoutColon = substr($token, 1);

			if (array_key_exists($keyWithColon, $params)) {
				return $this->quoteValue($params[$keyWithColon], $hasError);
			}
			if (array_key_exists($keyWithoutColon, $params)) {
				return $this->quoteValue($params[$keyWithoutColon], $hasError);
			}

			$hasError = true;
			$this->handleError("Missing named parameter: {$token}", \InvalidArgumentException::class);
			return '';
		}, $trimmed);

		if ($hasError || $compiled === null) {
			return '';
		}

		return $compiled;
	}

	public function exe_monsrch(string $sql, ?int $limit = null, int $scanSliceSize = 0): array {
		if (!$this->context['initialized']) {
			return [];
		}

		$parsed = $this->parseSelectSql($sql);
		if ($parsed === null) {
			return [];
		}

		if ($this->bloom['reliable'] && $parsed['pk_eq_value'] !== null && !$this->bloomMightContain((string)$parsed['pk_eq_value'])) {
			return [];
		}

		$stats = $this->fetchStats();
		if ($stats === null || $stats['row_count'] === 0 || $stats['is_alive'] === 0) {
			return [];
		}

		[$effectiveMin, $effectiveMax] = $this->narrowBoundsByWhere($parsed['where_clause'], $stats['min_id'], $stats['max_id']);
		if ($effectiveMin > $effectiveMax) {
			return [];
		}

		$candidates = [];
		if ($limit !== null && $limit > 0) {
			$candidates[] = $limit;
		}
		if ($parsed['limit'] !== null && $parsed['limit'] > 0) {
			$candidates[] = $parsed['limit'];
		}
		$effectiveLimit = !empty($candidates) ? min($candidates) : \PHP_INT_MAX;

		$resolvedSlice = ($scanSliceSize > 0)
			? max(10, $scanSliceSize)
			: $this->computeOptimalSliceSize($stats['row_count']);

		return $this->executeFissionSelect(
			$parsed['select_clause'],
			$parsed['where_clause'],
			$effectiveMin,
			$effectiveMax,
			$effectiveLimit,
			$resolvedSlice
		);
	}

	public function exe_monsrch_irow(string $sql, int $scanSliceSize = 0): ?array {
		$rows = $this->exe_monsrch($sql, 1, $scanSliceSize);
		return isset($rows[0]) ? $rows[0] : null;
	}

	public function mod_monsrch(string $sql, int $scanSliceSize = 0): int {
		if (!$this->context['initialized']) {
			return 0;
		}

		$trimmed = ltrim($sql);
		if (preg_match('/^(INSERT|UPDATE|DELETE|TRUNCATE)\b/i', $trimmed, $m) !== 1) {
			$this->handleError('Unsupported SQL statement passed to mod_monsrch(). Allowed: INSERT, UPDATE, DELETE, TRUNCATE.');
			return 0;
		}

		$command = strtoupper($m[1]);

		if ($command === 'INSERT') {
			return $this->executeInsert($trimmed);
		}
		if ($command === 'TRUNCATE') {
			return $this->executeTruncate($trimmed);
		}

		$stats = $this->fetchStats();
		$rowCount = ($stats !== null) ? $stats['row_count'] : 0;
		$resolvedChunk = ($scanSliceSize > 0)
			? max(50, $scanSliceSize)
			: $this->computeOptimalChunkSize($rowCount);

		if ($command === 'UPDATE') {
			return $this->executeFissionUpdate($trimmed, $resolvedChunk);
		}
		if ($command === 'DELETE') {
			return $this->executeFissionDelete($trimmed, $resolvedChunk);
		}

		return 0;
	}

	/**
	 * グローバルカタログ・ブルームフィルタ・未掃除ID空間（monsrch_void_cln_stats）を実データと再同期する。
	 * 既に掃除済み（monsrch_deleted_spaces）として保護されている空間は維持し、未掃除空間のみを再検出する。
	 */
	public function sync_monsrch_stats(bool $asCleanBaseline = false): void {
		if (!$this->context['initialized'] || (int)$this->context['table_id'] <= 0) {
			return;
		}

		if (!$this->assertTargetTableExists()) {
			return;
		}

		$qTable = $this->quote_identifier($this->context['table']);
		$qPk = $this->quote_identifier($this->context['pk']);
		$qStats = $this->quote_identifier($this->context['stats_table']);
		$tableId = (int)$this->context['table_id'];

		$stmt = $this->pdo->query(
			"SELECT COUNT(*) AS cnt, COALESCE(MIN({$qPk}), 0) AS min_id, COALESCE(MAX({$qPk}), 0) AS max_id FROM {$qTable}"
		);
		$row = $stmt ? $stmt->fetch(\PDO::FETCH_ASSOC) : false;
		if (!is_array($row)) {
			return;
		}

		$rowCount = (int)$row['cnt'];
		$minId = (int)$row['min_id'];
		$maxId = (int)$row['max_id'];
		$voidRatio = $this->calculateVoidRatio($rowCount, $minId, $maxId);

		$this->initBloomFilter(
			max((int)$this->bloom['expected_items'], $rowCount * 2),
			(float)$this->bloom['false_positive_rate']
		);
		if ($rowCount > 0) {
			$idStmt = $this->pdo->query("SELECT {$qPk} FROM {$qTable}");
			if ($idStmt) {
				while (($idVal = $idStmt->fetchColumn()) !== false) {
					$this->bloomAdd((string)$idVal);
				}
			}
		}

		$this->bloom['reliable'] = true;
		$this->persistBloomAndStats($qStats, $tableId, $rowCount, $minId, $maxId, $voidRatio, 0.0, 0);

		if ($rowCount > 0) {
			// $asCleanBaseline = true（新規テーブル初期登録）の場合は初期空白を保護済み空間として登録（清掃実行はせず空間登録のみ）
			$this->processVoidSpaces($asCleanBaseline, 0, 30, null, null, 50000, false);
		} else {
			$qVoid = $this->quote_identifier($this->context['void_table']);
			$qDeleted = $this->quote_identifier($this->context['deleted_table']);
			$this->pdo->prepare("DELETE FROM {$qVoid} WHERE table_id = :tid")->execute([':tid' => $tableId]);
			$this->pdo->prepare("DELETE FROM {$qDeleted} WHERE table_id = :tid")->execute([':tid' => $tableId]);
			$this->context['void_map'] = [];
		}
	}

	/**
	 * 【超空洞ボイド清掃＆孤児データ削除＆ストレージ物理最適化】
	 * 未掃除ID空間（monsrch_void_cln_stats）の空白区間をすべて清掃し、
	 * 掃除済みID空間（monsrch_deleted_spaces）へ昇格・記録する。
	 *
	 * @param int $minGapSize 最小連続欠番サイズ（0以下の場合は実データ総数の1%を自動採用）
	 * @param int $maxVoids 検出する空白区間の最大数
	 * @param string|null $orphanTable 【任意】孤児データを削除する子テーブル名
	 * @param string|null $orphanFkColumn 【任意】子テーブルの参照カラム名
	 * @param int $cleanChunkSize 子テーブル削除時のチャンクID幅
	 * @param bool $reclaimStorage 【任意】true の場合、VACUUM ANALYZE / OPTIMIZE TABLE 等で物理断片化を回収
	 * @return array<int, array{table_id: int, start_id: int, end_id: int, gap_size: int, cleaned_rows: int}>
	 */
	public function cln_monsrch_void(
		int $minGapSize = 0,
		int $maxVoids = 20,
		?string $orphanTable = null,
		?string $orphanFkColumn = null,
		int $cleanChunkSize = 50000,
		bool $reclaimStorage = false
	): array {
		if (!$this->context['initialized'] || (int)$this->context['table_id'] <= 0) {
			return [];
		}

		return $this->processVoidSpaces(true, $minGapSize, $maxVoids, $orphanTable, $orphanFkColumn, $cleanChunkSize, $reclaimStorage);
	}

	// =========================================================================
	// 内部コア：未掃除・掃除済み 2空間分離管理エンジン
	// =========================================================================

	private function processVoidSpaces(
		bool $performClean,
		int $minGapSize = 0,
		int $maxVoids = 30,
		?string $orphanTable = null,
		?string $orphanFkColumn = null,
		int $cleanChunkSize = 50000,
		bool $reclaimStorage = false
	): array {
		$stats = $this->fetchStats();
		if ($stats === null || $stats['row_count'] === 0 || $stats['is_alive'] === 0) {
			return [];
		}

		$tableId = (int)$this->context['table_id'];
		$qVoid = $this->quote_identifier($this->context['void_table']);
		$qDeleted = $this->quote_identifier($this->context['deleted_table']);
		$qStats = $this->quote_identifier($this->context['stats_table']);
		$qTable = $this->quote_identifier($this->context['table']);
		$qPk = $this->quote_identifier($this->context['pk']);

		// 既存の「掃除済みID空間 (monsrch_deleted_spaces)」を取得
		$cleanedMap = [];
		$exStmt = $this->pdo->prepare("SELECT start_id, end_id, cleaned_rows, cleaned_at FROM {$qDeleted} WHERE table_id = :tid");
		$exStmt->execute([':tid' => $tableId]);
		foreach ($exStmt->fetchAll(\PDO::FETCH_ASSOC) as $er) {
			$cleanedMap[$er['start_id'] . ':' . $er['end_id']] = $er;
		}

		$minGap = ($minGapSize > 0)
			? max(2, $minGapSize)
			: max(100, (int)floor($stats['row_count'] * 0.01));
		$limitVoids = max(1, $maxVoids);

		$qOrphanTable = null;
		$qOrphanCol = null;
		if ($performClean && $orphanTable !== null && $orphanFkColumn !== null) {
			$qOrphanTable = $this->quote_identifier($orphanTable);
			$qOrphanCol = $this->quote_identifier($orphanFkColumn);
			if ($qOrphanTable === '' || $qOrphanCol === '') {
				return [];
			}
		}

		$uncleanedList = [];
		$cleanedList = [];
		$returnList = [];

		$cur = $stats['min_id'];
		$maxId = $stats['max_id'];

		while ($cur < $maxId && (count($uncleanedList) + count($cleanedList)) < $limitVoids) {
			$probeTarget = $cur + $minGap;
			if ($probeTarget > $maxId) {
				break;
			}

			if ($this->hasAnyRecordInRange($qTable, $qPk, $cur + 1, $probeTarget)) {
				$nextAnchor = $this->findNearestRecordAtOrBefore($qTable, $qPk, $cur + 1, $probeTarget);
				$cur = ($nextAnchor !== null && $nextAnchor > $cur) ? $nextAnchor : $probeTarget;
				continue;
			}

			$voidStart = $cur + 1;
			$nextRealId = $this->findFirstRecordAfter($qTable, $qPk, $probeTarget, $maxId);
			$voidEnd = ($nextRealId !== null) ? ($nextRealId - 1) : $maxId;
			$gapSize = $voidEnd - $voidStart + 1;

			if ($gapSize >= $minGap) {
				$key = "{$voidStart}:{$voidEnd}";
				if (isset($cleanedMap[$key])) {
					// すでに掃除済みID空間として保護されている区間
					$item = [
						'table_id'     => $tableId,
						'start_id'     => $voidStart,
						'end_id'       => $voidEnd,
						'gap_size'     => $gapSize,
						'cleaned_rows' => (int)$cleanedMap[$key]['cleaned_rows'],
						'cleaned_at'   => $cleanedMap[$key]['cleaned_at'],
					];
					$cleanedList[] = $item;
					$returnList[] = [
						'table_id'     => $tableId,
						'start_id'     => $voidStart,
						'end_id'       => $voidEnd,
						'gap_size'     => $gapSize,
						'cleaned_rows' => (int)$cleanedMap[$key]['cleaned_rows'],
					];
				} elseif ($performClean) {
					// 未掃除ID空間を今回清掃し、掃除済みID空間（monsrch_deleted_spaces）へ昇格
					$cleanedRows = 0;
					if ($qOrphanTable !== null && $qOrphanCol !== null) {
						$cleanedRows = $this->purgeOrphanRange(
							$qOrphanTable,
							$qOrphanCol,
							$voidStart,
							$voidEnd,
							max(1000, $cleanChunkSize)
						);
					}
					$cleanedList[] = [
						'table_id'     => $tableId,
						'start_id'     => $voidStart,
						'end_id'       => $voidEnd,
						'gap_size'     => $gapSize,
						'cleaned_rows' => $cleanedRows,
						'cleaned_at'   => '__NOW__',
					];
					$returnList[] = [
						'table_id'     => $tableId,
						'start_id'     => $voidStart,
						'end_id'       => $voidEnd,
						'gap_size'     => $gapSize,
						'cleaned_rows' => $cleanedRows,
					];
				} else {
					// 検出のみ（sync_monsrch_stats時）：未掃除ID空間（monsrch_void_cln_stats）へ登録
					$uncleanedList[] = [
						'table_id' => $tableId,
						'start_id' => $voidStart,
						'end_id'   => $voidEnd,
						'gap_size' => $gapSize,
					];
					$returnList[] = [
						'table_id'     => $tableId,
						'start_id'     => $voidStart,
						'end_id'       => $voidEnd,
						'gap_size'     => $gapSize,
						'cleaned_rows' => 0,
					];
				}
			}

			if ($nextRealId === null) {
				break;
			}
			$cur = $nextRealId;
		}

		$nowExpr = $this->getSqlNowExpression();

		// 1. 未掃除ID空間テーブル (monsrch_void_cln_stats) の洗い替え
		$this->pdo->prepare("DELETE FROM {$qVoid} WHERE table_id = :tid")->execute([':tid' => $tableId]);
		if (!empty($uncleanedList)) {
			$insVoid = $this->pdo->prepare(
				"INSERT INTO {$qVoid} (table_id, start_id, end_id, gap_size, detected_at) VALUES (:tid, :s, :e, :g, {$nowExpr})"
			);
			foreach ($uncleanedList as $u) {
				$insVoid->execute([
					':tid' => $tableId,
					':s'   => $u['start_id'],
					':e'   => $u['end_id'],
					':g'   => $u['gap_size'],
				]);
			}
		}

		// 2. 掃除済みID空間テーブル (monsrch_deleted_spaces) の洗い替え
		$this->pdo->prepare("DELETE FROM {$qDeleted} WHERE table_id = :tid")->execute([':tid' => $tableId]);
		$cleanedGapTotal = 0;
		foreach ($cleanedList as $c) {
			$cleanedGapTotal += (int)$c['gap_size'];
			if ($c['cleaned_at'] === '__NOW__') {
				$insDel = $this->pdo->prepare(
					"INSERT INTO {$qDeleted} (table_id, start_id, end_id, gap_size, cleaned_rows, cleaned_at) VALUES (:tid, :s, :e, :g, :c, {$nowExpr})"
				);
				$insDel->execute([
					':tid' => $tableId,
					':s'   => $c['start_id'],
					':e'   => $c['end_id'],
					':g'   => $c['gap_size'],
					':c'   => $c['cleaned_rows'],
				]);
			} else {
				$insDel = $this->pdo->prepare(
					"INSERT INTO {$qDeleted} (table_id, start_id, end_id, gap_size, cleaned_rows, cleaned_at) VALUES (:tid, :s, :e, :g, :c, :cat)"
				);
				$insDel->execute([
					':tid' => $tableId,
					':s'   => $c['start_id'],
					':e'   => $c['end_id'],
					':g'   => $c['gap_size'],
					':c'   => $c['cleaned_rows'],
					':cat' => $c['cleaned_at'],
				]);
			}
		}

		$this->reloadVoidMapFromDb();

		// 3. 4種空間分解に基づく正確な空洞率の算出
		//    全体スパン = 生存実データ + 未掃除削除領域(クレーター+バラバラ歯抜け) + 掃除済み保護空間
		$span = max(1, $stats['max_id'] - $stats['min_id'] + 1);
		$totalDeletedGap = max(0, $span - $stats['row_count']);
		$totalVoidRatio = min(1.0, $totalDeletedGap / $span);

		// 未清掃の削除実データ総数（連続クレーター + バラバラ歯抜けの合計）
		$uncleanedDeletedGap = max(0, $totalDeletedGap - $cleanedGapTotal);
		// 清掃対象となるアクティブ母集団（全体スパンから掃除済み保護空間を除いた領域）
		$cleanablePopulation = max(1, $span - $cleanedGapTotal);

		// 明示的に清掃実行した直後($performClean=true)は未清掃率0%、検出・再同期時は未清掃削除割合を算出
		$uncleanedRatio = $performClean ? 0.0 : min(1.0, $uncleanedDeletedGap / $cleanablePopulation);
		$needsClean = ($uncleanedRatio >= self::VOID_CLEAN_THRESHOLD) ? 1 : 0;

		$updStats = $this->pdo->prepare(
			"UPDATE {$qStats} SET cln_void_ratio = :tr, uncleaned_void_ratio = :ur, cln_needs_clean = :nc, updated_at = {$nowExpr} WHERE id = :tid"
		);
		$updStats->execute([
			':tr'  => $totalVoidRatio,
			':ur'  => $uncleanedRatio,
			':nc'  => $needsClean,
			':tid' => $tableId,
		]);

		if ($performClean && $reclaimStorage) {
			$this->reclaimPhysicalStorage($qTable);
			if ($qOrphanTable !== null) {
				$this->reclaimPhysicalStorage($qOrphanTable);
			}
		}

		return $returnList;
	}

	private function computeOptimalSliceSize(int $rowCount): int {
		$workers = max(2, count($this->pool['sockets']) * 2);
		$estimated = (int)ceil($rowCount / ($workers * 64));
		return max(50, min(2000, $estimated));
	}

	private function computeOptimalChunkSize(int $rowCount): int {
		if ($rowCount <= 0) {
			return 500;
		}
		$estimated = (int)ceil($rowCount / 200);
		return max(200, min(5000, $estimated));
	}

	private function buildEdgeSliceSql(
		string $selectClause,
		string $whereClause,
		int $low,
		int $high,
		string $dir,
		int $scanLimit,
		int $targetLimit
	): string {
		$qTable = $this->quote_identifier($this->context['table']);
		$qPk = $this->quote_identifier($this->context['pk']);
		$qEdge = $this->quote_identifier('monsrch_edge');

		$openQ = preg_quote($this->context['spec']['quote'][0], '/');
		$closeQ = preg_quote($this->context['spec']['quote'][1], '/');
		$tblEsc = preg_quote($this->context['table'], '/');
		$tblPrefixPattern = '/(?:' . $openQ . ')?' . $tblEsc . '(?:' . $closeQ . ')?\./i';

		$cleanSelect = preg_replace($tblPrefixPattern, $qEdge . '.', $selectClause) ?? $selectClause;
		$cleanWhere = preg_replace($tblPrefixPattern, $qEdge . '.', $whereClause) ?? $whereClause;

		$projectedSelect = $this->ensurePkInSelectClause($cleanSelect, $qEdge, $qPk);

		if ($this->context['driver'] === 'sqlsrv') {
			return "SELECT TOP {$scanLimit} {$projectedSelect}, "
				 . "CASE WHEN ({$cleanWhere}) THEN 1 ELSE 0 END AS __monsrch_matched "
				 . "FROM (SELECT TOP {$scanLimit} * FROM {$qTable} WHERE {$qPk} BETWEEN {$low} AND {$high} ORDER BY {$qPk} {$dir}) AS {$qEdge}";
		}

		if ($this->context['driver'] === 'oci') {
			return "SELECT {$projectedSelect}, "
				 . "CASE WHEN ({$cleanWhere}) THEN 1 ELSE 0 END AS __monsrch_matched "
				 . "FROM (SELECT * FROM {$qTable} WHERE {$qPk} BETWEEN {$low} AND {$high} ORDER BY {$qPk} {$dir} FETCH FIRST {$scanLimit} ROWS ONLY) {$qEdge}";
		}

		return "SELECT {$projectedSelect}, "
			 . "CASE WHEN ({$cleanWhere}) THEN 1 ELSE 0 END AS __monsrch_matched "
			 . "FROM (SELECT * FROM {$qTable} WHERE {$qPk} BETWEEN {$low} AND {$high} ORDER BY {$qPk} {$dir} LIMIT {$scanLimit}) AS {$qEdge}";
	}

	private function ensurePkInSelectClause(string $selectClause, string $quotedSource, string $quotedPk): string {
		if ($selectClause === '*') {
			return "{$quotedSource}.*, {$quotedSource}.{$quotedPk} AS __monsrch_pk";
		}
		return "{$quotedSource}.{$quotedPk} AS __monsrch_pk, {$selectClause}";
	}

	private function extractHitRow(array $row, string $selectClause, array &$seenIds, array &$foundRows): void {
		if (!isset($row['__monsrch_pk']) || $row['__monsrch_pk'] === null) {
			return;
		}

		$rowPk = (string)$row['__monsrch_pk'];
		unset($row['__monsrch_pk'], $row['__monsrch_matched']);

		if (!isset($seenIds[$rowPk])) {
			$seenIds[$rowPk] = true;
			$foundRows[] = $this->projectColumns($row, $selectClause);
		}
	}

	private function buildInitialFissionQueue(int $minId, int $maxId): array {
		$intervals = $this->subtractKnownVoidsFromRange($minId, $maxId);

		$targetFragments = max(16, count($this->pool['sockets']) * 2);
		while (count($intervals) < $targetFragments) {
			$splitHappened = false;
			$next = [];
			foreach ($intervals as [$low, $high]) {
				if (($high - $low) >= 2000 && count($next) + count($intervals) < $targetFragments * 2) {
					$mid = intdiv($low + $high, 2);
					$next[] = [$low, $mid];
					$next[] = [$mid + 1, $high];
					$splitHappened = true;
				} else {
					$next[] = [$low, $high];
				}
			}
			$intervals = $next;
			if (!$splitHappened) {
				break;
			}
		}

		$validIntervals = array_values(array_filter($intervals, static function (array $pair): bool {
			return $pair[0] <= $pair[1];
		}));

		$queue = [];
		$left = 0;
		$right = count($validIntervals) - 1;

		while ($left <= $right) {
			[$lLow, $lHigh] = $validIntervals[$left];
			$queue[] = [$lLow, $lHigh, 'ASC'];
			$queue[] = [$lLow, $lHigh, 'DESC'];

			if ($left !== $right) {
				[$rLow, $rHigh] = $validIntervals[$right];
				$queue[] = [$rLow, $rHigh, 'DESC'];
				$queue[] = [$rLow, $rHigh, 'ASC'];
			}
			$left++;
			$right--;
		}

		return $queue;
	}

	private function executeFissionSelect(
		string $selectClause,
		string $whereClause,
		int $minId,
		int $maxId,
		int $targetLimit,
		int $scanLimit
	): array {
		if ($this->context['driver'] === 'mysql' && !empty($this->pool['sockets'])) {
			return $this->executeMysqlAsyncFissionSelect($selectClause, $whereClause, $minId, $maxId, $targetLimit, $scanLimit);
		}
		if ($this->context['driver'] === 'pgsql' && !empty($this->pool['sockets'])) {
			return $this->executePgsqlAsyncFissionSelect($selectClause, $whereClause, $minId, $maxId, $targetLimit, $scanLimit);
		}

		return $this->executeSyncSeekFissionSelect($selectClause, $whereClause, $minId, $maxId, $targetLimit, $scanLimit);
	}

	private function executeMysqlAsyncFissionSelect(
		string $selectClause,
		string $whereClause,
		int $minId,
		int $maxId,
		int $targetLimit,
		int $scanLimit
	): array {
		$poolSize = count($this->pool['sockets']);
		$busy = array_fill(0, $poolSize, false);
		$foundRows = [];
		$seenIds = [];
		$criticalSpan = max(100000, $scanLimit * 64);

		$queue = $this->buildInitialFissionQueue($minId, $maxId);

		while (!empty($queue) || $this->hasBusySocket($busy)) {
			foreach ($this->pool['sockets'] as $idx => $link) {
				if ($busy[$idx] === false && !empty($queue)) {
					if (!empty($this->pool['dirty'][$idx])) {
						$this->drainMysqlSocket($link);
						$this->pool['dirty'][$idx] = false;
					}

					[$low, $high, $dir] = array_shift($queue);
					if ($low > $high) {
						continue;
					}
					$sql = ($dir === 'DIRECT')
						? $this->buildDirectFusionSql($selectClause, $whereClause, $low, $high, $targetLimit)
						: $this->buildEdgeSliceSql($selectClause, $whereClause, $low, $high, $dir, $scanLimit, $targetLimit);
					$link->query($sql, MYSQLI_ASYNC);
					$busy[$idx] = [$low, $high, $dir];
				}
			}

			$read = $errors = $reject = [];
			foreach ($this->pool['sockets'] as $idx => $link) {
				if ($busy[$idx] !== false) {
					$read[] = $link;
					$errors[] = $link;
					$reject[] = $link;
				}
			}
			if (empty($read)) {
				break;
			}

			if (@mysqli_poll($read, $errors, $reject, 0, 10000) > 0) {
				$finishedLinks = array_merge($read, $errors);
				foreach ($finishedLinks as $completedLink) {
					$idx = array_search($completedLink, $this->pool['sockets'], true);
					if ($idx === false || $busy[$idx] === false) {
						continue;
					}

					[$low, $high, $dir] = $busy[$idx];
					$busy[$idx] = false;

					$scannedCount = 0;
					$cursorId = null;

					$res = $completedLink->reap_async_query();
					if ($res === false && $completedLink->errno !== 0) {
						if ($completedLink->errno === 1146) {
							$this->markTableMissingInCatalog((string)$this->context['table']);
						}
						$this->handleError("MySQL async worker error ({$completedLink->errno}): {$completedLink->error}");
					} elseif ($res instanceof \mysqli_result) {
						$fieldTypes = [];
						foreach ($res->fetch_fields() as $fInfo) {
							$fieldTypes[$fInfo->name] = $fInfo->type;
						}

						while ($row = $res->fetch_assoc()) {
							$scannedCount++;
							$pkVal = (int)$row['__monsrch_pk'];
							$cursorId = ($cursorId === null)
								? $pkVal
								: (($dir === 'ASC') ? max($cursorId, $pkVal) : min($cursorId, $pkVal));

							if ((int)$row['__monsrch_matched'] === 1) {
								foreach ($row as $colName => $colVal) {
									if ($colVal !== null && isset($fieldTypes[$colName])) {
										$t = $fieldTypes[$colName];
										if (in_array($t, [\MYSQLI_TYPE_TINY, \MYSQLI_TYPE_SHORT, \MYSQLI_TYPE_LONG, \MYSQLI_TYPE_LONGLONG, \MYSQLI_TYPE_INT24], true)) {
											$row[$colName] = (int)$colVal;
										} elseif (in_array($t, [\MYSQLI_TYPE_FLOAT, \MYSQLI_TYPE_DOUBLE], true)) {
											$row[$colName] = (float)$colVal;
										}
									}
								}

								$this->extractHitRow($row, $selectClause, $seenIds, $foundRows);
								if (count($foundRows) >= $targetLimit) {
									$res->free();
									$this->killBusyQueries($busy);
									return $foundRows;
								}
							}
						}
						$res->free();
					}

					if ($dir === 'DIRECT' || $scannedCount < $scanLimit || $cursorId === null) {
						continue;
					}

					$innerLow = ($dir === 'ASC') ? $cursorId + 1 : $low;
					$innerHigh = ($dir === 'DESC') ? $cursorId - 1 : $high;

					if ($innerLow <= $innerHigh) {
						if (($innerHigh - $innerLow + 1) <= $criticalSpan) {
							$queue[] = [$innerLow, $innerHigh, 'DIRECT'];
						} else {
							$nextMid = intdiv($innerLow + $innerHigh, 2);
							array_unshift(
								$queue,
								[$innerLow, $nextMid, 'ASC'],
								[$innerLow, $nextMid, 'DESC'],
								[$nextMid + 1, $innerHigh, 'ASC'],
								[$nextMid + 1, $innerHigh, 'DESC']
							);
						}
					}
				}
			}
		}

		return $foundRows;
	}

	private function executePgsqlAsyncFissionSelect(
		string $selectClause,
		string $whereClause,
		int $minId,
		int $maxId,
		int $targetLimit,
		int $scanLimit
	): array {
		$poolSize = count($this->pool['sockets']);
		$busy = array_fill(0, $poolSize, false);
		$foundRows = [];
		$seenIds = [];
		$criticalSpan = max(100000, $scanLimit * 64);

		$queue = $this->buildInitialFissionQueue($minId, $maxId);

		while (!empty($queue) || $this->hasBusySocket($busy)) {
			foreach ($this->pool['sockets'] as $idx => $conn) {
				if ($busy[$idx] === false && !empty($queue)) {
					if (!empty($this->pool['dirty'][$idx])) {
						$this->drainPgsqlSocket($conn);
						$this->pool['dirty'][$idx] = false;
					}

					[$low, $high, $dir] = array_shift($queue);
					if ($low > $high) {
						continue;
					}
					$sql = ($dir === 'DIRECT')
						? $this->buildDirectFusionSql($selectClause, $whereClause, $low, $high, $targetLimit)
						: $this->buildEdgeSliceSql($selectClause, $whereClause, $low, $high, $dir, $scanLimit, $targetLimit);
					if (@pg_send_query($conn, $sql)) {
						$busy[$idx] = [$low, $high, $dir];
					}
				}
			}

			$progressed = false;
			foreach ($this->pool['sockets'] as $idx => $conn) {
				if ($busy[$idx] === false) {
					continue;
				}
				if (!pg_connection_busy($conn)) {
					$progressed = true;
					[$low, $high, $dir] = $busy[$idx];
					$busy[$idx] = false;

					$scannedCount = 0;
					$cursorId = null;

					while ($res = @pg_get_result($conn)) {
						$errState = pg_result_error_field($res, \PGSQL_DIAG_SQLSTATE);
						if ($errState === '42P01') {
							$this->markTableMissingInCatalog((string)$this->context['table']);
							pg_free_result($res);
							$this->handleError("Target table `{$this->context['table']}` does not exist (42P01).");
							return $foundRows;
						}

						$numFields = pg_num_fields($res);
						$fieldTypes = [];
						for ($f = 0; $f < $numFields; $f++) {
							$fieldTypes[pg_field_name($res, $f)] = pg_field_type($res, $f);
						}

						while ($row = @pg_fetch_assoc($res)) {
							$scannedCount++;
							$pkVal = (int)$row['__monsrch_pk'];
							$cursorId = ($cursorId === null)
								? $pkVal
								: (($dir === 'ASC') ? max($cursorId, $pkVal) : min($cursorId, $pkVal));

							if ((int)$row['__monsrch_matched'] === 1) {
								foreach ($row as $colName => $colVal) {
									if ($colVal !== null && isset($fieldTypes[$colName])) {
										$t = $fieldTypes[$colName];
										if (in_array($t, ['int2', 'int4', 'int8', 'oid'], true)) {
											$row[$colName] = (int)$colVal;
										} elseif (in_array($t, ['float4', 'float8', 'numeric'], true)) {
											$row[$colName] = (float)$colVal;
										} elseif ($t === 'bool') {
											$row[$colName] = ($colVal === 't' || $colVal === 'true' || $colVal === '1');
										}
									}
								}

								$this->extractHitRow($row, $selectClause, $seenIds, $foundRows);
								if (count($foundRows) >= $targetLimit) {
									pg_free_result($res);
									$this->killBusyQueries($busy);
									return $foundRows;
								}
							}
						}
						pg_free_result($res);
					}

					if ($dir === 'DIRECT' || $scannedCount < $scanLimit || $cursorId === null) {
						continue;
					}

					$innerLow = ($dir === 'ASC') ? $cursorId + 1 : $low;
					$innerHigh = ($dir === 'DESC') ? $cursorId - 1 : $high;

					if ($innerLow <= $innerHigh) {
						if (($innerHigh - $innerLow + 1) <= $criticalSpan) {
							$queue[] = [$innerLow, $innerHigh, 'DIRECT'];
						} else {
							$nextMid = intdiv($innerLow + $innerHigh, 2);
							array_unshift(
								$queue,
								[$innerLow, $nextMid, 'ASC'],
								[$innerLow, $nextMid, 'DESC'],
								[$nextMid + 1, $innerHigh, 'ASC'],
								[$nextMid + 1, $innerHigh, 'DESC']
							);
						}
					}
				}
			}

			if (!$progressed) {
				usleep(1000);
			}
		}

		return $foundRows;
	}

	private function executeSyncSeekFissionSelect(
		string $selectClause,
		string $whereClause,
		int $minId,
		int $maxId,
		int $targetLimit,
		int $scanLimit
	): array {
		$foundRows = [];
		$seenIds = [];
		$criticalSpan = max(100000, $scanLimit * 64);

		$queue = $this->buildInitialFissionQueue($minId, $maxId);

		while (!empty($queue)) {
			[$low, $high, $dir] = array_shift($queue);
			if ($low > $high) {
				continue;
			}

			$sql = ($dir === 'DIRECT')
				? $this->buildDirectFusionSql($selectClause, $whereClause, $low, $high, $targetLimit)
				: $this->buildEdgeSliceSql($selectClause, $whereClause, $low, $high, $dir, $scanLimit, $targetLimit);
			try {
				$stmt = $this->pdo->query($sql);
			} catch (\PDOException $e) {
				if (in_array((string)$e->getCode(), ['42S02', '42P01'], true)) {
					$this->markTableMissingInCatalog((string)$this->context['table']);
				}
				throw $e;
			}

			$scannedCount = 0;
			$cursorId = null;

			if ($stmt !== false) {
				while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
					$scannedCount++;
					$pkVal = (int)$row['__monsrch_pk'];
					$cursorId = ($cursorId === null)
						? $pkVal
						: (($dir === 'ASC') ? max($cursorId, $pkVal) : min($cursorId, $pkVal));

					if ((int)$row['__monsrch_matched'] === 1) {
						$this->extractHitRow($row, $selectClause, $seenIds, $foundRows);
						if (count($foundRows) >= $targetLimit) {
							return $foundRows;
						}
					}
				}
			}

			if ($dir === 'DIRECT' || $scannedCount < $scanLimit || $cursorId === null) {
				continue;
			}

			$innerLow = ($dir === 'ASC') ? $cursorId + 1 : $low;
			$innerHigh = ($dir === 'DESC') ? $cursorId - 1 : $high;

			if ($innerLow <= $innerHigh) {
				if (($innerHigh - $innerLow + 1) <= $criticalSpan) {
					$queue[] = [$innerLow, $innerHigh, 'DIRECT'];
				} else {
					$nextMid = intdiv($innerLow + $innerHigh, 2);
					array_unshift(
						$queue,
						[$innerLow, $nextMid, 'ASC'],
						[$innerLow, $nextMid, 'DESC'],
						[$nextMid + 1, $innerHigh, 'ASC'],
						[$nextMid + 1, $innerHigh, 'DESC']
					);
				}
			}
		}

		return $foundRows;
	}

	private function subtractKnownVoidsFromRange(int $minId, int $maxId): array {
		$intervals = [[$minId, $maxId]];

		foreach ($this->context['void_map'] as $void) {
			$vStart = (int)$void['start_id'];
			$vEnd = (int)$void['end_id'];
			$nextIntervals = [];

			foreach ($intervals as [$iLow, $iHigh]) {
				if ($vEnd < $iLow || $vStart > $iHigh) {
					$nextIntervals[] = [$iLow, $iHigh];
					continue;
				}
				if ($iLow < $vStart) {
					$nextIntervals[] = [$iLow, $vStart - 1];
				}
				if ($vEnd < $iHigh) {
					$nextIntervals[] = [$vEnd + 1, $iHigh];
				}
			}
			$intervals = $nextIntervals;
		}

		return array_values(array_filter($intervals, static function (array $pair): bool {
			return $pair[0] <= $pair[1];
		}));
	}

	private function executeFissionUpdate(string $rawSql, int $chunkSize): int {
		if (preg_match('/^UPDATE\s+([a-zA-Z0-9_`"[\].]+)\s+SET\s+([\s\S]+?)(?:\s+WHERE\s+([\s\S]+))?$/i', $rawSql, $m) !== 1) {
			$this->handleError('Invalid UPDATE SQL syntax.');
			return 0;
		}

		if (!$this->isMatchingTargetTable($m[1])) {
			$this->handleError("Table mismatch: expected `{$this->context['table']}`, got `{$m[1]}`.");
			return 0;
		}

		$setClause = trim($m[2]);
		$whereClause = isset($m[3]) && trim($m[3]) !== '' ? trim($m[3]) : '1=1';

		$stats = $this->fetchStats();
		if ($stats === null || $stats['row_count'] === 0 || $stats['is_alive'] === 0) {
			return 0;
		}

		[$effectiveMin, $effectiveMax] = $this->narrowBoundsByWhere($whereClause, $stats['min_id'], $stats['max_id']);
		if ($effectiveMin > $effectiveMax) {
			return 0;
		}

		$qTable = $this->quote_identifier($this->context['table']);
		$qPk = $this->quote_identifier($this->context['pk']);
		$directThreshold = max(2000, $chunkSize * 4);

		$activeIntervals = $this->subtractKnownVoidsFromRange($effectiveMin, $effectiveMax);
		$totalAffected = 0;

		foreach ($activeIntervals as [$segLow, $segHigh]) {
			$cur = $segLow;
			while ($cur <= $segHigh) {
				if (($segHigh - $cur + 1) <= $directThreshold) {
					$sql = "UPDATE {$qTable} SET {$setClause} WHERE {$qPk} BETWEEN {$cur} AND {$segHigh} AND ({$whereClause})";
					$affected = $this->pdo->exec($sql);
					if ($affected !== false && $affected > 0) {
						$totalAffected += (int)$affected;
					}
					break;
				}

				$boundSql = $this->buildChunkUpperBoundSql($qTable, $qPk, $cur, $segHigh, $chunkSize);
				$boundStmt = $this->pdo->query($boundSql);
				$boundRow = $boundStmt ? $boundStmt->fetch(\PDO::FETCH_ASSOC) : false;

				if (!is_array($boundRow) || $boundRow['upper_id'] === null) {
					break;
				}

				$high = (int)$boundRow['upper_id'];
				$sql = "UPDATE {$qTable} SET {$setClause} WHERE {$qPk} BETWEEN {$cur} AND {$high} AND ({$whereClause})";
				$affected = $this->pdo->exec($sql);
				if ($affected !== false && $affected > 0) {
					$totalAffected += (int)$affected;
				}

				$cur = $high + 1;
			}
		}

		return $totalAffected;
	}

	private function executeFissionDelete(string $rawSql, int $chunkSize): int {
		if (preg_match('/^DELETE\s+FROM\s+([a-zA-Z0-9_`"[\].]+)(?:\s+WHERE\s+([\s\S]+))?$/i', $rawSql, $m) !== 1) {
			$this->handleError('Invalid DELETE SQL syntax.');
			return 0;
		}

		if (!$this->isMatchingTargetTable($m[1])) {
			$this->handleError("Table mismatch: expected `{$this->context['table']}`, got `{$m[1]}`.");
			return 0;
		}

		$whereClause = isset($m[2]) && trim($m[2]) !== '' ? trim($m[2]) : '1=1';

		$stats = $this->fetchStats();
		if ($stats === null || $stats['row_count'] === 0 || $stats['is_alive'] === 0) {
			return 0;
		}

		[$effectiveMin, $effectiveMax] = $this->narrowBoundsByWhere($whereClause, $stats['min_id'], $stats['max_id']);
		if ($effectiveMin > $effectiveMax) {
			return 0;
		}

		$qTable = $this->quote_identifier($this->context['table']);
		$qPk = $this->quote_identifier($this->context['pk']);
		$directThreshold = max(2000, $chunkSize * 4);

		$activeIntervals = $this->subtractKnownVoidsFromRange($effectiveMin, $effectiveMax);
		$totalDeleted = 0;

		foreach ($activeIntervals as [$segLow, $segHigh]) {
			$cur = $segLow;
			while ($cur <= $segHigh) {
				if (($segHigh - $cur + 1) <= $directThreshold) {
					$sql = "DELETE FROM {$qTable} WHERE {$qPk} BETWEEN {$cur} AND {$segHigh} AND ({$whereClause})";
					$deleted = $this->pdo->exec($sql);
					if ($deleted !== false && $deleted > 0) {
						$totalDeleted += (int)$deleted;
					}
					break;
				}

				$boundSql = $this->buildChunkUpperBoundSql($qTable, $qPk, $cur, $segHigh, $chunkSize);
				$boundStmt = $this->pdo->query($boundSql);
				$boundRow = $boundStmt ? $boundStmt->fetch(\PDO::FETCH_ASSOC) : false;

				if (!is_array($boundRow) || $boundRow['upper_id'] === null) {
					break;
				}

				$high = (int)$boundRow['upper_id'];
				$sql = "DELETE FROM {$qTable} WHERE {$qPk} BETWEEN {$cur} AND {$high} AND ({$whereClause})";
				$deleted = $this->pdo->exec($sql);
				if ($deleted !== false && $deleted > 0) {
					$totalDeleted += (int)$deleted;
				}

				$cur = $high + 1;
			}
		}

		if ($totalDeleted > 0) {
			$newRowCount = max(0, $stats['row_count'] - $totalDeleted);
			$span = max(1, $stats['max_id'] - $stats['min_id'] + 1);
			$totalDeletedGap = max(0, $span - $newRowCount);
			$totalVoidRatio = min(1.0, $totalDeletedGap / $span);

			$cleanedGapTotal = 0;
			foreach ($this->context['void_map'] as $v) {
				if ((int)$v['is_cleaned'] === 1) {
					$cleanedGapTotal += (int)$v['gap_size'];
				}
			}
			$uncleanedDeletedGap = max(0, $totalDeletedGap - $cleanedGapTotal);
			$cleanablePopulation = max(1, $span - $cleanedGapTotal);
			$newUncleanedRatio = min(1.0, $uncleanedDeletedGap / $cleanablePopulation);
			$needsClean = ($newUncleanedRatio >= self::VOID_CLEAN_THRESHOLD) ? 1 : 0;

			$qStats = $this->quote_identifier($this->context['stats_table']);
			$nowExpr = $this->getSqlNowExpression();
			$stmt = $this->pdo->prepare(
				"UPDATE {$qStats} SET row_count = :cnt, cln_void_ratio = :tr, uncleaned_void_ratio = :ur, cln_needs_clean = :nc, updated_at = {$nowExpr} WHERE id = :tid"
			);
			$stmt->execute([
				':cnt' => $newRowCount,
				':tr'  => $totalVoidRatio,
				':ur'  => $newUncleanedRatio,
				':nc'  => $needsClean,
				':tid' => (int)$this->context['table_id'],
			]);
		}

		return $totalDeleted;
	}

	private function buildChunkUpperBoundSql(string $qTable, string $qPk, int $cur, int $maxId, int $chunkSize): string {
		$qSub = $this->quote_identifier('monsrch_chunk');

		if ($this->context['driver'] === 'sqlsrv') {
			return "SELECT MAX({$qPk}) AS upper_id FROM ("
				 . "  SELECT TOP {$chunkSize} {$qPk} FROM {$qTable} WHERE {$qPk} BETWEEN {$cur} AND {$maxId} ORDER BY {$qPk} ASC"
				 . ") AS {$qSub}";
		}
		if ($this->context['driver'] === 'oci') {
			return "SELECT MAX({$qPk}) AS upper_id FROM ("
				 . "  SELECT {$qPk} FROM {$qTable} WHERE {$qPk} BETWEEN {$cur} AND {$maxId} ORDER BY {$qPk} ASC FETCH FIRST {$chunkSize} ROWS ONLY"
				 . ") {$qSub}";
		}
		return "SELECT MAX({$qPk}) AS upper_id FROM ("
			 . "  SELECT {$qPk} FROM {$qTable} WHERE {$qPk} BETWEEN {$cur} AND {$maxId} ORDER BY {$qPk} ASC LIMIT {$chunkSize}"
			 . ") AS {$qSub}";
	}

	private function hasAnyRecordInRange(string $qTable, string $qPk, int $low, int $high): bool {
		if ($low > $high) {
			return false;
		}

		if ($this->context['driver'] === 'sqlsrv') {
			$sql = "SELECT TOP 1 {$qPk} FROM {$qTable} WHERE {$qPk} BETWEEN {$low} AND {$high}";
		} elseif ($this->context['driver'] === 'oci') {
			$sql = "SELECT {$qPk} FROM {$qTable} WHERE {$qPk} BETWEEN {$low} AND {$high} FETCH FIRST 1 ROWS ONLY";
		} else {
			$sql = "SELECT {$qPk} FROM {$qTable} WHERE {$qPk} BETWEEN {$low} AND {$high} LIMIT 1";
		}

		$stmt = $this->pdo->query($sql);
		return ($stmt !== false && $stmt->fetchColumn() !== false);
	}

	private function findNearestRecordAtOrBefore(string $qTable, string $qPk, int $low, int $high): ?int {
		if ($this->context['driver'] === 'sqlsrv') {
			$sql = "SELECT TOP 1 {$qPk} FROM {$qTable} WHERE {$qPk} BETWEEN {$low} AND {$high} ORDER BY {$qPk} DESC";
		} elseif ($this->context['driver'] === 'oci') {
			$sql = "SELECT {$qPk} FROM {$qTable} WHERE {$qPk} BETWEEN {$low} AND {$high} ORDER BY {$qPk} DESC FETCH FIRST 1 ROWS ONLY";
		} else {
			$sql = "SELECT {$qPk} FROM {$qTable} WHERE {$qPk} BETWEEN {$low} AND {$high} ORDER BY {$qPk} DESC LIMIT 1";
		}

		$stmt = $this->pdo->query($sql);
		$val = $stmt ? $stmt->fetchColumn() : false;
		return ($val !== false) ? (int)$val : null;
	}

	private function findFirstRecordAfter(string $qTable, string $qPk, int $afterId, int $maxId): ?int {
		$low = $afterId + 1;
		if ($low > $maxId) {
			return null;
		}

		if ($this->context['driver'] === 'sqlsrv') {
			$sql = "SELECT TOP 1 {$qPk} FROM {$qTable} WHERE {$qPk} BETWEEN {$low} AND {$maxId} ORDER BY {$qPk} ASC";
		} elseif ($this->context['driver'] === 'oci') {
			$sql = "SELECT {$qPk} FROM {$qTable} WHERE {$qPk} BETWEEN {$low} AND {$maxId} ORDER BY {$qPk} ASC FETCH FIRST 1 ROWS ONLY";
		} else {
			$sql = "SELECT {$qPk} FROM {$qTable} WHERE {$qPk} BETWEEN {$low} AND {$maxId} ORDER BY {$qPk} ASC LIMIT 1";
		}

		$stmt = $this->pdo->query($sql);
		$val = $stmt ? $stmt->fetchColumn() : false;
		return ($val !== false) ? (int)$val : null;
	}

	private function purgeOrphanRange(string $qOrphanTable, string $qOrphanCol, int $startId, int $endId, int $step): int {
		$totalDeleted = 0;
		for ($cur = $startId; $cur <= $endId; $cur += $step) {
			$high = min($endId, $cur + $step - 1);
			$sql = "DELETE FROM {$qOrphanTable} WHERE {$qOrphanCol} BETWEEN {$cur} AND {$high}";
			$deleted = $this->pdo->exec($sql);
			if ($deleted !== false && $deleted > 0) {
				$totalDeleted += (int)$deleted;
			}
		}
		return $totalDeleted;
	}

	private function executeInsert(string $rawSql): int {
		if (preg_match('/^INSERT\s+(?:IGNORE\s+)?INTO\s+([a-zA-Z0-9_`"[\].]+)/i', $rawSql, $m) !== 1) {
			$this->handleError('Invalid INSERT SQL syntax.');
			return 0;
		}

		if (!$this->isMatchingTargetTable($m[1])) {
			$this->handleError("Table mismatch: expected `{$this->context['table']}`, got `{$m[1]}`.");
			return 0;
		}

		$affected = $this->pdo->exec($rawSql);
		if ($affected === false || $affected <= 0) {
			return 0;
		}

		$lastId = 0;
		try {
			$lastId = (int)$this->pdo->lastInsertId();
		} catch (\Throwable $e) {
			$lastId = 0;
		}

		$qStats = $this->quote_identifier($this->context['stats_table']);
		$nowExpr = $this->getSqlNowExpression();
		$tableId = (int)$this->context['table_id'];
		$curStats = $this->fetchStats() ?? ['row_count' => 0, 'min_id' => 0, 'max_id' => 0, 'uncleaned_void_ratio' => 0.0];

		if ($lastId > 0 && $affected <= 10000) {
			$endId = $lastId + $affected - 1;
			for ($id = $lastId; $id <= $endId; $id++) {
				$this->bloomAdd((string)$id);
			}

			$this->invalidateOverlappedVoids($lastId, $endId);

			$newCount = $curStats['row_count'] + $affected;
			$newMin = ($curStats['min_id'] === 0 || $lastId < $curStats['min_id']) ? $lastId : $curStats['min_id'];
			$newMax = ($endId > $curStats['max_id']) ? $endId : $curStats['max_id'];
			$totalVoidRatio = $this->calculateVoidRatio($newCount, $newMin, $newMax);
			$uncleanedRatio = (float)$curStats['uncleaned_void_ratio'];
			$needsClean = ($uncleanedRatio >= self::VOID_CLEAN_THRESHOLD) ? 1 : 0;

			$this->persistBloomAndStats($qStats, $tableId, $newCount, $newMin, $newMax, $totalVoidRatio, $uncleanedRatio, $needsClean);
		} else {
			$this->bloom['reliable'] = false;
			$qTable = $this->quote_identifier($this->context['table']);
			$qPk = $this->quote_identifier($this->context['pk']);
			$boundStmt = $this->pdo->query("SELECT COALESCE(MIN({$qPk}), 0) AS min_id, COALESCE(MAX({$qPk}), 0) AS max_id FROM {$qTable}");
			$bounds = $boundStmt ? $boundStmt->fetch(\PDO::FETCH_ASSOC) : false;

			$newCount = $curStats['row_count'] + $affected;
			$minId = is_array($bounds) ? (int)$bounds['min_id'] : 0;
			$maxId = is_array($bounds) ? (int)$bounds['max_id'] : 0;
			$totalVoidRatio = $this->calculateVoidRatio($newCount, $minId, $maxId);
			$uncleanedRatio = (float)$curStats['uncleaned_void_ratio'];
			$needsClean = ($uncleanedRatio >= self::VOID_CLEAN_THRESHOLD) ? 1 : 0;

			$this->invalidateOverlappedVoids($minId, $maxId);

			$stmt = $this->pdo->prepare(
				"UPDATE {$qStats} SET row_count = :cnt, min_id = :min_id, max_id = :max_id, "
			  . "cln_void_ratio = :tr, uncleaned_void_ratio = :ur, cln_needs_clean = :nc, updated_at = {$nowExpr} WHERE id = :tid"
			);
			$stmt->execute([
				':cnt'    => $newCount,
				':min_id' => $minId,
				':max_id' => $maxId,
				':tr'     => $totalVoidRatio,
				':ur'     => $uncleanedRatio,
				':nc'     => $needsClean,
				':tid'    => $tableId,
			]);
		}

		return (int)$affected;
	}

	private function invalidateOverlappedVoids(int $insertedStart, int $insertedEnd): void {
		if (empty($this->context['void_map'])) {
			return;
		}

		$overlapped = false;
		foreach ($this->context['void_map'] as $v) {
			if (!($insertedEnd < (int)$v['start_id'] || $insertedStart > (int)$v['end_id'])) {
				$overlapped = true;
				break;
			}
		}

		if ($overlapped) {
			$tid = (int)$this->context['table_id'];
			$qVoid = $this->quote_identifier($this->context['void_table']);
			$qDeleted = $this->quote_identifier($this->context['deleted_table']);

			$del1 = $this->pdo->prepare("DELETE FROM {$qVoid} WHERE table_id = :tid AND NOT (end_id < :s OR start_id > :e)");
			$del1->execute([':tid' => $tid, ':s' => $insertedStart, ':e' => $insertedEnd]);

			$del2 = $this->pdo->prepare("DELETE FROM {$qDeleted} WHERE table_id = :tid AND NOT (end_id < :s OR start_id > :e)");
			$del2->execute([':tid' => $tid, ':s' => $insertedStart, ':e' => $insertedEnd]);

			$this->reloadVoidMapFromDb();
		}
	}

	private function reclaimPhysicalStorage(string $quotedTable): void {
		try {
			switch ($this->context['driver']) {
				case 'pgsql':
					if (!$this->pdo->inTransaction()) {
						$this->pdo->exec("VACUUM ANALYZE {$quotedTable}");
					}
					break;
				case 'mysql':
					$stmt = $this->pdo->query("OPTIMIZE TABLE {$quotedTable}");
					if ($stmt !== false) {
						$stmt->fetchAll();
					}
					break;
				case 'sqlite':
					if (!$this->pdo->inTransaction()) {
						$this->pdo->exec('VACUUM');
					}
					break;
				case 'sqlsrv':
					$this->pdo->exec("ALTER INDEX ALL ON {$quotedTable} REORGANIZE");
					break;
				case 'oci':
					$this->pdo->exec("ALTER TABLE {$quotedTable} SHRINK SPACE COMPACT");
					break;
			}
		} catch (\Throwable $e) {
		}
	}

	private function executeTruncate(string $rawSql): int {
		if (preg_match('/^TRUNCATE\s+(?:TABLE\s+)?([a-zA-Z0-9_`"[\].]+)/i', $rawSql, $m) !== 1) {
			$this->handleError('Invalid TRUNCATE SQL syntax.');
			return 0;
		}

		if (!$this->isMatchingTargetTable($m[1])) {
			$this->handleError("Table mismatch: expected `{$this->context['table']}`, got `{$m[1]}`.");
			return 0;
		}

		if ($this->context['driver'] === 'sqlite') {
			$qTable = $this->quote_identifier($this->context['table']);
			$this->pdo->exec("DELETE FROM {$qTable}");
		} else {
			$this->pdo->exec($rawSql);
		}

		$this->initBloomFilter(
			(int)$this->bloom['expected_items'],
			(float)$this->bloom['false_positive_rate']
		);
		$this->bloom['reliable'] = true;

		$tableId = (int)$this->context['table_id'];
		$qVoid = $this->quote_identifier($this->context['void_table']);
		$qDeleted = $this->quote_identifier($this->context['deleted_table']);
		$this->pdo->prepare("DELETE FROM {$qVoid} WHERE table_id = :tid")->execute([':tid' => $tableId]);
		$this->pdo->prepare("DELETE FROM {$qDeleted} WHERE table_id = :tid")->execute([':tid' => $tableId]);
		$this->context['void_map'] = [];

		$qStats = $this->quote_identifier($this->context['stats_table']);
		$this->persistBloomAndStats($qStats, $tableId, 0, 0, 0, 0.0, 0.0, 0);

		return 0;
	}

	// =========================================================================
	// 内部コア：グローバルカタログ3テーブル ＆ ブルームフィルタ
	// =========================================================================

	private function ensureGlobalCatalogTables(): bool {
		$qStats = $this->quote_identifier($this->context['stats_table']);
		$qVoid = $this->quote_identifier($this->context['void_table']);
		$qDeleted = $this->quote_identifier($this->context['deleted_table']);

		if ($this->pdo->exec($this->buildCreateStatsTableDdl($qStats)) === false && $this->context['driver'] !== 'oci') {
			$this->handleError("Failed to ensure global catalog table `{$this->context['stats_table']}`.");
			return false;
		}
		if ($this->pdo->exec($this->buildCreateVoidTableDdl($qVoid)) === false && $this->context['driver'] !== 'oci') {
			$this->handleError("Failed to ensure global void table `{$this->context['void_table']}`.");
			return false;
		}
		if ($this->pdo->exec($this->buildCreateDeletedTableDdl($qDeleted)) === false && $this->context['driver'] !== 'oci') {
			$this->handleError("Failed to ensure global deleted-spaces table `{$this->context['deleted_table']}`.");
			return false;
		}

		try {
			$this->pdo->query("SELECT uncleaned_void_ratio FROM {$qStats} LIMIT 1");
		} catch (\Throwable $ignore) {
			if ($this->context['driver'] === 'mysql') {
				$this->pdo->exec("ALTER TABLE {$qStats} ADD COLUMN `uncleaned_void_ratio` DOUBLE NOT NULL DEFAULT 0 AFTER `cln_void_ratio`");
			} elseif ($this->context['driver'] === 'pgsql') {
				$this->pdo->exec("ALTER TABLE {$qStats} ADD COLUMN \"uncleaned_void_ratio\" DOUBLE PRECISION NOT NULL DEFAULT 0");
			} elseif ($this->context['driver'] === 'sqlite') {
				$this->pdo->exec("ALTER TABLE {$qStats} ADD COLUMN uncleaned_void_ratio REAL NOT NULL DEFAULT 0");
			} elseif ($this->context['driver'] === 'sqlsrv') {
				$this->pdo->exec("ALTER TABLE {$qStats} ADD uncleaned_void_ratio FLOAT NOT NULL DEFAULT 0");
			} elseif ($this->context['driver'] === 'oci') {
				$this->pdo->exec("ALTER TABLE {$qStats} ADD (uncleaned_void_ratio BINARY_DOUBLE DEFAULT 0 NOT NULL)");
			}
		}

		return true;
	}

	private function registerOrLoadTableCatalog(): bool {
		$qStats = $this->quote_identifier($this->context['stats_table']);
		$nowExpr = $this->getSqlNowExpression();

		$stmt = $this->pdo->prepare(
			"SELECT id, row_count, min_id, max_id, cln_void_ratio, uncleaned_void_ratio, cln_needs_clean, bloom_blob FROM {$qStats} WHERE table_name = :tbl"
		);
		$stmt->execute([':tbl' => $this->context['table']]);
		$row = $stmt->fetch(\PDO::FETCH_ASSOC);

		if (!is_array($row)) {
			$ins = $this->pdo->prepare(
				"INSERT INTO {$qStats} (table_name, pk_column, row_count, min_id, max_id, cln_void_ratio, uncleaned_void_ratio, cln_needs_clean, is_alive, updated_at) "
			  . "VALUES (:tbl, :pk, 0, 0, 0, 0, 0, 0, 1, {$nowExpr})"
			);
			$ins->execute([
				':tbl' => $this->context['table'],
				':pk'  => $this->context['pk'],
			]);

			$reFetch = $this->pdo->prepare("SELECT id FROM {$qStats} WHERE table_name = :tbl");
			$reFetch->execute([':tbl' => $this->context['table']]);
			$this->context['table_id'] = (int)$reFetch->fetchColumn();

			// 初回登録時はまだDELETEが起きていないため、初期空白は最初から保護済み空間（monsrch_deleted_spaces）として登録する
			$this->sync_monsrch_stats(true);
		} else {
			$this->context['table_id'] = (int)$row['id'];

			$aliveStmt = $this->pdo->prepare("UPDATE {$qStats} SET is_alive = 1 WHERE id = :tid");
			$aliveStmt->execute([':tid' => (int)$this->context['table_id']]);

			if (!empty($row['bloom_blob'])) {
				$blobData = is_resource($row['bloom_blob']) ? stream_get_contents($row['bloom_blob']) : (string)$row['bloom_blob'];
				if (strlen($blobData) === strlen((string)$this->bloom['bits'])) {
					$this->bloom['bits'] = $blobData;
					$this->bloom['reliable'] = true;
				} else {
					$this->bloom['reliable'] = false;
				}
			} else {
				$this->bloom['reliable'] = false;
			}
		}

		$this->reloadVoidMapFromDb();
		return ($this->context['table_id'] > 0);
	}

	private function persistBloomAndStats(
		string $qStats,
		int $tableId,
		int $rowCount,
		int $minId,
		int $maxId,
		float $totalVoidRatio,
		float $uncleanedVoidRatio,
		int $needsClean
	): void {
		$nowExpr = $this->getSqlNowExpression();
		$sql = "UPDATE {$qStats} SET row_count = :cnt, min_id = :min_id, max_id = :max_id, "
			 . "cln_void_ratio = :tr, uncleaned_void_ratio = :ur, cln_needs_clean = :nc, is_alive = 1, bloom_blob = :blob, updated_at = {$nowExpr} "
			 . "WHERE id = :tid";

		$stmt = $this->pdo->prepare($sql);
		$stmt->bindValue(':cnt', $rowCount, \PDO::PARAM_INT);
		$stmt->bindValue(':min_id', $minId, \PDO::PARAM_INT);
		$stmt->bindValue(':max_id', $maxId, \PDO::PARAM_INT);
		$stmt->bindValue(':tr', $totalVoidRatio);
		$stmt->bindValue(':ur', $uncleanedVoidRatio);
		$stmt->bindValue(':nc', $needsClean, \PDO::PARAM_INT);

		$stream = fopen('php://memory', 'r+b');
		if ($stream !== false) {
			fwrite($stream, (string)$this->bloom['bits']);
			rewind($stream);
			$stmt->bindValue(':blob', $stream, \PDO::PARAM_LOB);
			$stmt->bindValue(':tid', $tableId, \PDO::PARAM_INT);
			$stmt->execute();
			fclose($stream);
		} else {
			$stmt->bindValue(':blob', (string)$this->bloom['bits'], \PDO::PARAM_LOB);
			$stmt->bindValue(':tid', $tableId, \PDO::PARAM_INT);
			$stmt->execute();
		}
	}

	private function markTableMissingInCatalog(string $tableName): void {
		$qStats = $this->quote_identifier($this->context['stats_table']);
		$nowExpr = $this->getSqlNowExpression();
		$stmt = $this->pdo->prepare("UPDATE {$qStats} SET is_alive = 0, updated_at = {$nowExpr} WHERE table_name = :tbl");
		$stmt->execute([':tbl' => $tableName]);
	}

	private function reloadVoidMapFromDb(): void {
		$qVoid = $this->quote_identifier($this->context['void_table']);
		$qDeleted = $this->quote_identifier($this->context['deleted_table']);
		$tid = (int)$this->context['table_id'];

		$sql = "SELECT table_id, start_id, end_id, gap_size, 0 AS is_cleaned FROM {$qVoid} WHERE table_id = :tid1 "
			 . "UNION ALL "
			 . "SELECT table_id, start_id, end_id, gap_size, 1 AS is_cleaned FROM {$qDeleted} WHERE table_id = :tid2 "
			 . "ORDER BY start_id ASC";

		$stmt = $this->pdo->prepare($sql);
		$stmt->execute([':tid1' => $tid, ':tid2' => $tid]);
		$rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

		$this->context['void_map'] = array_map(static function (array $r): array {
			return [
				'table_id'   => (int)$r['table_id'],
				'start_id'   => (int)$r['start_id'],
				'end_id'     => (int)$r['end_id'],
				'gap_size'   => (int)$r['gap_size'],
				'is_cleaned' => (int)$r['is_cleaned'],
			];
		}, is_array($rows) ? $rows : []);
	}

	private function calculateVoidRatio(int $rowCount, int $minId, int $maxId): float {
		if ($rowCount <= 0 || $maxId <= $minId) {
			return 0.0;
		}
		$span = $maxId - $minId + 1;
		if ($span <= $rowCount) {
			return 0.0;
		}
		return ($span - $rowCount) / $span;
	}

	private function buildCreateStatsTableDdl(string $quotedStatsTable): string {
		switch ($this->context['driver']) {
			case 'pgsql':
				return "CREATE TABLE IF NOT EXISTS {$quotedStatsTable} ("
					 . "  id SERIAL PRIMARY KEY,"
					 . "  table_name VARCHAR(128) NOT NULL UNIQUE,"
					 . "  pk_column VARCHAR(64) NOT NULL DEFAULT 'id',"
					 . "  row_count BIGINT NOT NULL DEFAULT 0,"
					 . "  min_id BIGINT NOT NULL DEFAULT 0,"
					 . "  max_id BIGINT NOT NULL DEFAULT 0,"
					 . "  cln_void_ratio DOUBLE PRECISION NOT NULL DEFAULT 0,"
					 . "  uncleaned_void_ratio DOUBLE PRECISION NOT NULL DEFAULT 0,"
					 . "  cln_needs_clean SMALLINT NOT NULL DEFAULT 0,"
					 . "  is_alive SMALLINT NOT NULL DEFAULT 1,"
					 . "  bloom_blob BYTEA NULL,"
					 . "  updated_at TIMESTAMP NOT NULL"
					 . ")";
			case 'sqlite':
				return "CREATE TABLE IF NOT EXISTS {$quotedStatsTable} ("
					 . "  id INTEGER PRIMARY KEY AUTOINCREMENT,"
					 . "  table_name TEXT NOT NULL UNIQUE,"
					 . "  pk_column TEXT NOT NULL DEFAULT 'id',"
					 . "  row_count INTEGER NOT NULL DEFAULT 0,"
					 . "  min_id INTEGER NOT NULL DEFAULT 0,"
					 . "  max_id INTEGER NOT NULL DEFAULT 0,"
					 . "  cln_void_ratio REAL NOT NULL DEFAULT 0,"
					 . "  uncleaned_void_ratio REAL NOT NULL DEFAULT 0,"
					 . "  cln_needs_clean INTEGER NOT NULL DEFAULT 0,"
					 . "  is_alive INTEGER NOT NULL DEFAULT 1,"
					 . "  bloom_blob BLOB NULL,"
					 . "  updated_at TEXT NOT NULL"
					 . ")";
			case 'sqlsrv':
				return "IF OBJECT_ID(N'{$this->context['stats_table']}', N'U') IS NULL "
					 . "CREATE TABLE {$quotedStatsTable} ("
					 . "  id INT IDENTITY(1,1) PRIMARY KEY,"
					 . "  table_name NVARCHAR(128) NOT NULL UNIQUE,"
					 . "  pk_column NVARCHAR(64) NOT NULL DEFAULT 'id',"
					 . "  row_count BIGINT NOT NULL DEFAULT 0,"
					 . "  min_id BIGINT NOT NULL DEFAULT 0,"
					 . "  max_id BIGINT NOT NULL DEFAULT 0,"
					 . "  cln_void_ratio FLOAT NOT NULL DEFAULT 0,"
					 . "  uncleaned_void_ratio FLOAT NOT NULL DEFAULT 0,"
					 . "  cln_needs_clean TINYINT NOT NULL DEFAULT 0,"
					 . "  is_alive TINYINT NOT NULL DEFAULT 1,"
					 . "  bloom_blob VARBINARY(MAX) NULL,"
					 . "  updated_at DATETIME2 NOT NULL"
					 . ")";
			case 'oci':
				return "DECLARE cnt NUMBER; BEGIN "
					 . "SELECT COUNT(*) INTO cnt FROM user_tables WHERE table_name = UPPER('{$this->context['stats_table']}'); "
					 . "IF cnt = 0 THEN EXECUTE IMMEDIATE 'CREATE TABLE {$quotedStatsTable} ("
					 . "  id NUMBER(10) GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,"
					 . "  table_name VARCHAR2(128) NOT NULL UNIQUE,"
					 . "  pk_column VARCHAR2(64) DEFAULT ''id'' NOT NULL,"
					 . "  row_count NUMBER(19) DEFAULT 0 NOT NULL,"
					 . "  min_id NUMBER(19) DEFAULT 0 NOT NULL,"
					 . "  max_id NUMBER(19) DEFAULT 0 NOT NULL,"
					 . "  cln_void_ratio BINARY_DOUBLE DEFAULT 0 NOT NULL,"
					 . "  uncleaned_void_ratio BINARY_DOUBLE DEFAULT 0 NOT NULL,"
					 . "  cln_needs_clean NUMBER(1) DEFAULT 0 NOT NULL,"
					 . "  is_alive NUMBER(1) DEFAULT 1 NOT NULL,"
					 . "  bloom_blob BLOB NULL,"
					 . "  updated_at TIMESTAMP NOT NULL"
					 . ")'; END IF; END;";
			case 'mysql':
			default:
				return "CREATE TABLE IF NOT EXISTS {$quotedStatsTable} ("
					 . "  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,"
					 . "  `table_name` VARCHAR(128) NOT NULL UNIQUE,"
					 . "  `pk_column` VARCHAR(64) NOT NULL DEFAULT 'id',"
					 . "  `row_count` BIGINT UNSIGNED NOT NULL DEFAULT 0,"
					 . "  `min_id` BIGINT NOT NULL DEFAULT 0,"
					 . "  `max_id` BIGINT NOT NULL DEFAULT 0,"
					 . "  `cln_void_ratio` DOUBLE NOT NULL DEFAULT 0,"
					 . "  `uncleaned_void_ratio` DOUBLE NOT NULL DEFAULT 0,"
					 . "  `cln_needs_clean` TINYINT(1) NOT NULL DEFAULT 0,"
					 . "  `is_alive` TINYINT(1) NOT NULL DEFAULT 1,"
					 . "  `bloom_blob` MEDIUMBLOB NULL,"
					 . "  `updated_at` DATETIME NOT NULL"
					 . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
		}
	}

	private function buildCreateVoidTableDdl(string $quotedVoidTable): string {
		switch ($this->context['driver']) {
			case 'pgsql':
				return "CREATE TABLE IF NOT EXISTS {$quotedVoidTable} ("
					 . "  id SERIAL PRIMARY KEY,"
					 . "  table_id INT NOT NULL,"
					 . "  start_id BIGINT NOT NULL,"
					 . "  end_id BIGINT NOT NULL,"
					 . "  gap_size BIGINT NOT NULL,"
					 . "  cleaned_rows BIGINT NOT NULL DEFAULT 0,"
					 . "  detected_at TIMESTAMP NOT NULL"
					 . ")";
			case 'sqlite':
				return "CREATE TABLE IF NOT EXISTS {$quotedVoidTable} ("
					 . "  id INTEGER PRIMARY KEY AUTOINCREMENT,"
					 . "  table_id INTEGER NOT NULL,"
					 . "  start_id INTEGER NOT NULL,"
					 . "  end_id INTEGER NOT NULL,"
					 . "  gap_size INTEGER NOT NULL,"
					 . "  cleaned_rows INTEGER NOT NULL DEFAULT 0,"
					 . "  detected_at TEXT NOT NULL"
					 . ")";
			case 'sqlsrv':
				return "IF OBJECT_ID(N'{$this->context['void_table']}', N'U') IS NULL "
					 . "CREATE TABLE {$quotedVoidTable} ("
					 . "  id INT IDENTITY(1,1) PRIMARY KEY,"
					 . "  table_id INT NOT NULL,"
					 . "  start_id BIGINT NOT NULL,"
					 . "  end_id BIGINT NOT NULL,"
					 . "  gap_size BIGINT NOT NULL,"
					 . "  cleaned_rows BIGINT NOT NULL DEFAULT 0,"
					 . "  detected_at DATETIME2 NOT NULL"
					 . ")";
			case 'oci':
				return "DECLARE cnt NUMBER; BEGIN "
					 . "SELECT COUNT(*) INTO cnt FROM user_tables WHERE table_name = UPPER('{$this->context['void_table']}'); "
					 . "IF cnt = 0 THEN EXECUTE IMMEDIATE 'CREATE TABLE {$quotedVoidTable} ("
					 . "  id NUMBER(10) GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,"
					 . "  table_id NUMBER(10) NOT NULL,"
					 . "  start_id NUMBER(19) NOT NULL,"
					 . "  end_id NUMBER(19) NOT NULL,"
					 . "  gap_size NUMBER(19) NOT NULL,"
					 . "  cleaned_rows NUMBER(19) DEFAULT 0 NOT NULL,"
					 . "  detected_at TIMESTAMP NOT NULL"
					 . ")'; END IF; END;";
			case 'mysql':
			default:
				return "CREATE TABLE IF NOT EXISTS {$quotedVoidTable} ("
					 . "  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,"
					 . "  `table_id` INT UNSIGNED NOT NULL,"
					 . "  `start_id` BIGINT NOT NULL,"
					 . "  `end_id` BIGINT NOT NULL,"
					 . "  `gap_size` BIGINT NOT NULL,"
					 . "  `cleaned_rows` BIGINT UNSIGNED NOT NULL DEFAULT 0,"
					 . "  `detected_at` DATETIME NOT NULL,"
					 . "  INDEX `idx_table_id` (`table_id`)"
					 . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
		}
	}

	private function buildCreateDeletedTableDdl(string $quotedDeletedTable): string {
		switch ($this->context['driver']) {
			case 'pgsql':
				return "CREATE TABLE IF NOT EXISTS {$quotedDeletedTable} ("
					 . "  id SERIAL PRIMARY KEY,"
					 . "  table_id INT NOT NULL,"
					 . "  start_id BIGINT NOT NULL,"
					 . "  end_id BIGINT NOT NULL,"
					 . "  gap_size BIGINT NOT NULL,"
					 . "  cleaned_rows BIGINT NOT NULL DEFAULT 0,"
					 . "  cleaned_at TIMESTAMP NOT NULL"
					 . ")";
			case 'sqlite':
				return "CREATE TABLE IF NOT EXISTS {$quotedDeletedTable} ("
					 . "  id INTEGER PRIMARY KEY AUTOINCREMENT,"
					 . "  table_id INTEGER NOT NULL,"
					 . "  start_id INTEGER NOT NULL,"
					 . "  end_id INTEGER NOT NULL,"
					 . "  gap_size INTEGER NOT NULL,"
					 . "  cleaned_rows INTEGER NOT NULL DEFAULT 0,"
					 . "  cleaned_at TEXT NOT NULL"
					 . ")";
			case 'sqlsrv':
				return "IF OBJECT_ID(N'{$this->context['deleted_table']}', N'U') IS NULL "
					 . "CREATE TABLE {$quotedDeletedTable} ("
					 . "  id INT IDENTITY(1,1) PRIMARY KEY,"
					 . "  table_id INT NOT NULL,"
					 . "  start_id BIGINT NOT NULL,"
					 . "  end_id BIGINT NOT NULL,"
					 . "  gap_size BIGINT NOT NULL,"
					 . "  cleaned_rows BIGINT NOT NULL DEFAULT 0,"
					 . "  cleaned_at DATETIME2 NOT NULL"
					 . ")";
			case 'oci':
				return "DECLARE cnt NUMBER; BEGIN "
					 . "SELECT COUNT(*) INTO cnt FROM user_tables WHERE table_name = UPPER('{$this->context['deleted_table']}'); "
					 . "IF cnt = 0 THEN EXECUTE IMMEDIATE 'CREATE TABLE {$quotedDeletedTable} ("
					 . "  id NUMBER(10) GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,"
					 . "  table_id NUMBER(10) NOT NULL,"
					 . "  start_id NUMBER(19) NOT NULL,"
					 . "  end_id NUMBER(19) NOT NULL,"
					 . "  gap_size NUMBER(19) NOT NULL,"
					 . "  cleaned_rows NUMBER(19) DEFAULT 0 NOT NULL,"
					 . "  cleaned_at TIMESTAMP NOT NULL"
					 . ")'; END IF; END;";
			case 'mysql':
			default:
				return "CREATE TABLE IF NOT EXISTS {$quotedDeletedTable} ("
					 . "  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,"
					 . "  `table_id` INT UNSIGNED NOT NULL,"
					 . "  `start_id` BIGINT NOT NULL,"
					 . "  `end_id` BIGINT NOT NULL,"
					 . "  `gap_size` BIGINT NOT NULL,"
					 . "  `cleaned_rows` BIGINT UNSIGNED NOT NULL DEFAULT 0,"
					 . "  `cleaned_at` DATETIME NOT NULL,"
					 . "  INDEX `idx_del_table_id` (`table_id`)"
					 . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
		}
	}

	private function getSqlNowExpression(): string {
		if ($this->context['driver'] === 'sqlite') {
			return "datetime('now')";
		}
		if ($this->context['driver'] === 'sqlsrv') {
			return 'SYSDATETIME()';
		}
		if ($this->context['driver'] === 'oci') {
			return 'SYSTIMESTAMP';
		}
		return 'NOW()';
	}

	private function fetchStats(): ?array {
		$qStats = $this->quote_identifier($this->context['stats_table']);
		$stmt = $this->pdo->prepare(
			"SELECT row_count, min_id, max_id, cln_void_ratio, uncleaned_void_ratio, cln_needs_clean, is_alive FROM {$qStats} WHERE id = :tid"
		);
		$stmt->execute([':tid' => (int)$this->context['table_id']]);
		$row = $stmt->fetch(\PDO::FETCH_ASSOC);

		if (!is_array($row)) {
			return null;
		}

		return [
			'row_count'            => (int)$row['row_count'],
			'min_id'               => (int)$row['min_id'],
			'max_id'               => (int)$row['max_id'],
			'cln_void_ratio'       => (float)$row['cln_void_ratio'],
			'uncleaned_void_ratio' => (float)$row['uncleaned_void_ratio'],
			'cln_needs_clean'      => (int)$row['cln_needs_clean'],
			'is_alive'             => (int)$row['is_alive'],
		];
	}

	private function initBloomFilter(int $expectedItems, float $falsePositiveRate): void {
		$bitSize = (int)ceil(-($expectedItems * log($falsePositiveRate)) / (\M_LN2 ** 2));
		$hashCount = max(1, (int)round(($bitSize / $expectedItems) * \M_LN2));
		$byteLength = (int)ceil($bitSize / 8);

		$this->bloom['size'] = $bitSize;
		$this->bloom['hashes'] = $hashCount;
		$this->bloom['bits'] = str_repeat("\0", $byteLength);
	}

	private function bloomAdd(string $value): void {
		[$h1, $h2] = $this->computeDoubleHash($value);
		$bitSize = (int)$this->bloom['size'];
		$hashCount = (int)$this->bloom['hashes'];

		for ($i = 0; $i < $hashCount; $i++) {
			$bitIndex = ($h1 + $i * $h2) % $bitSize;
			$bytePos = $bitIndex >> 3;
			$bitMask = 1 << ($bitIndex & 7);
			$this->bloom['bits'][$bytePos] = chr(ord($this->bloom['bits'][$bytePos]) | $bitMask);
		}
	}

	private function bloomMightContain(string $value): bool {
		[$h1, $h2] = $this->computeDoubleHash($value);
		$bitSize = (int)$this->bloom['size'];
		$hashCount = (int)$this->bloom['hashes'];

		for ($i = 0; $i < $hashCount; $i++) {
			$bitIndex = ($h1 + $i * $h2) % $bitSize;
			$bytePos = $bitIndex >> 3;
			$bitMask = 1 << ($bitIndex & 7);
			if ((ord($this->bloom['bits'][$bytePos]) & $bitMask) === 0) {
				return false;
			}
		}
		return true;
	}

	private function computeDoubleHash(string $value): array {
		$h1 = 2166136261;
		$h2 = 5381;
		$len = strlen($value);

		for ($i = 0; $i < $len; $i++) {
			$ch = ord($value[$i]);
			$h1 ^= $ch;
			$h1 = ($h1 * 16777619) & 0x7fffffff;
			$h2 = ((($h2 << 5) + $h2) ^ $ch) & 0x7fffffff;
		}

		return [$h1, $h2];
	}

	// =========================================================================
	// 内部ユーティリティ：セッション検査・接続プール・SQL解析・構文安全性検証
	// =========================================================================

	private function inspectPdoSession(): ?array {
		if ($this->context['driver'] === 'mysql') {
			$stmt = $this->pdo->query(
				'SELECT DATABASE() AS db_name, @@SESSION.character_set_client AS charset, @@SESSION.sql_mode AS sql_mode, @@SESSION.time_zone AS tz'
			);
			$info = $stmt ? $stmt->fetch(\PDO::FETCH_ASSOC) : false;
			if (!is_array($info) || empty($info['db_name'])) {
				$this->handleError('No database selected in MySQL PDO handler.');
				return null;
			}
			return $info;
		}

		if ($this->context['driver'] === 'pgsql') {
			$stmt = $this->pdo->query("SELECT current_database() AS db_name, current_setting('client_encoding') AS charset, current_setting('TimeZone') AS tz");
			$info = $stmt ? $stmt->fetch(\PDO::FETCH_ASSOC) : false;
			if (!is_array($info) || empty($info['db_name'])) {
				$this->handleError('No database selected in PostgreSQL PDO handler.');
				return null;
			}
			return $info;
		}

		if ($this->context['driver'] === 'sqlsrv') {
			$stmt = $this->pdo->query('SELECT DB_NAME() AS db_name');
			$info = $stmt ? $stmt->fetch(\PDO::FETCH_ASSOC) : false;
			return ['db_name' => is_array($info) ? (string)$info['db_name'] : 'master'];
		}

		return ['db_name' => (string)($this->pool['config']['dbname'] ?? 'default')];
	}

	private function initAsyncPool(array $sessionInfo, int $poolSize): bool {
		if (empty($this->pool['config'])) {
			return true;
		}

		if ($this->context['driver'] === 'mysql') {
			mysqli_report(\MYSQLI_REPORT_OFF);
			$host = (string)($this->pool['config']['host'] ?? '127.0.0.1');
			$user = (string)($this->pool['config']['user'] ?? '');
			$pass = (string)($this->pool['config']['password'] ?? '');
			$port = (int)($this->pool['config']['port'] ?? 3306);
			$charset = !empty($sessionInfo['charset']) ? (string)$sessionInfo['charset'] : 'utf8mb4';

			for ($i = 0; $i < $poolSize; $i++) {
				$link = @new \mysqli($host, $user, $pass, $this->context['db'], $port);
				if ($link->connect_errno !== 0) {
					$this->handleError("Failed to establish MySQL async socket: {$link->connect_error}");
					return false;
				}
				$link->set_charset($charset);
				if (!empty($sessionInfo['sql_mode'])) {
					$link->query("SET SESSION sql_mode = '" . $link->real_escape_string((string)$sessionInfo['sql_mode']) . "'");
				}
				if (!empty($sessionInfo['tz'])) {
					$link->query("SET SESSION time_zone = '" . $link->real_escape_string((string)$sessionInfo['tz']) . "'");
				}
				$this->pool['sockets'][$i] = $link;
				$this->pool['backend_ids'][$i] = (int)$link->thread_id;
				$this->pool['dirty'][$i] = false;
			}
			return true;
		}

		if ($this->context['driver'] === 'pgsql' && function_exists('pg_connect')) {
			$host = (string)($this->pool['config']['host'] ?? '127.0.0.1');
			$user = (string)($this->pool['config']['user'] ?? '');
			$pass = (string)($this->pool['config']['password'] ?? '');
			$port = (int)($this->pool['config']['port'] ?? 5432);
			$connStr = sprintf(
				"host=%s port=%d dbname=%s user=%s password=%s",
				addslashes($host),
				$port,
				addslashes($this->context['db']),
				addslashes($user),
				addslashes($pass)
			);

			for ($i = 0; $i < $poolSize; $i++) {
				$conn = @pg_connect($connStr, \PGSQL_CONNECT_FORCE_NEW);
				if ($conn === false) {
					$this->handleError('Failed to establish PostgreSQL async socket.');
					return false;
				}
				$this->pool['sockets'][$i] = $conn;
				$this->pool['backend_ids'][$i] = (int)pg_get_pid($conn);
				$this->pool['dirty'][$i] = false;
			}
			return true;
		}

		return true;
	}

	private function assertTargetTableExists(): bool {
		if ($this->quote_identifier($this->context['table']) === '' || $this->quote_identifier($this->context['pk']) === '') {
			return false;
		}

		if ($this->context['driver'] === 'sqlite') {
			$stmt = $this->pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = :tbl");
			$stmt->execute([':tbl' => $this->context['table']]);
		} elseif ($this->context['driver'] === 'oci') {
			$stmt = $this->pdo->prepare('SELECT COUNT(*) FROM user_tables WHERE table_name = UPPER(:tbl)');
			$stmt->execute([':tbl' => $this->context['table']]);
		} elseif ($this->context['driver'] === 'pgsql') {
			$stmt = $this->pdo->prepare(
				"SELECT COUNT(*) FROM information_schema.tables WHERE table_catalog = :db AND table_schema = current_schema() AND table_name = :tbl"
			);
			$stmt->execute([':db' => $this->context['db'], ':tbl' => $this->context['table']]);
		} else {
			$stmt = $this->pdo->prepare(
				'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = :db AND TABLE_NAME = :tbl'
			);
			$dbParam = $this->context['driver'] === 'sqlsrv' ? 'dbo' : $this->context['db'];
			$stmt->execute([':db' => $dbParam, ':tbl' => $this->context['table']]);
		}

		if ((int)$stmt->fetchColumn() === 0) {
			$this->markTableMissingInCatalog($this->context['table']);
			$this->handleError("Target table `{$this->context['table']}` does not exist in database `{$this->context['db']}`.");
			return false;
		}

		return true;
	}

	private function narrowBoundsByWhere(string $whereClause, int $globalMin, int $globalMax): array {
		if (preg_match('/\b(?:OR|NOT)\b/i', $whereClause) === 1) {
			return [$globalMin, $globalMax];
		}

		$minBound = $globalMin;
		$maxBound = $globalMax;

		$openQ = preg_quote($this->context['spec']['quote'][0], '/');
		$closeQ = preg_quote($this->context['spec']['quote'][1], '/');
		$pkPattern = '(?:' . $openQ . ')?' . preg_quote($this->context['pk'], '/') . '(?:' . $closeQ . ')?';

		if (preg_match('/\b' . $pkPattern . '\s+BETWEEN\s+(\d+)\s+AND\s+(\d+)/i', $whereClause, $m) === 1) {
			$minBound = max($minBound, (int)$m[1]);
			$maxBound = min($maxBound, (int)$m[2]);
		}

		if (preg_match('/\b' . $pkPattern . '\s*(>=|>)\s*(\d+)/i', $whereClause, $m) === 1) {
			$val = ($m[1] === '>') ? (int)$m[2] + 1 : (int)$m[2];
			$minBound = max($minBound, $val);
		}

		if (preg_match('/\b' . $pkPattern . '\s*(<=|<)\s*(\d+)/i', $whereClause, $m) === 1) {
			$val = ($m[1] === '<') ? (int)$m[2] - 1 : (int)$m[2];
			$maxBound = min($maxBound, $val);
		}

		if (preg_match('/(?:^|\bAND\s+)' . $pkPattern . '\s*=\s*(\d+)(?:\s|$|\bAND\b)/i', $whereClause, $m) === 1) {
			$val = (int)$m[1];
			$minBound = max($minBound, $val);
			$maxBound = min($maxBound, $val);
		}

		return [$minBound, $maxBound];
	}

	private function parseSelectSql(string $sql): ?array {
		$trimmed = rtrim(trim($sql), ';');
		if (strpos($trimmed, ';') !== false) {
			$this->handleError('Multiple SQL statements are prohibited.');
			return null;
		}

		if (preg_match('/^SELECT\s+([\s\S]+?)\s+FROM\s+([a-zA-Z0-9_`"[\].]+)(?:[\s\S]*)$/i', $trimmed, $m) !== 1) {
			$this->handleError('Invalid SELECT SQL syntax.');
			return null;
		}

		$selectClause = trim($m[1]);
		if (!$this->isMatchingTargetTable($m[2])) {
			$this->handleError("Table mismatch: expected `{$this->context['table']}`, got `{$m[2]}`.");
			return null;
		}

		$whereClause = '1=1';
		if (preg_match('/\bWHERE\s+([\s\S]+?)(?:\bORDER\s+BY\b|\bGROUP\s+BY\b|\bLIMIT\b|\bFETCH\b|$)/i', $trimmed, $wm) === 1) {
			$whereClause = trim($wm[1]);
		}

		$limitVal = null;
		if (preg_match('/\bLIMIT\s+(\d+)\s*$/i', $trimmed, $lm) === 1) {
			$limitVal = (int)$lm[1];
		}

		$pkEqValue = null;
		if (preg_match('/\b(?:OR|NOT)\b/i', $whereClause) !== 1) {
			$openQ = preg_quote($this->context['spec']['quote'][0], '/');
			$closeQ = preg_quote($this->context['spec']['quote'][1], '/');
			$pkPattern = '/(?:^|\bAND\s+)(?:' . $openQ . ')?' . preg_quote($this->context['pk'], '/') . '(?:' . $closeQ . ')?\s*=\s*(\d+)(?:\s|$|\bAND\b)/i';

			if (preg_match($pkPattern, $whereClause, $pkm) === 1) {
				$pkEqValue = (int)$pkm[1];
			}
		}

		return [
			'select_clause' => $selectClause,
			'where_clause'  => $whereClause,
			'limit'         => $limitVal,
			'pk_eq_value'   => $pkEqValue,
		];
	}

	private function projectColumns(array $row, string $selectClause): array {
		if ($selectClause === '*') {
			return $row;
		}

		$cols = array_map('trim', explode(',', $selectClause));
		$projected = [];

		foreach ($cols as $colExpr) {
			if (preg_match('/^(?:[`"[\]]?([a-zA-Z0-9_]+)[`"[\]]?\.)?[`"[\]]?([a-zA-Z0-9_]+)[`"[\]]?(?:\s+AS\s+[`"[\]]?([a-zA-Z0-9_]+)[`"[\]]?)?$/i', $colExpr, $cm) === 1) {
				$colName = $cm[2];
				$alias = !empty($cm[3]) ? $cm[3] : $colName;
				if (array_key_exists($colName, $row)) {
					$projected[$alias] = $row[$colName];
				}
			} else {
				return $row;
			}
		}

		return !empty($projected) ? $projected : $row;
	}

	private function quoteValue($value, bool &$hasError): string {
		if ($value === null) {
			return 'NULL';
		}
		if (is_bool($value)) {
			if ($this->context['driver'] === 'pgsql') {
				return $value ? 'TRUE' : 'FALSE';
			}
			return $value ? '1' : '0';
		}
		if (is_int($value)) {
			return (string)$value;
		}
		if (is_float($value)) {
			if (!is_finite($value)) {
				$hasError = true;
				$this->handleError('Infinite or NaN float value is not allowed.', \InvalidArgumentException::class);
				return '';
			}
			return (string)$value;
		}
		if (is_string($value)) {
			$quoted = $this->pdo->quote($value);
			if ($quoted !== false) {
				return $quoted;
			}
			return "'" . str_replace("'", "''", $value) . "'";
		}
		if (is_array($value)) {
			if (empty($value)) {
				$hasError = true;
				$this->handleError('Empty array cannot be bound to SQL.', \InvalidArgumentException::class);
				return '';
			}
			$items = [];
			foreach ($value as $item) {
				$items[] = $this->quoteValue($item, $hasError);
				if ($hasError) {
					return '';
				}
			}
			return '(' . implode(', ', $items) . ')';
		}

		$hasError = true;
		$this->handleError('Unsupported parameter type: ' . gettype($value), \InvalidArgumentException::class);
		return '';
	}

	private function isMatchingTargetTable(string $rawIdentifier): bool {
		$parts = explode('.', $rawIdentifier);
		$tablePart = trim(end($parts), "`\"[]");
		return $tablePart === $this->context['table'];
	}

	private function hasBusySocket(array $busy): bool {
		foreach ($busy as $state) {
			if ($state !== false) {
				return true;
			}
		}
		return false;
	}

	private function drainMysqlSocket(\mysqli $sock): void {
		$r = [$sock];
		$e = [$sock];
		$j = [$sock];
		if (@mysqli_poll($r, $e, $j, 0, 200000) > 0) {
			$res = @$sock->reap_async_query();
			if ($res instanceof \mysqli_result) {
				$res->free();
			}
		}
	}

	private function drainPgsqlSocket($conn): void {
		$tries = 0;
		while (pg_connection_busy($conn) && $tries < 50) {
			usleep(2000);
			$tries++;
		}
		while (!pg_connection_busy($conn) && ($res = @pg_get_result($conn))) {
			pg_free_result($res);
		}
	}

	private function killBusyQueries(array $busy): void {
		if ($this->context['driver'] === 'mysql') {
			$host = (string)($this->pool['config']['host'] ?? '127.0.0.1');
			$user = (string)($this->pool['config']['user'] ?? '');
			$pass = (string)($this->pool['config']['password'] ?? '');
			$port = (int)($this->pool['config']['port'] ?? 3306);

			$killer = @new \mysqli($host, $user, $pass, $this->context['db'], $port);
			if ($killer->connect_errno === 0) {
				foreach ($busy as $idx => $state) {
					if ($state !== false && isset($this->pool['backend_ids'][$idx])) {
						@$killer->query("KILL QUERY {$this->pool['backend_ids'][$idx]}");
						$this->pool['dirty'][$idx] = true;
					}
				}
				@$killer->close();
			} else {
				foreach ($busy as $idx => $state) {
					if ($state !== false) {
						$this->pool['dirty'][$idx] = true;
					}
				}
			}
			return;
		}

		if ($this->context['driver'] === 'pgsql' && function_exists('pg_cancel_query')) {
			foreach ($busy as $idx => $state) {
				if ($state !== false && isset($this->pool['sockets'][$idx])) {
					@pg_cancel_query($this->pool['sockets'][$idx]);
					$this->pool['dirty'][$idx] = true;
				}
			}
		}
	}

	private function handleError(string $message, string $exceptionClass = \RuntimeException::class): void {
		if ($this->context['error_mode'] === \PDO::ERRMODE_EXCEPTION) {
			throw new $exceptionClass("[MONSRCH] {$message}");
		}
		if ($this->context['error_mode'] === \PDO::ERRMODE_WARNING) {
			trigger_error("[MONSRCH] {$message}", \E_USER_WARNING);
		}
	}
}
