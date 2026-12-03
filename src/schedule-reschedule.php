<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Data.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'view.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'schedule-input.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'schedule-reminder.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'schedule-repository.php';

//期限を超過した予定を、新しい予定として登録し直す（再登録する）処理
//・新しい予定を登録し、再登録元の ID（rescheduled_from_id）を入れる
//・元の予定は消さずに、再登録した日時（rescheduled_at）を入れて「再登録済み」にする
//この2つは、トランザクションで「両方成功するか、両方取り消すか」のどちらかにする

//エラー画面の戻り先（ホーム）
const RESCHEDULE_HOME_URL = 'index.php';
const RESCHEDULE_HOME_LABEL = 'ホームに戻る';

//POST以外のアクセスは受け付けない
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    renderMessagePage('再登録できません', 'このページは予定の再登録フォームから送信してください。', 405, RESCHEDULE_HOME_URL, RESCHEDULE_HOME_LABEL);
    exit;
}

//再登録する元の予定の ID を確認する（1以上の整数のみ）
$id = $_POST['id'] ?? null;
if (!is_string($id) || filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
    renderMessagePage('再登録できません', '再登録する予定の指定が正しくありません。', 422, RESCHEDULE_HOME_URL, RESCHEDULE_HOME_LABEL);
    exit;
}
$originalId = (int) $id;

//入力のエラーのときは、同じ予定の再登録フォームに戻れるようにする
$formUrl = 'reschedule-schedule-form.php?id=' . $originalId;
$formLabel = '再登録フォームに戻る';

//入力をチェックする（登録・変更と同じチェック。正しくなければエラーメッセージが返ってくる）
$schedule = validateTimeBlockInput($_POST);
if (is_string($schedule)) {
    renderMessagePage('入力内容を確認してください', $schedule, 422, $formUrl, $formLabel);
    exit;
}

//今の日時（日本時間）。新しい予定の作成日時と、元の予定の再登録日時に使う
$nowDateTime = new DateTimeImmutable('now', new DateTimeZone('Asia/Tokyo'));
$now = $nowDateTime->format('Y-m-d H:i:s');

//過去の日時で再登録すると、すぐにまた期限超過になるので、終了日時は今より後だけにする
if ($schedule['end_at'] <= $now) {
    renderMessagePage('入力内容を確認してください', '再登録する予定の終了日時は、今より後にしてください。', 422, $formUrl, $formLabel);
    exit;
}

$connection = null;
try {
    $connection = getDatabaseConnection();
    $connection->beginTransaction();

    //元の予定が、今も再登録できる状態か確かめる（期限を超過していて、まだ完了・削除・再登録をしていない）
    if (fetchOverdueScheduleById($connection, $originalId, $nowDateTime) === false) {
        $connection->rollBack();
        renderMessagePage(
            '再登録できません',
            '再登録できる予定が見つかりませんでした。期限を超過していないか、すでに完了・削除・再登録されている可能性があります。',
            404,
            RESCHEDULE_HOME_URL,
            RESCHEDULE_HOME_LABEL
        );
        exit;
    }

    //新しい予定を登録する（保存の SQL は schedule-repository.php にまとめてある）
    insertTimeBlockSchedule($connection, $schedule, $now, $originalId);

    //元の予定に「再登録済み」の印を付ける
    $statement = $connection->prepare(
        'UPDATE schedules
         SET rescheduled_at = :rescheduled_at, updated_at = :updated_at
         WHERE id = :id AND completed_at IS NULL AND deleted_at IS NULL AND rescheduled_at IS NULL'
    );
    $statement->execute([
        'rescheduled_at' => $now,
        'updated_at' => $now,
        'id' => $originalId,
    ]);
    //確かめたあとに、別の操作で元の予定が変わっていたら、新しい予定の登録ごと取り消す
    if ($statement->rowCount() !== 1) {
        $connection->rollBack();
        renderMessagePage('再登録できません', '元の予定が変更されたため、再登録を取り消しました。もう一度お試しください。', 409, RESCHEDULE_HOME_URL, RESCHEDULE_HOME_LABEL);
        exit;
    }

    $connection->commit();
} catch (PDOException $exception) {
    //途中でエラーになったら、ここまでの変更をすべて取り消す
    if ($connection instanceof PDO && $connection->inTransaction()) {
        $connection->rollBack();
    }
    error_log($exception->getMessage());
    renderMessagePage('再登録に失敗しました', 'データベースへの保存中にエラーが発生しました。', 500, RESCHEDULE_HOME_URL, RESCHEDULE_HOME_LABEL);
    exit;
}

//再登録できたらホームに戻る（再読み込みで二重送信しないように303でリダイレクト）
header('Location: index.php?rescheduled=1', true, 303);
exit;
