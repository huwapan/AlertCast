<?php
declare(strict_types=1);

// マイグレーション 004 を、本物のDBの写しで試す（本物のDBにはふれない）
// 一度きりの確認の記録（planMD/006）。今の DB にはもう 004 が当たっているので、当てる前の DB の写しがないと試せない
// 使い方：php tests/scripts/migrations/test-migration-004.php <004 を当てる前の DB の写し>
$projectRoot = dirname(__DIR__, 3);
require_once $projectRoot . '/src/Data.php';

//渡された写しを、さらに一時フォルダーへ写してから試す（渡された写しも書きかえない）
$sourcePath = $argv[1] ?? null;
if ($sourcePath === null || !is_file($sourcePath)) {
    exit("使い方：php tests/scripts/migrations/test-migration-004.php <004 を当てる前の DB の写し>\n");
}
$copyPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'alertcast-migration-test-004.sqlite';
if (!copy($sourcePath, $copyPath)) {
    exit("写しを作れませんでした\n");
}
$connection = new PDO('sqlite:' . $copyPath);
$connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$connection->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$connection->exec('PRAGMA foreign_keys = ON');

$failures = 0;
function check(string $label, bool $condition): void
{
    global $failures;
    echo ($condition ? 'OK  ' : 'NG  ') . $label . "\n";
    if (!$condition) {
        $failures++;
    }
}

$before = $connection->query('SELECT * FROM schedules ORDER BY id')->fetchAll();
echo '適用前のマイグレーション: ' . implode(', ', $connection->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN)) . "\n";

applyDatabaseMigrations($connection, $projectRoot);

$columns = array_column($connection->query('PRAGMA table_info(schedules)')->fetchAll(), 'name');
check('rescheduled_at 列ができる', in_array('rescheduled_at', $columns, true));
check('rescheduled_from_id 列ができる', in_array('rescheduled_from_id', $columns, true));
$after = $connection->query('SELECT * FROM schedules ORDER BY id')->fetchAll();
$unchanged = count($before) === count($after);
foreach ($before as $index => $row) {
    $afterRow = $after[$index];
    if ($afterRow['rescheduled_at'] !== null || $afterRow['rescheduled_from_id'] !== null) {
        $unchanged = false;
    }
    //写しにもともとあった列だけを比べる
    //（今は 004 のあとのマイグレーション（005 の allow_overlap など）も一緒に当たるので、増えた列は比べない）
    $afterRow = array_intersect_key($afterRow, $row);
    if ($afterRow !== $row) {
        $unchanged = false;
    }
}
check('今ある予定（' . count($before) . '件）の中身は変わらず、新しい列は NULL', $unchanged);
check('schema_migrations に 004 が記録される', in_array('004_add_reschedule_columns_to_schedules.sql', $connection->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN), true));

// 外部キー：存在しない予定を再登録元にはできない
try {
    $connection->exec("INSERT INTO schedules (title, schedule_type, start_at, end_at, priority, rescheduled_from_id) VALUES ('外部キーテスト', 'time_block', '2026-12-10 10:00:00', '2026-12-10 11:00:00', 1, 99999999)");
    check('存在しない予定を再登録元にするとエラーになる', false);
} catch (PDOException $exception) {
    check('存在しない予定を再登録元にするとエラーになる', str_contains($exception->getMessage(), 'FOREIGN KEY'));
}

// もう一度呼んでもエラーにならない（適用済みはとばす）
applyDatabaseMigrations($connection, $projectRoot);
check('もう一度呼んでもエラーにならない', true);

$connection = null;
unlink($copyPath);
echo $failures === 0 ? "\nすべてOK\n" : "\n{$failures}件 NG\n";
exit($failures === 0 ? 0 : 1);
