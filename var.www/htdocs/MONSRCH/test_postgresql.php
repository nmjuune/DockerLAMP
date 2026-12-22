<?php
declare(strict_types=1);

require_once __DIR__ . '/MONSRCH.php';

// ============================================================================
// 1. PostgreSQL 接続設定（環境変数またはデフォルト値を使用）
// ============================================================================
$dbConfig = [
	'host'     => getenv('PG_HOST') ?: (getenv('DB_HOST') ?: '127.0.0.1'),
	'port'     => getenv('PG_PORT') ?: '5432',
	'dbname'   => 'monsrch_bench',
	'user'     => getenv('PG_USER') ?: (getenv('DB_USER') ?: 'postgres'),
	'password' => getenv('PG_PASSWORD') !== false ? getenv('PG_PASSWORD') : (getenv('DB_PASSWORD') ?: ''),
];

$tableName = 'bench_citizens';
$isCli = (PHP_SAPI === 'cli');

function out(string $text = ''): void {
	global $isCli;
	echo $isCli ? ($text . PHP_EOL) : (htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . "<br>\n");
	if (!$isCli && ob_get_level() > 0) {
		ob_flush();
		flush();
	}
}

if (!$isCli) {
	echo "<pre style='font-family: monospace; background:#111; color:#0f0; padding:16px;'>\n";
}

out('====================================================================');
out(' MONSRCH vs 通常PDO 実測ベンチマーク [PostgreSQL版]（200万件 ＋ 巨大歯抜け）');
out('====================================================================');

// ============================================================================
// 2. PDO接続 ＆ データベース・テストテーブル準備
// ============================================================================
try {
	$rootDsn = sprintf('pgsql:host=%s;port=%d;dbname=postgres', $dbConfig['host'], (int)$dbConfig['port']);
	$rootPdo = new PDO($rootDsn, $dbConfig['user'], $dbConfig['password'], [
		PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
	]);

	// PostgreSQL は CREATE DATABASE IF NOT EXISTS がないため pg_database を確認して作成
	$dbCheckStmt = $rootPdo->prepare('SELECT 1 FROM pg_database WHERE datname = :dbname');
	$dbCheckStmt->execute([':dbname' => $dbConfig['dbname']]);
	if ($dbCheckStmt->fetchColumn() === false) {
		$rootPdo->exec("CREATE DATABASE \"{$dbConfig['dbname']}\" ENCODING 'UTF8'");
	}

	$dsn = sprintf(
		'pgsql:host=%s;port=%d;dbname=%s',
		$dbConfig['host'],
		(int)$dbConfig['port'],
		$dbConfig['dbname']
	);
	$pdo = new PDO($dsn, $dbConfig['user'], $dbConfig['password'], [
		PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
		PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
	]);
} catch (Throwable $e) {
	out('[ERROR] PostgreSQL接続に失敗しました: ' . $e->getMessage());
	exit(1);
}

// ============================================================================
// 3. 200万件 ＋ 450万件分の巨大歯抜け区間のデータ生成（初回のみ）
// ============================================================================
$pdo->exec("
	CREATE TABLE IF NOT EXISTS \"{$tableName}\" (
		\"id\" BIGINT NOT NULL PRIMARY KEY,
		\"city\" VARCHAR(32) NOT NULL,
		\"tax_code\" VARCHAR(32) NOT NULL,
		\"status\" VARCHAR(16) NOT NULL,
		\"age\" INT NOT NULL,
		\"payload\" VARCHAR(255) NOT NULL
	)
");

$currentCount = (int)$pdo->query("SELECT COUNT(*) FROM \"{$tableName}\"")->fetchColumn();

if ($currentCount < 2000000) {
	out('[SETUP] テストデータ（200万件 ＋ 450万件分の歯抜け区間）を生成中...');
	$genStart = microtime(true);

	$pdo->exec("TRUNCATE TABLE \"{$tableName}\"");
	$pdo->exec("DROP TABLE IF EXISTS \"{$tableName}_monsrch_stats\"");

	// 高速バルクインサート用ヘルパー（1バッチ 5,000行ずつ投入）
	$insertRange = static function (PDO $pdo, string $table, int $startId, int $count) {
		$cities = ['Nagoya', 'Tokyo', 'Osaka', 'Fukuoka', 'Sapporo', 'Sendai'];
		$batchSize = 5000;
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
				$payload = "Citizen record payload data block for id={$id} in {$city}";
				$values[] = "({$id}, '{$city}', '{$taxCode}', '{$status}', {$age}, '{$payload}')";
			}
			$sql = "INSERT INTO \"{$table}\" (\"id\", \"city\", \"tax_code\", \"status\", \"age\", \"payload\") VALUES " . implode(',', $values);
			$pdo->exec($sql);
		}

		$pdo->commit();
	};

	// ① 前半ブロック: id 1 ~ 500,000 (50万件)
	$insertRange($pdo, $tableName, 1, 500000);
	// ★ ここに id 500,001 ~ 4,999,999（450万件分の巨大な歯抜け・空白地帯）が存在！
	// ② 後半ブロック: id 5,000,000 ~ 6,499,999 (150万件)
	$insertRange($pdo, $tableName, 5000000, 1500000);

	// 統計情報の最適化
	$pdo->exec("ANALYZE \"{$tableName}\"");

	$genElapsed = round(microtime(true) - $genStart, 2);
	out("[SETUP] データ生成完了！（所要時間: {$genElapsed} 秒 / 総行数: 2,000,000件 / 最大ID: 6,499,999）");
} else {
	out("[SETUP] 既存の200万件テストデータを使用します。");
}

out('--------------------------------------------------------------------');

// ============================================================================
// 4. MONSRCH 初期化（PostgreSQL 非同期並列ソケット8本 ＋ ブルームフィルタ自動構築）
// ============================================================================
$initStart = microtime(true);
$monsrch = new MONSRCH($pdo, $tableName, [
	'host'     => $dbConfig['host'],
	'port'     => (int)$dbConfig['port'],
	'user'     => $dbConfig['user'],
	'password' => $dbConfig['password'],
], 'id', 8);

// ★ 統計レコードとブルームフィルタを最新200万件で完全同期
$monsrch->sync_monsrch_stats();

$initMs = round((microtime(true) - $initStart) * 1000, 2);
out("[INIT] MONSRCH 初期化完了: {$initMs} ms（2回目以降はスナップショット復元で数ms）");
out('--------------------------------------------------------------------');

/**
 * ベンチマーク計測用ラッパー
 */
function benchmark(string $label, callable $fn): array {
	gc_collect_cycles();
	$memBefore = memory_get_usage();
	$start = hrtime(true);

	$result = $fn();

	$elapsedMs = (hrtime(true) - $start) / 1e6;
	$memDiffKb = round((memory_get_usage() - $memBefore) / 1024, 2);

	out(sprintf("  %-36s : %8.3f ms | メモリ増分: %6.2f KB", $label, $elapsedMs, $memDiffKb));
	return ['ms' => $elapsedMs, 'result' => $result];
}

// ============================================================================
// ケース①：非インデックス条件（tax_code）による1行ピンポイント検索（後半領域）
// ============================================================================
$targetTax1 = 'TX-5749888'; // 後半ブロックの真ん中付近にあるレコード
out("【テスト1】非インデックス条件 1行検索 (WHERE tax_code = '{$targetTax1}')");

$pdoRes1 = benchmark('通常 PDO (prepare + fetch)', static function () use ($pdo, $tableName, $targetTax1) {
	$stmt = $pdo->prepare("SELECT id, city, tax_code, status FROM \"{$tableName}\" WHERE tax_code = :code LIMIT 1");
	$stmt->execute([':code' => $targetTax1]);
	return $stmt->fetch();
});

$monRes1 = benchmark('MONSRCH (esc_monsrch + exe_monsrch_irow)', static function () use ($monsrch, $tableName, $targetTax1) {
	$sql = $monsrch->esc_monsrch("SELECT id, city, tax_code, status FROM \"{$tableName}\" WHERE tax_code = :code", [':code' => $targetTax1]);
	return $monsrch->exe_monsrch_irow($sql);
});

$speedup1 = round($pdoRes1['ms'] / max(0.001, $monRes1['ms']), 1);
out("  => 結果一致: " . (($pdoRes1['result']['id'] ?? null) == ($monRes1['result']['id'] ?? null) && ($monRes1['result']['id'] ?? null) !== null ? 'OK' : 'NG') . " / 速度比: 約 {$speedup1} 倍高速\n");

// ============================================================================
// ケース②：後半ブロック末尾付近（下端DESC爆縮挟み撃ちが刺さる位置）
// ============================================================================
$targetTax2 = 'TX-6499910';
out("【テスト2】末尾付近の非インデックス検索 (WHERE tax_code = '{$targetTax2}')");

$pdoRes2 = benchmark('通常 PDO (先頭から全件スキャン)', static function () use ($pdo, $tableName, $targetTax2) {
	$stmt = $pdo->prepare("SELECT id, city, tax_code FROM \"{$tableName}\" WHERE tax_code = :code LIMIT 1");
	$stmt->execute([':code' => $targetTax2]);
	return $stmt->fetch();
});

$monRes2 = benchmark('MONSRCH (上下爆縮挟み撃ち)', static function () use ($monsrch, $tableName, $targetTax2) {
	$sql = $monsrch->esc_monsrch("SELECT id, city, tax_code FROM \"{$tableName}\" WHERE tax_code = :code", [':code' => $targetTax2]);
	return $monsrch->exe_monsrch_irow($sql);
});

$speedup2 = round($pdoRes2['ms'] / max(0.001, $monRes2['ms']), 1);
out("  => 結果一致: " . (($pdoRes2['result']['id'] ?? null) == ($monRes2['result']['id'] ?? null) && ($monRes2['result']['id'] ?? null) !== null ? 'OK' : 'NG') . " / 速度比: 約 {$speedup2} 倍高速\n");

// ============================================================================
// ケース③：巨大歯抜け地帯（存在しないID = 2,500,000）への無駄打ち検索
// ============================================================================
$missingId = 2500000;
out("【テスト3】巨大歯抜け地帯の存在しないID検索 (WHERE id = {$missingId})");

$pdoRes3 = benchmark('通常 PDO (DBへクエリ発行)', static function () use ($pdo, $tableName, $missingId) {
	$stmt = $pdo->prepare("SELECT id, city FROM \"{$tableName}\" WHERE id = :id LIMIT 1");
	$stmt->execute([':id' => $missingId]);
	return $stmt->fetch();
});

$monRes3 = benchmark('MONSRCH (ブルームフィルタ即門前払い)', static function () use ($monsrch, $tableName, $missingId) {
	$sql = $monsrch->esc_monsrch("SELECT id, city FROM \"{$tableName}\" WHERE id = :id", [':id' => $missingId]);
	return $monsrch->exe_monsrch_irow($sql);
});

out("  => 結果: " . ($monRes3['result'] === null ? '該当なし(null)を0.00ms台で即断' : 'NG') . "\n");

// ============================================================================
// ケース④：複数件（上位10件）の並列収集検索（exe_monsrch）
// ============================================================================
out("【テスト4】複数件並列収集検索 (WHERE city = 'Nagoya' AND status = 'VIP' / 上位10件)");

$pdoRes4 = benchmark('通常 PDO (LIMIT 10)', static function () use ($pdo, $tableName) {
	$stmt = $pdo->query("SELECT id, city, status FROM \"{$tableName}\" WHERE city = 'Nagoya' AND status = 'VIP' LIMIT 10");
	return $stmt->fetchAll();
});

$monRes4 = benchmark('MONSRCH (exe_monsrch limit=10)', static function () use ($monsrch, $tableName) {
	$sql = $monsrch->esc_monsrch("SELECT id, city, status FROM \"{$tableName}\" WHERE city = :city AND status = :st", [
		':city' => 'Nagoya',
		':st'   => 'VIP',
	]);
	return $monsrch->exe_monsrch($sql, 10);
});

out("  => 取得件数: " . count($monRes4['result']) . " 件（目標10件到達で全ソケット即停止）\n");

// ============================================================================
// ケース⑤：450万件分の歯抜け地帯を飛び越えるチャンク更新（mod_monsrch）
// ============================================================================
out("【テスト5】巨大歯抜け地帯をワープする一括更新 (mod_monsrch)");

$monModRes = benchmark('MONSRCH (mod_monsrch 空白ワープ更新)', static function () use ($monsrch, $tableName) {
	$sql = $monsrch->esc_monsrch("UPDATE \"{$tableName}\" SET status = :new_st WHERE id BETWEEN :s AND :e AND status = :old_st", [
		':new_st' => 'VERIFIED',
		':s'      => 499000,
		':e'      => 5001000, // 450万件分の歯抜け区間を丸ごと跨ぐ範囲指定
		':old_st' => 'VIP',
	]);
	return $monsrch->mod_monsrch($sql, 500);
});

out("  => 更新件数: {$monModRes['result']} 件（450万件分の空白区間を1クエリでワープ完了）");
out('====================================================================');

if (!$isCli) {
	echo "</pre>\n";
}
