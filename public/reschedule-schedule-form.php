<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Data.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'view.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'schedule-reminder.php';

header('Content-Type: text/html; charset=UTF-8');

//期限を超過した予定を、新しい日時で登録し直す（再登録する）ためのフォーム
//URL の id（例：reschedule-schedule-form.php?id=3）で、再登録する元の予定を選ぶ

//元の予定の ID を確認する（1以上の整数のみ）
$requestedId = $_GET['id'] ?? null;
if (!is_string($requestedId) || filter_var($requestedId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
    renderMessagePage('再登録できません', '再登録する予定の指定が正しくありません。', 422, 'index.php', 'ホームに戻る');
    exit;
}

//再登録できる予定（期限を超過していて、まだ完了・削除・再登録をしていない予定）だけを取り出す
$now = new DateTimeImmutable('now', new DateTimeZone('Asia/Tokyo'));
try {
    $connection = getDatabaseConnection();
    $original = fetchOverdueScheduleById($connection, (int) $requestedId, $now);
} catch (PDOException $exception) {
    error_log($exception->getMessage());
    renderMessagePage('予定を読み込めませんでした', '時間をおいて再度お試しください。', 500, 'index.php', 'ホームに戻る');
    exit;
}
if ($original === false) {
    renderMessagePage(
        '再登録できません',
        '再登録できる予定が見つかりませんでした。期限を超過していないか、すでに完了・削除・再登録されている可能性があります。',
        404,
        'index.php',
        'ホームに戻る'
    );
    exit;
}
?>
<!DOCTYPE html>
<html lang="ja">
    <head>
        <meta charset="UTF-8">
        <title>予定の再登録</title>
        <link rel="stylesheet" href="assets/css/index.css">
    </head>
    <body>
        <a href="index.php">ホーム</a>
        <h1>予定の再登録</h1>
        <!--再登録する元の予定（期限を超過した予定）-->
        <section aria-labelledby="original-schedule-heading">
            <h2 id="original-schedule-heading">期限を超過した予定</h2>
            <p>
                <?= escapeHtml($original['title']) ?>
                （<?= escapeHtml($original['start_at']) ?> 〜 <?= escapeHtml($original['end_at']) ?>）
                優先度 <?= (int) $original['priority'] ?>
                ・終了から<?= countElapsedDays($original['end_at'], $now) ?>日
            </p>
        </section>
        <!--新しい日時で登録し直すフォーム（タイトルと優先度は元の予定から入れておく）-->
        <section aria-labelledby="reschedule-form-heading">
            <h2 id="reschedule-form-heading">新しい日時で登録し直す</h2>
            <p>新しい予定として登録します。元の予定は「再登録済み」になり、ホームの期限超過の一覧から消えます。終了日時は、今より後にしてください。</p>
            <form action="reschedule-schedule.php" method="post">
                <input type="hidden" name="id" value="<?= (int) $original['id'] ?>">
                <p>
                    <label for="title">タイトル</label>
                    <input id="title" name="title" type="text" value="<?= escapeHtml($original['title']) ?>" required>
                </p>
                <p>
                    <label for="start_at">開始日時</label>
                    <input id="start_at" name="start_at" type="datetime-local" required>
                </p>
                <p>
                    <label for="end_at">終了日時</label>
                    <input id="end_at" name="end_at" type="datetime-local" required>
                </p>
                <!--優先度は数字が大きいほど大事（一覧の並びと予定の作り直しもこの向きで動く）-->
                <p>
                    <label for="priority">優先度（1以上。数字が大きいほど優先）</label>
                    <input id="priority" name="priority" type="number" min="1" step="1" value="<?= (int) $original['priority'] ?>" required>
                </p>
                <!--「ほかの予定と重ねる」の印（元の予定に印があれば、最初からチェックしておく）-->
                <p>
                    <input id="allow_overlap" name="allow_overlap" type="checkbox" value="1"<?= (int) $original['allow_overlap'] === 1 ? ' checked' : '' ?>>
                    <label for="allow_overlap">ほかの予定と重ねる（例：旅行や合宿のように、その間にほかの予定も入る予定）</label>
                </p>
                <button type="submit">再登録する</button>
            </form>
        </section>
    </body>
</html>
