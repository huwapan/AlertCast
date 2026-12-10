<?php
declare(strict_types=1);

// メモリ上のDBと決まった「今」で、schedule-reminder.php の関数を確かめる（005：長く放置されている予定）
$projectRoot = dirname(__DIR__, 2);
require_once $projectRoot . '/src/Data.php';
require_once $projectRoot . '/src/schedule-reminder.php';

$connection = new PDO('sqlite::memory:');
$connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$connection->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
applyDatabaseMigrations($connection, $projectRoot);

$insert = $connection->prepare(
    "INSERT INTO schedules (title, schedule_type, start_at, end_at, priority, completed_at, deleted_at)
     VALUES (:title, 'time_block', :start_at, :end_at, 1, :completed_at, :deleted_at)"
);
// 今は 2026-11-26 12:00:00
$rows = [
    // タイトル, 開始, 終了, 完了日時, 削除日時
    ['ended_2h_ago',          '2026-11-26 09:00:00', '2026-11-26 10:00:00', null, null],
    ['ended_24h_minus_1s',    '2026-11-25 11:00:00', '2026-11-25 12:00:01', null, null],
    ['ended_exactly_1d',      '2026-11-25 11:00:00', '2026-11-25 12:00:00', null, null],
    ['ended_2d_ago',          '2026-11-24 11:00:00', '2026-11-24 12:00:00', null, null],
    ['ended_3d_minus_1s',     '2026-11-23 11:00:00', '2026-11-23 12:00:01', null, null],
    ['ended_exactly_3d',      '2026-11-23 11:00:00', '2026-11-23 12:00:00', null, null],
    ['ended_10d_ago',         '2026-11-16 10:00:00', '2026-11-16 11:00:00', null, null],
    ['neglected_completed',   '2026-11-16 10:00:00', '2026-11-16 11:00:00', '2026-11-16 11:30:00', null],
    ['neglected_deleted',     '2026-11-16 10:00:00', '2026-11-16 11:00:00', null, '2026-11-17 09:00:00'],
    ['future',                '2026-11-27 10:00:00', '2026-11-27 11:00:00', null, null],
];
foreach ($rows as [$title, $startAt, $endAt, $completedAt, $deletedAt]) {
    $insert->execute(['title' => $title, 'start_at' => $startAt, 'end_at' => $endAt, 'completed_at' => $completedAt, 'deleted_at' => $deletedAt]);
}

$now = new DateTimeImmutable('2026-11-26 12:00:00', new DateTimeZone('Asia/Tokyo'));
$titlesOf = fn(array $schedules): array => array_column($schedules, 'title');

$failures = 0;
function check(string $label, mixed $actual, mixed $expected): void
{
    global $failures;
    if ($actual === $expected) {
        echo "OK  {$label}\n";
        return;
    }
    $failures++;
    echo "NG  {$label}\n    expected: " . var_export($expected, true) . "\n    actual:   " . var_export($actual, true) . "\n";
}

check('完了通知（1日より前）', $titlesOf(fetchRecentlyEndedSchedules($connection, $now)), ['ended_24h_minus_1s', 'ended_2h_ago']);
check('期限超過（1日〜3日より前）', $titlesOf(fetchOverdueSchedules($connection, $now)), ['ended_3d_minus_1s', 'ended_2d_ago', 'ended_exactly_1d']);
check('長く放置（3日以上、終わった順）', $titlesOf(fetchNeglectedSchedules($connection, $now)), ['ended_10d_ago', 'ended_exactly_3d']);

// 1秒進めると、3日より1秒短かった予定も長く放置に移る
$oneSecondLater = $now->modify('+1 second');
check('1秒後の長く放置', $titlesOf(fetchNeglectedSchedules($connection, $oneSecondLater)), ['ended_10d_ago', 'ended_exactly_3d', 'ended_3d_minus_1s']);
check('1秒後の期限超過', $titlesOf(fetchOverdueSchedules($connection, $oneSecondLater)), ['ended_2d_ago', 'ended_exactly_1d', 'ended_24h_minus_1s']);

// 3つの一覧に、同じ予定が2回出ない
$all = array_merge(
    $titlesOf(fetchRecentlyEndedSchedules($connection, $now)),
    $titlesOf(fetchOverdueSchedules($connection, $now)),
    $titlesOf(fetchNeglectedSchedules($connection, $now))
);
check('同じ予定が2か所に出ない', count($all), count(array_unique($all)));

check('終了から10日（端数は切り捨て）', countElapsedDays('2026-11-16 11:00:00', $now), 10);
check('ちょうど3日', countElapsedDays('2026-11-23 12:00:00', $now), 3);
check('3日より1秒短いと2日', countElapsedDays('2026-11-23 12:00:01', $now), 2);
check('これからの日時は0日', countElapsedDays('2026-11-27 11:00:00', $now), 0);
check('形が違う日時は0日', countElapsedDays('2026-11-16', $now), 0);

echo $failures === 0 ? "\nすべてOK\n" : "\n{$failures}件 NG\n";
exit($failures === 0 ? 0 : 1);
