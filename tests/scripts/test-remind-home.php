<?php
declare(strict_types=1);

// 本物のDBにテスト用の予定だけを追加して、ホーム画面の表示と完了ボタンを確かめる
// 最後に、テストで追加した予定だけを消す
$projectRoot = dirname(__DIR__, 2);
require_once $projectRoot . '/src/Data.php';
$baseUrl = 'http://127.0.0.1:8000/';

$connection = getDatabaseConnection();
$beforeCount = (int) $connection->query('SELECT COUNT(*) FROM schedules')->fetchColumn();

$now = new DateTimeImmutable('now', new DateTimeZone('Asia/Tokyo'));
$format = fn(DateTimeImmutable $dateTime): string => $dateTime->format('Y-m-d H:i:s');
$insert = $connection->prepare(
    "INSERT INTO schedules (title, schedule_type, start_at, end_at, priority, deleted_at)
     VALUES (:title, 'time_block', :start_at, :end_at, 1, :deleted_at)"
);
$testRows = [
    'today' => ['想起テスト<b>今日</b>', $now->modify('+1 minute'), $now->modify('+2 minutes'), null],
    'ended' => ['想起テスト完了通知', $now->modify('-3 hours'), $now->modify('-2 hours'), null],
    'overdue' => ['想起テスト期限超過', $now->modify('-30 hours'), $now->modify('-26 hours'), null],
    'deleted' => ['想起テスト削除済み', $now->modify('-30 hours'), $now->modify('-26 hours'), $format($now)],
];
$testIds = [];
foreach ($testRows as $key => [$title, $startAt, $endAt, $deletedAt]) {
    $insert->execute(['title' => $title, 'start_at' => $format($startAt), 'end_at' => $format($endAt), 'deleted_at' => $deletedAt]);
    $testIds[$key] = (int) $connection->lastInsertId();
}

$failures = 0;
function check(string $label, bool $condition): void
{
    global $failures;
    echo ($condition ? 'OK  ' : 'NG  ') . $label . "\n";
    if (!$condition) {
        $failures++;
    }
}

// ページの中から、見出しの id で指定した section だけを取り出す（なければ空文字）
function sectionOf(string $html, string $headingId): string
{
    $start = strpos($html, 'id="' . $headingId . '"');
    if ($start === false) {
        return '';
    }
    $end = strpos($html, '</section>', $start);
    return substr($html, $start, $end === false ? null : $end - $start);
}

function request(string $url, ?array $postData = null): array
{
    $options = ['http' => ['ignore_errors' => true, 'follow_location' => 0]];
    if ($postData !== null) {
        $options['http']['method'] = 'POST';
        $options['http']['header'] = 'Content-Type: application/x-www-form-urlencoded';
        $options['http']['content'] = http_build_query($postData);
    }
    $body = file_get_contents($url, false, stream_context_create($options));
    $headers = http_get_last_response_headers() ?? [];
    return [$headers[0] ?? '', $headers, (string) $body];
}

try {
    [$status, , $html] = request($baseUrl . 'index.php');
    check('ホームが 200 で表示される', str_contains($status, '200'));

    $today = sectionOf($html, 'today-schedules-heading');
    $ended = sectionOf($html, 'completion-notice-heading');
    $overdue = sectionOf($html, 'overdue-schedules-heading');

    check('今日の予定に、これからの予定が出る（タイトルはエスケープされる）', str_contains($today, '想起テスト&lt;b&gt;今日&lt;/b&gt;'));
    check('今日の予定に、今日終わった予定も出る', str_contains($today, '想起テスト完了通知'));
    check('今日の予定に、昨日終わった予定は出ない', !str_contains($today, '想起テスト期限超過'));
    check('完了通知に、2時間前に終わった予定が出る', str_contains($ended, '想起テスト完了通知'));
    check('完了通知に、26時間前に終わった予定は出ない', !str_contains($ended, '想起テスト期限超過'));
    check('完了通知に、これからの予定は出ない', !str_contains($ended, '想起テスト&lt;b&gt;'));
    check('期限超過に、26時間前に終わった予定が出る', str_contains($overdue, '想起テスト期限超過'));
    check('期限超過に、2時間前に終わった予定は出ない', !str_contains($overdue, '想起テスト完了通知'));
    check('削除済みの予定はどこにも出ない', !str_contains($html, '想起テスト削除済み'));
    check('期限超過の予定に完了ボタンがある', str_contains($overdue, 'value="' . $testIds['overdue'] . '"'));
    check('仮の文字「期限を超過した予定一覧」は残っていない', !str_contains($html, '<p>期限を超過した予定一覧</p>'));

    // 期限超過の予定を完了にする
    [$status, $headers] = request($baseUrl . 'complete-schedule.php', ['id' => (string) $testIds['overdue']]);
    $location = '';
    foreach ($headers as $header) {
        if (stripos($header, 'Location:') === 0) {
            $location = trim(substr($header, strlen('Location:')));
        }
    }
    check('完了を押すと 303 で index.php?completed=1 に戻る', str_contains($status, '303') && $location === 'index.php?completed=1');

    [, , $html] = request($baseUrl . 'index.php?completed=1');
    check('「予定を完了にしました。」と表示される', str_contains($html, '予定を完了にしました。'));
    check('完了にした予定はホームから消える', !str_contains($html, '想起テスト期限超過'));
    $completedAt = $connection->query('SELECT completed_at FROM schedules WHERE id = ' . $testIds['overdue'])->fetchColumn();
    check('DB の completed_at に日時が入る', is_string($completedAt) && $completedAt !== '');
} finally {
    // テストで追加した予定だけを消す
    $delete = $connection->prepare('DELETE FROM schedules WHERE id = :id');
    foreach ($testIds as $testId) {
        $delete->execute(['id' => $testId]);
    }
    $afterCount = (int) $connection->query('SELECT COUNT(*) FROM schedules')->fetchColumn();
    check('テスト予定を消して、予定の件数が元に戻る', $afterCount === $beforeCount);
}

echo $failures === 0 ? "\nすべてOK\n" : "\n{$failures}件 NG\n";
exit($failures === 0 ? 0 : 1);
