<?php
declare(strict_types=1);

// 本物のDBにテスト用の予定だけを追加して、破棄・再登録の流れを確かめる
// 最後に、テストで追加した予定（再登録で増えた予定も含む）だけを消す
// 使い方：サーバー（php -S 127.0.0.1:8000 -t public）を動かしてから、php tests/scripts/test-reschedule-http.php
// 引数に「004 を当てる前の DB の写し」を渡したときだけ、マイグレーション 004 で今ある予定が変わっていないかも比べる（004 を当てた直後だけ意味がある、一度きりの確認）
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

function rowContaining(string $html, string $text): string
{
    return preg_match('#<tr>((?:(?!</tr>).)*' . preg_quote($text, '#') . '(?:(?!</tr>).)*)</tr>#us', $html, $matches) === 1 ? $matches[1] : '';
}

// 最初にサーバー経由でホームを開き、本物のDBにマイグレーション 004 を入れる
request($baseUrl . 'index.php');
$connection = getDatabaseConnection();

// マイグレーション 004 が本物のDBに入り、今ある予定が変わっていないことを、バックアップと比べる（写しを渡したときだけ）
if ($backupPath === null || !is_file($backupPath)) {
    echo "（004 を当てる前の DB の写しが渡されていないので、今ある予定の比べっこは飛ばす）\n";
} else {
    $backup = new PDO('sqlite:' . $backupPath);
    $backup->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $backupRows = $backup->query('SELECT * FROM schedules ORDER BY id')->fetchAll();
    $backup = null;
    $realRows = $connection->query('SELECT * FROM schedules ORDER BY id')->fetchAll();
    $migrationOk = count($backupRows) === count($realRows);
    foreach ($backupRows as $index => $row) {
        $realRow = $realRows[$index] ?? [];
        // ?? は値が NULL のときも置きかえてしまうので、列があるかは array_key_exists で確かめる
        if (!array_key_exists('rescheduled_at', $realRow) || $realRow['rescheduled_at'] !== null
            || !array_key_exists('rescheduled_from_id', $realRow) || $realRow['rescheduled_from_id'] !== null) {
            $migrationOk = false;
        }
        unset($realRow['rescheduled_at'], $realRow['rescheduled_from_id']);
        if ($realRow !== $row) {
            $migrationOk = false;
        }
    }
    check('本物のDBに 004 が入り、今ある予定（' . count($backupRows) . '件）は変わっていない', $migrationOk);
}

$beforeCount = (int) $connection->query('SELECT COUNT(*) FROM schedules')->fetchColumn();
$now = new DateTimeImmutable('now', new DateTimeZone('Asia/Tokyo'));
$format = fn(DateTimeImmutable $dateTime): string => $dateTime->format('Y-m-d H:i:s');
$insert = $connection->prepare(
    "INSERT INTO schedules (title, schedule_type, start_at, end_at, priority, completed_at, deleted_at)
     VALUES (:title, 'time_block', :start_at, :end_at, :priority, :completed_at, :deleted_at)"
);
$testRows = [
    'overdue' => ['再登録テスト<b>期限超過</b>', $now->modify('-2 days -1 hour'), $now->modify('-2 days'), 3, null, null],
    'neglected' => ['再登録テスト放置', $now->modify('-5 days -1 hour'), $now->modify('-5 days'), 1, null, null],
    'recent' => ['再登録テスト終わったばかり', $now->modify('-3 hours'), $now->modify('-2 hours'), 1, null, null],
    'completed' => ['再登録テスト完了済み', $now->modify('-2 days -1 hour'), $now->modify('-2 days'), 1, $format($now), null],
    'deleted' => ['再登録テスト削除済み', $now->modify('-2 days -1 hour'), $now->modify('-2 days'), 1, null, $format($now)],
];
$testIds = [];
foreach ($testRows as $key => [$title, $startAt, $endAt, $priority, $completedAt, $deletedAt]) {
    $insert->execute(['title' => $title, 'start_at' => $format($startAt), 'end_at' => $format($endAt), 'priority' => $priority, 'completed_at' => $completedAt, 'deleted_at' => $deletedAt]);
    $testIds[$key] = (int) $connection->lastInsertId();
}
$rowOf = function (int $id) use ($connection): array|false {
    $statement = $connection->prepare('SELECT * FROM schedules WHERE id = :id');
    $statement->execute(['id' => $id]);
    return $statement->fetch();
};
$childrenOf = function (int $id) use ($connection): array {
    $statement = $connection->prepare('SELECT * FROM schedules WHERE rescheduled_from_id = :id');
    $statement->execute(['id' => $id]);
    return $statement->fetchAll();
};

$tomorrow = $now->modify('+1 day');
$validInput = [
    'title' => '再登録テスト再登録後',
    'start_at' => $tomorrow->format('Y-m-d') . 'T10:00',
    'end_at' => $tomorrow->format('Y-m-d') . 'T11:00',
    'priority' => '4',
];

try {
    // ホームの一覧にリンクが出る
    [, , $html] = request($baseUrl . 'index.php');
    $overdue = sectionOf($html, 'overdue-schedules-heading');
    $neglected = sectionOf($html, 'neglected-schedules-heading');
    check('期限超過に「再登録する」リンク', str_contains($overdue, 'href="reschedule-schedule-form.php?id=' . $testIds['overdue'] . '"'));
    check('期限超過に「削除する」リンク', str_contains($overdue, 'href="delete-schedule-form.php?id=' . $testIds['overdue'] . '"'));
    check('長く放置に「再登録する」リンク', str_contains($neglected, 'href="reschedule-schedule-form.php?id=' . $testIds['neglected'] . '"'));
    check('長く放置に「削除する」リンク', str_contains($neglected, 'href="delete-schedule-form.php?id=' . $testIds['neglected'] . '"'));
    check('「この予定を変更する」リンクはなくなった', !str_contains($html, 'この予定を変更する'));

    // 再登録フォーム
    [$status, , $html] = request($baseUrl . 'reschedule-schedule-form.php?id=' . $testIds['overdue']);
    check('再登録フォームが 200 で表示される', str_contains($status, '200'));
    check('元の予定が表示される（タイトルはエスケープされる）', str_contains(sectionOf($html, 'original-schedule-heading'), '再登録テスト&lt;b&gt;期限超過&lt;/b&gt;'));
    check('タイトルが最初から入っている', str_contains($html, 'name="title" type="text" value="再登録テスト&lt;b&gt;期限超過&lt;/b&gt;"'));
    check('優先度が最初から入っている', preg_match('#id="priority"[^>]*value="3"#', $html) === 1);
    check('新しい日時は空', preg_match('#id="start_at"[^>]*value=#', $html) === 0 && preg_match('#id="end_at"[^>]*value=#', $html) === 0);
    check('元の予定の ID が hidden で入っている', str_contains($html, 'name="id" value="' . $testIds['overdue'] . '"'));
    check('フォームの id=abc は 422', str_contains(request($baseUrl . 'reschedule-schedule-form.php?id=abc')[0], '422'));
    check('フォームの id なしは 422', str_contains(request($baseUrl . 'reschedule-schedule-form.php')[0], '422'));
    check('フォーム：終わったばかりの予定は 404', str_contains(request($baseUrl . 'reschedule-schedule-form.php?id=' . $testIds['recent'])[0], '404'));
    check('フォーム：完了済みは 404', str_contains(request($baseUrl . 'reschedule-schedule-form.php?id=' . $testIds['completed'])[0], '404'));
    check('フォーム：削除済みは 404', str_contains(request($baseUrl . 'reschedule-schedule-form.php?id=' . $testIds['deleted'])[0], '404'));
    check('フォーム：存在しない予定は 404', str_contains(request($baseUrl . 'reschedule-schedule-form.php?id=99999999')[0], '404'));

    // 再登録の異常系（新しい予定は登録されない）
    [$status, $headers] = request($baseUrl . 'reschedule-schedule.php');
    check('GET は 405（Allow: POST）', str_contains($status, '405') && headerValue($headers, 'Allow') === 'POST');
    check('id=abc は 422', str_contains(request($baseUrl . 'reschedule-schedule.php', ['id' => 'abc'] + $validInput)[0], '422'));
    [$status, , $html] = request($baseUrl . 'reschedule-schedule.php', ['id' => (string) $testIds['overdue'], 'title' => ' '] + $validInput);
    check('タイトルが空は 422', str_contains($status, '422') && str_contains($html, 'タイトルを入力してください。'));
    check('入力エラーの画面から再登録フォームに戻れる', str_contains($html, 'href="reschedule-schedule-form.php?id=' . $testIds['overdue'] . '"'));
    $yesterday = $now->modify('-1 day')->format('Y-m-d');
    [$status, , $html] = request($baseUrl . 'reschedule-schedule.php', ['id' => (string) $testIds['overdue'], 'start_at' => $yesterday . 'T10:00', 'end_at' => $yesterday . 'T11:00'] + $validInput);
    check('終了日時が過去は 422', str_contains($status, '422') && str_contains($html, '終了日時は、今より後にしてください。'));
    check('終了が開始より前は 422', str_contains(request($baseUrl . 'reschedule-schedule.php', ['id' => (string) $testIds['overdue'], 'end_at' => $tomorrow->format('Y-m-d') . 'T09:00'] + $validInput)[0], '422'));
    foreach (['recent' => '終わったばかり', 'completed' => '完了済み', 'deleted' => '削除済み'] as $key => $label) {
        check("{$label}の予定は 404", str_contains(request($baseUrl . 'reschedule-schedule.php', ['id' => (string) $testIds[$key]] + $validInput)[0], '404'));
    }
    $noChildren = true;
    foreach ($testIds as $testId) {
        if ($childrenOf($testId) !== []) {
            $noChildren = false;
        }
    }
    check('エラーのときは新しい予定が登録されない', $noChildren);
    check('エラーのときは元の予定に印が付かない', $rowOf($testIds['overdue'])['rescheduled_at'] === null);

    // 再登録する（期限超過）
    [$status, $headers] = request($baseUrl . 'reschedule-schedule.php', ['id' => (string) $testIds['overdue']] + $validInput);
    check('再登録すると 303 で index.php?rescheduled=1 に戻る', str_contains($status, '303') && headerValue($headers, 'Location') === 'index.php?rescheduled=1');
    $children = $childrenOf($testIds['overdue']);
    check('新しい予定が1件登録される', count($children) === 1);
    $child = $children[0] ?? [];
    check('新しい予定の中身', ($child['title'] ?? '') === '再登録テスト再登録後' && ($child['start_at'] ?? '') === $tomorrow->format('Y-m-d') . ' 10:00:00' && ($child['end_at'] ?? '') === $tomorrow->format('Y-m-d') . ' 11:00:00' && (int) ($child['priority'] ?? 0) === 4);
    check('新しい予定の作成日時は日本時間の今', ($child['created_at'] ?? '') >= $format($now->modify('-5 seconds')) && ($child['created_at'] ?? '') <= $format($now->modify('+1 minute')));
    $original = $rowOf($testIds['overdue']);
    check('元の予定に「再登録済み」の印が付く', $original['rescheduled_at'] !== null && $original['updated_at'] === $original['rescheduled_at']);
    check('元の予定は完了・削除にはならない', $original['completed_at'] === null && $original['deleted_at'] === null);
    [, , $html] = request($baseUrl . 'index.php?rescheduled=1');
    check('「予定を再登録しました。」と表示される', str_contains($html, '予定を再登録しました。'));
    check('元の予定はホームの期限超過から消える', !str_contains(sectionOf($html, 'overdue-schedules-heading'), '再登録テスト&lt;b&gt;'));
    check('同じ予定をもう一度再登録すると 404', str_contains(request($baseUrl . 'reschedule-schedule.php', ['id' => (string) $testIds['overdue']] + $validInput)[0], '404'));
    check('もう一度再登録しても、新しい予定は増えない', count($childrenOf($testIds['overdue'])) === 1);

    // 再登録する（長く放置）
    [$status] = request($baseUrl . 'reschedule-schedule.php', ['id' => (string) $testIds['neglected'], 'title' => '再登録テスト放置の再登録後'] + $validInput);
    check('長く放置の予定も再登録できる', str_contains($status, '303') && count($childrenOf($testIds['neglected'])) === 1);
    [, , $html] = request($baseUrl . 'index.php');
    check('長く放置の予定はホームから消える', !str_contains(sectionOf($html, 'neglected-schedules-heading'), '再登録テスト放置</'));

    // 予定一覧で、再登録したことが分かる
    [, , $html] = request($baseUrl . 'show-table.php');
    check('予定一覧：元の予定は「再登録済み」', str_contains(rowContaining($html, '再登録テスト&lt;b&gt;期限超過'), '<td>再登録済み</td>'));
    check('予定一覧：新しい予定に再登録元の日時が出る', str_contains(rowContaining($html, '再登録テスト再登録後'), escapeTestHtml($testRows['overdue'][1]->format('Y-m-d H:i:s')) . ' 〜 ' . $testRows['overdue'][2]->format('Y-m-d H:i:s') . ' の予定'));
    check('予定一覧：新しい予定は「未完了」', str_contains(rowContaining($html, '再登録テスト再登録後'), '<td>未完了</td>'));

    // 変更する予定の一覧でも「再登録済み」
    [, , $html] = request($baseUrl . 'update-schedule-form.php');
    check('変更の一覧：元の予定は「再登録済み」', str_contains(rowContaining($html, '再登録テスト&lt;b&gt;期限超過'), '<td>再登録済み</td>'));

    // 削除フォームを ?id= 付きで開くと、その予定が選ばれている
    [, , $html] = request($baseUrl . 'delete-schedule-form.php?id=' . $testIds['recent']);
    check('削除フォーム：?id の予定が選ばれている', preg_match('#value="' . $testIds['recent'] . '" required checked>#', $html) === 1);
    check('削除フォーム：選ばれているのは1つだけ', substr_count($html, ' checked>') === 1);
    [, , $html] = request($baseUrl . 'delete-schedule-form.php?id=abc');
    check('削除フォーム：id=abc ならどれも選ばれない', substr_count($html, ' checked>') === 0);
    [, , $html] = request($baseUrl . 'delete-schedule-form.php');
    check('削除フォーム：id なしならどれも選ばれない', substr_count($html, ' checked>') === 0);
} finally {
    // テストで追加した予定だけを消す（再登録で増えた予定を先に消す。元の予定を指しているため）
    $deleteChildren = $connection->prepare('DELETE FROM schedules WHERE rescheduled_from_id = :id');
    $delete = $connection->prepare('DELETE FROM schedules WHERE id = :id');
    foreach ($testIds as $testId) {
        $deleteChildren->execute(['id' => $testId]);
    }
    foreach ($testIds as $testId) {
        $delete->execute(['id' => $testId]);
    }
    $afterCount = (int) $connection->query('SELECT COUNT(*) FROM schedules')->fetchColumn();
    check('テスト予定を消して、予定の件数が元に戻る', $afterCount === $beforeCount);
}

function escapeTestHtml(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

echo $failures === 0 ? "\nすべてOK\n" : "\n{$failures}件 NG\n";
exit($failures === 0 ? 0 : 1);
