<?php
declare(strict_types=1);
// 作り直しの確定（rebuild-schedule.php）を、画面（HTTP）を通して確かめる
// テスト用の予定だけを作って確かめ、最後にそれだけを消す
// 案に本物の予定が入っていたら、確定のテストはしないで止める（本物の予定を動かさないため）
require dirname(__DIR__, 2) . '/src/Data.php';
require dirname(__DIR__, 2) . '/src/schedule-planner.php';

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
function header_value(array $headers, string $name): ?string {
    foreach ($headers as $header) {
        if (stripos($header, $name . ':') === 0) { return trim(substr($header, strlen($name) + 1)); }
    }
    return null;
}
function fingerprint_from_page(): string {
    $page = request('GET', 'rebuild-schedule-form.php');
    preg_match('/name="fingerprint" value="([0-9a-f]{64})"/', $page['body'], $m);
    return $m[1] ?? '';
}

$db = getDatabaseConnection();
$testStartedAt = (new DateTimeImmutable('now', new DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s');
$suffix = bin2hex(random_bytes(3));
$t = fn (string $key): string => 'TEST007-' . $key . '-' . $suffix;

// 本物の予定（テスト予定以外）の写し。最後に、1文字も変わっていないことを比べる
$realRowsBefore = $db->query("SELECT * FROM schedules WHERE title NOT LIKE 'TEST007-%' ORDER BY id")->fetchAll();

$rows = [
    'A' => ['2027-06-10 10:00:00', '2027-06-10 11:00:00', 3, 0],
    'B' => ['2027-06-10 10:30:00', '2027-06-10 11:30:00', 2, 0],
    'C' => ['2027-06-10 11:30:00', '2027-06-10 12:30:00', 1, 0],
    'M' => ['2027-06-10 09:00:00', '2027-06-10 17:00:00', 1, 1],   // 印のある予定（動かさない）
];
$ids = [];
$insert = $db->prepare("INSERT INTO schedules (title, schedule_type, start_at, end_at, priority, allow_overlap, created_at, updated_at)
                        VALUES (:title, 'time_block', :start_at, :end_at, :priority, :allow_overlap, '2026-12-03 10:00:00', '2026-12-03 10:00:00')");
$fetchRow = function (string $key) use ($db, &$ids): array {
    return $db->query('SELECT start_at, end_at, updated_at FROM schedules WHERE id = ' . $ids[$key])->fetch();
};
$snapshotTestRows = function () use ($db, &$ids): array {
    return $db->query('SELECT id, start_at, end_at, updated_at FROM schedules WHERE id IN (' . implode(',', $ids) . ') ORDER BY id')->fetchAll();
};

try {
    foreach ($rows as $key => [$startAt, $endAt, $priority, $allowOverlap]) {
        $insert->execute(['title' => $t($key), 'start_at' => $startAt, 'end_at' => $endAt, 'priority' => $priority, 'allow_overlap' => $allowOverlap]);
        $ids[$key] = (int) $db->lastInsertId();
    }

    // 安全確認：案の「動かす予定」が、すべてテスト予定か
    $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Tokyo'));
    $plan = planScheduleRebuild(fetchRebuildTargetSchedules($db, $now), $now, 360, 1440);
    $movingIds = array_column($plan['moves'], 'id');
    $onlyTestRows = array_diff($movingIds, array_values($ids)) === [];
    check($onlyTestRows, '案の動かす予定は、すべてテスト予定（本物の予定は入っていない）');
    if (!$onlyTestRows) {
        echo '本物の予定が案に入っているので、確定のテストはしないで止めます。' . PHP_EOL;
        return;
    }

    // 異常系（どれも予定は変わらない）
    $before = $snapshotTestRows();
    $r = request('GET', 'rebuild-schedule.php');
    check($r['status'] === 405 && header_value($r['headers'], 'Allow') === 'POST', 'GET は 405（Allow: POST）');
    check(request('POST', 'rebuild-schedule.php', ['active_start' => '345', 'active_end' => '1440', 'fingerprint' => str_repeat('0', 64)])['status'] === 422, '活動時間が正しくないと 422');
    check(request('POST', 'rebuild-schedule.php', ['active_start' => '360', 'active_end' => '1440'])['status'] === 422, '指紋がないと 422');
    check(request('POST', 'rebuild-schedule.php', ['active_start' => '360', 'active_end' => '1440', 'fingerprint' => 'abc'])['status'] === 422, '指紋の形が正しくないと 422');
    check(request('POST', 'rebuild-schedule.php', ['active_start' => '360', 'active_end' => '1440', 'fingerprint' => str_repeat('0', 64)])['status'] === 409, '指紋が合わないと 409');
    check($snapshotTestRows() === $before, '異常系では、どの予定も変わらない');

    // 案を見せたあとに予定が変わった場合：A の終了を 11:15 にすると、B の行き先が変わる → 409
    $shownFingerprint = fingerprint_from_page();
    $db->exec("UPDATE schedules SET end_at = '2027-06-10 11:15:00' WHERE id = " . $ids['A']);
    $before = $snapshotTestRows();
    $r = request('POST', 'rebuild-schedule.php', ['active_start' => '360', 'active_end' => '1440', 'fingerprint' => $shownFingerprint]);
    check($r['status'] === 409 && str_contains($r['body'], '案を見せたあとに予定が変わったため'), '見せたあとに予定が変わると 409 で、反映しない');
    check($snapshotTestRows() === $before, '409 のときは、どの予定も変わらない');
    $db->exec("UPDATE schedules SET end_at = '2027-06-10 11:00:00' WHERE id = " . $ids['A']);   // 元に戻す

    // 正しく確定する
    $shownFingerprint = fingerprint_from_page();
    $r = request('POST', 'rebuild-schedule.php', ['active_start' => '360', 'active_end' => '1440', 'fingerprint' => $shownFingerprint]);
    check($r['status'] === 303, '確定すると 303');
    check(header_value($r['headers'], 'Location') === 'rebuild-schedule-form.php?active_start=360&active_end=1440&rebuilt=2', '作り直しのページ（同じ活動時間・2件を移動）に戻る');
    $rowB = $fetchRow('B'); $rowC = $fetchRow('C'); $rowA = $fetchRow('A'); $rowM = $fetchRow('M');
    check([$rowB['start_at'], $rowB['end_at']] === ['2027-06-10 11:00:00', '2027-06-10 12:00:00'], 'B は 11:00〜12:00 に動いた');
    check([$rowC['start_at'], $rowC['end_at']] === ['2027-06-10 12:00:00', '2027-06-10 13:00:00'], 'C は 12:00〜13:00 に動いた');
    check($rowB['updated_at'] >= $testStartedAt && $rowC['updated_at'] >= $testStartedAt, '動いた予定の更新日時が、今の日本時間になった');
    check([$rowA['start_at'], $rowA['end_at'], $rowA['updated_at']] === ['2027-06-10 10:00:00', '2027-06-10 11:00:00', '2026-12-03 10:00:00'], 'A は変わらない');
    check([$rowM['start_at'], $rowM['end_at'], $rowM['updated_at']] === ['2027-06-10 09:00:00', '2027-06-10 17:00:00', '2026-12-03 10:00:00'], '印のある予定は変わらない');

    // 同じ指紋をもう一度送る（二重送信）→ もう案が変わっているので 409
    $before = $snapshotTestRows();
    check(request('POST', 'rebuild-schedule.php', ['active_start' => '360', 'active_end' => '1440', 'fingerprint' => $shownFingerprint])['status'] === 409, '同じ確定をもう一度送ると 409（二重に反映しない）');
    check($snapshotTestRows() === $before, '二重送信では、どの予定も変わらない');

    // 確定のあと：テスト予定は案に出ない
    $page = request('GET', 'rebuild-schedule-form.php?active_start=360&active_end=1440&rebuilt=2');
    check(str_contains($page['body'], '予定を作り直しました（2件を移動）。'), '確定のあとのメッセージが出る');
    check(!str_contains($page['body'], '<td>' . $t('B') . '</td>') && !str_contains($page['body'], '<td>' . $t('C') . '</td>'), '確定のあとは、B・C は案に出ない（重なりがなくなった）');
} finally {
    $delete = $db->prepare('DELETE FROM schedules WHERE id = :id AND title LIKE :prefix');
    foreach ($ids as $id) {
        $delete->execute(['id' => $id, 'prefix' => 'TEST007-%']);
    }
    $left = $db->query("SELECT COUNT(*) FROM schedules WHERE title LIKE 'TEST007-%'")->fetchColumn();
    check((int) $left === 0, 'テストで作った予定を消した');
    $realRowsAfter = $db->query("SELECT * FROM schedules WHERE title NOT LIKE 'TEST007-%' ORDER BY id")->fetchAll();
    check($realRowsAfter === $realRowsBefore, '本物の予定（' . count($realRowsAfter) . '件）は1文字も変わっていない');
}
echo $ok ? 'ALL OK' . PHP_EOL : 'SOMETHING NG' . PHP_EOL;
