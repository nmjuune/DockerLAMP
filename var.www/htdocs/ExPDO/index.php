<?php
$host   = getenv('DB_HOST')     ?: 'localhost';
$port   = getenv('DB_PORT')     ?: '3306';
$user   = getenv('DB_USER')     ?: '本番のDBユーザー';
$pass   = getenv('DB_PASSWORD') ?: '本番のDBパスワード';
$dbname = 'world';
$dsn = "mysql:host={$host};port={$port};dbname={$dbname};charset=utf8mb4";

    try {
        $pdo = new PDO(
            $dsn,
            $user,
            $pass
        );
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_OBJ);
    } catch (PDOException $e) {
        header('Content-Type: text/html; charset=UTF-8', true, 500);
        exit($e->getMessage());
    }

    $stmt = $pdo->prepare("SELECT * FROM `city` WHERE `CountryCode` = 'JPN' ORDER BY `Population` DESC;");

    $stmt->execute();


	///////////////////////////////////////////////////////////////////
	use Aura\Sql\ExtendedPdo;
	use Aura\SqlQuery\QueryFactory;

	// 1. ExtendedPdo で MySQL に接続（環境変数を利用）
	$dsn = sprintf(
		'mysql:host=%s;port=%s;dbname=information_schema;charset=utf8mb4',
		getenv('DB_HOST') ?: 'mysql_server',
		getenv('DB_PORT') ?: '3306'
	);
	$pdo = new ExtendedPdo(
		$dsn,
		getenv('DB_USER') ?: 'root',
		getenv('DB_PASSWORD') ?: 'root'
	);

	// 2. QueryFactory でクエリを組み立てて実行
	$queryFactory = new QueryFactory('mysql');
	$select = $queryFactory->newSelect();
	$select
		->cols(['SCHEMA_NAME'])
		->from('SCHEMATA')
		->limit(5);

	// 組み立てたSQLとバインド値をそのまま ExtendedPdo に渡せる
	$rows = $pdo->fetchAll($select->getStatement(), $select->getBindValues());

	header('Content-Type: application/json; charset=utf-8');
	echo json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);





?>
<!DOCTYPE html>
<html lang="ja">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>AWS RDS</title>
</head>
<body>
    <table border="1" rules="all" cellpadding="10">
        <tr>
            <th>ID</th>
            <th>Name</th>
            <th>CountryCode</th>
            <th>District</th>
            <th>Population</th>
        </tr>
        <?php while ($row = $stmt->fetch(PDO::FETCH_OBJ)): ?>
            <tr>
                <td><?php echo $row->ID; ?></td>
                <td><?php echo $row->Name; ?></td>
                <td><?php echo $row->CountryCode; ?></td>
                <td><?php echo $row->District; ?></td>
                <td><?php echo $row->Population; ?></td>
            </tr>
        <?php endwhile ?>
    </table>

    <?php
        $stmt = $pdo->prepare("SHOW TABLES FROM `world`;");
        $stmt->execute();
    ?>
    <?php while ($row = $stmt->fetch(PDO::FETCH_OBJ)): ?>
        <p><?php var_dump($row->Tables_in_world) ?></p>
    <?php endwhile ?>
</body>
</html>
