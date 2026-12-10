<?php
declare(strict_types=1);
// マイグレーション 005 を、本物の DB の写しで試す
// 一度きりの確認の記録（planMD/007）。今の DB にはもう 005 が当たっているので、当てる前の DB の写しがないと試せない
// 使い方：php tests/scripts/migrations/test-migration-005.php <005 を当てる前の DB の写し>
// 注意：渡した写しそのものにマイグレーションを当てる（写しが書きかわる）。本物の DB は渡さないこと
require dirname(__DIR__, 3) . '/src/Data.php';
$copyPath = $argv[1] ?? null;
if ($copyPath === null || !is_file($copyPath)) {
    exit("使い方：php tests/scripts/migrations/test-migration-005.php <005 を当てる前の DB の写し>\n");
}
//本物の DB を渡してしまったときは、書きかえる前に止める
$realDatabasePath = realpath(dirname(__DIR__, 3) . '/database/alertcast.sqlite');
if ($realDatabasePath !== false && realpath($copyPath) === $realDatabasePath) {
    exit("本物の DB は渡せません。写しを渡してください。\n");
}
$connection = new PDO('sqlite:' . $copyPath);
$connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$connection->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$connection->exec('PRAGMA foreign_keys = ON');

$before = $connection->query('SELECT * FROM schedules ORDER BY id')->fetchAll();
applyDatabaseMigrations($connection, dirname(__DIR__, 3));
$after = $connection->query('SELECT * FROM schedules ORDER BY id')->fetchAll();

$ok = true;
$check = function (bool $condition, string $label) use (&$ok): void {
    echo ($condition ? 'OK ' : 'NG ') . $label . PHP_EOL;
    $ok = $ok && $condition;
};
$applied = $connection->query("SELECT version FROM schema_migrations WHERE version = '005_add_allow_overlap_to_schedules.sql'")->fetchColumn();
$check($applied !== false, '005 が schema_migrations に記録された');
$columns = array_column($connection->query('PRAGMA table_info(schedules)')->fetchAll(), null, 'name');
$check(isset($columns['allow_overlap']), 'allow_overlap 列がある');
$check(count($before) === count($after), '予定の件数が変わらない（' . count($after) . '件）');
$allZero = true; $othersSame = true;
foreach ($after as $index => $row) {
    if ($row['allow_overlap'] !== 0) { $allZero = false; }
    $withoutNew = $row; unset($withoutNew['allow_overlap']);
    if ($withoutNew !== $before[$index]) { $othersSame = false; }
}
$check($allZero, '今ある予定の allow_overlap はすべて 0（整数）');
$check($othersSame, 'ほかの列の値は変わらない');
// CHECK 制約：0 と 1 以外は入らない
try {
    $connection->exec('UPDATE schedules SET allow_overlap = 2 WHERE id = (SELECT MIN(id) FROM schedules)');
    $check(false, 'allow_overlap = 2 は入らない');
} catch (PDOException $exception) {
    $check(true, 'allow_overlap = 2 は入らない（CHECK 制約）');
}
echo $ok ? 'ALL OK' . PHP_EOL : 'SOMETHING NG' . PHP_EOL;
