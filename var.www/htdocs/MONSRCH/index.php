<?php
declare(strict_types=1);

require_once __DIR__ . '/MONSRCH.php';

// ============================================================================
// バックエンド API 処理（マルチテーブル・虫食い削除・空洞清掃・ベンチマーク）
// ============================================================================
if (isset($_GET['action'])) {
	@set_time_limit(0);
	@ini_set('memory_limit', '1024M');
	header('Content-Type: application/json; charset=utf-8');

	$action = (string)$_GET['action'];
	$driver = (string)($_GET['driver'] ?? 'mysql'); // 'mysql' | 'pgsql'
	$allowedTables = ['bench_citizens', 'bench_orders', 'bench_logs'];
	$tableName = (string)($_GET['table'] ?? 'bench_citizens');
	if (!in_array($tableName, $allowedTables, true)) {
		$tableName = 'bench_citizens';
	}
	$histTableName = 'bench_history';

	try {
		if ($driver === 'pgsql') {
			$host = getenv('PG_HOST') ?: 'host_master-db';
			$port = (int)(getenv('PG_PORT') ?: 5432);
			$user = getenv('PG_USER') ?: 'root';
			$pass = getenv('PG_PASSWORD') !== false ? getenv('PG_PASSWORD') : 'root';
			$dbName = 'monsrch_bench';

			$rootPdo = new PDO("pgsql:host={$host};port={$port};dbname=postgres", $user, $pass, [
				PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
			]);
			$chk = $rootPdo->prepare('SELECT 1 FROM pg_database WHERE datname = :db');
			$chk->execute([':db' => $dbName]);
			if ($chk->fetchColumn() === false) {
				$rootPdo->exec("CREATE DATABASE \"{$dbName}\" ENCODING 'UTF8'");
			}

			$pdo = new PDO("pgsql:host={$host};port={$port};dbname={$dbName}", $user, $pass, [
				PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
				PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
			]);
			$qTbl = "\"{$tableName}\"";
			$qHist = "\"{$histTableName}\"";

			$ddls = [
				"CREATE TABLE IF NOT EXISTS \"bench_citizens\" (
					\"id\" BIGINT NOT NULL PRIMARY KEY,
					\"city\" VARCHAR(32) NOT NULL,
					\"tax_code\" VARCHAR(32) NOT NULL,
					\"status\" VARCHAR(16) NOT NULL,
					\"age\" INT NOT NULL,
					\"payload\" VARCHAR(255) NOT NULL
				)",
				"CREATE TABLE IF NOT EXISTS \"bench_orders\" (
					\"id\" BIGINT NOT NULL PRIMARY KEY,
					\"city\" VARCHAR(32) NOT NULL,
					\"tax_code\" VARCHAR(32) NOT NULL,
					\"status\" VARCHAR(16) NOT NULL,
					\"age\" INT NOT NULL,
					\"payload\" VARCHAR(255) NOT NULL
				)",
				"CREATE TABLE IF NOT EXISTS \"bench_logs\" (
					\"id\" BIGINT NOT NULL PRIMARY KEY,
					\"citizen_id\" BIGINT NOT NULL,
					\"city\" VARCHAR(32) NOT NULL,
					\"tax_code\" VARCHAR(32) NOT NULL,
					\"status\" VARCHAR(16) NOT NULL,
					\"age\" INT NOT NULL,
					\"payload\" VARCHAR(255) NOT NULL
				)",
				"CREATE INDEX IF NOT EXISTS \"idx_bench_logs_cid\" ON \"bench_logs\" (\"citizen_id\")",
			];
			$histDdl = "CREATE TABLE IF NOT EXISTS {$qHist} (
				\"id\" SERIAL PRIMARY KEY,
				\"driver\" VARCHAR(16) NOT NULL,
				\"table_name\" VARCHAR(64) NOT NULL DEFAULT 'bench_citizens',
				\"run_no\" INT NOT NULL,
				\"case_idx\" INT NOT NULL,
				\"case_label\" VARCHAR(64) NOT NULL,
				\"pdo_ms\" DOUBLE PRECISION NOT NULL,
				\"sync_ms\" DOUBLE PRECISION NOT NULL,
				\"async_ms\" DOUBLE PRECISION NOT NULL,
				\"created_at\" TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
			)";
		} else {
			$host = getenv('DB_HOST') ?: '127.0.0.1';
			$port = (int)(getenv('DB_PORT') ?: 3306);
			$user = getenv('DB_USER') ?: 'root';
			$pass = getenv('DB_PASSWORD') !== false ? getenv('DB_PASSWORD') : '';
			$dbName = 'monsrch_bench';

			$rootPdo = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, [
				PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
			]);
			$rootPdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4");

			$pdo = new PDO("mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4", $user, $pass, [
				PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
				PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
			]);
			$qTbl = "`{$tableName}`";
			$qHist = "`{$histTableName}`";

			$ddls = [
				"CREATE TABLE IF NOT EXISTS `bench_citizens` (
					`id` BIGINT NOT NULL PRIMARY KEY,
					`city` VARCHAR(32) NOT NULL,
					`tax_code` VARCHAR(32) NOT NULL,
					`status` VARCHAR(16) NOT NULL,
					`age` INT NOT NULL,
					`payload` VARCHAR(255) NOT NULL
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
				"CREATE TABLE IF NOT EXISTS `bench_orders` (
					`id` BIGINT NOT NULL PRIMARY KEY,
					`city` VARCHAR(32) NOT NULL,
					`tax_code` VARCHAR(32) NOT NULL,
					`status` VARCHAR(16) NOT NULL,
					`age` INT NOT NULL,
					`payload` VARCHAR(255) NOT NULL
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
				"CREATE TABLE IF NOT EXISTS `bench_logs` (
					`id` BIGINT NOT NULL PRIMARY KEY,
					`citizen_id` BIGINT NOT NULL,
					`city` VARCHAR(32) NOT NULL,
					`tax_code` VARCHAR(32) NOT NULL,
					`status` VARCHAR(16) NOT NULL,
					`age` INT NOT NULL,
					`payload` VARCHAR(255) NOT NULL,
					INDEX `idx_citizen_id` (`citizen_id`)
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			];
			$histDdl = "CREATE TABLE IF NOT EXISTS {$qHist} (
				`id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
				`driver` VARCHAR(16) NOT NULL,
				`table_name` VARCHAR(64) NOT NULL DEFAULT 'bench_citizens',
				`run_no` INT UNSIGNED NOT NULL,
				`case_idx` TINYINT UNSIGNED NOT NULL,
				`case_label` VARCHAR(64) NOT NULL,
				`pdo_ms` DOUBLE NOT NULL,
				`sync_ms` DOUBLE NOT NULL,
				`async_ms` DOUBLE NOT NULL,
				`created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
		}

		foreach ($ddls as $sqlDdl) {
			$pdo->exec($sqlDdl);
		}
		$pdo->exec($histDdl);

		// 既存の履歴テーブルに table_name カラムが無い場合は自動マイグレーション
		try {
			$pdo->query("SELECT table_name FROM {$qHist} LIMIT 1");
		} catch (Throwable $ignore) {
			if ($driver === 'pgsql') {
				$pdo->exec("ALTER TABLE {$qHist} ADD COLUMN \"table_name\" VARCHAR(64) NOT NULL DEFAULT 'bench_citizens'");
			} else {
				$pdo->exec("ALTER TABLE {$qHist} ADD COLUMN `table_name` VARCHAR(64) NOT NULL DEFAULT 'bench_citizens' AFTER `driver`");
			}
		}

		$quoteIdent = static function (string $name) use ($driver): string {
			return ($driver === 'pgsql') ? "\"{$name}\"" : "`{$name}`";
		};

		// 全3テーブルの現在件数とカタログ3テーブル状態を取得するヘルパー
		$fetchCatalogSummary = static function () use ($pdo, $allowedTables, $quoteIdent): array {
			$tablesInfo = [];
			foreach ($allowedTables as $tbl) {
				$qt = $quoteIdent($tbl);
				$cnt = (int)$pdo->query("SELECT COUNT(*) FROM {$qt}")->fetchColumn();
				$tablesInfo[$tbl] = [
					'table_name'         => $tbl,
					'row_count'          => $cnt,
					'ready'              => ($cnt >= 100000),
					'table_id'           => null,
					'min_id'             => 0,
					'max_id'             => 0,
					'total_void_pct'     => 0.0,
					'uncleaned_void_pct' => 0.0,
					'needs_clean'        => false,
					'is_alive'           => true,
					'uncleaned_voids'    => [], // monsrch_void_cln_stats（未掃除ID空間）
					'cleaned_spaces'     => [], // monsrch_deleted_spaces（掃除済みID空間）
				];
			}

			try {
				$catRows = $pdo->query(
					"SELECT id, table_name, row_count, min_id, max_id, cln_void_ratio, uncleaned_void_ratio, cln_needs_clean, is_alive FROM monsrch_table_stats ORDER BY id ASC"
				)->fetchAll();

				foreach ($catRows as $cr) {
					$tName = (string)$cr['table_name'];
					$tid = (int)$cr['id'];

					$vStmt = $pdo->prepare("SELECT start_id, end_id, gap_size, detected_at FROM monsrch_void_cln_stats WHERE table_id = :tid ORDER BY start_id ASC");
					$vStmt->execute([':tid' => $tid]);
					$uncleanedRows = $vStmt->fetchAll();

					$dStmt = $pdo->prepare("SELECT start_id, end_id, gap_size, cleaned_rows, cleaned_at FROM monsrch_deleted_spaces WHERE table_id = :tid ORDER BY start_id ASC");
					$dStmt->execute([':tid' => $tid]);
					$cleanedRows = $dStmt->fetchAll();

					if (!isset($tablesInfo[$tName])) {
						$tablesInfo[$tName] = [
							'table_name' => $tName,
							'row_count'  => (int)$cr['row_count'],
							'ready'      => ((int)$cr['row_count'] > 0),
						];
					}
					$tablesInfo[$tName]['table_id'] = $tid;
					$tablesInfo[$tName]['min_id'] = (int)$cr['min_id'];
					$tablesInfo[$tName]['max_id'] = (int)$cr['max_id'];
					$tablesInfo[$tName]['total_void_pct'] = round(((float)$cr['cln_void_ratio']) * 100, 1);
					$tablesInfo[$tName]['uncleaned_void_pct'] = round(((float)$cr['uncleaned_void_ratio']) * 100, 1);
					$tablesInfo[$tName]['needs_clean'] = ((int)$cr['cln_needs_clean'] === 1);
					$tablesInfo[$tName]['is_alive'] = ((int)$cr['is_alive'] === 1);
					$tablesInfo[$tName]['uncleaned_voids'] = $uncleanedRows;
					$tablesInfo[$tName]['cleaned_spaces'] = $cleanedRows;
				}
			} catch (Throwable $ignore) {
			}

			return $tablesInfo;
		};

		// 数値配列から統計指標（平均・中央値・標準偏差・変動係数・Min・Max・P95）を算出
		$computeStats = static function (array $values): array {
			$n = count($values);
			if ($n === 0) {
				return ['n' => 0, 'mean' => 0.0, 'median' => 0.0, 'stddev' => 0.0, 'cv' => 0.0, 'min' => 0.0, 'max' => 0.0, 'p95' => 0.0];
			}
			sort($values, SORT_NUMERIC);
			$mean = array_sum($values) / $n;
			$mid = intdiv($n, 2);
			$median = ($n % 2 === 1) ? (float)$values[$mid] : (($values[$mid - 1] + $values[$mid]) / 2.0);

			$varianceSum = 0.0;
			foreach ($values as $v) {
				$varianceSum += ($v - $mean) ** 2;
			}
			$stddev = ($n > 1) ? sqrt($varianceSum / ($n - 1)) : 0.0;
			$cv = ($mean > 0) ? ($stddev / $mean) * 100.0 : 0.0;
			$p95Index = min($n - 1, (int)ceil($n * 0.95) - 1);

			return [
				'n'      => $n,
				'mean'   => round($mean, 3),
				'median' => round($median, 3),
				'stddev' => round($stddev, 3),
				'cv'     => round($cv, 1),
				'min'    => round((float)$values[0], 3),
				'max'    => round((float)$values[$n - 1], 3),
				'p95'    => round((float)$values[max(0, $p95Index)], 3),
			];
		};

		$fetchHistoryPayload = static function (PDO $pdo, string $qHist, string $driver, string $tableName) use ($computeStats): array {
			$stmt = $pdo->prepare(
				"SELECT run_no, case_idx, case_label, pdo_ms, sync_ms, async_ms, created_at FROM {$qHist} "
			  . "WHERE driver = :drv AND table_name = :tbl ORDER BY run_no ASC, case_idx ASC"
			);
			$stmt->execute([':drv' => $driver, ':tbl' => $tableName]);
			$rows = $stmt->fetchAll();

			$byCase = [];
			$runNos = [];
			foreach ($rows as $r) {
				$cIdx = (int)$r['case_idx'];
				$rNo = (int)$r['run_no'];
				$runNos[$rNo] = $r['created_at'];
				if (!isset($byCase[$cIdx])) {
					$byCase[$cIdx] = ['case_idx' => $cIdx, 'case_label' => $r['case_label'], 'series' => []];
				}
				$byCase[$cIdx]['series'][] = [
					'run_no'     => $rNo,
					'pdo_ms'     => (float)$r['pdo_ms'],
					'sync_ms'    => (float)$r['sync_ms'],
					'async_ms'   => (float)$r['async_ms'],
					'created_at' => $r['created_at'],
				];
			}

			$caseStats = [];
			foreach ($byCase as $cIdx => $info) {
				$pdoArr = array_column($info['series'], 'pdo_ms');
				$syncArr = array_column($info['series'], 'sync_ms');
				$asyncArr = array_column($info['series'], 'async_ms');
				$cnt = count($info['series']);

				$prevDiff = null;
				if ($cnt >= 2) {
					$cur = $info['series'][$cnt - 1];
					$prv = $info['series'][$cnt - 2];
					$prevDiff = [
						'prev_run_no' => $prv['run_no'],
						'pdo_delta'   => round($cur['pdo_ms'] - $prv['pdo_ms'], 3),
						'sync_delta'  => round($cur['sync_ms'] - $prv['sync_ms'], 3),
						'async_delta' => round($cur['async_ms'] - $prv['async_ms'], 3),
						'async_pct'   => ($prv['async_ms'] > 0) ? round((($cur['async_ms'] - $prv['async_ms']) / $prv['async_ms']) * 100, 1) : 0.0,
					];
				}

				$caseStats[$cIdx] = [
					'case_idx'   => $cIdx,
					'case_label' => $info['case_label'],
					'series'     => $info['series'],
					'prev_diff'  => $prevDiff,
					'stats'      => [
						'pdo'   => $computeStats($pdoArr),
						'sync'  => $computeStats($syncArr),
						'async' => $computeStats($asyncArr),
					],
				];
			}

			return ['total_runs' => count($runNos), 'by_case' => array_values($caseStats)];
		};

		// --------------------------------------------------------------------
		// アクション1: 現在のステータス ＆ カタログ情報 ＆ 履歴取得
		// --------------------------------------------------------------------
		if ($action === 'status') {
			$catalogSummary = $fetchCatalogSummary();
			$curTableInfo = $catalogSummary[$tableName] ?? null;

			echo json_encode([
				'ok'          => true,
				'driver'      => $driver,
				'table'       => $tableName,
				'row_count'   => $curTableInfo['row_count'] ?? 0,
				'ready'       => $curTableInfo['ready'] ?? false,
				'catalog'     => $curTableInfo,
				'all_catalog' => array_values($catalogSummary),
				'history'     => $fetchHistoryPayload($pdo, $qHist, $driver, $tableName),
			]);
			exit;
		}

		// --------------------------------------------------------------------
		// アクション2: 計測履歴のクリア
		// --------------------------------------------------------------------
		if ($action === 'clear_history') {
			$delStmt = $pdo->prepare("DELETE FROM {$qHist} WHERE driver = :drv AND table_name = :tbl");
			$delStmt->execute([':drv' => $driver, ':tbl' => $tableName]);
			echo json_encode([
				'ok'      => true,
				'history' => $fetchHistoryPayload($pdo, $qHist, $driver, $tableName),
			]);
			exit;
		}

		// --------------------------------------------------------------------
		// アクション3: 全3テーブル（または指定テーブル）へ200万件データ生成＋カタログ登録
		// --------------------------------------------------------------------
		if ($action === 'seed') {
			$genStart = microtime(true);
			$seedMode = (string)($_GET['mode'] ?? 'single'); // 'single' | 'all'
			$targetList = ($seedMode === 'all') ? $allowedTables : [$tableName];

			$insertRange = static function (PDO $pdo, string $tbl, string $qTbl, int $startId, int $count) {
				$cities = ['Nagoya', 'Tokyo', 'Osaka', 'Fukuoka', 'Sapporo', 'Sendai'];
				$batchSize = 5000;
				$isLog = ($tbl === 'bench_logs');
				$pdo->beginTransaction();

				for ($offset = 0; $offset < $count; $offset += $batchSize) {
					$limit = min($batchSize, $count - $offset);
					$values = [];
					for ($i = 0; $i < $limit; $i++) {
						$id = $startId + $offset + $i;
						$city = $cities[$id % 6];
						$taxCode = 'TX-' . $id;
						$status = ($id % 10 === 0) ? 'VIP' : 'ACTIVE';
						$age = 18 + ($id % 70);
						$payload = "Record block id={$id} on {$tbl} ({$city})";
						if ($isLog) {
							$values[] = "({$id}, {$id}, '{$city}', '{$taxCode}', '{$status}', {$age}, '{$payload}')";
						} else {
							$values[] = "({$id}, '{$city}', '{$taxCode}', '{$status}', {$age}, '{$payload}')";
						}
					}
					if ($isLog) {
						$pdo->exec("INSERT INTO {$qTbl} (id, citizen_id, city, tax_code, status, age, payload) VALUES " . implode(',', $values));
					} else {
						$pdo->exec("INSERT INTO {$qTbl} (id, city, tax_code, status, age, payload) VALUES " . implode(',', $values));
					}
				}
				$pdo->commit();
			};

			foreach ($targetList as $tName) {
				$qt = $quoteIdent($tName);
				$pdo->exec("TRUNCATE TABLE {$qt}");

				// 既存カタログ記録があれば一旦クリアして新規登録扱いにする
				try {
					$delVoid = $pdo->prepare("DELETE FROM monsrch_void_cln_stats WHERE table_id IN (SELECT id FROM monsrch_table_stats WHERE table_name = :tbl)");
					$delVoid->execute([':tbl' => $tName]);
					$delCat = $pdo->prepare("DELETE FROM monsrch_table_stats WHERE table_name = :tbl");
					$delCat->execute([':tbl' => $tName]);
				} catch (Throwable $ignore) {
				}

				// 200万件生成（1〜500,000 および 5,000,000〜6,499,999）
				$insertRange($pdo, $tName, $qt, 1, 500000);
				$insertRange($pdo, $tName, $qt, 5000000, 1500000);

				if ($driver === 'pgsql') {
					$pdo->exec("ANALYZE {$qt}");
				}

				// MONSRCH を起動して monsrch_table_stats に自動採番登録＆ブルームフィルタ同期
				$mon = new MONSRCH($pdo, $tName, [
					'host' => $host, 'port' => $port, 'user' => $user, 'password' => $pass,
				], 'id', 8);
				$mon->sync_monsrch_stats();
			}

			$catalogSummary = $fetchCatalogSummary();
			echo json_encode([
				'ok'          => true,
				'elapsed_ms'  => round((microtime(true) - $genStart) * 1000, 2),
				'seeded_cnt'  => count($targetList),
				'row_count'   => $catalogSummary[$tableName]['row_count'] ?? 2000000,
				'catalog'     => $catalogSummary[$tableName] ?? null,
				'all_catalog' => array_values($catalogSummary),
			]);
			exit;
		}

		// --------------------------------------------------------------------
		// アクション4: 虫食いデータ削除（塊クレーター削除 ＋ バラバラ歯抜け削除）
		// --------------------------------------------------------------------
		if ($action === 'fragment_delete') {
			$delStart = microtime(true);
			$mon = new MONSRCH($pdo, $tableName, [
				'host' => $host, 'port' => $port, 'user' => $user, 'password' => $pass,
			], 'id', 8);

			$totalRemoved = 0;

			// 1. 固まった塊（クレーター）の連続削除（ランダム位置から 40,000〜70,000件の連続区間を2箇所削除）
			for ($c = 0; $c < 2; $c++) {
				$blockStart = ($c === 0)
					? random_int(50000, 380000)
					: random_int(5100000, 6200000);
				$blockLen = random_int(40000, 70000);
				$blockEnd = $blockStart + $blockLen;

				$sqlBlock = $mon->esc_monsrch("DELETE FROM {$tableName} WHERE id BETWEEN :s AND :e", [
					':s' => $blockStart,
					':e' => $blockEnd,
				]);
				$totalRemoved += $mon->mod_monsrch($sqlBlock, 2000);
			}

			// 2. バラバラの虫食い削除（ランダムな小区間・条件で歯抜けを散りばめる）
			for ($r = 0; $r < 12; $r++) {
				$randCenter = ($r % 2 === 0)
					? random_int(10000, 490000)
					: random_int(5010000, 6480000);
				$randWidth = random_int(500, 2500);
				$sqlScatter = $mon->esc_monsrch("DELETE FROM {$tableName} WHERE id BETWEEN :s AND :e AND age >= :age", [
					':s'   => $randCenter,
					':e'   => $randCenter + $randWidth,
					':age' => 45,
				]);
				$totalRemoved += $mon->mod_monsrch($sqlScatter, 500);
			}

			// 削除後の最新統計と空洞率をカタログへ反映
			$mon->sync_monsrch_stats();
			$catalogSummary = $fetchCatalogSummary();

			echo json_encode([
				'ok'          => true,
				'removed'     => $totalRemoved,
				'elapsed_ms'  => round((microtime(true) - $delStart) * 1000, 2),
				'row_count'   => $catalogSummary[$tableName]['row_count'] ?? 0,
				'catalog'     => $catalogSummary[$tableName] ?? null,
				'all_catalog' => array_values($catalogSummary),
			]);
			exit;
		}

		// --------------------------------------------------------------------
		// アクション5: 超空洞ボイド検出＆孤児データ清掃 (cln_monsrch_void)
		// --------------------------------------------------------------------
		if ($action === 'clean_voids') {
			$clnStart = microtime(true);
			$mon = new MONSRCH($pdo, $tableName, [
				'host' => $host, 'port' => $port, 'user' => $user, 'password' => $pass,
			], 'id', 8);

			// bench_citizens の場合は子テーブル bench_logs の孤児データ(citizen_id)も同時に真空掃除する
			if ($tableName === 'bench_citizens') {
				$voids = $mon->cln_monsrch_void(10000, 30, 'bench_logs', 'citizen_id', 50000, true);
			} else {
				$voids = $mon->cln_monsrch_void(10000, 30, null, null, 50000, true);
			}

			$totalOrphansCleaned = array_sum(array_column($voids, 'cleaned_rows'));
			$catalogSummary = $fetchCatalogSummary();

			echo json_encode([
				'ok'              => true,
				'voids_found'     => count($voids),
				'orphans_cleaned' => $totalOrphansCleaned,
				'voids'           => $voids,
				'elapsed_ms'      => round((microtime(true) - $clnStart) * 1000, 2),
				'catalog'         => $catalogSummary[$tableName] ?? null,
				'all_catalog'     => array_values($catalogSummary),
			]);
			exit;
		}

		// --------------------------------------------------------------------
		// アクション6: 3指標比較ベンチマーク実行（歯抜け・削除後状態でも自動適応）
		// --------------------------------------------------------------------
		if ($action === 'run') {
			$curCount = (int)$pdo->query("SELECT COUNT(*) FROM {$qTbl}")->fetchColumn();
			if ($curCount < 10000) {
				throw new RuntimeException("対象テーブル（{$tableName}）のデータが不足しています。先に「データ生成」を押してください。");
			}

			// 削除後でも確実にヒットする実在レコードのIDを後半ブロック中央・末尾付近から動的にピックアップ
			$midCandidate = $pdo->query("SELECT id, tax_code FROM {$qTbl} WHERE id >= 5500000 ORDER BY id ASC LIMIT 1")->fetch();
			if (!is_array($midCandidate)) {
				$midCandidate = $pdo->query("SELECT id, tax_code FROM {$qTbl} ORDER BY id DESC LIMIT 1 OFFSET " . intdiv($curCount, 4))->fetch();
			}
			$tailCandidate = $pdo->query("SELECT id, tax_code FROM {$qTbl} ORDER BY id DESC LIMIT 1 OFFSET 50")->fetch();

			$midTaxCode = (string)($midCandidate['tax_code'] ?? 'TX-5749888');
			$tailTaxCode = (string)($tailCandidate['tax_code'] ?? 'TX-6499910');

			$monSyncOnly = new MONSRCH($pdo, $tableName, [], 'id');

			$initStart = hrtime(true);
			$monAsyncFull = new MONSRCH($pdo, $tableName, [
				'host' => $host, 'port' => $port, 'user' => $user, 'password' => $pass,
			], 'id', 8);
			$initMs = round((hrtime(true) - $initStart) / 1e6, 3);

			$measure = static function (callable $fn): array {
				gc_collect_cycles();
				$memBefore = memory_get_usage();
				$start = hrtime(true);
				$res = $fn();
				$ms = round((hrtime(true) - $start) / 1e6, 3);
				$memKb = round(max(0, memory_get_usage() - $memBefore) / 1024, 2);
				return ['ms' => $ms, 'mem_kb' => $memKb, 'res' => $res];
			};

			$cases = [];

			// --- テスト1: 非インデックス中間検索 ---
			$t1Pdo = $measure(static function () use ($pdo, $qTbl, $midTaxCode) {
				$stmt = $pdo->prepare("SELECT id, city, tax_code, status FROM {$qTbl} WHERE tax_code = :c LIMIT 1");
				$stmt->execute([':c' => $midTaxCode]);
				return $stmt->fetch();
			});
			$t1Sync = $measure(static function () use ($monSyncOnly, $tableName, $midTaxCode) {
				$sql = $monSyncOnly->esc_monsrch("SELECT id, city, tax_code, status FROM {$tableName} WHERE tax_code = :c", [':c' => $midTaxCode]);
				return $monSyncOnly->exe_monsrch_irow($sql);
			});
			$t1Async = $measure(static function () use ($monAsyncFull, $tableName, $midTaxCode) {
				$sql = $monAsyncFull->esc_monsrch("SELECT id, city, tax_code, status FROM {$tableName} WHERE tax_code = :c", [':c' => $midTaxCode]);
				return $monAsyncFull->exe_monsrch_irow($sql);
			});

			$cases[] = [
				'case_idx'    => 1,
				'short_label' => 'テスト1 (中間検索)',
				'category'    => 'search',
				'title'       => 'テスト1：非インデックス中間検索（1行ピンポイント）',
				'subtitle'    => "WHERE tax_code = '{$midTaxCode}'（実データ {$curCount} 行中の後半ブロック中央付近）",
				'insight'     => '通常PDOは先頭から全件走査するが、MONSRCHは既知空白マップ事前ワープ＋核分裂挟み撃ちで即座に命中しKILL QUERYで収束。',
				'verified'    => (($t1Pdo['res']['id'] ?? null) === ($t1Async['res']['id'] ?? null) && ($t1Async['res']['id'] ?? null) !== null),
				'pdo'         => ['ms' => $t1Pdo['ms'],   'mem' => $t1Pdo['mem_kb']],
				'sync'        => ['ms' => $t1Sync['ms'],  'mem' => $t1Sync['mem_kb']],
				'async'       => ['ms' => $t1Async['ms'], 'mem' => $t1Async['mem_kb']],
			];

			// --- テスト2: 非インデックス末尾付近検索 ---
			$t2Pdo = $measure(static function () use ($pdo, $qTbl, $tailTaxCode) {
				$stmt = $pdo->prepare("SELECT id, city, tax_code FROM {$qTbl} WHERE tax_code = :c LIMIT 1");
				$stmt->execute([':c' => $tailTaxCode]);
				return $stmt->fetch();
			});
			$t2Sync = $measure(static function () use ($monSyncOnly, $tableName, $tailTaxCode) {
				$sql = $monSyncOnly->esc_monsrch("SELECT id, city, tax_code FROM {$tableName} WHERE tax_code = :c", [':c' => $tailTaxCode]);
				return $monSyncOnly->exe_monsrch_irow($sql);
			});
			$t2Async = $measure(static function () use ($monAsyncFull, $tableName, $tailTaxCode) {
				$sql = $monAsyncFull->esc_monsrch("SELECT id, city, tax_code FROM {$tableName} WHERE tax_code = :c", [':c' => $tailTaxCode]);
				return $monAsyncFull->exe_monsrch_irow($sql);
			});

			$cases[] = [
				'case_idx'    => 2,
				'short_label' => 'テスト2 (末尾検索)',
				'category'    => 'search',
				'title'       => 'テスト2：末尾付近の非インデックス検索（下端DESC爆縮挟み撃ち）',
				'subtitle'    => "WHERE tax_code = '{$tailTaxCode}'（最大ID直前の実在レコード）",
				'insight'     => '通常PDOにとって最悪ケース（全行フルスキャン）だが、MONSRCHは下端からのDESC爆縮スキャン1発目で即仕留める。',
				'verified'    => (($t2Pdo['res']['id'] ?? null) === ($t2Async['res']['id'] ?? null) && ($t2Async['res']['id'] ?? null) !== null),
				'pdo'         => ['ms' => $t2Pdo['ms'],   'mem' => $t2Pdo['mem_kb']],
				'sync'        => ['ms' => $t2Sync['ms'],  'mem' => $t2Sync['mem_kb']],
				'async'       => ['ms' => $t2Async['ms'], 'mem' => $t2Async['mem_kb']],
			];

			// --- テスト3: 巨大歯抜け地帯・不在ID検索 (id = 2500000) ---
			$t3Pdo = $measure(static function () use ($pdo, $qTbl) {
				$stmt = $pdo->prepare("SELECT id, city FROM {$qTbl} WHERE id = :id LIMIT 1");
				$stmt->execute([':id' => 2500000]);
				return $stmt->fetch();
			});
			$t3Sync = $measure(static function () use ($monSyncOnly, $tableName) {
				$sql = $monSyncOnly->esc_monsrch("SELECT id, city FROM {$tableName} WHERE id = :id", [':id' => 2500000]);
				return $monSyncOnly->exe_monsrch_irow($sql);
			});
			$t3Async = $measure(static function () use ($monAsyncFull, $tableName) {
				$sql = $monAsyncFull->esc_monsrch("SELECT id, city FROM {$tableName} WHERE id = :id", [':id' => 2500000]);
				return $monAsyncFull->exe_monsrch_irow($sql);
			});

			$cases[] = [
				'case_idx'    => 3,
				'short_label' => 'テスト3 (不在ID遮断)',
				'category'    => 'filter',
				'title'       => 'テスト3：巨大歯抜け地帯の不在ID検索（ブルームフィルタ即門前払い）',
				'subtitle'    => "WHERE id = 2500000（欠番空白地帯・DBクエリ発生ゼロ）",
				'insight'     => 'メモリ上の超軽量ブルームフィルタが「100%存在しない」と即断し、DBサーバーへ1回もクエリを飛ばさずに防御。',
				'verified'    => ($t3Async['res'] === null),
				'pdo'         => ['ms' => $t3Pdo['ms'],   'mem' => $t3Pdo['mem_kb']],
				'sync'        => ['ms' => $t3Sync['ms'],  'mem' => $t3Sync['mem_kb']],
				'async'       => ['ms' => $t3Async['ms'], 'mem' => $t3Async['mem_kb']],
			];

			// --- テスト4: 歯抜けを飛び越える範囲一括更新 (mod_monsrch) ---
			$t4Pdo = $measure(static function () use ($pdo, $qTbl) {
				$stmt = $pdo->prepare("UPDATE {$qTbl} SET age = age WHERE id BETWEEN :s AND :e AND status = :st");
				$stmt->execute([':s' => 499000, ':e' => 5001000, ':st' => 'VIP']);
				return $stmt->rowCount();
			});
			$t4Sync = $measure(static function () use ($monSyncOnly, $tableName) {
				$sql = $monSyncOnly->esc_monsrch("UPDATE {$tableName} SET age = age WHERE id BETWEEN :s AND :e AND status = :st", [
					':s' => 499000, ':e' => 5001000, ':st' => 'VIP',
				]);
				return $monSyncOnly->mod_monsrch($sql, 500);
			});
			$t4Async = $measure(static function () use ($monAsyncFull, $tableName) {
				$sql = $monAsyncFull->esc_monsrch("UPDATE {$tableName} SET age = age WHERE id BETWEEN :s AND :e AND status = :st", [
					':s' => 499000, ':e' => 5001000, ':st' => 'VIP',
				]);
				return $monAsyncFull->mod_monsrch($sql, 500);
			});

			$cases[] = [
				'case_idx'    => 4,
				'short_label' => 'テスト4 (空白ワープ更新)',
				'category'    => 'mutate',
				'title'       => 'テスト4：巨大歯抜け区間をワープする一括更新（mod_monsrch）',
				'subtitle'    => "WHERE id BETWEEN 499000 AND 5001000（空白地帯を跨ぐ分割更新）",
				'insight'     => 'WHERE句の開始境界へ直接ワープし、途中の空白地帯を一気に飛び越えてチャンク更新するためロック競合ゼロ。',
				'verified'    => ($t4Pdo['res'] === $t4Async['res']),
				'pdo'         => ['ms' => $t4Pdo['ms'],   'mem' => $t4Pdo['mem_kb']],
				'sync'        => ['ms' => $t4Sync['ms'],  'mem' => $t4Sync['mem_kb']],
				'async'       => ['ms' => $t4Async['ms'], 'mem' => $t4Async['mem_kb']],
			];

			// --- テスト5: 巨大空白区間（Void）の飛び石検出＆カタログ保存 (cln_monsrch_void) ---
			$t5Pdo = $measure(static function () use ($pdo, $qTbl) {
				$sql = "SELECT prev_id + 1 AS start_id, id - 1 AS end_id, (id - prev_id - 1) AS gap_size "
					 . "FROM (SELECT id, LAG(id) OVER (ORDER BY id) AS prev_id FROM {$qTbl}) sub "
					 . "WHERE prev_id IS NOT NULL AND (id - prev_id - 1) >= 10000";
				$stmt = $pdo->query($sql);
				return $stmt ? $stmt->fetchAll() : [];
			});
			$t5Sync = $measure(static function () use ($monSyncOnly) {
				return $monSyncOnly->cln_monsrch_void(10000);
			});
			$t5Async = $measure(static function () use ($monAsyncFull) {
				return $monAsyncFull->cln_monsrch_void(10000);
			});

			$voidCount = count($t5Async['res']);
			$largestVoid = null;
			foreach ($t5Async['res'] as $vItem) {
				if ($largestVoid === null || $vItem['gap_size'] > $largestVoid['gap_size']) {
					$largestVoid = $vItem;
				}
			}
			$voidDesc = $largestVoid
				? "検出計 {$voidCount} 区間（最大空洞: ID {$largestVoid['start_id']}〜{$largestVoid['end_id']} / " . number_format((int)$largestVoid['gap_size']) . "件）"
				: "空洞なし";

			$cases[] = [
				'case_idx'    => 5,
				'short_label' => 'テスト5 (超空洞検出)',
				'category'    => 'clean',
				'title'       => 'テスト5：巨大空白セグメント検出＆カタログ記録（cln_monsrch_void）',
				'subtitle'    => "cln_monsrch_void(10000) — {$voidDesc}",
				'insight'     => '標準SQL(LAG全走査)は全行の隣接比較で重くなるが、MONSRCHは飛び石インデックス跳躍で全空洞区間を特定しmonsrch_void_cln_statsへ保存。',
				'verified'    => (count($t5Pdo['res']) === $voidCount && $voidCount > 0),
				'pdo'         => ['ms' => $t5Pdo['ms'],   'mem' => $t5Pdo['mem_kb']],
				'sync'        => ['ms' => $t5Sync['ms'],  'mem' => $t5Sync['mem_kb']],
				'async'       => ['ms' => $t5Async['ms'], 'mem' => $t5Async['mem_kb']],
			];

			// 試行履歴へ保存
			$maxRunStmt = $pdo->prepare("SELECT COALESCE(MAX(run_no), 0) FROM {$qHist} WHERE driver = :drv AND table_name = :tbl");
			$maxRunStmt->execute([':drv' => $driver, ':tbl' => $tableName]);
			$nextRunNo = (int)$maxRunStmt->fetchColumn() + 1;

			$insHist = $pdo->prepare(
				"INSERT INTO {$qHist} (driver, table_name, run_no, case_idx, case_label, pdo_ms, sync_ms, async_ms) "
			  . "VALUES (:drv, :tbl, :rno, :cidx, :clbl, :pdo, :sync, :async)"
			);
			foreach ($cases as $c) {
				$insHist->execute([
					':drv'   => $driver,
					':tbl'   => $tableName,
					':rno'   => $nextRunNo,
					':cidx'  => $c['case_idx'],
					':clbl'  => $c['short_label'],
					':pdo'   => $c['pdo']['ms'],
					':sync'  => $c['sync']['ms'],
					':async' => $c['async']['ms'],
				]);
			}

			$catalogSummary = $fetchCatalogSummary();
			echo json_encode([
				'ok'          => true,
				'driver'      => $driver,
				'table'       => $tableName,
				'run_no'      => $nextRunNo,
				'init_ms'     => $initMs,
				'cases'       => $cases,
				'catalog'     => $catalogSummary[$tableName] ?? null,
				'all_catalog' => array_values($catalogSummary),
				'history'     => $fetchHistoryPayload($pdo, $qHist, $driver, $tableName),
			]);
			exit;
		}

		throw new InvalidArgumentException('Unknown action.');
	} catch (Throwable $e) {
		http_response_code(500);
		echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
		exit;
	}
}
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>MONSRCH — マルチテーブル・虫食い削除＆空洞清掃ベンチマークスタジオ</title>
<style>
	:root {
		--bg-dark: #0b0f19;
		--bg-panel: #131a2a;
		--bg-panel-alt: #182236;
		--border: #25324b;
		--text-main: #e2e8f0;
		--text-muted: #8b9bb4;
		--accent-pdo: #f43f5e;
		--accent-sync: #f59e0b;
		--accent-async: #10b981;
		--accent-blue: #38bdf8;
		--accent-purple: #a855f7;
	}
	* { box-sizing: border-box; margin: 0; padding: 0; }
	body {
		background-color: var(--bg-dark);
		color: var(--text-main);
		font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
		line-height: 1.6;
		padding: 24px;
	}
	.container { max-width: 1280px; margin: 0 auto; }
	header {
		display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center;
		gap: 16px; border-bottom: 1px solid var(--border); padding-bottom: 20px; margin-bottom: 20px;
	}
	.title-block h1 {
		font-size: 1.55rem; font-weight: 700; letter-spacing: 0.02em;
		background: linear-gradient(90deg, #38bdf8, #10b981);
		-webkit-background-clip: text; -webkit-text-fill-color: transparent;
	}
	.title-block p { color: var(--text-muted); font-size: 0.88rem; margin-top: 4px; }
	.controls { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }

	select, button {
		background: var(--bg-panel); color: var(--text-main);
		border: 1px solid var(--border); border-radius: 8px;
		padding: 9px 14px; font-size: 0.86rem; font-weight: 600;
		cursor: pointer; transition: all 0.18s ease;
	}
	select:hover, button:hover:not(:disabled) { border-color: var(--accent-blue); }
	button:disabled { opacity: 0.45; cursor: not-allowed; }
	.btn-seed-all { background: linear-gradient(135deg, #0284c7, #0369a1); border-color: #38bdf8; color: #fff; }
	.btn-seed-one { background: #1e293b; border-color: #38bdf8; color: #7dd3fc; }
	.btn-frag { background: linear-gradient(135deg, #be123c, #e11d48); border-color: #fb7185; color: #fff; }
	.btn-clean { background: linear-gradient(135deg, #6d28d9, #7c3aed); border-color: #c084fc; color: #fff; }
	.btn-run { background: linear-gradient(135deg, #059669, #10b981); border-color: #34d399; color: #fff; }
	.btn-clear { background: #1e293b; border-color: #475569; color: #cbd5e1; }

	.status-bar {
		background: var(--bg-panel); border: 1px solid var(--border);
		border-radius: 10px; padding: 13px 18px; margin-bottom: 20px;
		display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 12px;
		font-size: 0.88rem;
	}
	.badge {
		display: inline-block; padding: 3px 10px; border-radius: 999px;
		font-size: 0.76rem; font-weight: 700; letter-spacing: 0.03em;
	}
	.badge-ok { background: rgba(16, 185, 129, 0.15); color: #34d399; border: 1px solid rgba(16, 185, 129, 0.4); }
	.badge-warn { background: rgba(245, 158, 11, 0.15); color: #fbbf24; border: 1px solid rgba(245, 158, 11, 0.4); }
	.badge-danger { background: rgba(244, 63, 94, 0.18); color: #fda4af; border: 1px solid rgba(244, 63, 94, 0.45); }
	.badge-info { background: rgba(56, 189, 248, 0.15); color: #7dd3fc; border: 1px solid rgba(56, 189, 248, 0.4); }

	.panel {
		background: var(--bg-panel); border: 1px solid var(--border);
		border-radius: 12px; padding: 20px; margin-bottom: 22px;
	}
	.panel-header {
		display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center;
		gap: 12px; margin-bottom: 14px;
	}
	.panel-title { font-size: 1.05rem; font-weight: 700; color: #f8fafc; }

	.legend { display: flex; flex-wrap: wrap; gap: 18px; font-size: 0.82rem; color: var(--text-muted); }
	.legend-item { display: flex; align-items: center; gap: 7px; }
	.dot { width: 11px; height: 11px; border-radius: 3px; display: inline-block; }

	.grid-cards {
		display: grid; grid-template-columns: repeat(auto-fit, minmax(360px, 1fr));
		gap: 18px; margin-bottom: 22px;
	}
	.card {
		background: var(--bg-panel); border: 1px solid var(--border);
		border-radius: 12px; padding: 18px; display: flex; flex-direction: column; justify-content: space-between;
	}
	.card-title { font-size: 0.98rem; font-weight: 700; margin-bottom: 4px; }
	.card-sub { font-size: 0.78rem; color: var(--text-muted); font-family: monospace; margin-bottom: 12px; }

	.metric-row { margin-bottom: 10px; }
	.metric-label { display: flex; justify-content: space-between; font-size: 0.81rem; margin-bottom: 3px; }
	.bar-track { width: 100%; height: 9px; background: #0b0f19; border-radius: 5px; overflow: hidden; }
	.bar-fill { height: 100%; border-radius: 5px; transition: width 0.55s cubic-bezier(0.22, 1, 0.36, 1); }

	.speedup-banner {
		margin-top: 10px; padding: 8px 12px; border-radius: 8px;
		background: var(--bg-panel-alt); border: 1px solid var(--border);
		display: flex; justify-content: space-between; align-items: center; font-size: 0.82rem;
	}
	.speedup-val { font-size: 1.02rem; font-weight: 800; color: #34d399; }
	.insight-box {
		margin-top: 8px; font-size: 0.78rem; color: var(--text-muted);
		border-top: 1px dashed var(--border); padding-top: 7px;
	}

	.case-tabs { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 14px; }
	.case-tab {
		background: var(--bg-panel-alt); color: var(--text-muted); border: 1px solid var(--border);
		border-radius: 6px; padding: 6px 12px; font-size: 0.82rem; font-weight: 600; cursor: pointer;
	}
	.case-tab.active { background: var(--accent-blue); color: #0b0f19; border-color: var(--accent-blue); }

	.chart-wrap {
		width: 100%; background: var(--bg-dark); border: 1px solid var(--border);
		border-radius: 8px; padding: 10px; margin-bottom: 16px;
	}
	canvas { width: 100%; display: block; }

	.stats-table {
		width: 100%; border-collapse: collapse; font-size: 0.83rem; font-variant-numeric: tabular-nums;
	}
	.stats-table th, .stats-table td {
		padding: 9px 11px; border-bottom: 1px solid var(--border); text-align: right;
	}
	.stats-table th:first-child, .stats-table td:first-child { text-align: left; }
	.stats-table th { color: var(--text-muted); font-weight: 600; background: var(--bg-panel-alt); }
	.delta-up { color: #f87171; font-weight: 700; }
	.delta-down { color: #34d399; font-weight: 700; }

	.loader {
		display: inline-block; width: 15px; height: 15px;
		border: 2px solid rgba(255,255,255,0.3); border-radius: 50%;
		border-top-color: #fff; animation: spin 0.75s linear infinite;
		vertical-align: middle; margin-right: 6px;
	}
	@keyframes spin { to { transform: rotate(360deg); } }
</style>
</head>
<body>
<div class="container">
	<header>
		<div class="title-block">
			<h1>MONSRCH — マルチテーブル・虫食い削除＆空洞清掃スタジオ</h1>
			<p>3テーブル×200万件（計600万件）環境でのランダム虫食い削除・超空洞ボイド清掃・システムカタログ統合検証</p>
		</div>
		<div class="controls">
			<select id="driverSelect" title="検証RDBMSドライバ">
				<option value="mysql">MySQL (mysqli_poll 8並列)</option>
				<option value="pgsql">PostgreSQL (pg_send_query 8並列)</option>
			</select>
			<select id="tableSelect" title="操作対象テーブル">
				<option value="bench_citizens">bench_citizens（市民台帳・親）</option>
				<option value="bench_orders">bench_orders（注文履歴）</option>
				<option value="bench_logs">bench_logs（アクセスログ・子）</option>
			</select>
			<button class="btn-seed-all" id="seedAllBtn" onclick="seedData('all')">① 全3テーブル(600万件)生成</button>
			<button class="btn-seed-one" id="seedOneBtn" onclick="seedData('single')">選択テーブルのみ再生成</button>
			<button class="btn-frag" id="fragBtn" onclick="fragmentDelete()">② 虫食いデータ削除（塊＋乱数）</button>
			<button class="btn-clean" id="cleanBtn" onclick="cleanVoids()">③ 空洞検出＆孤児清掃</button>
			<button class="btn-run" id="runBtn" onclick="runBenchmark()">▶ ベンチマーク実行</button>
			<button class="btn-clear" id="clearBtn" onclick="clearHistory()">🗑️ 履歴リセット</button>
		</div>
	</header>

	<div class="status-bar">
		<div id="statusText"><span class="badge badge-info">確認中</span> データベースとシステムカタログ状態を取得しています...</div>
		<div id="metaInfo" style="color: var(--text-muted); font-family: monospace;">MONSRCH v<?= htmlspecialchars(MONSRCH::VERSION, ENT_QUOTES, 'UTF-8') ?></div>
	</div>

	<!-- グローバル・システムカタログ監視パネル (monsrch_table_stats × monsrch_void_cln_stats × monsrch_deleted_spaces) -->
	<div class="panel">
		<div class="panel-header">
			<div class="panel-title">🗄️ グローバル・システムカタログ監視（3テーブル正規化・2空間分離ビュー）</div>
			<span style="font-size: 0.8rem; color: var(--text-muted);">未清掃VACUUM可能空洞率が 30% 以上で要清掃フラグ自動点灯（論理削除は実データ扱い）</span>
		</div>
		<div style="overflow-x: auto;">
			<table class="stats-table">
				<thead>
					<tr>
						<th>table_id / テーブル名</th>
						<th>実データ件数</th>
						<th>空洞率（全体 / 未清掃）</th>
						<th>掃除推奨</th>
						<th>🟦 実データ生存空間（Active Islands）</th>
						<th>⚠️ 未掃除ID空間（monsrch_void_cln_stats）</th>
						<th>✅ 掃除済みID空間（monsrch_deleted_spaces）</th>
					</tr>
				</thead>
				<tbody id="catalogTableBody">
					<tr><td colspan="7" style="text-align:center; color: var(--text-muted);">読み込み中...</td></tr>
				</tbody>
			</table>
		</div>
	</div>

	<!-- 最新1回の即時比較パネル -->
	<div class="panel">
		<div class="panel-header">
			<div class="panel-title" id="latestRunTitle">📊 最新ベンチマーク比較（3エンジン対決）</div>
			<div class="legend">
				<div class="legend-item"><span class="dot" style="background: var(--accent-pdo);"></span>① 標準 PDO (未使用)</div>
				<div class="legend-item"><span class="dot" style="background: var(--accent-sync);"></span>② MONSRCH 同期核分裂</div>
				<div class="legend-item"><span class="dot" style="background: var(--accent-async);"></span>③ MONSRCH 非同期フル (8並列)</div>
			</div>
		</div>
		<div class="chart-wrap">
			<canvas id="benchChart" height="210"></canvas>
		</div>
	</div>

	<div class="grid-cards" id="cardsContainer"></div>

	<!-- 累積試行履歴パネル -->
	<div class="panel">
		<div class="panel-header">
			<div>
				<div class="panel-title">📈 累積試行の再現性・統計分析（前回比・標準偏差・変動係数 CV・P95）</div>
				<div style="font-size: 0.8rem; color: var(--text-muted); margin-top: 2px;" id="historySubtitle">
					選択中テーブルの過去試行履歴をDBに永続化しています
				</div>
			</div>
			<div class="case-tabs" id="caseTabs"></div>
		</div>

		<div class="chart-wrap">
			<canvas id="historyChart" height="230"></canvas>
		</div>

		<div style="overflow-x: auto;">
			<table class="stats-table">
				<thead>
					<tr>
						<th>実行エンジン</th>
						<th>試行回数 (N)</th>
						<th>前回値 (ms)</th>
						<th>最新値 (ms)</th>
						<th>前回比差分</th>
						<th>平均 (Mean)</th>
						<th>中央値 (Median)</th>
						<th>標準偏差 (σ)</th>
						<th>変動係数 (CV)</th>
						<th>最小 (Min)</th>
						<th>95%点 (P95)</th>
					</tr>
				</thead>
				<tbody id="statsTableBody"></tbody>
			</table>
		</div>
	</div>
</div>

<script>
const driverSelect = document.getElementById('driverSelect');
const tableSelect = document.getElementById('tableSelect');
const statusText = document.getElementById('statusText');
const metaInfo = document.getElementById('metaInfo');
const cardsContainer = document.getElementById('cardsContainer');
const caseTabsEl = document.getElementById('caseTabs');
const statsTableBody = document.getElementById('statsTableBody');
const catalogTableBody = document.getElementById('catalogTableBody');
const historySubtitle = document.getElementById('historySubtitle');

let cachedHistory = null;
let selectedCaseIdx = 1;

function setBusy(busy, msgHtml = '') {
	['seedAllBtn', 'seedOneBtn', 'fragBtn', 'cleanBtn', 'runBtn', 'clearBtn', 'driverSelect', 'tableSelect'].forEach(id => {
		const el = document.getElementById(id);
		if (el) el.disabled = busy;
	});
	if (msgHtml) statusText.innerHTML = msgHtml;
}

function computeActiveIslands(minId, maxId, uncleanedVoids, cleanedSpaces) {
	if (!minId || !maxId || maxId < minId) return [];

	// すべての空白区間（未掃除＋掃除済）を昇順ソート
	const allVoids = []
		.concat(Array.isArray(uncleanedVoids) ? uncleanedVoids : [])
		.concat(Array.isArray(cleanedSpaces) ? cleanedSpaces : [])
		.map(v => ({ start: Number(v.start_id), end: Number(v.end_id) }))
		.sort((a, b) => a.start - b.start);

	const islands = [];
	let cursor = Number(minId);
	const endLimit = Number(maxId);

	for (const v of allVoids) {
		if (v.end < cursor) continue;
		if (v.start > endLimit) break;
		if (cursor < v.start) {
			islands.push({
				start_id: cursor,
				end_id: v.start - 1,
				span_size: (v.start - 1) - cursor + 1
			});
		}
		cursor = Math.max(cursor, v.end + 1);
	}

	if (cursor <= endLimit) {
		islands.push({
			start_id: cursor,
			end_id: endLimit,
			span_size: endLimit - cursor + 1
		});
	}

	return islands;
}

function buildVisualMapBar(minId, maxId, islands, uncleanedVoids, cleanedSpaces) {
	const totalSpan = Math.max(1, Number(maxId) - Number(minId) + 1);
	const segments = [];

	islands.forEach(s => segments.push({ start: s.start_id, end: s.end_id, color: '#38bdf8', label: '実データ' }));
	(uncleanedVoids || []).forEach(v => segments.push({ start: Number(v.start_id), end: Number(v.end_id), color: '#f43f5e', label: '未掃除空洞' }));
	(cleanedSpaces || []).forEach(v => segments.push({ start: Number(v.start_id), end: Number(v.end_id), color: '#10b981', label: '掃除済空洞' }));

	segments.sort((a, b) => a.start - b.start);
	if (segments.length === 0) return '';

	const bars = segments.map(seg => {
		const widthPct = Math.max(0.8, ((seg.end - seg.start + 1) / totalSpan) * 100);
		return `<div title="${seg.label}: ID ${seg.start.toLocaleString()}〜${seg.end.toLocaleString()}" style="width:${widthPct}%; height:100%; background:${seg.color};"></div>`;
	}).join('');

	return `<div style="display:flex; width:100%; height:6px; background:#0b0f19; border-radius:3px; overflow:hidden; margin-top:6px;">${bars}</div>`;
}

function formatSpaceList(list, type) {
	if (!Array.isArray(list) || list.length === 0) {
		return '<span style="color: var(--text-muted);">なし</span>';
	}
	const color = (type === 'active') ? '#7dd3fc' : ((type === 'cleaned') ? '#34d399' : '#fbbf24');
	let html = list.slice(0, 3).map(v => {
		const sizeVal = Number(v.span_size !== undefined ? v.span_size : v.gap_size);
		const unitLabel = (type === 'active') ? '幅' : '件';
		const extra = (type === 'cleaned' && Number(v.cleaned_rows) > 0) ? ` / 孤児削除:${Number(v.cleaned_rows).toLocaleString()}件` : '';
		return `<div style="font-family:monospace; font-size:0.75rem; color:${color};">ID ${Number(v.start_id).toLocaleString()}〜${Number(v.end_id).toLocaleString()} (${sizeVal.toLocaleString()}${unitLabel}${extra})</div>`;
	}).join('');
	if (list.length > 3) {
		html += `<div style="font-size:0.73rem; color: var(--accent-blue);">...他 ${list.length - 3} 区間</div>`;
	}
	return html;
}

function renderCatalogTable(allCatalog) {
	if (!Array.isArray(allCatalog) || allCatalog.length === 0) {
		catalogTableBody.innerHTML = '<tr><td colspan="7" style="text-align:center; color: var(--text-muted);">カタログ未登録です</td></tr>';
		return;
	}

	catalogTableBody.innerHTML = allCatalog.map(c => {
		const idLabel = c.table_id ? `#${c.table_id}` : '未登録';
		const isCurrent = (c.table_name === tableSelect.value);
		const rowStyle = isCurrent ? 'background: rgba(56, 189, 248, 0.08);' : '';
		const cleanBadge = c.needs_clean
			? `<span class="badge badge-danger">⚠️ 要清掃 (1)</span>`
			: `<span class="badge badge-ok">✅ 正常/清掃済 (0)</span>`;

		const activeIslands = computeActiveIslands(c.min_id, c.max_id, c.uncleaned_voids, c.cleaned_spaces);
		const activeHtml = formatSpaceList(activeIslands, 'active');
		const mapBarHtml = buildVisualMapBar(c.min_id, c.max_id, activeIslands, c.uncleaned_voids, c.cleaned_spaces);
		const uncleanedHtml = formatSpaceList(c.uncleaned_voids, 'uncleaned');
		const cleanedHtml = formatSpaceList(c.cleaned_spaces, 'cleaned');

		return `
			<tr style="${rowStyle}">
				<td>
					<strong>${idLabel} ${c.table_name}</strong> ${isCurrent ? '<span class="badge badge-info">選択中</span>' : ''}
					<div style="font-family:monospace; font-size:0.73rem; color:var(--text-muted); margin-top:2px;">境界: ${Number(c.min_id).toLocaleString()} 〜 ${Number(c.max_id).toLocaleString()}</div>
					${mapBarHtml}
				</td>
				<td>${Number(c.row_count).toLocaleString()} 件</td>
				<td>
					<div style="font-size:0.76rem; color:var(--text-muted);">全体: ${c.total_void_pct}%</div>
					<div><strong>未清掃: ${c.uncleaned_void_pct}%</strong></div>
				</td>
				<td>${cleanBadge}</td>
				<td style="text-align:left;">${activeHtml}</td>
				<td style="text-align:left;">${uncleanedHtml}</td>
				<td style="text-align:left;">${cleanedHtml}</td>
			</tr>
		`;
	}).join('');
}

async function checkStatus() {
	try {
		const res = await fetch(`?action=status&driver=${driverSelect.value}&table=${tableSelect.value}`);
		const data = await res.json();
		if (!data.ok) throw new Error(data.error || 'Status check failed');

		renderCatalogTable(data.all_catalog || []);

		if (data.ready && data.catalog) {
			const c = data.catalog;
			const catBadge = c.needs_clean
				? `<span class="badge badge-danger">未清掃空洞率 ${c.uncleaned_void_pct}% / 全体 ${c.total_void_pct}%（⚠️ 要清掃 cln_needs_clean=1）</span>`
				: `<span class="badge badge-ok">未清掃空洞率 ${c.uncleaned_void_pct}% / 全体 ${c.total_void_pct}%（✅ 正常・保護済）</span>`;
			statusText.innerHTML = `<span class="badge badge-ok">READY</span> [${data.driver.toUpperCase()} / ${data.table}] 実データ: ${Number(data.row_count).toLocaleString()} 件 ${catBadge}`;
		} else {
			statusText.innerHTML = `<span class="badge badge-warn">未生成</span> [${data.driver.toUpperCase()} / ${data.table}] データ未生成です。「① 全3テーブル(600万件)生成」を押してください。`;
		}

		cachedHistory = data.history;
		renderHistorySection();
	} catch (e) {
		statusText.innerHTML = `<span class="badge badge-danger">エラー</span> ${e.message}`;
	}
}

async function seedData(mode) {
	const targets = (mode === 'all')
		? ['bench_citizens', 'bench_orders', 'bench_logs']
		: [tableSelect.value];

	setBusy(true);
	let totalSec = 0;

	try {
		for (let i = 0; i < targets.length; i++) {
			const tbl = targets[i];
			statusText.innerHTML = `<span class="loader"></span> [${i + 1} / ${targets.length}] <strong>${tbl}</strong>（200万件）を生成＆システムカタログ登録中...`;

			const res = await fetch(`?action=seed&driver=${driverSelect.value}&table=${tbl}&mode=single`);
			const rawText = await res.text();
			let data;
			try {
				data = JSON.parse(rawText);
			} catch (parseErr) {
				throw new Error(`サーバー応答エラー (${tbl}): ` + rawText.replace(/<[^>]*>/g, '').trim().slice(0, 180));
			}

			if (!data.ok) throw new Error(data.error || `Seed failed on ${tbl}`);
			totalSec += (data.elapsed_ms / 1000);
			renderCatalogTable(data.all_catalog || []);
		}

		statusText.innerHTML = `<span class="badge badge-ok">生成完了</span> ${targets.length}テーブル（計 ${(targets.length * 200).toLocaleString()}万件）の生成とカタログ登録が完了しました（合計時間: ${totalSec.toFixed(2)} 秒）`;
		await checkStatus();
	} catch (e) {
		statusText.innerHTML = `<span class="badge badge-danger">生成失敗</span> ${e.message}`;
	} finally {
		setBusy(false);
	}
}

async function fragmentDelete() {
	setBusy(true, `<span class="loader"></span> ${tableSelect.value} に対して「連続塊クレーター削除 ＋ ランダム虫食い削除」を実行中です...`);
	try {
		const res = await fetch(`?action=fragment_delete&driver=${driverSelect.value}&table=${tableSelect.value}`);
		const data = await res.json();
		if (!data.ok) throw new Error(data.error || 'Fragment delete failed');
		renderCatalogTable(data.all_catalog || []);
		const uncleanedPct = data.catalog ? data.catalog.uncleaned_void_pct : 0;
		const totalPct = data.catalog ? data.catalog.total_void_pct : 0;
		statusText.innerHTML = `<span class="badge badge-warn">虫食い削除完了</span> ${Number(data.removed).toLocaleString()} 件をランダム＋塊で削除しました（未清掃空洞率: ${uncleanedPct}% / 全体: ${totalPct}% / ${data.elapsed_ms} ms）— この歯抜け状態のままベンチマークや空洞清掃が可能です！`;
	} catch (e) {
		statusText.innerHTML = `<span class="badge badge-danger">削除失敗</span> ${e.message}`;
	} finally {
		setBusy(false);
	}
}

async function cleanVoids() {
	setBusy(true, `<span class="loader"></span> ${tableSelect.value} の超空洞ボイド検出＆孤児データ清掃（cln_monsrch_void）を実行中です...`);
	try {
		const res = await fetch(`?action=clean_voids&driver=${driverSelect.value}&table=${tableSelect.value}`);
		const data = await res.json();
		if (!data.ok) throw new Error(data.error || 'Clean voids failed');
		renderCatalogTable(data.all_catalog || []);
		const orphanMsg = (data.orphans_cleaned > 0) ? ` ／ 子テーブル(bench_logs)の孤児レコード ${data.orphans_cleaned} 件を一括削除！` : '';
		statusText.innerHTML = `<span class="badge badge-ok">空洞検出＆清掃完了</span> ${data.voids_found} 箇所の巨大空白セグメントを特定しカタログへ保存しました${orphanMsg}（${data.elapsed_ms} ms）`;
	} catch (e) {
		statusText.innerHTML = `<span class="badge badge-danger">清掃失敗</span> ${e.message}`;
	} finally {
		setBusy(false);
	}
}

async function runBenchmark() {
	setBusy(true, `<span class="loader"></span> [${driverSelect.value.toUpperCase()} / ${tableSelect.value}] 3エンジン比較ベンチマーク（テスト1〜5）を実行中...`);
	try {
		const res = await fetch(`?action=run&driver=${driverSelect.value}&table=${tableSelect.value}`);
		const data = await res.json();
		if (!data.ok) throw new Error(data.error || 'Benchmark failed');

		renderCatalogTable(data.all_catalog || []);
		statusText.innerHTML = `<span class="badge badge-ok">計測完了</span> 第 ${data.run_no} 回目の計測完了（MONSRCH 8並列プール初期化: ${data.init_ms} ms）`;
		document.getElementById('latestRunTitle').textContent = `📊 最新ベンチマーク比較（${tableSelect.value} / 第 ${data.run_no} 回目）`;

		renderCards(data.cases);
		drawLatestBarChart(data.cases);

		cachedHistory = data.history;
		renderHistorySection();
	} catch (e) {
		statusText.innerHTML = `<span class="badge badge-danger">計測エラー</span> ${e.message}`;
	} finally {
		setBusy(false);
	}
}

async function clearHistory() {
	if (!confirm(`${driverSelect.value.toUpperCase()} / ${tableSelect.value} の累積計測履歴をリセットしますか？`)) return;
	setBusy(true, `<span class="loader"></span> 履歴を削除中...`);
	try {
		const res = await fetch(`?action=clear_history&driver=${driverSelect.value}&table=${tableSelect.value}`);
		const data = await res.json();
		if (!data.ok) throw new Error(data.error || 'Clear failed');
		cachedHistory = data.history;
		renderHistorySection();
		statusText.innerHTML = `<span class="badge badge-info">リセット完了</span> 計測履歴をクリアしました。`;
	} finally {
		setBusy(false);
	}
}

function renderCards(cases) {
	cardsContainer.innerHTML = cases.map(c => {
		const maxMs = Math.max(c.pdo.ms, c.sync.ms, c.async.ms, 0.001);
		const bestMonsrch = Math.min(c.sync.ms, c.async.ms);
		const ratio = bestMonsrch > 0 ? (c.pdo.ms / bestMonsrch).toFixed(1) : '∞';
		const verifyBadge = c.verified
			? `<span class="badge badge-ok">結果完全一致: OK</span>`
			: `<span class="badge badge-danger">結果不一致</span>`;

		return `
			<div class="card">
				<div>
					<div style="display:flex; justify-content:space-between; align-items:flex-start; gap:8px;">
						<div class="card-title">${c.title}</div>
						${verifyBadge}
					</div>
					<div class="card-sub">${c.subtitle}</div>

					<div class="metric-row">
						<div class="metric-label"><span>① 標準 PDO (未使用)</span><strong>${c.pdo.ms.toFixed(3)} ms</strong></div>
						<div class="bar-track"><div class="bar-fill" style="width:${(c.pdo.ms / maxMs) * 100}%; background:var(--accent-pdo);"></div></div>
					</div>
					<div class="metric-row">
						<div class="metric-label"><span>② MONSRCH 同期核分裂</span><strong>${c.sync.ms.toFixed(3)} ms</strong></div>
						<div class="bar-track"><div class="bar-fill" style="width:${(c.sync.ms / maxMs) * 100}%; background:var(--accent-sync);"></div></div>
					</div>
					<div class="metric-row">
						<div class="metric-label"><span>③ MONSRCH 非同期フル (8並列)</span><strong>${c.async.ms.toFixed(3)} ms</strong></div>
						<div class="bar-track"><div class="bar-fill" style="width:${(c.async.ms / maxMs) * 100}%; background:var(--accent-async);"></div></div>
					</div>
				</div>
				<div>
					<div class="speedup-banner">
						<span>最高速度倍率（vs 標準PDO）</span>
						<span class="speedup-val">${c.category === 'filter' ? 'DBクエリ 0回遮断' : ratio + 'x 高速'}</span>
					</div>
					<div class="insight-box">💡 ${c.insight}</div>
				</div>
			</div>
		`;
	}).join('');
}

function drawLatestBarChart(cases) {
	const canvas = document.getElementById('benchChart');
	const ctx = canvas.getContext('2d');
	const dpr = window.devicePixelRatio || 1;
	const rect = canvas.getBoundingClientRect();
	canvas.width = rect.width * dpr;
	canvas.height = 210 * dpr;
	ctx.scale(dpr, dpr);

	const W = rect.width, H = 210;
	const padL = 62, padR = 20, padT = 20, padB = 38;
	const plotW = W - padL - padR, plotH = H - padT - padB;
	ctx.clearRect(0, 0, W, H);

	let maxVal = 10;
	cases.forEach(c => { maxVal = Math.max(maxVal, c.pdo.ms, c.sync.ms, c.async.ms); });
	maxVal *= 1.15;

	ctx.strokeStyle = '#1e293b'; ctx.fillStyle = '#8b9bb4';
	ctx.font = '11px monospace'; ctx.textAlign = 'right';
	for (let i = 0; i <= 4; i++) {
		const y = padT + (plotH * i) / 4;
		const val = maxVal * (1 - i / 4);
		ctx.beginPath(); ctx.moveTo(padL, y); ctx.lineTo(W - padR, y); ctx.stroke();
		ctx.fillText(val.toFixed(0) + 'ms', padL - 8, y + 4);
	}

	const groupW = plotW / cases.length;
	const barW = Math.min(34, (groupW - 28) / 3);
	const colors = ['#f43f5e', '#f59e0b', '#10b981'];

	cases.forEach((c, idx) => {
		const centerX = padL + groupW * idx + groupW / 2;
		const vals = [c.pdo.ms, c.sync.ms, c.async.ms];
		vals.forEach((v, bIdx) => {
			const h = (v / maxVal) * plotH;
			const x = centerX - (barW * 1.5 + 4) + bIdx * (barW + 4);
			const y = padT + plotH - h;
			ctx.fillStyle = colors[bIdx];
			ctx.fillRect(x, y, barW, h);
		});
		ctx.fillStyle = '#cbd5e1'; ctx.font = '11px sans-serif'; ctx.textAlign = 'center';
		ctx.fillText(c.short_label, centerX, H - 12);
	});
}

function renderHistorySection() {
	if (!cachedHistory || cachedHistory.total_runs === 0) {
		historySubtitle.textContent = `${tableSelect.value} の累積試行履歴はまだありません（ベンチマーク実行で自動蓄積されます）`;
		caseTabsEl.innerHTML = '';
		statsTableBody.innerHTML = '<tr><td colspan="11" style="text-align:center; color:var(--text-muted);">データなし</td></tr>';
		return;
	}

	historySubtitle.textContent = `対象: ${tableSelect.value} ／ 累計試行回数: N = ${cachedHistory.total_runs} 回`;
	caseTabsEl.innerHTML = cachedHistory.by_case.map(c => `
		<button class="case-tab ${c.case_idx === selectedCaseIdx ? 'active' : ''}"
			onclick="selectedCaseIdx=${c.case_idx}; renderHistorySection();">
			${c.case_label}
		</button>
	`).join('');

	const targetCase = cachedHistory.by_case.find(c => c.case_idx === selectedCaseIdx) || cachedHistory.by_case[0];
	if (!targetCase) return;

	drawHistoryLineChart(targetCase);

	const engines = [
		{ key: 'pdo',   label: '① 標準 PDO (未使用)',         color: '#f43f5e', prevKey: 'pdo_ms',   deltaKey: 'pdo_delta' },
		{ key: 'sync',  label: '② MONSRCH 同期核分裂',        color: '#f59e0b', prevKey: 'sync_ms',  deltaKey: 'sync_delta' },
		{ key: 'async', label: '③ MONSRCH 非同期フル (8並列)', color: '#10b981', prevKey: 'async_ms', deltaKey: 'async_delta' },
	];

	const sLen = targetCase.series.length;
	const latestRow = targetCase.series[sLen - 1];
	const prevRow = sLen >= 2 ? targetCase.series[sLen - 2] : null;

	statsTableBody.innerHTML = engines.map(eng => {
		const st = targetCase.stats[eng.key];
		const latestVal = latestRow[eng.prevKey].toFixed(3);
		const prevVal = prevRow ? prevRow[eng.prevKey].toFixed(3) : '-';
		let deltaHtml = '-';
		if (targetCase.prev_diff) {
			const d = targetCase.prev_diff[eng.deltaKey];
			const cls = d > 0 ? 'delta-up' : (d < 0 ? 'delta-down' : '');
			const sign = d > 0 ? '+' : '';
			deltaHtml = `<span class="${cls}">${sign}${d.toFixed(3)} ms</span>`;
		}
		return `
			<tr>
				<td><span class="dot" style="background:${eng.color}; margin-right:6px;"></span><strong>${eng.label}</strong></td>
				<td>${st.n}</td>
				<td>${prevVal}</td>
				<td><strong>${latestVal}</strong></td>
				<td>${deltaHtml}</td>
				<td>${st.mean.toFixed(3)}</td>
				<td>${st.median.toFixed(3)}</td>
				<td>±${st.stddev.toFixed(3)}</td>
				<td>${st.cv.toFixed(1)}%</td>
				<td>${st.min.toFixed(3)}</td>
				<td>${st.p95.toFixed(3)}</td>
			</tr>
		`;
	}).join('');
}

function drawHistoryLineChart(targetCase) {
	const canvas = document.getElementById('historyChart');
	const ctx = canvas.getContext('2d');
	const dpr = window.devicePixelRatio || 1;
	const rect = canvas.getBoundingClientRect();
	canvas.width = rect.width * dpr;
	canvas.height = 230 * dpr;
	ctx.scale(dpr, dpr);

	const W = rect.width, H = 230;
	const padL = 62, padR = 24, padT = 20, padB = 34;
	const plotW = W - padL - padR, plotH = H - padT - padB;
	ctx.clearRect(0, 0, W, H);

	const series = targetCase.series;
	let maxVal = 5;
	series.forEach(s => { maxVal = Math.max(maxVal, s.pdo_ms, s.sync_ms, s.async_ms); });
	maxVal *= 1.15;

	ctx.strokeStyle = '#1e293b'; ctx.fillStyle = '#8b9bb4';
	ctx.font = '11px monospace'; ctx.textAlign = 'right';
	for (let i = 0; i <= 4; i++) {
		const y = padT + (plotH * i) / 4;
		const val = maxVal * (1 - i / 4);
		ctx.beginPath(); ctx.moveTo(padL, y); ctx.lineTo(W - padR, y); ctx.stroke();
		ctx.fillText(val.toFixed(1) + 'ms', padL - 8, y + 4);
	}

	const lines = [
		{ key: 'pdo_ms',   color: '#f43f5e' },
		{ key: 'sync_ms',  color: '#f59e0b' },
		{ key: 'async_ms', color: '#10b981' },
	];

	const getX = (i) => series.length === 1 ? padL + plotW / 2 : padL + (plotW * i) / (series.length - 1);
	const getY = (val) => padT + plotH - (val / maxVal) * plotH;

	lines.forEach(ln => {
		ctx.strokeStyle = ln.color; ctx.lineWidth = 2.2;
		ctx.beginPath();
		series.forEach((pt, i) => {
			const x = getX(i), y = getY(pt[ln.key]);
			if (i === 0) ctx.moveTo(x, y); else ctx.lineTo(x, y);
		});
		ctx.stroke();

		ctx.fillStyle = ln.color;
		series.forEach((pt, i) => {
			ctx.beginPath();
			ctx.arc(getX(i), getY(pt[ln.key]), 3.5, 0, Math.PI * 2);
			ctx.fill();
		});
	});

	ctx.fillStyle = '#94a3b8'; ctx.font = '11px monospace'; ctx.textAlign = 'center';
	series.forEach((pt, i) => {
		if (series.length <= 15 || i % Math.ceil(series.length / 12) === 0 || i === series.length - 1) {
			ctx.fillText(`#${pt.run_no}`, getX(i), H - 10);
		}
	});
}

driverSelect.addEventListener('change', checkStatus);
tableSelect.addEventListener('change', checkStatus);
checkStatus();
</script>
</body>
</html>
