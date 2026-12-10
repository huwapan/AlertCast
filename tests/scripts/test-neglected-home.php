<?php
declare(strict_types=1);

// 本物のDBにテスト用の予定だけを追加して、ホームの「長く放置されている予定」と登録の作成日時を確かめる
// 最後に、テストで追加した予定だけを消す
// 使い方：サーバー（php -S 127.0.0.1:8000 -t public）を動かしてから、php tests/scripts/test-neglected-home.php
// 引数に「003 を当てる前の DB の写し」を渡したときだけ、マイグレーション 003 が本物のDBに正しく入ったかも比べる（003 を当てた直後だけ意味がある、一度きりの確認）
$projectRoot = dirname(__DIR__, 2);
$backupPath = $argv[1] ?? null;
require_once $projectRoot . '/src/Data.php';
$baseUrl = 'http://127.0.0.1:8000/';

$failures = 0;
function check(string $label, bool $condition): void
{
    global $failures;
    echo ($condition ? 'OK  ' : 'NG  ') . $label . "\n";
    if (!$condition) {
        $failures++;
    }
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

function headerValue(array $headers, string $name): string
{
    foreach ($headers as $header) {
        if (stripos($header, $name . ':') === 0) {
            return trim(substr($header, strlen($name) + 1));
        }
    }
    return '';
}

function sectionOf(string $html, string $headingId): string
{
    $start = strpos($html, 'id="' . $headingId . '"');
    if ($start === false) {
        return '';
    }
    $end = strpos($html, '</section>', $start);
    return substr($html, $start, $end === false ? null : $end - $start);
}

// 最初にサーバー経由でホームを開き、本物のDBにマイグレーション 003 を入れる
request($baseUrl . 'index.php');

$connection = getDatabaseConnection();
$beforeCount = (int) $connection->query('SELECT COUNT(*) FROM schedules')->fetchColumn();

// マイグレーション 003 が本物のDBに正しく入ったかを、バックアップと比べる（写しを渡したときだけ）
if ($backupPath === null || !is_file($backupPath)) {
    echo "（003 を当てる前の DB の写しが渡されていないので、作成日時の比べっこは飛ばす）\n";
} else {
    $backup = new PDO('sqlite:' . $backupPath);
    $backup->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $backupRows = $backup->query('SELECT id, created_at, updated_at FROM schedules ORDER BY id')->fetchAll(PDO::FETCH_UNIQUE);
    $backup = null;
    $realRows = $connection->query('SELECT id, created_at, updated_at FROM schedules ORDER BY id')->fetchAll(PDO::FETCH_UNIQUE);
    $plus9 = fn(string $value): string => (new DateTimeImmutable($value))->modify('+9 hours')->format('Y-m-d H:i:s');
    $migrationOk = array_keys($backupRows) === array_keys($realRows);
    foreach ($backupRows as $id => $row) {
        $expectedUpdatedAt = $row['updated_at'] === $row['created_at'] ? $plus9($row['updated_at']) : $row['updated_at'];
        if (($realRows[$id]['created_at'] ?? null) !== $plus9($row['created_at']) || ($realRows[$id]['updated_at'] ?? null) !== $expectedUpdatedAt) {
            $migrationOk = false;
            echo "    id={$id} がバックアップと合わない\n";
        }
    }
    check('本物のDBの作成日時が、バックアップより9時間後になっている（' . count($backupRows) . '件）', $migrationOk);
}
$applied = $connection->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
check('schema_migrations に 003 が記録されている', in_array('003_convert_created_at_to_japan_time.sql', $applied, true));

$now = new DateTimeImmutable('now', new DateTimeZone('Asia/Tokyo'));
$format = fn(DateTimeImmutable $dateTime): string => $dateTime->format('Y-m-d H:i:s');
$insert = $connection->prepare(
    "INSERT INTO schedules (title, schedule_type, start_at, end_at, priority, completed_at, deleted_at)
     VALUES (:title, 'time_block', :start_at, :end_at, 1, :completed_at, :deleted_at)"
);
$testRows = [
    'overdue' => ['放置テスト期限超過', $now->modify('-2 days -1 hour'), $now->modify('-2 days'), null, null],
    'neglected' => ['放置テスト<b>放置</b>', $now->modify('-5 days -1 hour'), $now->modify('-5 days -10 minutes'), null, null],
    'completed' => ['放置テスト完了済み', $now->modify('-5 days -1 hour'), $now->modify('-5 days'), $format($now), null],
    'deleted' => ['放置テスト削除済み', $now->modify('-5 days -1 hour'), $now->modify('-5 days'), null, $format($now)],
];
$testIds = [];
foreach ($testRows as $key => [$title, $startAt, $endAt, $completedAt, $deletedAt]) {
    $insert->execute(['title' => $title, 'start_at' => $format($startAt), 'end_at' => $format($endAt), 'completed_at' => $completedAt, 'deleted_at' => $deletedAt]);
    $testIds[$key] = (int) $connection->lastInsertId();
}

$registeredId = null;
try {
    [$status, , $html] = request($baseUrl . 'index.php');
    check('ホームが 200 で表示される', str_contains($status, '200'));
    $overdue = sectionOf($html, 'overdue-schedules-heading');
    $neglected = sectionOf($html, 'neglected-schedules-heading');

    check('期限超過に、2日前に終わった予定が出る', str_contains($overdue, '放置テスト期限超過'));
    check('期限超過に、5日前に終わった予定は出ない', !str_contains($overdue, '放置テスト&lt;b&gt;'));
    check('長く放置に、5日前に終わった予定が出る（タイトルはエスケープされる）', str_contains($neglected, '放置テスト&lt;b&gt;放置&lt;/b&gt;'));
    check('長く放置に、2日前に終わった予定は出ない', !str_contains($neglected, '放置テスト期限超過'));
    check('長く放置に「終了から5日」と出る', str_contains($neglected, '終了から5日'));
    check('長く放置の説明に「3日以上」と出る', str_contains($neglected, '終わってから3日以上たっても'));
    check('長く放置に完了ボタンがある', str_contains($neglected, 'name="id" value="' . $testIds['neglected'] . '"'));
    //006（破棄・再登録）から、「この予定を変更する」は「再登録する」に変わり、削除フォームへのリンクにも ?id=番号 が付いた
    check('長く放置に、この予定の再登録フォームへのリンクがある', str_contains($neglected, 'href="reschedule-schedule-form.php?id=' . $testIds['neglected'] . '"'));
    check('長く放置に、この予定が選ばれた削除フォームへのリンクがある', str_contains($neglected, 'href="delete-schedule-form.php?id=' . $testIds['neglected'] . '"'));
    check('完了済みの予定はどこにも出ない', !str_contains($html, '放置テスト完了済み'));
    check('削除済みの予定はどこにも出ない', !str_contains($html, '放置テスト削除済み'));

    // リンク先の再登録フォームが開ける
    [$status, , $html] = request($baseUrl . 'reschedule-schedule-form.php?id=' . $testIds['neglected']);
    check('リンク先の再登録フォームに、この予定が入っている', str_contains($status, '200') && str_contains($html, 'value="放置テスト&lt;b&gt;放置&lt;/b&gt;"'));

    // 長く放置されている予定を完了にする
    [$status, $headers] = request($baseUrl . 'complete-schedule.php', ['id' => (string) $testIds['neglected']]);
    check('完了を押すと 303 で index.php?completed=1 に戻る', str_contains($status, '303') && headerValue($headers, 'Location') === 'index.php?completed=1');
    [, , $html] = request($baseUrl . 'index.php?completed=1');
    check('完了にした予定はホームから消える', !str_contains($html, '放置テスト&lt;b&gt;'));

    // 登録した予定の作成日時が日本時間になる
    $beforeRegister = new DateTimeImmutable('now', new DateTimeZone('Asia/Tokyo'));
    [$status] = request($baseUrl . 'register-schedule.php', ['title' => '放置テスト登録確認', 'start_at' => '2026-11-29T10:00', 'end_at' => '2026-11-29T11:00', 'priority' => '1']);
    $afterRegister = new DateTimeImmutable('now', new DateTimeZone('Asia/Tokyo'));
    $statement = $connection->prepare("SELECT id, created_at, updated_at FROM schedules WHERE title = '放置テスト登録確認'");
    $statement->execute();
    $registered = $statement->fetch();
    $registeredId = $registered === false ? null : (int) $registered['id'];
    check('登録できる', str_contains($status, '303') && $registered !== false);
    $createdAt = $registered === false ? '' : $registered['created_at'];
    check(
        '登録した予定の created_at が日本時間（' . $createdAt . '）',
        $createdAt >= $format($beforeRegister->modify('-1 second')) && $createdAt <= $format($afterRegister->modify('+1 second'))
    );
    check('登録した予定の updated_at は created_at と同じ', $registered !== false && $registered['updated_at'] === $registered['created_at']);
} finally {
    $delete = $connection->prepare('DELETE FROM schedules WHERE id = :id');
    foreach (array_merge(array_values($testIds), $registeredId === null ? [] : [$registeredId]) as $testId) {
        $delete->execute(['id' => $testId]);
    }
    $afterCount = (int) $connection->query('SELECT COUNT(*) FROM schedules')->fetchColumn();
    check('テスト予定を消して、予定の件数が元に戻る', $afterCount === $beforeCount);
}

echo $failures === 0 ? "\nすべてOK\n" : "\n{$failures}件 NG\n";
exit($failures === 0 ? 0 : 1);
