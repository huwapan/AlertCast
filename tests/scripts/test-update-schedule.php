<?php
declare(strict_types=1);

// 本物のDBにテスト用の予定だけを追加して、予定の変更と登録を確かめる
// 最後に、テストで追加した予定だけを消す
$projectRoot = dirname(__DIR__, 2);
require_once $projectRoot . '/src/Data.php';
$baseUrl = 'http://127.0.0.1:8000/';

$connection = getDatabaseConnection();
$beforeCount = (int) $connection->query('SELECT COUNT(*) FROM schedules')->fetchColumn();

$insert = $connection->prepare(
    "INSERT INTO schedules (title, schedule_type, start_at, end_at, priority, completed_at, deleted_at, updated_at)
     VALUES (:title, 'time_block', :start_at, :end_at, :priority, :completed_at, :deleted_at, '2000-01-01 00:00:00')"
);
$testRows = [
    'active' => ['変更テスト<b>未完了</b>', '2026-11-27 10:00:00', '2026-11-27 11:00:00', 2, null, null],
    'completed' => ['変更テスト完了済み', '2026-11-25 10:00:00', '2026-11-25 11:00:00', 1, '2026-11-25 11:05:00', null],
    'deleted' => ['変更テスト削除済み', '2026-11-25 10:00:00', '2026-11-25 11:00:00', 1, null, '2026-11-25 12:00:00'],
];
$testIds = [];
foreach ($testRows as $key => [$title, $startAt, $endAt, $priority, $completedAt, $deletedAt]) {
    $insert->execute([
        'title' => $title, 'start_at' => $startAt, 'end_at' => $endAt, 'priority' => $priority,
        'completed_at' => $completedAt, 'deleted_at' => $deletedAt,
    ]);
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

// HTTPリクエストを送って、[ステータス行, ヘッダーの配列, 本文] を返す（リダイレクトはたどらない）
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

// 表の中から、指定した文字を含む行（<tr>〜</tr>）を取り出す
function rowContaining(string $html, string $text): string
{
    return preg_match('#<tr>((?:(?!</tr>).)*' . preg_quote($text, '#') . '(?:(?!</tr>).)*)</tr>#us', $html, $matches) === 1 ? $matches[1] : '';
}

$rowOf = function (int $id) use ($connection): array {
    $statement = $connection->prepare('SELECT title, start_at, end_at, priority, completed_at, deleted_at, updated_at FROM schedules WHERE id = :id');
    $statement->execute(['id' => $id]);
    return $statement->fetch();
};

$registeredId = null;
try {
    // 編集ページから変更フォームに移動できる
    [, , $html] = request($baseUrl . 'schedule-edit.html');
    check('編集ページに「予定の変更フォーム」のリンクがある', str_contains($html, '<a href="update-schedule-form.php">予定の変更フォーム</a>'));

    // 変更する予定を選ぶ一覧
    [$status, , $html] = request($baseUrl . 'update-schedule-form.php');
    check('一覧が 200 で表示される', str_contains($status, '200'));
    check('一覧に未完了のテスト予定が出る（タイトルはエスケープされる）', str_contains($html, '変更テスト&lt;b&gt;未完了&lt;/b&gt;'));
    check('一覧の完了済みの予定は「完了」と表示される', str_contains(rowContaining($html, '変更テスト完了済み'), '<td>完了</td>'));
    check('一覧に削除済みの予定は出ない', !str_contains($html, '変更テスト削除済み'));
    check('一覧のフォームは GET で同じページを開く', str_contains($html, '<form action="update-schedule-form.php" method="get">'));

    // 変更フォームに今の内容が入っている
    [$status, , $html] = request($baseUrl . 'update-schedule-form.php?id=' . $testIds['active']);
    check('変更フォームが 200 で表示される', str_contains($status, '200'));
    check('タイトルが入っている', str_contains($html, 'value="変更テスト&lt;b&gt;未完了&lt;/b&gt;"'));
    check('開始日時が入っている', str_contains($html, 'value="2026-11-27T10:00"'));
    check('終了日時が入っている', str_contains($html, 'value="2026-11-27T11:00"'));
    check('優先度が入っている', preg_match('#id="priority"[^>]*value="2"#', $html) === 1);
    check('予定の ID が hidden で入っている', str_contains($html, 'name="id" value="' . $testIds['active'] . '"'));

    // 変更フォームの異常系
    check('id=abc は 422', str_contains(request($baseUrl . 'update-schedule-form.php?id=abc')[0], '422'));
    check('id=0 は 422', str_contains(request($baseUrl . 'update-schedule-form.php?id=0')[0], '422'));
    check('削除済みの予定は 404', str_contains(request($baseUrl . 'update-schedule-form.php?id=' . $testIds['deleted'])[0], '404'));
    check('存在しない予定は 404', str_contains(request($baseUrl . 'update-schedule-form.php?id=99999999')[0], '404'));

    // 未完了の予定を変更する
    $newValues = ['id' => (string) $testIds['active'], 'title' => '変更テスト変更後', 'start_at' => '2026-11-28T09:00', 'end_at' => '2026-11-28T09:30', 'priority' => '3'];
    [$status, $headers] = request($baseUrl . 'update-schedule.php', $newValues);
    check('保存すると 303 で update-schedule-form.php?updated=1 に戻る', str_contains($status, '303') && headerValue($headers, 'Location') === 'update-schedule-form.php?updated=1');
    $row = $rowOf($testIds['active']);
    check('DB の内容が変わる', $row['title'] === '変更テスト変更後' && $row['start_at'] === '2026-11-28 09:00:00' && $row['end_at'] === '2026-11-28 09:30:00' && (int) $row['priority'] === 3);
    check('updated_at が変わる', $row['updated_at'] !== '2000-01-01 00:00:00');
    check('未完了のまま', $row['completed_at'] === null);
    [, , $html] = request($baseUrl . 'update-schedule-form.php?updated=1');
    check('「予定を変更しました。」と表示される', str_contains($html, '予定を変更しました。'));
    check('一覧に変更後のタイトルが出る', str_contains($html, '変更テスト変更後'));

    // 完了済みの予定を変更しても、完了の記録はそのまま
    [$status] = request($baseUrl . 'update-schedule.php', ['id' => (string) $testIds['completed'], 'title' => '変更テスト完了済み（直した）', 'start_at' => '2026-11-25T10:00', 'end_at' => '2026-11-25T11:30', 'priority' => '1']);
    $row = $rowOf($testIds['completed']);
    check('完了済みの予定も変更できる', str_contains($status, '303') && $row['title'] === '変更テスト完了済み（直した）' && $row['end_at'] === '2026-11-25 11:30:00');
    check('完了済みの予定の completed_at はそのまま', $row['completed_at'] === '2026-11-25 11:05:00');

    // 変更処理の異常系
    [$status, $headers] = request($baseUrl . 'update-schedule.php');
    check('GET は 405（Allow: POST）', str_contains($status, '405') && headerValue($headers, 'Allow') === 'POST');
    check('id=abc は 422', str_contains(request($baseUrl . 'update-schedule.php', ['id' => 'abc'] + $newValues)[0], '422'));
    [$status, , $html] = request($baseUrl . 'update-schedule.php', ['title' => '  '] + $newValues);
    check('タイトルが空は 422', str_contains($status, '422') && str_contains($html, 'タイトルを入力してください。'));
    check('入力エラーの画面から同じ予定の変更フォームに戻れる', str_contains($html, 'href="update-schedule-form.php?id=' . $testIds['active'] . '"'));
    check('終了が開始より前は 422', str_contains(request($baseUrl . 'update-schedule.php', ['end_at' => '2026-11-28T08:00'] + $newValues)[0], '422'));
    check('優先度が0は 422', str_contains(request($baseUrl . 'update-schedule.php', ['priority' => '0'] + $newValues)[0], '422'));
    check('入力エラーのときは DB が変わらない', $rowOf($testIds['active'])['title'] === '変更テスト変更後');
    check('削除済みの予定は 404', str_contains(request($baseUrl . 'update-schedule.php', ['id' => (string) $testIds['deleted']] + $newValues)[0], '404'));
    check('削除済みの予定は変わらない', $rowOf($testIds['deleted'])['title'] === '変更テスト削除済み');
    check('存在しない予定は 404', str_contains(request($baseUrl . 'update-schedule.php', ['id' => '99999999'] + $newValues)[0], '404'));

    // 登録が今まで通りにできる（入力チェックを切り出しても壊れていない）
    [$status, $headers] = request($baseUrl . 'register-schedule.php', ['title' => '変更テスト登録確認', 'start_at' => '2026-11-29T10:00', 'end_at' => '2026-11-29T11:00', 'priority' => '4']);
    check('登録すると 303 で schedule-edit.html?registered=1 に戻る', str_contains($status, '303') && headerValue($headers, 'Location') === 'schedule-edit.html?registered=1');
    $statement = $connection->prepare("SELECT id, start_at, end_at, priority FROM schedules WHERE title = '変更テスト登録確認'");
    $statement->execute();
    $registered = $statement->fetch();
    $registeredId = $registered === false ? null : (int) $registered['id'];
    check('登録した予定が DB に入る', $registered !== false && $registered['start_at'] === '2026-11-29 10:00:00' && $registered['end_at'] === '2026-11-29 11:00:00' && (int) $registered['priority'] === 4);
    [$status, , $html] = request($baseUrl . 'register-schedule.php', ['title' => '', 'start_at' => '2026-11-29T10:00', 'end_at' => '2026-11-29T11:00', 'priority' => '4']);
    check('登録でもタイトルが空は 422', str_contains($status, '422') && str_contains($html, 'タイトルを入力してください。'));
    check('登録の GET は 405', str_contains(request($baseUrl . 'register-schedule.php')[0], '405'));
} finally {
    // テストで追加した予定だけを消す
    $delete = $connection->prepare('DELETE FROM schedules WHERE id = :id');
    foreach (array_merge(array_values($testIds), $registeredId === null ? [] : [$registeredId]) as $testId) {
        $delete->execute(['id' => $testId]);
    }
    $afterCount = (int) $connection->query('SELECT COUNT(*) FROM schedules')->fetchColumn();
    check('テスト予定を消して、予定の件数が元に戻る', $afterCount === $beforeCount);
}

echo $failures === 0 ? "\nすべてOK\n" : "\n{$failures}件 NG\n";
exit($failures === 0 ? 0 : 1);
