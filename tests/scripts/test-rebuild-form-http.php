<?php
declare(strict_types=1);
// 作り直しのページ（rebuild-schedule-form.php）の表示を、画面（HTTP）を通して確かめる
// テスト用の予定だけを作って確かめ、最後にそれだけを消す（確定はしない）
require dirname(__DIR__, 2) . '/src/Data.php';
require dirname(__DIR__, 2) . '/src/schedule-planner.php';

const BASE = 'http://127.0.0.1:8000/';
$ok = true;
function check(bool $condition, string $label): void {
    global $ok;
    echo ($condition ? 'OK ' : 'NG ') . $label . PHP_EOL;
    $ok = $ok && $condition;
}
function request(string $path): array {
    $body = file_get_contents(BASE . $path, false, stream_context_create(['http' => ['ignore_errors' => true]]));
    $headers = http_get_last_response_headers() ?? [];
    preg_match('/\s(\d{3})\s/', $headers[0] ?? '', $m);
    return ['status' => (int) ($m[1] ?? 0), 'body' => (string) $body];
}
// 表の中から、タイトルを含む行（<tr>〜</tr>）を取り出す
function findRow(string $body, string $title): ?string {
    $escaped = preg_quote(htmlspecialchars($title, ENT_QUOTES, 'UTF-8'), '/');
    return preg_match('/<tr>(?:(?!<\/tr>).)*' . $escaped . '(?:(?!<\/tr>).)*<\/tr>/s', $body, $m) ? $m[0] : null;
}

$db = getDatabaseConnection();
$suffix = bin2hex(random_bytes(3));
$titles = [
    'A' => 'TEST007-A-' . $suffix,
    'B' => 'TEST007-B<&>-' . $suffix,   // 特別な文字がエスケープされるかも確かめる
    'C' => 'TEST007-C-' . $suffix,
    'L' => 'TEST007-20時間-' . $suffix,
    'O' => 'TEST007-期限超過-' . $suffix,
];
$rows = [
    ['A', '2027-06-10 10:00:00', '2027-06-10 11:00:00', 3],
    ['B', '2027-06-10 10:30:00', '2027-06-10 11:30:00', 2],
    ['C', '2027-06-10 11:30:00', '2027-06-10 12:30:00', 1],
    ['L', '2027-06-12 10:00:00', '2027-06-13 06:00:00', 1],   // 20時間：A2 と重なるが、活動時間（18時間）に入らない
    ['A2', '2027-06-12 10:00:00', '2027-06-12 11:00:00', 3],
    ['O', '2026-11-20 10:00:00', '2026-11-20 11:00:00', 1],   // 期限を超過した予定
];
$titles['A2'] = 'TEST007-A2-' . $suffix;
$createdIds = [];
$insert = $db->prepare("INSERT INTO schedules (title, schedule_type, start_at, end_at, priority, created_at, updated_at)
                        VALUES (:title, 'time_block', :start_at, :end_at, :priority, '2026-12-03 10:00:00', '2026-12-03 10:00:00')");
try {
    foreach ($rows as [$key, $startAt, $endAt, $priority]) {
        $insert->execute(['title' => $titles[$key], 'start_at' => $startAt, 'end_at' => $endAt, 'priority' => $priority]);
        $createdIds[] = (int) $db->lastInsertId();
    }

    $edit = request('schedule-edit.html');
    check(str_contains($edit['body'], 'href="rebuild-schedule-form.php"'), '編集ページに「予定の作り直し」のリンクがある');

    // 初期値の活動時間で開く
    $page = request('rebuild-schedule-form.php');
    check($page['status'] === 200, 'ページが開ける（200）');
    check(str_contains($page['body'], '<option value="360" selected>6:00</option>') && str_contains($page['body'], '<option value="1440" selected>24:00</option>'), '活動時間の初期値は 6:00〜24:00');
    $rowB = findRow($page['body'], $titles['B']);
    check($rowB !== null && str_contains($rowB, '2027-06-10 11:00:00 〜 2027-06-10 12:00:00'), 'B は 11:00〜12:00 へ動く案になっている');
    check(!str_contains($page['body'], 'TEST007-B<&>') && str_contains($page['body'], 'TEST007-B&lt;&amp;&gt;'), 'タイトルの特別な文字はエスケープされている');
    $rowC = findRow($page['body'], $titles['C']);
    check($rowC !== null && str_contains($rowC, '2027-06-10 12:00:00 〜 2027-06-10 13:00:00') && str_contains($rowC, '（動かした予定）'), 'C は 12:00〜13:00 へ動き、重なっていた予定に「動かした予定」と出る');
    $rowL = findRow($page['body'], $titles['L']);
    check($rowL !== null && str_contains($rowL, '入れる場所が見つからなかったため'), '20時間の予定は「重ねたままにする予定」に出る');
    check(!str_contains($page['body'], '<td>' . $titles['A'] . '</td>'), 'そのままの予定（A）は、表の行としては出ない（B の「重なっていた予定」にだけ出る）');
    check(str_contains($page['body'], 'この案で確定'), '動かす予定があるので「この案で確定」が出る');

    // 指紋：DB から同じように計算した指紋と同じ
    $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Tokyo'));
    $plan = planScheduleRebuild(fetchRebuildTargetSchedules($db, $now), $now, 360, 1440);
    preg_match('/name="fingerprint" value="([0-9a-f]{64})"/', $page['body'], $fp);
    check(($fp[1] ?? '') === createRebuildPlanFingerprint($plan, 360, 1440), 'フォームの指紋は、DB から計算した指紋と同じ');
    check(str_contains($page['body'], 'name="active_start" value="360"') && str_contains($page['body'], 'name="active_end" value="1440"'), '確定のフォームに活動時間が入っている');

    // 期限を超過した予定の案内
    $overdueCount = count(fetchOverdueSchedules($db, $now)) + count(fetchNeglectedSchedules($db, $now));
    check(str_contains($page['body'], '期限を超過した予定が ' . $overdueCount . ' 件あります。'), '期限を超過した予定の件数（' . $overdueCount . '件）を案内する');

    // 活動時間を変える（6:00〜11:30）→ B は 11:00〜12:00 に入らないので、次の日の 6:00 へ
    $page = request('rebuild-schedule-form.php?active_start=360&active_end=690');
    check(str_contains($page['body'], '<option value="690" selected>11:30</option>'), '選んだ活動時間が選ばれたままになる');
    $rowB = findRow($page['body'], $titles['B']);
    check($rowB !== null && str_contains($rowB, '2027-06-11 06:00:00 〜 2027-06-11 07:00:00'), '活動時間を変えると、B の行き先も変わる（次の日の 6:00）');

    // 活動時間が正しくないと 422
    check(request('rebuild-schedule-form.php?active_start=345&active_end=1440')['status'] === 422, '30分単位でない活動時間は 422');
    check(request('rebuild-schedule-form.php?active_start=600&active_end=600')['status'] === 422, '始まりと終わりが同じなら 422');
    check(request('rebuild-schedule-form.php?active_start=360')['status'] === 422, '片方しかないと 422');

    // 確定のあとのメッセージ
    check(str_contains(request('rebuild-schedule-form.php?rebuilt=3')['body'], '予定を作り直しました（3件を移動）。'), '確定のあとのメッセージが出る');
    check(!str_contains(request('rebuild-schedule-form.php?rebuilt=abc')['body'], '予定を作り直しました'), '件数が正しくないときはメッセージを出さない');
} finally {
    $delete = $db->prepare('DELETE FROM schedules WHERE id = :id AND title LIKE :prefix');
    foreach ($createdIds as $id) {
        $delete->execute(['id' => $id, 'prefix' => 'TEST007-%']);
    }
    $left = $db->query("SELECT COUNT(*) FROM schedules WHERE title LIKE 'TEST007-%'")->fetchColumn();
    check((int) $left === 0, 'テストで作った予定を消した');
}
echo $ok ? 'ALL OK' . PHP_EOL : 'SOMETHING NG' . PHP_EOL;
