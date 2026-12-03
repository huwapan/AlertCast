<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Data.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'view.php';

header('Content-Type: text/html; charset=UTF-8');

try {
    $connection = getDatabaseConnection();
    //再登録した予定は、再登録元の予定（origin）の日時も一緒に取り出す
    //LEFT JOIN なので、再登録元がない普通の予定は origin_start_at などが NULL になる
    $statement = $connection->query(
        "SELECT schedule.title, schedule.start_at, schedule.end_at, schedule.priority,
                schedule.completed_at, schedule.rescheduled_at, schedule.allow_overlap,
                origin.start_at AS origin_start_at, origin.end_at AS origin_end_at
         FROM schedules AS schedule
         LEFT JOIN schedules AS origin ON origin.id = schedule.rescheduled_from_id
         WHERE schedule.schedule_type = 'time_block'
           AND schedule.deleted_at IS NULL
         ORDER BY schedule.priority DESC, schedule.start_at ASC"
    );
    $schedules = $statement->fetchAll();
} catch (PDOException $exception) {
    error_log($exception->getMessage());
    http_response_code(500);
    $schedules = null;
}
?>
<!DOCTYPE html>
<html lang="ja">
    <head>
        <meta charset="UTF-8">
        <title>優先度順の予定一覧</title>
        <link rel="stylesheet" href="assets/css/show-table.css">
    </head>
    <body>
        <a href="index.php">ホーム</a>
        <h1>優先度順の予定一覧</h1>
        <?php if ($schedules === null): ?>
            <p role="alert">予定を読み込めませんでした。時間をおいて再度お試しください。</p>
        <?php elseif ($schedules === []): ?>
            <p>登録済みの時間指定予定はありません。</p>
        <?php else: ?>
            <table>
                <thead>
                    <tr>
                        <th scope="col">優先度</th>
                        <th scope="col">タイトル</th>
                        <th scope="col">開始日時</th>
                        <th scope="col">終了日時</th>
                        <th scope="col">状態</th>
                        <th scope="col">重ねる</th>
                        <th scope="col">再登録元</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($schedules as $schedule): ?>
                        <tr>
                            <td><?= (int) $schedule['priority'] ?></td>
                            <td><?= escapeHtml($schedule['title']) ?></td>
                            <td><?= escapeHtml($schedule['start_at']) ?></td>
                            <td><?= escapeHtml($schedule['end_at']) ?></td>
                            <!--完了・再登録済み・未完了のどれか（view.php の describeScheduleState()）-->
                            <td><?= describeScheduleState($schedule) ?></td>
                            <!--「ほかの予定と重ねる」の印があれば ○ を出す-->
                            <td><?= (int) $schedule['allow_overlap'] === 1 ? '○' : '' ?></td>
                            <!--期限を超過した予定から再登録した予定には、元の予定の日時を出す-->
                            <td>
                                <?php if ($schedule['origin_start_at'] !== null): ?>
                                    <?= escapeHtml($schedule['origin_start_at']) ?> 〜 <?= escapeHtml($schedule['origin_end_at']) ?> の予定
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </body>
</html>
