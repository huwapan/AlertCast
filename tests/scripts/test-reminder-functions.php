<?php
declare(strict_types=1);

// メモリ上のDBと決まった「今」で、schedule-reminder.php の関数を確かめる
$projectRoot = dirname(__DIR__, 2);
require_once $projectRoot . '/src/Data.php';
require_once $projectRoot . '/src/schedule-reminder.php';

$connection = new PDO('sqlite::memory:');
$connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$connection->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
applyDatabaseMigrations($connection, $projectRoot);

$insert = $connection->prepare(
    "INSERT INTO schedules (title, schedule_type, start_at, end_at, priority, completed_at, deleted_at)
     VALUES (:title, 'time_block', :start_at, :end_at, :priority, :completed_at, :deleted_at)"
);
$rows = [
    // タイトル, 開始, 終了, 優先度, 完了日時, 削除日時
    ['today_ended',        '2026-11-26 10:00:00', '2026-11-26 11:00:00', 1, null, null],
    ['today_future',       '2026-11-26 13:00:00', '2026-11-26 14:00:00', 2, null, null],
    ['from_yesterday',     '2026-11-25 23:00:00', '2026-11-26 01:00:00', 1, null, null],
    ['to_tomorrow',        '2026-11-26 23:00:00', '2026-11-27 01:00:00', 1, null, null],
    ['ends_at_midnight',   '2026-11-25 22:00:00', '2026-11-26 00:00:00', 1, null, null],
    ['tomorrow',           '2026-11-27 00:00:00', '2026-11-27 01:00:00', 1, null, null],
    ['today_completed',    '2026-11-26 08:00:00', '2026-11-26 09:00:00', 1, '2026-11-26 09:10:00', null],
    ['today_deleted',      '2026-11-26 15:00:00', '2026-11-26 16:00:00', 1, null, '2026-11-26 09:00:00'],
    ['ended_25h_ago',      '2026-11-25 10:00:00', '2026-11-25 11:00:00', 1, null, null],
    ['ended_exactly_24h',  '2026-11-25 11:00:00', '2026-11-25 12:00:00', 1, null, null],
    ['ended_24h_minus_1s', '2026-11-25 11:00:00', '2026-11-25 12:00:01', 1, null, null],
    ['overdue_completed',  '2026-11-20 10:00:00', '2026-11-20 11:00:00', 1, '2026-11-21 09:00:00', null],
    ['overdue_deleted',    '2026-11-20 10:00:00', '2026-11-20 11:00:00', 1, null, '2026-11-21 09:00:00'],
    ['same_start_low',     '2026-11-26 18:00:00', '2026-11-26 19:00:00', 1, null, null],
    ['same_start_high',    '2026-11-26 18:00:00', '2026-11-26 19:00:00', 5, null, null],
];
foreach ($rows as [$title, $startAt, $endAt, $priority, $completedAt, $deletedAt]) {
    $insert->execute([
        'title' => $title, 'start_at' => $startAt, 'end_at' => $endAt, 'priority' => $priority,
        'completed_at' => $completedAt, 'deleted_at' => $deletedAt,
    ]);
}

$now = new DateTimeImmutable('2026-11-26 12:00:00', new DateTimeZone('Asia/Tokyo'));
$titlesOf = fn(array $schedules): array => array_column($schedules, 'title');

$failures = 0;
function check(string $label, array $actual, array $expected): void
{
    global $failures;
    if ($actual === $expected) {
        echo "OK  {$label}\n";
        return;
    }
    $failures++;
    echo "NG  {$label}\n    expected: " . implode(', ', $expected) . "\n    actual:   " . implode(', ', $actual) . "\n";
}

check('今日の予定（開始順、同じ開始なら優先度の高い順）', $titlesOf(fetchTodaySchedules($connection, $now)), [
    'from_yesterday', 'today_completed', 'today_ended', 'today_future', 'same_start_high', 'same_start_low', 'to_tomorrow',
]);
check('完了通知（終わってから1日以内、終わった順）', $titlesOf(fetchRecentlyEndedSchedules($connection, $now)), [
    'ended_24h_minus_1s', 'ends_at_midnight', 'from_yesterday', 'today_ended',
]);
check('期限超過（終わってから1日以上、終わった順）', $titlesOf(fetchOverdueSchedules($connection, $now)), [
    'ended_25h_ago', 'ended_exactly_24h',
]);

// 1秒進めると、24時間より1秒短かった予定も期限超過に移る
$oneSecondLater = $now->modify('+1 second');
check('1秒後の期限超過', $titlesOf(fetchOverdueSchedules($connection, $oneSecondLater)), [
    'ended_25h_ago', 'ended_exactly_24h', 'ended_24h_minus_1s',
]);

// 今日の予定は、今日の完了済みの予定の completed_at も返す
$todayCompleted = array_values(array_filter(
    fetchTodaySchedules($connection, $now),
    fn(array $schedule): bool => $schedule['title'] === 'today_completed'
));
check('今日の完了済み予定の completed_at', [$todayCompleted[0]['completed_at'] ?? 'なし'], ['2026-11-26 09:10:00']);

echo $failures === 0 ? "\nすべてOK\n" : "\n{$failures}件 NG\n";
exit($failures === 0 ? 0 : 1);
