<?php
declare(strict_types=1);

// 完了機能の動作確認スクリプト（planMD/002 のときに書いたもの）
// 使い方：サーバー（php -S 127.0.0.1:8000 -t public）を動かしてから、php tests/scripts/test-complete.php
// 本物のDBにテスト用の予定（タイトルが TEST で始まる）だけを作って確かめ、最後にそれだけを消す
// 2026-12-10：日付を「今」から計算する形にし、最後に予定を消すようにした（前は決まった日付で作り、DB を写しから戻す前提だった）
require dirname(__DIR__, 2) . '/src/Data.php';

const BASE = 'http://127.0.0.1:8000/';

// HTTPリクエストを送り、[ステータスコード, Locationヘッダー, 本文] を返す
function request(string $method, string $path, array $form = []): array
{
    $options = ['http' => [
        'method' => $method,
        'follow_location' => 0,
        'ignore_errors' => true,
    ]];
    if ($method === 'POST') {
        $options['http']['header'] = 'Content-Type: application/x-www-form-urlencoded';
        $options['http']['content'] = http_build_query($form);
    }
    $body = file_get_contents(BASE . $path, false, stream_context_create($options));
    $status = 0;
    $location = '';
    foreach (http_get_last_response_headers() ?? [] as $line) {
        if (preg_match('#^HTTP/\S+ (\d+)#', $line, $m)) {
            $status = (int) $m[1];
        }
        if (stripos($line, 'Location:') === 0) {
            $location = trim(substr($line, 9));
        }
    }
    return [$status, $location, (string) $body];
}

// 予定一覧の中から、指定したタイトルの行の「状態」を取り出す
function stateOf(string $tableHtml, string $title): ?string
{
    $pattern = '#<td>' . preg_quote($title, '#') . '</td>.*?<td>(未完了|完了)</td>#s';
    return preg_match($pattern, $tableHtml, $m) === 1 ? $m[1] : null;
}

// ホームの「完了通知」の部分（section）だけを取り出す。通知が出ていなければ空文字
//（ホームには 003 から「今日の予定」の表もあり、完了した予定もそこに出るので、ページ全体から探すと見まちがえる）
function noticeSection(string $homeHtml): string
{
    $start = strpos($homeHtml, 'id="completion-notice-heading"');
    if ($start === false) {
        return '';
    }
    $end = strpos($homeHtml, '</section>', $start);
    return substr($homeHtml, $start, $end === false ? null : $end - $start);
}

$failures = 0;
function check(string $label, bool $ok): void
{
    global $failures;
    echo ($ok ? '[OK] ' : '[NG] ') . $label . "\n";
    if (!$ok) {
        $failures++;
    }
}

// テスト用の予定のタイトルと日時（「今」から計算する）
//・過去の予定：2〜3時間前に終わった予定（終わってから1日以内なので、ホームの「完了通知」に出る）
//・未来の予定：明日の予定
$suffix = bin2hex(random_bytes(3));
$pastTitle = 'TEST-完了-過去-' . $suffix;
$futureTitle = 'TEST-完了-未来-' . $suffix;
$nowForTest = new DateTimeImmutable('now', new DateTimeZone('Asia/Tokyo'));
$formatInput = fn(DateTimeImmutable $dateTime): string => $dateTime->format('Y-m-d\TH:i');
$db = getDatabaseConnection();
$pastId = 0;
$futureId = 0;

//ここから下の finally までがテストの本体（途中で止まっても、finally でテストの予定を消す）
try {
// 1. 過去と未来の予定を登録
[$s1] = request('POST', 'register-schedule.php', ['title' => $pastTitle, 'start_at' => $formatInput($nowForTest->modify('-3 hours')), 'end_at' => $formatInput($nowForTest->modify('-2 hours')), 'priority' => '3']);
[$s2] = request('POST', 'register-schedule.php', ['title' => $futureTitle, 'start_at' => $formatInput($nowForTest->modify('+1 day')), 'end_at' => $formatInput($nowForTest->modify('+1 day +1 hour')), 'priority' => '2']);
check('過去・未来の予定を登録できる（303）', $s1 === 303 && $s2 === 303);
$findId = function (string $title) use ($db): int {
    $statement = $db->prepare('SELECT id FROM schedules WHERE title = :title');
    $statement->execute(['title' => $title]);
    return (int) $statement->fetchColumn();
};
$pastId = $findId($pastTitle);
$futureId = $findId($futureTitle);
$deletedId = (int) $db->query('SELECT id FROM schedules WHERE deleted_at IS NOT NULL LIMIT 1')->fetchColumn();
echo "  過去ID={$pastId} 未来ID={$futureId} 削除済みID={$deletedId}\n";

// 2. ホームの通知
[$rootStatus, , $root] = request('GET', '');
[$homeStatus, , $home] = request('GET', 'index.php');
check('/ と index.php でホームが表示される（200）', $rootStatus === 200 && $homeStatus === 200 && str_contains($root, '<h1>お知らせ放送</h1>'));
check('通知の見出しが出る', str_contains($home, '終わった予定があります。完了しましたか？'));
check('過去の予定が通知に出る', str_contains(noticeSection($home), $pastTitle));
check('未来の予定は通知に出ない', !str_contains(noticeSection($home), $futureTitle));
// 完了ボタンの数をDBから数える（ユーザーの予定も含めて、終わっていて未完了・未削除・未再登録のもの）
// ホームでは、完了通知・期限超過・長く放置のどこかに、それぞれ完了ボタンが1つ出る（006 から再登録済みは出ない）
$expectedCount = (int) $db->query(
    "SELECT COUNT(*) FROM schedules WHERE schedule_type = 'time_block' AND end_at <= '"
    . (new DateTimeImmutable('now', new DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s')
    . "' AND completed_at IS NULL AND deleted_at IS NULL AND rescheduled_at IS NULL"
)->fetchColumn();
check("完了ボタンの数がDBの「終わった未完了の予定」の数と同じ（{$expectedCount}件）", substr_count($home, 'action="complete-schedule.php"') === $expectedCount);
//削除済みの予定を DB から1件取り出して、そのタイトルが通知に出ないことを確かめる
//（本物の予定のタイトルをこのファイルに書き込まないため。削除済みの予定がなければ飛ばす）
$deletedTitle = $deletedId > 0 ? (string) $db->query("SELECT title FROM schedules WHERE id = {$deletedId}")->fetchColumn() : '';
if ($deletedTitle === '') {
    echo "  （削除済みの予定がないので、この確認は飛ばす）\n";
} else {
    check('削除済みの予定は通知に出ない', !str_contains(noticeSection($home), htmlspecialchars($deletedTitle, ENT_QUOTES, 'UTF-8')));
}
check('完了ボタンに過去の予定のIDが入っている', str_contains($home, 'name="id" value="' . $pastId . '"'));

// 3. 予定一覧の状態列（完了前）
[, , $table] = request('GET', 'show-table.php');
check('予定一覧に「状態」列がある', str_contains($table, '<th scope="col">状態</th>'));
check('予定一覧にフォーム・ボタンがない', !str_contains($table, '<form') && !str_contains($table, '<button'));
check('完了前はテスト予定が2件とも未完了', stateOf($table, $pastTitle) === '未完了' && stateOf($table, $futureTitle) === '未完了');

// 4. 完了にする
[$cs, $cl] = request('POST', 'complete-schedule.php', ['id' => (string) $pastId]);
check('完了にすると303で index.php?completed=1 に戻る', $cs === 303 && $cl === 'index.php?completed=1');
[, , $after] = request('GET', 'index.php?completed=1');
check('「予定を完了にしました。」が出る', str_contains($after, '予定を完了にしました。'));
//（ユーザーの予定で完了通知に出るものがあると、通知の見出し自体は残るので、テストの予定が消えたことだけを確かめる）
check('完了した予定は通知から消える', !str_contains(noticeSection($after), $pastTitle));
[, , $plain] = request('GET', 'index.php');
check('普通に開いたときは完了メッセージが出ない', !str_contains($plain, '予定を完了にしました。'));
$completedAt = $db->query("SELECT completed_at FROM schedules WHERE id = {$pastId}")->fetchColumn();
check("DBに completed_at が入る（{$completedAt}）", is_string($completedAt) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $completedAt) === 1);
$futureCompleted = $db->query("SELECT completed_at FROM schedules WHERE id = {$futureId}")->fetchColumn();
check('未来の予定は未完了のまま', $futureCompleted === null);

// 5. 予定一覧の状態列（完了後）
[, , $table2] = request('GET', 'show-table.php');
check('完了後は過去の予定が「完了」、未来の予定は「未完了」', stateOf($table2, $pastTitle) === '完了' && stateOf($table2, $futureTitle) === '未完了');

// 6. 異常系
[$e1] = request('GET', 'complete-schedule.php');
[$e2] = request('POST', 'complete-schedule.php', ['id' => 'abc']);
[$e3, , $e3body] = request('POST', 'complete-schedule.php', ['id' => (string) $pastId]);
[$e4] = request('POST', 'complete-schedule.php', ['id' => (string) $deletedId]);
[$e5] = request('POST', 'complete-schedule.php', ['id' => '99999']);
check('GET は 405', $e1 === 405);
check('id=abc は 422', $e2 === 422);
check('完了済みの予定は 404', $e3 === 404);
check('削除済みの予定は 404', $e4 === 404);
check('存在しない予定は 404', $e5 === 404);
check('エラー画面に「ホームに戻る」（index.php）がある', str_contains($e3body, '<a href="index.php">ホームに戻る</a>'));

// 7. ほかのページのリンク
foreach (['schedule-edit.html', 'show-table.php', 'delete-schedule-form.php'] as $page) {
    [, , $html] = request('GET', $page);
    check("{$page} のホームリンクが index.php", str_contains($html, 'href="index.php"') && !str_contains($html, 'href="index.html"'));
}
[, , $home3] = request('GET', 'index.php');
check('ホームから編集ページ・予定一覧へのリンクがある', str_contains($home3, 'href="schedule-edit.html"') && str_contains($home3, 'href="show-table.php"'));
} finally {
    // テストで作った予定だけを消す（ID とタイトルの両方が合う行だけ）
    $delete = $db->prepare('DELETE FROM schedules WHERE id = :id AND title LIKE :prefix');
    foreach ([$pastId, $futureId] as $id) {
        if ($id > 0) {
            $delete->execute(['id' => $id, 'prefix' => 'TEST-完了-%']);
        }
    }
    $left = (int) $db->query("SELECT COUNT(*) FROM schedules WHERE title LIKE 'TEST-完了-%'")->fetchColumn();
    check('テストで作った予定を消した', $left === 0);
}

echo $failures === 0 ? "\nすべてOK\n" : "\n{$failures}件 NG\n";
