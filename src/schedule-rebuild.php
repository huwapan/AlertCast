<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Data.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'view.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'schedule-reminder.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'schedule-planner.php';

//予定の作り直しの「この案で確定」を受け取って、反映する処理（planMD/007）
//1. DB から案をもう一度計算して、指紋（ハッシュ）を作る
//2. 送られてきた指紋（ページで見せた案の指紋）と同じなら、動かす予定の日時をまとめて書きかえる
//   違えば、見せたあとに予定が変わった（または時間がたって予定が始まった）ので、反映しない
//書きかえは、トランザクションで「全部成功するか、全部取り消すか」のどちらかにする

//エラー画面の戻り先（作り直しのページ）
const REBUILD_FORM_URL = 'rebuild-schedule-form.php';
const REBUILD_FORM_LABEL = '予定の作り直しに戻る';

//POST以外のアクセスは受け付けない
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    renderMessagePage('確定できません', 'このページは予定の作り直しのページから送信してください。', 405, REBUILD_FORM_URL, REBUILD_FORM_LABEL);
    exit;
}

//活動時間を確認する（作り直しのページと同じチェック）
$activeHours = validateActiveHoursInput($_POST);
if (is_string($activeHours)) {
    renderMessagePage('確定できません', $activeHours, 422, REBUILD_FORM_URL, REBUILD_FORM_LABEL);
    exit;
}

//同じ活動時間で、作り直しのページを開き直すための URL
$formUrl = REBUILD_FORM_URL . '?' . http_build_query([
    'active_start' => $activeHours['start'],
    'active_end' => $activeHours['end'],
]);

//指紋の形を確認する（SHA-256 は 64 文字の16進数）
$sentFingerprint = $_POST['fingerprint'] ?? null;
if (!is_string($sentFingerprint) || preg_match('/\A[0-9a-f]{64}\z/', $sentFingerprint) !== 1) {
    renderMessagePage('確定できません', '確定する案の指定が正しくありません。', 422, $formUrl, REBUILD_FORM_LABEL);
    exit;
}

//今の日時（日本時間）。案の計算と、更新日時に使う
$nowDateTime = new DateTimeImmutable('now', new DateTimeZone('Asia/Tokyo'));
$now = $nowDateTime->format(STORED_DATE_TIME_FORMAT);

$connection = null;
try {
    $connection = getDatabaseConnection();
    $connection->beginTransaction();

    //1. DB から案をもう一度計算して、指紋を作る
    $plan = planScheduleRebuild(
        fetchRebuildTargetSchedules($connection, $nowDateTime),
        $nowDateTime,
        $activeHours['start'],
        $activeHours['end']
    );
    $currentFingerprint = createRebuildPlanFingerprint($plan, $activeHours['start'], $activeHours['end']);

    //2. 見せた案の指紋と比べる。違えば反映しない
    //hash_equals() は、ハッシュなどの文字列を比べるときの決まった関数（比べる時間から中身を推測されないようにできている）
    if (!hash_equals($currentFingerprint, $sentFingerprint)) {
        $connection->rollBack();
        renderMessagePage(
            '確定できませんでした',
            '案を見せたあとに予定が変わったため、反映しませんでした。もう一度、案を確かめてください。',
            409,
            $formUrl,
            '作り直しの案をもう一度見る'
        );
        exit;
    }

    //3. 動かす予定の日時を書きかえる
    //条件に「今の日時が案のときと同じ」「未完了・未削除・未再登録・印なし」も入れて、1件でも合わなければ全部取り消す
    $statement = $connection->prepare(
        "UPDATE schedules
         SET start_at = :new_start_at, end_at = :new_end_at, updated_at = :updated_at
         WHERE id = :id
           AND schedule_type = 'time_block'
           AND start_at = :start_at
           AND end_at = :end_at
           AND completed_at IS NULL
           AND deleted_at IS NULL
           AND rescheduled_at IS NULL
           AND allow_overlap = 0"
    );
    foreach ($plan['moves'] as $move) {
        $statement->execute([
            'new_start_at' => $move['new_start_at'],
            'new_end_at' => $move['new_end_at'],
            'updated_at' => $now,
            'id' => $move['id'],
            'start_at' => $move['start_at'],
            'end_at' => $move['end_at'],
        ]);
        if ($statement->rowCount() !== 1) {
            $connection->rollBack();
            renderMessagePage(
                '確定できませんでした',
                '反映している途中で予定が変わったため、すべて取り消しました。もう一度、案を確かめてください。',
                409,
                $formUrl,
                '作り直しの案をもう一度見る'
            );
            exit;
        }
    }

    $connection->commit();
} catch (PDOException $exception) {
    //途中でエラーになったら、ここまでの変更をすべて取り消す
    if ($connection instanceof PDO && $connection->inTransaction()) {
        $connection->rollBack();
    }
    error_log($exception->getMessage());
    renderMessagePage('確定に失敗しました', 'データベースの更新中にエラーが発生しました。', 500, $formUrl, REBUILD_FORM_LABEL);
    exit;
}

//反映できたら作り直しのページに戻る（再読み込みで二重送信しないように303でリダイレクト）
header('Location: ' . $formUrl . '&rebuilt=' . count($plan['moves']), true, 303);
exit;
