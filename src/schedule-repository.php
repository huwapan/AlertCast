<?php
declare(strict_types=1);

//予定を DB に保存する処理をまとめたファイル（リポジトリ：DB への保存や読み出しをまとめておく場所）
//予定の登録（schedule-create.php）と再登録（schedule-reschedule.php）の両方から使う
//保存する列が増えたとき（例：カテゴリー）に、直す場所が1か所で済むようにしている

//時間指定予定を1件保存して、新しい予定の ID を返す
//・$schedule：validateTimeBlockInput() が返した配列（title, start_at, end_at, priority, allow_overlap）
//・$now：作成日時・更新日時に入れる日本時間（YYYY-MM-DD HH:MM:SS）
//・$rescheduledFromId：再登録のときだけ、再登録元の予定の ID を渡す（普通の登録では null）
function insertTimeBlockSchedule(PDO $connection, array $schedule, string $now, ?int $rescheduledFromId = null): int
{
    $statement = $connection->prepare(
        'INSERT INTO schedules (title, schedule_type, start_at, end_at, priority, allow_overlap, rescheduled_from_id, created_at, updated_at)
         VALUES (:title, :schedule_type, :start_at, :end_at, :priority, :allow_overlap, :rescheduled_from_id, :created_at, :updated_at)'
    );
    $statement->execute([
        'title' => $schedule['title'],
        'schedule_type' => 'time_block',
        'start_at' => $schedule['start_at'],
        'end_at' => $schedule['end_at'],
        'priority' => $schedule['priority'],
        'allow_overlap' => $schedule['allow_overlap'],
        'rescheduled_from_id' => $rescheduledFromId,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    return (int) $connection->lastInsertId();
}
