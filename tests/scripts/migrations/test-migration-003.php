<?php
declare(strict_types=1);

// マイグレーション 003 を、本物のDBの写しで試す（本物のDBにはふれない）
// 一度きりの確認の記録（planMD/005）。今の DB にはもう 003 が当たっているので、当てる前の DB の写しがないと試せない
// 使い方：php tests/scripts/migrations/test-migration-003.php <003 を当てる前の DB の写し>
$projectRoot = dirname(__DIR__, 3);
require_once $projectRoot . '/src/Data.php';

//渡された写しを、さらに一時フォルダーへ写してから試す（渡された写しも書きかえない）
$sourcePath = $argv[1] ?? null;
if ($sourcePath === null || !is_file($sourcePath)) {
    exit("使い方：php tests/scripts/migrations/test-migration-003.php <003 を当てる前の DB の写し>\n");
}
$copyPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'alertcast-migration-test-003.sqlite';
if (!copy($sourcePath, $copyPath)) {
    exit("写しを作れませんでした\n");
}
$connection = new PDO('sqlite:' . $copyPath);
$connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$connection->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$applied = $connection->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);
echo '適用前のマイグレーション: ' . implode(', ', $applied) . "\n";

// 一度も更新していない予定（created_at と updated_at が同じ UTC）を、写しにだけ足す
$connection->exec(
    "INSERT INTO schedules (title, schedule_type, start_at, end_at, priority, created_at, updated_at)
     VALUES ('未更新テスト', 'time_block', '2026-11-20 10:00:00', '2026-11-20 11:00:00', 1, '2026-11-20 01:00:00', '2026-11-20 01:00:00')"
);
$neverUpdatedId = (int) $connection->lastInsertId();

$before = $connection->query('SELECT id, created_at, updated_at FROM schedules ORDER BY id')->fetchAll(PDO::FETCH_UNIQUE);

applyDatabaseMigrations($connection, $projectRoot);

$after = $connection->query('SELECT id, created_at, updated_at FROM schedules ORDER BY id')->fetchAll(PDO::FETCH_UNIQUE);
$applied = $connection->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);

$failures = 0;
$plus9 = fn(string $value): string => (new DateTimeImmutable($value))->modify('+9 hours')->format('Y-m-d H:i:s');
foreach ($before as $id => $row) {
    $expectedUpdatedAt = $row['updated_at'] === $row['created_at'] ? $plus9($row['updated_at']) : $row['updated_at'];
    $ok = $after[$id]['created_at'] === $plus9($row['created_at']) && $after[$id]['updated_at'] === $expectedUpdatedAt;
    if (!$ok) {
        $failures++;
    }
    printf("%s  id=%d  created_at %s -> %s  updated_at %s -> %s\n", $ok ? 'OK' : 'NG', $id, $row['created_at'], $after[$id]['created_at'], $row['updated_at'], $after[$id]['updated_at']);
}
$neverUpdated = $after[$neverUpdatedId];
$ok = $neverUpdated['created_at'] === '2026-11-20 10:00:00' && $neverUpdated['updated_at'] === '2026-11-20 10:00:00';
echo ($ok ? 'OK' : 'NG') . "  一度も更新していない予定は、created_at と updated_at の両方が日本時間になる\n";
$failures += $ok ? 0 : 1;
$ok = in_array('003_convert_created_at_to_japan_time.sql', $applied, true);
echo ($ok ? 'OK' : 'NG') . "  schema_migrations に 003 が記録される\n";
$failures += $ok ? 0 : 1;

// もう一度適用しても、二重に9時間足されない
applyDatabaseMigrations($connection, $projectRoot);
$again = $connection->query('SELECT id, created_at, updated_at FROM schedules ORDER BY id')->fetchAll(PDO::FETCH_UNIQUE);
$ok = $again === $after;
echo ($ok ? 'OK' : 'NG') . "  もう一度呼んでも、二重に直さない\n";
$failures += $ok ? 0 : 1;

$connection = null;
unlink($copyPath);
echo $failures === 0 ? "\nすべてOK\n" : "\n{$failures}件 NG\n";
exit($failures === 0 ? 0 : 1);
