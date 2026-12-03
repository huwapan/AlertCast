<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Data.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'view.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'schedule-reminder.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'schedule-planner.php';

header('Content-Type: text/html; charset=UTF-8');

//予定の作り直しのページ（planMD/007）
//・開くと、活動時間（初期値 6:00〜24:00）で作り直しの案を計算して、表で見せる
//・活動時間を変えて「この時間帯で案を作る」を押すと、URL に活動時間を付けて（GET）計算し直す
//・「この案で確定」を押すと、確定の処理（rebuild-schedule.php）に、活動時間と案の指紋を送る

//活動時間を決める。URL に活動時間がなければ初期値を使う
if (!isset($_GET['active_start']) && !isset($_GET['active_end'])) {
    $activeHours = ['start' => DEFAULT_ACTIVE_START_MINUTES, 'end' => DEFAULT_ACTIVE_END_MINUTES];
} else {
    $activeHours = validateActiveHoursInput($_GET);
    if (is_string($activeHours)) {
        renderMessagePage('活動時間を確認してください', $activeHours, 422, 'rebuild-schedule-form.php', '予定の作り直しに戻る');
        exit;
    }
}

//今の日時（日本時間）で、案を計算する
$now = new DateTimeImmutable('now', new DateTimeZone('Asia/Tokyo'));
try {
    $connection = getDatabaseConnection();
    $targetSchedules = fetchRebuildTargetSchedules($connection, $now);
    //期限を超過した予定（期限超過と長く放置の両方）は作り直しでは動かさないので、件数だけ数えて案内する
    $overdueCount = count(fetchOverdueSchedules($connection, $now)) + count(fetchNeglectedSchedules($connection, $now));
} catch (PDOException $exception) {
    error_log($exception->getMessage());
    renderMessagePage('予定を読み込めませんでした', '時間をおいて再度お試しください。', 500);
    exit;
}
$plan = planScheduleRebuild($targetSchedules, $now, $activeHours['start'], $activeHours['end']);
//確定のときに、見せた案と同じかを確かめるための指紋
$fingerprint = createRebuildPlanFingerprint($plan, $activeHours['start'], $activeHours['end']);

//重ねたままにする理由の文字
$stackReasonLabels = [
    STACK_REASON_IN_PROGRESS => '進行中の予定は動かせないため',
    STACK_REASON_NO_SLOT => '入れる場所が見つからなかったため',
];

//確定の処理から戻ってきたときの、移動した件数（0以上の整数のときだけ表示する）
$rebuiltCount = null;
if (isset($_GET['rebuilt']) && is_string($_GET['rebuilt'])) {
    $validatedCount = filter_var($_GET['rebuilt'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    $rebuiltCount = $validatedCount === false ? null : $validatedCount;
}
?>
<!DOCTYPE html>
<html lang="ja">
    <head>
        <meta charset="UTF-8">
        <title>予定の作り直し</title>
        <link rel="stylesheet" href="assets/css/index.css">
    </head>
    <body>
        <a href="index.php">ホーム</a> | <a href="schedule-edit.html">スケジュール編集ページに戻る</a>
        <h1>予定の作り直し</h1>
        <?php if ($rebuiltCount !== null): ?>
            <p role="status">予定を作り直しました（<?= $rebuiltCount ?>件を移動）。</p>
        <?php endif; ?>
        <p>時間が重なっている予定のうち、優先度の低い予定を、活動時間の中の空いている時間へ動かす案です。案を確かめてから「この案で確定」を押すと反映します。</p>

        <!--活動時間（動かす先を探す時間帯）。30分単位で選ぶ。変えると案を計算し直す-->
        <section aria-labelledby="active-hours-heading">
            <h2 id="active-hours-heading">活動時間</h2>
            <form action="rebuild-schedule-form.php" method="get">
                <label for="active_start">始まり</label>
                <select id="active_start" name="active_start">
                    <?php foreach (listActiveStartOptions() as $minutes): ?>
                        <option value="<?= $minutes ?>"<?= $minutes === $activeHours['start'] ? ' selected' : '' ?>><?= formatMinutesAsClock($minutes) ?></option>
                    <?php endforeach; ?>
                </select>
                〜
                <label for="active_end">終わり</label>
                <select id="active_end" name="active_end">
                    <?php foreach (listActiveEndOptions() as $minutes): ?>
                        <option value="<?= $minutes ?>"<?= $minutes === $activeHours['end'] ? ' selected' : '' ?>><?= formatMinutesAsClock($minutes) ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="submit">この時間帯で案を作る</button>
            </form>
            <p>予定を動かすときだけ、この時間帯の中に入れます。自分で入れた予定は、この時間帯の外にあっても動かしません。</p>
        </section>

        <?php if ($overdueCount > 0): ?>
            <!--期限を超過した予定は作り直しでは動かさないので、ホームでの再登録・削除を案内する-->
            <p role="note">期限を超過した予定が <?= $overdueCount ?> 件あります。作り直しでは動かさないので、<a href="index.php">ホーム</a>から再登録または削除してください。</p>
        <?php endif; ?>

        <?php if ($plan['moves'] === [] && $plan['stacked'] === []): ?>
            <p>重なっている予定はありません。</p>
        <?php endif; ?>

        <!--動かす予定-->
        <?php if ($plan['moves'] !== []): ?>
            <section aria-labelledby="moves-heading">
                <h2 id="moves-heading">動かす予定（<?= count($plan['moves']) ?>件）</h2>
                <table>
                    <thead>
                        <tr>
                            <th scope="col">優先度</th>
                            <th scope="col">タイトル</th>
                            <th scope="col">今の日時</th>
                            <th scope="col">新しい日時</th>
                            <th scope="col">重なっていた予定</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($plan['moves'] as $move): ?>
                            <tr>
                                <td><?= (int) $move['priority'] ?></td>
                                <td><?= escapeHtml($move['title']) ?></td>
                                <td><?= escapeHtml($move['start_at']) ?> 〜 <?= escapeHtml($move['end_at']) ?></td>
                                <td><?= escapeHtml($move['new_start_at']) ?> 〜 <?= escapeHtml($move['new_end_at']) ?></td>
                                <td>
                                    <ul>
                                        <?php foreach ($move['conflicts'] as $conflict): ?>
                                            <!--動かした予定に押し出されたときは「動かした予定」、進行中の予定なら「進行中」と付ける-->
                                            <li>
                                                <?= escapeHtml($conflict['title']) ?>
                                                （<?= escapeHtml($conflict['start_at']) ?> 〜 <?= escapeHtml($conflict['end_at']) ?>）
                                                <?= $conflict['moved'] ? '（動かした予定）' : '' ?><?= $conflict['in_progress'] ? '（進行中）' : '' ?>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </section>
        <?php endif; ?>

        <!--重ねたままにする予定（動かさない）-->
        <?php if ($plan['stacked'] !== []): ?>
            <section aria-labelledby="stacked-heading">
                <h2 id="stacked-heading">重ねたままにする予定（<?= count($plan['stacked']) ?>件）</h2>
                <table>
                    <thead>
                        <tr>
                            <th scope="col">優先度</th>
                            <th scope="col">タイトル</th>
                            <th scope="col">日時</th>
                            <th scope="col">重なっている予定</th>
                            <th scope="col">理由</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($plan['stacked'] as $stackedSchedule): ?>
                            <tr>
                                <td><?= (int) $stackedSchedule['priority'] ?></td>
                                <td><?= escapeHtml($stackedSchedule['title']) ?></td>
                                <td><?= escapeHtml($stackedSchedule['start_at']) ?> 〜 <?= escapeHtml($stackedSchedule['end_at']) ?></td>
                                <td>
                                    <ul>
                                        <?php foreach ($stackedSchedule['conflicts'] as $conflict): ?>
                                            <li>
                                                <?= escapeHtml($conflict['title']) ?>
                                                （<?= escapeHtml($conflict['start_at']) ?> 〜 <?= escapeHtml($conflict['end_at']) ?>）
                                                <?= $conflict['moved'] ? '（動かした予定）' : '' ?><?= $conflict['in_progress'] ? '（進行中）' : '' ?>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                </td>
                                <td><?= escapeHtml($stackReasonLabels[$stackedSchedule['reason']]) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </section>
        <?php endif; ?>

        <!--確定のフォーム（動かす予定があるときだけ出す）-->
        <!--確定の処理では、DB から案を計算し直し、この指紋と同じときだけ反映する-->
        <?php if ($plan['moves'] !== []): ?>
            <form action="rebuild-schedule.php" method="post">
                <input type="hidden" name="active_start" value="<?= $activeHours['start'] ?>">
                <input type="hidden" name="active_end" value="<?= $activeHours['end'] ?>">
                <input type="hidden" name="fingerprint" value="<?= escapeHtml($fingerprint) ?>">
                <p>
                    <button type="submit">この案で確定</button>
                    （動かす予定 <?= count($plan['moves']) ?> 件の日時を書きかえます）
                </p>
            </form>
        <?php elseif ($plan['stacked'] !== []): ?>
            <!--重ねたままの予定だけがあるとき-->
            <p>動かす予定はありません。</p>
        <?php endif; ?>
    </body>
</html>
