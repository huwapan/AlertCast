<?php
declare(strict_types=1);
// 「ほかの予定と重ねる」印を、画面（HTTP）を通して確かめる
// あわせて、3つのフォーム（登録・変更・再登録）の優先度の欄に、数字の向きが書いてあるかも確かめる（008）
// テスト用の予定だけを作って確かめ、最後にそれだけを消す
require dirname(__DIR__, 2) . '/src/Data.php';

const BASE = 'http://127.0.0.1:8000/';
$ok = true;
function check(bool $condition, string $label): void {
    global $ok;
    echo ($condition ? 'OK ' : 'NG ') . $label . PHP_EOL;
    $ok = $ok && $condition;
}
function request(string $method, string $path, array $data = []): array {
    $options = ['http' => ['method' => $method, 'ignore_errors' => true, 'follow_location' => 0]];
    if ($method === 'POST') {
        $options['http']['header'] = 'Content-Type: application/x-www-form-urlencoded';
        $options['http']['content'] = http_build_query($data);
    }
    $body = file_get_contents(BASE . $path, false, stream_context_create($options));
    $headers = http_get_last_response_headers() ?? [];
    preg_match('/\s(\d{3})\s/', $headers[0] ?? '', $m);
    return ['status' => (int) ($m[1] ?? 0), 'body' => (string) $body, 'headers' => $headers];
}

// 最初のアクセスで、本物の DB にマイグレーション 005 が当たる
$home = request('GET', 'index.php');
check($home['status'] === 200, 'ホームが開ける（200）');
$db = getDatabaseConnection();
$applied = $db->query("SELECT version FROM schema_migrations WHERE version = '005_add_allow_overlap_to_schedules.sql'")->fetchColumn();
check($applied !== false, '本物の DB に 005 が当たった');

$suffix = bin2hex(random_bytes(3));
$markedTitle = 'TEST007-印あり-' . $suffix;
$plainTitle = 'TEST007-印なし-' . $suffix;
$createdIds = [];
$findId = function (string $title) use ($db): int|false {
    $s = $db->prepare('SELECT id FROM schedules WHERE title = :t');
    $s->execute(['t' => $title]);
    $id = $s->fetchColumn();
    return $id === false ? false : (int) $id;
};
$fetchMark = function (int $id) use ($db): int {
    return (int) $db->query('SELECT allow_overlap FROM schedules WHERE id = ' . $id)->fetchColumn();
};
// 優先度の欄の名前（<label for="priority">〜</label>）に「数字が大きいほど優先」があるか（008）
// ページのほかの場所（コメントなど）に当たらないように、label の形ごと探す
$hasPriorityDirection = function (string $html): bool {
    return (bool) preg_match('#<label for="priority">[^<]*数字が大きいほど優先[^<]*</label>#u', $html);
};

try {
    // 登録：チェックあり・なし
    $edit = request('GET', 'schedule-edit.html');
    check(str_contains($edit['body'], 'name="allow_overlap"'), '登録フォームにチェックボックスがある');
    check($hasPriorityDirection($edit['body']), '登録フォームの優先度の欄に、数字の向きが書いてある（008）');
    $r = request('POST', 'register-schedule.php', ['title' => $markedTitle, 'start_at' => '2027-03-10T10:00', 'end_at' => '2027-03-12T18:00', 'priority' => '2', 'allow_overlap' => '1']);
    check($r['status'] === 303, '印ありで登録できる（303）');
    $r = request('POST', 'register-schedule.php', ['title' => $plainTitle, 'start_at' => '2027-03-11T10:00', 'end_at' => '2027-03-11T11:00', 'priority' => '1']);
    check($r['status'] === 303, '印なしで登録できる（303）');
    $markedId = $findId($markedTitle); $plainId = $findId($plainTitle);
    if ($markedId !== false) { $createdIds[] = $markedId; }
    if ($plainId !== false) { $createdIds[] = $plainId; }
    check($markedId !== false && $fetchMark($markedId) === 1, '印ありの予定は allow_overlap = 1');
    check($plainId !== false && $fetchMark($plainId) === 0, '印なしの予定は allow_overlap = 0');
    $r = request('POST', 'register-schedule.php', ['title' => 'TEST007-不正-' . $suffix, 'start_at' => '2027-03-11T10:00', 'end_at' => '2027-03-11T11:00', 'priority' => '1', 'allow_overlap' => '2']);
    check($r['status'] === 422 && $findId('TEST007-不正-' . $suffix) === false, '印の値が不正なら 422 で、登録されない');

    // 予定一覧：印ありの行に ○
    $table = request('GET', 'show-table.php');
    check(str_contains($table['body'], '<th scope="col">重ねる</th>'), '予定一覧に「重ねる」の列がある');
    preg_match('/<tr>(?:(?!<\/tr>).)*' . preg_quote($markedTitle, '/') . '(?:(?!<\/tr>).)*<\/tr>/s', $table['body'], $markedRow);
    preg_match('/<tr>(?:(?!<\/tr>).)*' . preg_quote($plainTitle, '/') . '(?:(?!<\/tr>).)*<\/tr>/s', $table['body'], $plainRow);
    check(isset($markedRow[0]) && str_contains($markedRow[0], '<td>○</td>'), '印ありの行に ○ が出る');
    check(isset($plainRow[0]) && !str_contains($plainRow[0], '<td>○</td>'), '印なしの行には ○ が出ない');

    // 変更：フォームにチェックが入っている → 外して保存 → 付けて保存
    $form = request('GET', 'update-schedule-form.php?id=' . $markedId);
    check((bool) preg_match('/name="allow_overlap" type="checkbox" value="1" checked/', $form['body']), '変更フォームで、印ありの予定はチェックが入っている');
    check($hasPriorityDirection($form['body']), '変更フォームの優先度の欄に、数字の向きが書いてある（008）');
    $form = request('GET', 'update-schedule-form.php?id=' . $plainId);
    check(!preg_match('/name="allow_overlap" type="checkbox" value="1" checked/', $form['body']), '変更フォームで、印なしの予定はチェックが入っていない');
    $r = request('POST', 'update-schedule.php', ['id' => (string) $markedId, 'title' => $markedTitle, 'start_at' => '2027-03-10T10:00', 'end_at' => '2027-03-12T18:00', 'priority' => '2']);
    check($r['status'] === 303 && $fetchMark($markedId) === 0, '変更でチェックを外すと印がなくなる');
    $r = request('POST', 'update-schedule.php', ['id' => (string) $markedId, 'title' => $markedTitle, 'start_at' => '2027-03-10T10:00', 'end_at' => '2027-03-12T18:00', 'priority' => '2', 'allow_overlap' => '1']);
    check($r['status'] === 303 && $fetchMark($markedId) === 1, '変更でチェックを付けると印が付く');
    $r = request('POST', 'update-schedule.php', ['id' => (string) $markedId, 'title' => $markedTitle, 'start_at' => '2027-03-10T10:00', 'end_at' => '2027-03-12T18:00', 'priority' => '2', 'allow_overlap' => 'yes']);
    check($r['status'] === 422 && $fetchMark($markedId) === 1, '変更で印の値が不正なら 422 で、変わらない');

    // 再登録：期限を超過した印ありの予定 → フォームにチェック → 再登録した予定にも印
    $overdueTitle = 'TEST007-期限超過-' . $suffix;
    $s = $db->prepare("INSERT INTO schedules (title, schedule_type, start_at, end_at, priority, allow_overlap, created_at, updated_at)
                       VALUES (:t, 'time_block', '2026-11-20 10:00:00', '2026-11-20 11:00:00', 3, 1, '2026-11-19 10:00:00', '2026-11-19 10:00:00')");
    $s->execute(['t' => $overdueTitle]);
    $overdueId = (int) $db->lastInsertId();
    $createdIds[] = $overdueId;
    $form = request('GET', 'reschedule-schedule-form.php?id=' . $overdueId);
    check($form['status'] === 200 && (bool) preg_match('/name="allow_overlap" type="checkbox" value="1" checked/', $form['body']), '再登録フォームに、元の予定の印が入っている');
    check($hasPriorityDirection($form['body']), '再登録フォームの優先度の欄に、数字の向きが書いてある（008）');
    $r = request('POST', 'reschedule-schedule.php', ['id' => (string) $overdueId, 'title' => $overdueTitle, 'start_at' => '2027-03-20T10:00', 'end_at' => '2027-03-20T11:00', 'priority' => '3', 'allow_overlap' => '1']);
    $s = $db->prepare('SELECT id, allow_overlap FROM schedules WHERE rescheduled_from_id = :id');
    $s->execute(['id' => $overdueId]);
    $child = $s->fetch();
    if ($child !== false) { array_unshift($createdIds, (int) $child['id']); }  // 外部キーがあるので、先に消す
    check($r['status'] === 303 && $child !== false && (int) $child['allow_overlap'] === 1, '再登録した新しい予定にも印が付く');
} finally {
    // テストで作った予定だけを消す（再登録した新しい予定を先に消す）
    $delete = $db->prepare('DELETE FROM schedules WHERE id = :id AND title LIKE :prefix');
    foreach ($createdIds as $id) {
        $delete->execute(['id' => $id, 'prefix' => 'TEST007-%']);
    }
    $left = $db->query("SELECT COUNT(*) FROM schedules WHERE title LIKE 'TEST007-%'")->fetchColumn();
    check((int) $left === 0, 'テストで作った予定を消した');
}
echo $ok ? 'ALL OK' . PHP_EOL : 'SOMETHING NG' . PHP_EOL;
