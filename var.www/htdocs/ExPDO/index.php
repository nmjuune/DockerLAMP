<?php
declare(strict_types=1);

require_once __DIR__ . '/ExPDO.php';

use ExPDO\ExPDO;

// =============================================================================
// 1. Docker LAMP (MySQL) 接続設定（環境に合わせて変更してください）
// =============================================================================
$config = [
	'driver'   => 'mysql',
	'host'     => getenv('DB_HOST') ?: 'db',
	'port'     => (int)(getenv('DB_PORT') ?: 3306),
	'dbname'   => getenv('DB_NAME') ?: 'expdo_test_db',
	'username' => getenv('DB_USER') ?: 'root',
	'password' => getenv('DB_PASSWORD') ?: 'root',
	'charset'  => 'utf8mb4',
	'options'  => [
		PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
		PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
		PDO::ATTR_EMULATE_PREPARES   => false,
	],
];

$isCli = (PHP_SAPI === 'cli');
$mode = $isCli
	? ($argv[1] ?? 'basic')
	: (string)($_GET['mode'] ?? 'basic');
$resetMode = (!$isCli && isset($_GET['reset']) && $_GET['reset'] === '1')
		|| ($isCli && in_array('--reset', $argv ?? [], true));

$logs = [];
$statusMetrics = [];
$setupNotice = null;

$addLog = static function (string $title, bool $ok, string $detail = '', ?float $elapsedMs = null) use (&$logs): void {
	$timeStr = $elapsedMs !== null ? sprintf(' [%.2f ms]', $elapsedMs) : '';
	$logs[] = [
		'title'  => $title,
		'ok'     => $ok,
		'detail' => $detail . $timeStr,
	];
};

$measure = static function (callable $fn): array {
	$start = microtime(true);
	$result = $fn();
	$ms = (microtime(true) - $start) * 1000;
	return [$result, $ms];
};

try {
	// =========================================================================
	// 2. データベースの存在確認 ＆ 自動作成
	// =========================================================================
	$dbName = (string)$config['dbname'];
	if (!preg_match('/^[a-zA-Z0-9_]+$/', $dbName)) {
		throw new \InvalidArgumentException("データベース名は英数字とアンダースコアのみ使用できます: {$dbName}");
	}

	try {
		$serverDsn = "mysql:host={$config['host']};port={$config['port']};charset={$config['charset']}";
		$bootstrapPdo = new \PDO($serverDsn, $config['username'], $config['password'], $config['options']);
		$bootstrapPdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
		$bootstrapPdo = null;
		$addLog("データベース確認・自動作成: {$dbName}", true, 'DBが存在しない場合は自動作成されました');
	} catch (\Throwable $bootstrapEx) {
		$addLog("データベース自動作成スキップ: {$dbName}", true, '権限制限等のため既存DBへの直接接続を試みます');
	}

	try {
		[$db, $connectMs] = $measure(static function () use ($config): ExPDO {
			return ExPDO::fromConfig($config);
		});
		$addLog('DB接続（ExPDO::fromConfig）', true, "Driver: {$config['driver']} / DB: {$dbName}", $connectMs);
	} catch (\Throwable $connectEx) {
		$setupNotice = "データベース `{$dbName}` への接続に失敗しました。\n"
					. "あらかじめ以下のSQL等でデータベースを作成してから再実行してください：\n"
					. "CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;";
		throw $connectEx;
	}

	// =========================================================================
	// 3. DB状態 ＆ ExPDO(PDO) ステータス情報の検証
	// =========================================================================
	$dbStatusRow = $db->rawFetchOne('SELECT DATABASE() AS current_db, VERSION() AS version, @@character_set_database AS charset, @@collation_database AS collation, @@autocommit AS autocommit');
	$statusMetrics = [
		'接続中DB'               => (string)($dbStatusRow['current_db'] ?? 'unknown'),
		'DBサーバーバージョン'   => (string)($dbStatusRow['version'] ?? 'unknown'),
		'DB文字コード / 照合順序' => ($dbStatusRow['charset'] ?? '') . ' / ' . ($dbStatusRow['collation'] ?? ''),
		'PDOドライバ名'          => (string)$db->getAttribute(PDO::ATTR_DRIVER_NAME),
		'接続ステータス'         => (string)$db->getAttribute(PDO::ATTR_CONNECTION_STATUS),
		'エラーモード'           => ($db->getAttribute(PDO::ATTR_ERRMODE) === PDO::ERRMODE_EXCEPTION) ? 'ERRMODE_EXCEPTION (安全)' : 'その他',
		'動的プレースホルダ'     => ($db->getAttribute(PDO::ATTR_EMULATE_PREPARES) === false) ? '無効 / 静的プレースホルダ (安全)' : '有効',
		'トランザクション中'     => $db->inTransaction() ? 'YES' : 'NO (待機中)',
	];
	$addLog('DB状態・ExPDOステータス検証', ($dbStatusRow['current_db'] === $dbName), "Charset: {$dbStatusRow['charset']} / EmulatePrepares: OFF");

	// =========================================================================
	// 4. テーブル存在確認 ＆ 自動セットアップ（?reset=1 で再作成可能）
	// =========================================================================
	$usersTable = 'expdo_test_users';
	$ordersTable = 'expdo_test_orders';
	$profilesTable = 'expdo_test_profiles';

	if ($resetMode) {
		$db->rawExecute("DROP TABLE IF EXISTS `{$profilesTable}`");
		$db->rawExecute("DROP TABLE IF EXISTS `{$ordersTable}`");
		$db->rawExecute("DROP TABLE IF EXISTS `{$usersTable}`");
		$addLog('テーブル初期化（--reset / ?reset=1）', true, '既存テストテーブルをすべて削除しました');
	}

	$tableExists = static function (ExPDO $db, string $dbName, string $tableName): bool {
		return $db->select('information_schema.TABLES')
			->where('TABLE_SCHEMA', '=', $dbName)
			->where('TABLE_NAME', '=', $tableName)
			->count() > 0;
	};

	if (!$tableExists($db, $dbName, $usersTable)) {
		$db->rawExecute("
			CREATE TABLE `{$usersTable}` (
				`id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
				`name` VARCHAR(100) NOT NULL,
				`email` VARCHAR(150) NOT NULL UNIQUE,
				`role` VARCHAR(30) NOT NULL DEFAULT 'member',
				`status` VARCHAR(20) NOT NULL DEFAULT 'active',
				`deleted_at` DATETIME NULL DEFAULT NULL,
				`created_at` DATETIME NOT NULL
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
		");
		$addLog("テーブル作成: {$usersTable}", true, '新規作成しました');
	}

	if (!$tableExists($db, $dbName, $ordersTable)) {
		$db->rawExecute("
			CREATE TABLE `{$ordersTable}` (
				`id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
				`user_id` INT UNSIGNED NOT NULL,
				`item_name` VARCHAR(100) NOT NULL,
				`amount` INT NOT NULL,
				`status` VARCHAR(20) NOT NULL DEFAULT 'paid',
				`created_at` DATETIME NOT NULL,
				INDEX `idx_user_id` (`user_id`),
				INDEX `idx_status` (`status`)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
		");
		$addLog("テーブル作成: {$ordersTable}", true, '新規作成しました');
	}

	if (!$tableExists($db, $dbName, $profilesTable)) {
		$db->rawExecute("
			CREATE TABLE `{$profilesTable}` (
				`user_id` INT UNSIGNED PRIMARY KEY,
				`prefecture` VARCHAR(50) NOT NULL,
				`rank_name` VARCHAR(30) NOT NULL
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
		");
		$addLog("テーブル作成: {$profilesTable}", true, '新規作成しました');
	}

	// =========================================================================
	// 5. ベースデータ投入（ユーザー100件・プロフィール50件・注文1,000件）
	// =========================================================================
	$currentOrderCount = $db->select($ordersTable)->count();

	if ($currentOrderCount < 1000) {
		[, $seedMs] = $measure(static function () use ($db, $usersTable, $ordersTable, $profilesTable): void {
			$db->transaction(function (ExPDO $tx) use ($usersTable, $ordersTable, $profilesTable): void {
				$tx->delete($profilesTable)->execute();
				$tx->delete($ordersTable)->execute();
				$tx->delete($usersTable)->execute();

				$roles = ['admin', 'editor', 'member', 'guest'];
				$statuses = ['active', 'active', 'active', 'inactive'];
				$now = date('Y-m-d H:i:s');

				$userRows = [];
				for ($i = 1; $i <= 100; $i++) {
					$userRows[] = [
						'name'       => sprintf('Test User %03d', $i),
						'email'      => sprintf('user%03d@example.com', $i),
						'role'       => $roles[$i % count($roles)],
						'status'     => $statuses[$i % count($statuses)],
						'deleted_at' => ($i % 10 === 0) ? $now : null,
						'created_at' => date('Y-m-d H:i:s', strtotime("-{$i} hours")),
					];
				}
				$tx->bulkInsert($usersTable, $userRows)->execute();

				$userIds = $tx->select($usersTable)->orderBy('id', 'ASC')->pluck('id');

				// 半分のユーザー（50件）だけにプロフィールを登録（LEFT JOINのNULL検証用）
				$prefs = ['Tokyo', 'Aichi', 'Osaka', 'Fukuoka', 'Hokkaido'];
				$profileRows = [];
				for ($k = 0; $k < 50; $k++) {
					$profileRows[] = [
						'user_id'    => (int)$userIds[$k],
						'prefecture' => $prefs[$k % count($prefs)],
						'rank_name'  => ($k % 5 === 0) ? 'Gold' : 'Standard',
					];
				}
				$tx->bulkInsert($profilesTable, $profileRows)->execute();

				$items = ['Keyboard', 'Mouse', 'Monitor', 'USB-C Hub', 'Webcam', 'Headset', 'Laptop Stand'];
				$orderStatuses = ['paid', 'paid', 'shipped', 'pending', 'cancelled'];
				$orderBatch = [];
				for ($j = 1; $j <= 1000; $j++) {
					$orderBatch[] = [
						'user_id'    => (int)$userIds[($j - 1) % count($userIds)],
						'item_name'  => $items[$j % count($items)],
						'amount'     => (($j % 20) + 1) * 1000,
						'status'     => $orderStatuses[$j % count($orderStatuses)],
						'created_at' => date('Y-m-d H:i:s', strtotime("-{$j} minutes")),
					];
					if (count($orderBatch) === 500) {
						$tx->bulkInsert($ordersTable, $orderBatch)->execute();
						$orderBatch = [];
					}
				}
			});
		});

		$addLog('ベースデータ投入（Users:100 / Profiles:50 / Orders:1,000）', true, '一括投入完了', $seedMs);
	}
	// =========================================================================
	// 6. モード別テスト実行（basic / advanced / stress / stack）
	// =========================================================================

	if ($mode === 'basic') {
		// --- [基本モード] 標準CRUD・集計・ページング・UPSERT・ロック・UNION ---
		$firstUser = $db->select($usersTable, ['id', 'name', 'email'])
			->where('status', '=', 'active')
			->whereLike('name', '%User 00%')
			->orderBy('id', 'ASC')
			->first();
		$existsCheck = $db->select($usersTable)->where('email', '=', 'user001@example.com')->exists();
		$singleVal = $db->select($usersTable, ["{$usersTable}.name AS uname"])->where('email', '=', 'user001@example.com')->value('uname');
		$addLog('SELECT基本（first / value / exists / whereLike）', ($firstUser !== null && $existsCheck && $singleVal === 'Test User 001'), "取得: {$singleVal}");

		$pageNormal = $db->select($ordersTable)->where('status', '=', 'paid')->paginate(2, 25);
		$pageGrouped = $db->select($ordersTable, ['user_id'])->groupBy(['user_id'])->paginate(1, 10);
		$addLog('ページネーション（paginate 通常 & GROUP BY対応）', ($pageNormal['meta']['current_page'] === 2 && $pageGrouped['meta']['total'] === 100), "通常総数: {$pageNormal['meta']['total']} / グループ総数: {$pageGrouped['meta']['total']}");

		$db->upsert($usersTable, ['name' => 'Upsert Target', 'email' => 'upsert@example.com', 'role' => 'member', 'status' => 'active', 'created_at' => date('Y-m-d H:i:s')], ['email'], ['name', 'role']);
		$db->upsert($usersTable, ['name' => 'Upsert Updated!', 'email' => 'upsert@example.com', 'role' => 'admin', 'status' => 'active', 'created_at' => date('Y-m-d H:i:s')], ['email'], ['name', 'role']);
		$upsertedUser = $db->select($usersTable)->where('email', '=', 'upsert@example.com')->first();
		$addLog('UPSERT（新規挿入→衝突更新）', ($upsertedUser['name'] ?? '') === 'Upsert Updated!', "更新後: {$upsertedUser['name']}");

		$db->transaction(function (ExPDO $tx) use ($usersTable): void {
			$locked = $tx->select($usersTable)->where('email', '=', 'upsert@example.com')->forUpdate()->first();
			if ($locked !== null) {
				$tx->update($usersTable, ['status' => 'verified'])->where('id', '=', (int)$locked['id'])->execute();
			}
		});
		$verified = $db->select($usersTable)->where('email', '=', 'upsert@example.com')->value('status');
		$addLog('トランザクション ＆ 排他ロック（forUpdate）', $verified === 'verified', "状態: {$verified}");

	} elseif ($mode === 'advanced') {
		// --- [高度クエリモード] 多段ネストグループ・3テーブルJOIN・UNION ALL実実行・ロールバック ---

		// 1. 3テーブル結合（INNER JOIN + LEFT JOIN でプロフィール未登録ユーザーのNULLも検証）
		[$joinedRows, $joinMs] = $measure(static function () use ($db, $ordersTable, $usersTable, $profilesTable): array {
			return $db->select("{$ordersTable} AS o", ['o.id', 'u.name AS user_name', 'p.prefecture', 'p.rank_name', 'o.amount'])
				->innerJoin("{$usersTable} AS u", 'o.user_id', '=', 'u.id')
				->leftJoin("{$profilesTable} AS p", 'u.id', '=', 'p.user_id')
				->where('o.status', '=', 'paid')
				->orderBy(['o.amount' => 'DESC', 'o.id' => 'ASC'])
				->limit(10)
				->get();
		});
		$nullProfCount = count(array_filter($joinedRows, static function (array $r): bool {
			return $r['prefecture'] === null;
		}));
		$addLog('3テーブル結合（INNER JOIN + LEFT JOIN NULL保持）', count($joinedRows) === 10, "取得10件中 プロフィール未登録(NULL): {$nullProfCount}件", $joinMs);

		// 2. 多段ネスト whereGroup: status = 'active' AND (role = 'admin' OR (role = 'editor' AND id <= 30))
		[$nestedRows, $nestMs] = $measure(static function () use ($db, $usersTable): array {
			return $db->select($usersTable, ['id', 'name', 'role'])
				->where('status', '=', 'active')
				->whereGroup(function (ExPDO $q1): void {
					$q1->where('role', '=', 'admin')
					->orWhereGroup(function (ExPDO $q2): void {
						$q2->where('role', '=', 'editor')
							->where('id', '<=', 30);
					});
				})
				->get();
		});
		$addLog('多段ネスト括弧グループ（whereGroup 入れ子）', count($nestedRows) > 0, '条件一致件数: ' . count($nestedRows) . '件', $nestMs);

		// 3. UNION ALL 実データ取得（プレースホルダ衝突なしの実証）
		[$unionRows, $unionMs] = $measure(static function () use ($db, $usersTable): array {
			return $db->select($usersTable, ['id', 'name', 'role'])
				->where('role', '=', 'admin')
				->unionAll(function (ExPDO $q) use ($usersTable): void {
					$q->select($usersTable, ['id', 'name', 'role'])
					->where('role', '=', 'guest');
				})
				->get();
		});
		$rolesFound = array_unique(array_column($unionRows, 'role'));
		sort($rolesFound);
		$addLog('UNION ALL 実データ結合（プレースホルダ分離確認）', $rolesFound === ['admin', 'guest'], '結合結果ロール: ' . implode(', ', $rolesFound) . ' / 計' . count($unionRows) . '件', $unionMs);

		// 4. トランザクションの例外時自動ロールバック検証
		$beforeCount = $db->select($usersTable)->count();
		$rolledBack = false;
		try {
			$db->transaction(function (ExPDO $tx) use ($usersTable): void {
				$tx->insert($usersTable, [
					'name'       => 'Rollback Ghost User',
					'email'      => 'rollback_ghost@example.com',
					'role'       => 'guest',
					'status'     => 'active',
					'created_at' => date('Y-m-d H:i:s'),
				])->execute();
				throw new \RuntimeException('Intentional rollback test exception');
			});
		} catch (\RuntimeException $e) {
			$rolledBack = true;
		}
		$afterCount = $db->select($usersTable)->count();
		$addLog('トランザクション自動ロールバック検証', ($rolledBack && $beforeCount === $afterCount), "ロールバック前後レコード数: {$beforeCount}件 -> {$afterCount}件");

	} elseif ($mode === 'stress') {
		// --- [負荷テストモード] 10,000件追加投入 ＋ 集計・チャンク走査ベンチマーク ---
		$userIds = $db->select($usersTable)->pluck('id');
		$memBefore = memory_get_usage(true);

		[, $insert10kMs] = $measure(static function () use ($db, $ordersTable, $userIds): void {
			$db->transaction(function (ExPDO $tx) use ($ordersTable, $userIds): void {
				$items = ['Server Rack', 'NVMe SSD 4TB', 'GPU Card', '10GbE Switch', 'UPS Battery'];
				$now = date('Y-m-d H:i:s');
				$batch = [];
				$userCount = count($userIds);

				for ($i = 1; $i <= 10000; $i++) {
					$batch[] = [
						'user_id'    => (int)$userIds[$i % $userCount],
						'item_name'  => $items[$i % 5],
						'amount'     => (($i % 50) + 1) * 1000,
						'status'     => ($i % 4 === 0) ? 'pending' : 'paid',
						'created_at' => $now,
					];
					if (count($batch) === 1000) {
						$tx->bulkInsert($ordersTable, $batch)->execute();
						$batch = [];
					}
				}
			});
		});

		$totalOrders = $db->select($ordersTable)->count();
		$memUsedMb = round((memory_get_peak_usage(true) - $memBefore) / 1024 / 1024, 2);
		$addLog('負荷テスト: 10,000件一括投入（1,000件×10バッチ）', true, "総レコード数: {$totalOrders}件 / ピーク増加メモリ: {$memUsedMb} MB", $insert10kMs);

		// 全件に対する GROUP BY + SUM + HAVING 集計速度
		[$heavyStats, $aggMs] = $measure(static function () use ($db, $ordersTable, $usersTable): array {
			return $db->select("{$ordersTable} AS o", ['o.user_id', 'u.name'])
				->selectRaw('COUNT(*) AS cnt')
				->selectRaw('SUM(o.amount) AS total')
				->innerJoin("{$usersTable} AS u", 'o.user_id', '=', 'u.id')
				->where('o.status', '=', 'paid')
				->groupBy(['o.user_id', 'u.name'])
				->having('total', '>', 100000)
				->orderBy('total', 'DESC')
				->get();
		});
		$addLog("負荷テスト: {$totalOrders}件のJOIN+GROUP BY+HAVING集計", count($heavyStats) > 0, '該当ユーザー数: ' . count($heavyStats) . '人', $aggMs);

		// chunk(2000) による全件分割走査ベンチマーク
		$scanned = 0;
		[, $chunkMs] = $measure(static function () use ($db, $ordersTable, &$scanned): void {
			$db->select($ordersTable)->orderBy('id', 'ASC')->chunk(2000, function (array $rows) use (&$scanned): void {
				$scanned += count($rows);
			});
		});
		$addLog("負荷テスト: chunk(2000) による全件分割走査", $scanned === $totalOrders, "走査完了: {$scanned}件", $chunkMs);

	} elseif ($mode === 'stack') {
		// --- [スタック投入モード] バッファリングによるメモリ省電力バルクインサート検証 ---
		$userIds = $db->select($usersTable)->pluck('id');
		$stackLimit = 500;
		$totalToPush = 5000;
		$stack = [];
		$flushCount = 0;
		$insertedTotal = 0;

		$flushStack = static function () use ($db, $ordersTable, &$stack, &$flushCount, &$insertedTotal): void {
			if (empty($stack)) {
				return;
			}
			$insertedTotal += $db->bulkInsert($ordersTable, $stack)->execute();
			$stack = []; // スタック解放
			$flushCount++;
		};

		[, $stackMs] = $measure(static function () use ($totalToPush, $stackLimit, $userIds, &$stack, $flushStack): void {
			$now = date('Y-m-d H:i:s');
			$uCount = count($userIds);
			for ($i = 1; $i <= $totalToPush; $i++) {
				$stack[] = [
					'user_id'    => (int)$userIds[$i % $uCount],
					'item_name'  => "Stack Item #{$i}",
					'amount'     => 2500,
					'status'     => 'paid',
					'created_at' => $now,
				];
				if (count($stack) >= $stackLimit) {
					$flushStack();
				}
			}
			// 端数があれば最後にフラッシュ
			$flushStack();
		});

		$addLog(
			"スタック処理投入（5,000件を{$stackLimit}件スタック単位で自動フラッシュ）",
			($insertedTotal === $totalToPush && $flushCount === 10),
			"フラッシュ回数: {$flushCount}回 / 投入成功: {$insertedTotal}件 / 残スタック: " . count($stack) . '件',
			$stackMs
		);
	}

} catch (\Throwable $e) {
	$addLog('例外エラー発生', false, get_class($e) . ': ' . $e->getMessage());
}

// =============================================================================
// 7. レポート出力（CLI / ブラウザ自動切替）
// =============================================================================
if ($isCli) {
	if ($setupNotice !== null) {
		echo "[SETUP REQUIRED]\n{$setupNotice}\n\n";
	}
	echo "=== DB & ExPDO Status ===\n";
	foreach ($statusMetrics as $k => $v) {
		echo "  {$k}: {$v}\n";
	}
	echo "\n=== Test Results (mode: {$mode}) ===\n";
	foreach ($logs as $log) {
		$mark = $log['ok'] ? '[PASS]' : '[FAIL]';
		echo "{$mark} {$log['title']} - {$log['detail']}\n";
	}
	exit;
}
?>
<!DOCTYPE html>
<html lang="ja">
	<head>
		<meta charset="UTF-8">
		<title>ExPDO 動作確認 ＆ ベンチマークテスト</title>
		<style>
			body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; margin: 2rem; background: #f8fafc; color: #1e293b; }
			h1 { font-size: 1.5rem; margin-bottom: 0.5rem; }
			h2 { font-size: 1.1rem; margin: 1.5rem 0 0.5rem; color: #334155; }
			.note { background: #eff6ff; border-left: 4px solid #2563eb; padding: 0.75rem 1rem; margin-bottom: 1rem; font-size: 0.9rem; border-radius: 4px; }
			.alert { background: #fef2f2; border-left: 4px solid #dc2626; padding: 1rem; margin-bottom: 1rem; font-size: 0.9rem; border-radius: 4px; white-space: pre-wrap; color: #991b1b; }
			.actions { display: flex; flex-wrap: wrap; gap: 0.5rem; margin-bottom: 1.5rem; }
			.btn { display: inline-block; padding: 0.55rem 1rem; background: #2563eb; color: #fff; text-decoration: none; border-radius: 6px; font-size: 0.9rem; font-weight: 500; }
			.btn:hover { opacity: 0.9; }
			.btn-adv { background: #7c3aed; }
			.btn-stress { background: #d97706; }
			.btn-stack { background: #059669; }
			.btn-danger { background: #dc2626; }
			.active-mode { outline: 3px solid #93c5fd; }
			.status-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 0.75rem; margin-bottom: 1.5rem; }
			.status-card { background: #fff; padding: 0.75rem 1rem; border-radius: 6px; border: 1px solid #e2e8f0; font-size: 0.85rem; }
			.status-card span { display: block; color: #64748b; font-size: 0.75rem; margin-bottom: 0.2rem; }
			table { width: 100%; border-collapse: collapse; background: #fff; box-shadow: 0 1px 3px rgba(0,0,0,0.1); border-radius: 8px; overflow: hidden; }
			th, td { padding: 0.75rem 1rem; border-bottom: 1px solid #e2e8f0; text-align: left; font-size: 0.9rem; }
			th { background: #f1f5f9; font-weight: 600; }
			.pass { color: #16a34a; font-weight: bold; }
			.fail { color: #dc2626; font-weight: bold; }
			code { background: #f1f5f9; padding: 0.15rem 0.4rem; border-radius: 4px; font-size: 0.85rem; word-break: break-all; }
		</style>
	</head>
	<body>
		<h1>ExPDO 動作確認 ＆ 負荷・高度クエリテスト</h1>
		<div class="note">
			<strong>事前準備について：</strong>本スクリプトは接続時にデータベース（<code><?= htmlspecialchars((string)$config['dbname'], ENT_QUOTES, 'UTF-8') ?></code>）およびテスト用テーブルを自動作成します。権限の都合で自動作成できない環境の場合は、あらかじめ空のデータベースを作成してからアクセスしてください。
		</div>

		<?php if ($setupNotice !== null): ?>
			<div class="alert"><?= htmlspecialchars($setupNotice, ENT_QUOTES, 'UTF-8') ?></div>
		<?php endif; ?>

		<div class="actions">
			<a href="?mode=basic" class="btn <?= $mode === 'basic' ? 'active-mode' : '' ?>">基本テスト (1,000件)</a>
			<a href="?mode=advanced" class="btn btn-adv <?= $mode === 'advanced' ? 'active-mode' : '' ?>">高度クエリ検証 (多段JOIN / ネスト / UNION / Rollback)</a>
			<a href="?mode=stress" class="btn btn-stress <?= $mode === 'stress' ? 'active-mode' : '' ?>">負荷ベンチマーク (+10,000件投入 ＆ 集計速度)</a>
			<a href="?mode=stack" class="btn btn-stack <?= $mode === 'stack' ? 'active-mode' : '' ?>">スタック一括投入 (+5,000件 / 500件バッファ)</a>
			<a href="?mode=basic&reset=1" class="btn btn-danger" onclick="return confirm('全テストテーブルを削除して初期状態（1,000件）に戻しますか？');">テーブルリセット (?reset=1)</a>
		</div>

		<?php if (!empty($statusMetrics)): ?>
			<h2>DB ＆ ExPDO ステータス情報</h2>
			<div class="status-grid">
				<?php foreach ($statusMetrics as $label => $val): ?>
					<div class="status-card">
						<span><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></span>
						<strong><?= htmlspecialchars((string)$val, ENT_QUOTES, 'UTF-8') ?></strong>
					</div>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>

		<h2>テスト実行結果（モード: <?= htmlspecialchars($mode, ENT_QUOTES, 'UTF-8') ?>）</h2>
		<table>
			<thead>
				<tr>
					<th style="width: 80px;">結果</th>
					<th style="width: 340px;">テスト項目</th>
					<th>詳細 / 実行時間</th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ($logs as $log): ?>
				<tr>
					<td class="<?= $log['ok'] ? 'pass' : 'fail' ?>"><?= $log['ok'] ? 'PASS' : 'FAIL' ?></td>
					<td><?= htmlspecialchars($log['title'], ENT_QUOTES, 'UTF-8') ?></td>
					<td><code><?= htmlspecialchars($log['detail'], ENT_QUOTES, 'UTF-8') ?></code></td>
				</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</body>
</html>
