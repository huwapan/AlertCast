<?php
declare(strict_types=1);

// メモリ上のDBと決まった「今」で、006 で足した・変えた関数を確かめる
$projectRoot = dirname(__DIR__, 2);
require_once $projectRoot . '/src/Data.php';
require_once $projectRoot . '/src/view.php';
require_once $projectRoot . '/src/schedule-reminder.php';
require_once $projectRoot . '/src/schedule-repository.php';

$connection = new PDO('sqlite::memory:');
$connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$connection->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$connection->exec('PRAGMA foreign_keys = ON');
applyDatabaseMigrations($connection, $projectRoot);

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

// insertTimeBlockSchedule：普通の登録
$input = ['title' => '保存テスト', 'start_at' => '2026-12-10 10:00:00', 'end_at' => '2026-12-10 11:00:00', 'priority' => 2, 'allow_overlap' => 0];
$newId = insertTimeBlockSchedule($connection, $input, '2026-12-03 12:00:00');
$row = $connection->query("SELECT * FROM schedules WHERE id = {$newId}")->fetch();
check('保存した予定の中身', [$row['title'], $row['schedule_type'], $row['start_at'], $row['end_at'], (int) $row['priority']], ['保存テスト', 'time_block', '2026-12-10 10:00:00', '2026-12-10 11:00:00', 2]);
check('作成日時・更新日時に渡した日時が入る', [$row['created_at'], $row['updated_at']], ['2026-12-03 12:00:00', '2026-12-03 12:00:00']);
check('普通の登録では再登録元は NULL', $row['rescheduled_from_id'], null);

// insertTimeBlockSchedule：再登録
$rescheduledId = insertTimeBlockSchedule($connection, $input, '2026-12-03 12:00:00', $newId);
check('再登録では再登録元の ID が入る', (int) $connection->query("SELECT rescheduled_from_id FROM schedules WHERE id = {$rescheduledId}")->fetchColumn(), $newId);

// describeScheduleState
check('状態：未完了', describeScheduleState(['completed_at' => null, 'rescheduled_at' => null]), '未完了');
check('状態：完了', describeScheduleState(['completed_at' => '2026-12-01 10:00:00', 'rescheduled_at' => null]), '完了');
check('状態：再登録済み', describeScheduleState(['completed_at' => null, 'rescheduled_at' => '2026-12-01 10:00:00']), '再登録済み');

// 一覧から再登録済みが外れる・再登録できる予定の判定（今は 2026-12-03 12:00:00）
$connection->exec('DELETE FROM schedules');
$insert = $connection->prepare(
    "INSERT INTO schedules (title, schedule_type, start_at, end_at, priority, completed_at, deleted_at, rescheduled_at)
     VALUES (:title, 'time_block', :start_at, :end_at, 1, :completed_at, :deleted_at, :rescheduled_at)"
);
$rows = [
    // タイトル, 開始, 終了, 完了, 削除, 再登録
    'overdue' => ['overdue', '2026-12-01 10:00:00', '2026-12-01 11:00:00', null, null, null],
    'overdue_rescheduled' => ['overdue_rescheduled', '2026-12-01 10:00:00', '2026-12-01 11:00:00', null, null, '2026-12-02 09:00:00'],
    'neglected' => ['neglected', '2026-11-25 10:00:00', '2026-11-25 11:00:00', null, null, null],
    'neglected_rescheduled' => ['neglected_rescheduled', '2026-11-25 10:00:00', '2026-11-25 11:00:00', null, null, '2026-11-30 09:00:00'],
    'recent' => ['recent', '2026-12-03 09:00:00', '2026-12-03 10:00:00', null, null, null],
    'future' => ['future', '2026-12-05 09:00:00', '2026-12-05 10:00:00', null, null, null],
    'overdue_completed' => ['overdue_completed', '2026-12-01 10:00:00', '2026-12-01 11:00:00', '2026-12-01 11:30:00', null, null],
    'overdue_deleted' => ['overdue_deleted', '2026-12-01 10:00:00', '2026-12-01 11:00:00', null, '2026-12-02 08:00:00', null],
    'exactly_1d' => ['exactly_1d', '2026-12-02 11:00:00', '2026-12-02 12:00:00', null, null, null],
    'just_under_1d' => ['just_under_1d', '2026-12-02 11:00:00', '2026-12-02 12:00:01', null, null, null],
];
$ids = [];
foreach ($rows as $key => [$title, $startAt, $endAt, $completedAt, $deletedAt, $rescheduledAt]) {
    $insert->execute(['title' => $title, 'start_at' => $startAt, 'end_at' => $endAt, 'completed_at' => $completedAt, 'deleted_at' => $deletedAt, 'rescheduled_at' => $rescheduledAt]);
    $ids[$key] = (int) $connection->lastInsertId();
}
$now = new DateTimeImmutable('2026-12-03 12:00:00', new DateTimeZone('Asia/Tokyo'));
$titlesOf = fn(array $schedules): array => array_column($schedules, 'title');

check('期限超過から再登録済みが外れる', $titlesOf(fetchOverdueSchedules($connection, $now)), ['overdue', 'exactly_1d']);
check('長く放置から再登録済みが外れる', $titlesOf(fetchNeglectedSchedules($connection, $now)), ['neglected']);
check('完了通知は今まで通り', $titlesOf(fetchRecentlyEndedSchedules($connection, $now)), ['just_under_1d', 'recent']);

$titleOfById = fn(string $key): string => (fetchOverdueScheduleById($connection, $ids[$key], $now) ?: ['title' => 'なし'])['title'];
check('再登録できる：期限超過', $titleOfById('overdue'), 'overdue');
check('再登録できる：長く放置', $titleOfById('neglected'), 'neglected');
check('再登録できる：ちょうど1日', $titleOfById('exactly_1d'), 'exactly_1d');
check('再登録できない：1日より1秒短い', $titleOfById('just_under_1d'), 'なし');
check('再登録できない：終わったばかり', $titleOfById('recent'), 'なし');
check('再登録できない：これからの予定', $titleOfById('future'), 'なし');
check('再登録できない：完了済み', $titleOfById('overdue_completed'), 'なし');
check('再登録できない：削除済み', $titleOfById('overdue_deleted'), 'なし');
check('再登録できない：再登録済み', $titleOfById('overdue_rescheduled'), 'なし');
check('再登録できない：存在しない ID', fetchOverdueScheduleById($connection, 99999999, $now), false);
check('再登録できる予定は優先度も返す', (int) fetchOverdueScheduleById($connection, $ids['overdue'], $now)['priority'], 1);

echo $failures === 0 ? "\nすべてOK\n" : "\n{$failures}件 NG\n";
exit($failures === 0 ? 0 : 1);
