<?php
declare(strict_types=1);

//保存の日時の形（STORED_DATE_TIME_FORMAT）は schedule-reminder.php のものを使う
require_once __DIR__ . DIRECTORY_SEPARATOR . 'schedule-reminder.php';

//予定の作り直し（planMD/007）の計算をまとめたファイル
//中心は DB を使わない関数 planScheduleRebuild()。予定の配列・今の日時・活動時間を受け取って、案を返すだけ
//・同じ入力なら必ず同じ結果になるので、いろいろなパターンをテストしやすい
//・発表のあとにカレンダーを作るときも、カレンダーから呼ぶ API でそのまま使える
//
//ルール（くわしくは planMD/007_rebuild-schedule.md）
//・基本：優先度の高い予定が時間を取り、低い予定は空いている時間へ動く。同じ優先度なら開始が早いほうが残る
//・①：動かした予定のほうが優先度が高ければ、行き先にある予定を押し出す。同じ優先度なら押し出さない
//・②：進行中の予定は動かせない。これからの予定のほうが優先度が高ければ重ねる。低ければ（同じでも）動く
//・③：「ほかの予定と重ねる」の印がある予定は、作り直しではないものとして扱う
//・④：完了済みの予定も、作り直しではないものとして扱う
//・⑤：入れる場所がない予定は、元の時間のまま重ねる。それより優先度の低い予定は、その時間を避ける

//活動時間の初期値（0:00 からの分。6:00〜24:00）と、選べる単位（30分）
const DEFAULT_ACTIVE_START_MINUTES = 360;
const DEFAULT_ACTIVE_END_MINUTES = 1440;
const ACTIVE_HOURS_STEP_MINUTES = 30;
const MINUTES_PER_DAY = 1440;

//動かす先を探す期間（元の開始日時から30日以内に始まる時間）
const REBUILD_SEARCH_PERIOD = 'P30D';

//重ねたままにする理由
const STACK_REASON_IN_PROGRESS = 'in_progress';  //進行中の予定は動かせないため（②）
const STACK_REASON_NO_SLOT = 'no_slot';          //入れる場所が見つからなかったため（⑤）

//作り直しの対象になりうる予定を DB から取り出す
//削除済み・再登録済み・もう終わった予定だけを除く
//完了済み・印のある予定・進行中の予定の扱いは planScheduleRebuild() で決める（ルールを1か所にまとめてテストするため）
function fetchRebuildTargetSchedules(PDO $connection, DateTimeImmutable $now): array
{
    $statement = $connection->prepare(
        "SELECT id, title, start_at, end_at, priority, allow_overlap, completed_at
         FROM schedules
         WHERE schedule_type = 'time_block'
           AND deleted_at IS NULL
           AND rescheduled_at IS NULL
           AND end_at > :now
         ORDER BY id ASC"
    );
    $statement->execute(['now' => $now->format(STORED_DATE_TIME_FORMAT)]);
    return $statement->fetchAll();
}

//作り直しの案を作る（DB を使わない関数）
//・$schedules：予定の配列（id, title, start_at, end_at, priority, allow_overlap, completed_at）
//・$now：今の日時
//・$activeStartMinutes / $activeEndMinutes：活動時間（0:00 からの分。例：6:00〜24:00 なら 360 と 1440）
//戻り値：['moves' => 動かす予定の一覧, 'stacked' => 重ねたままにする予定の一覧]（どちらも決めた順）
function planScheduleRebuild(array $schedules, DateTimeImmutable $now, int $activeStartMinutes, int $activeEndMinutes): array
{
    $nowTimestamp = $now->getTimestamp();
    //決まった予定（あとから決める予定は、この時間を避ける）
    $placedItems = [];
    //これからの予定（まだ始まっていない予定）
    $futureItems = [];

    foreach ($schedules as $schedule) {
        //③④ 印のある予定と完了済みの予定は、作り直しではないものとして扱う（動かさず、時間もふさがない）
        if ((int) $schedule['allow_overlap'] === 1 || $schedule['completed_at'] !== null) {
            continue;
        }
        $item = createPlannerItem($schedule);
        //もう終わった予定（期限超過など）は動かさない
        if ($item['end'] <= $nowTimestamp) {
            continue;
        }
        //② 進行中の予定は動かせないので、最初から「決まった予定」にする
        if ($item['start'] <= $nowTimestamp) {
            $item['in_progress'] = true;
            $placedItems[] = $item;
            continue;
        }
        $futureItems[] = $item;
    }

    //優先度の高い順（数字が大きいほど高い）に並べる。同じ優先度なら開始が早い順、それも同じなら ID の小さい順（登録が早い順）
    //配列どうしを <=> で比べると、1つ目の値から順に比べてくれる
    usort(
        $futureItems,
        fn (array $a, array $b): int => [$b['priority'], $a['start'], $a['id']] <=> [$a['priority'], $b['start'], $b['id']]
    );

    $moves = [];
    $stacked = [];
    foreach ($futureItems as $index => $item) {
        //今の時間で重なっている「決まった予定」を、ふさぐ予定（優先度が同じか高い）と、
        //優先度の低い進行中の予定（重ねるだけで、ふさがない）に分ける
        $blockingItems = [];
        $lowerInProgressItems = [];
        foreach ($placedItems as $placedItem) {
            if (!plannerIntervalsOverlap($item['start'], $item['end'], $placedItem['start'], $placedItem['end'])) {
                continue;
            }
            if ($placedItem['priority'] >= $item['priority']) {
                $blockingItems[] = $placedItem;
            } elseif ($placedItem['in_progress']) {
                $lowerInProgressItems[] = $placedItem;
            }
        }

        //ふさぐ予定と重なっていなければ、そのままにする
        if ($blockingItems === []) {
            $placedItems[] = $item;
            //② 優先度の低い進行中の予定と重なっているときは「重ねる」として記録する
            if ($lowerInProgressItems !== []) {
                $stacked[] = describeStackedItem($item, STACK_REASON_IN_PROGRESS, $lowerInProgressItems);
            }
            continue;
        }

        //動かす先で避ける予定
        //・決まった予定のうち、優先度が同じか高い予定（優先度の低い進行中の予定には重ねてよい）
        //・まだ決めていない、同じ優先度の予定の今の時間（①「同じ優先度なら押し出さない」）
        //まだ決めていない、優先度の低い予定は気にしない。あとでその予定を決めるときに押し出される（①）
        $avoidItems = array_values(array_filter(
            $placedItems,
            fn (array $placedItem): bool => $placedItem['priority'] >= $item['priority']
        ));
        foreach (array_slice($futureItems, $index + 1) as $laterItem) {
            if ($laterItem['priority'] === $item['priority']) {
                $avoidItems[] = $laterItem;
            }
        }

        $duration = $item['end'] - $item['start'];
        $newStart = findEarliestRebuildSlot($item['start'], $duration, $avoidItems, $activeStartMinutes, $activeEndMinutes);

        //⑤ 入れる場所が見つからなければ、元の時間のまま重ねる（決まった予定にして、優先度の低い予定には避けてもらう）
        if ($newStart === null) {
            $placedItems[] = $item;
            $stacked[] = describeStackedItem($item, STACK_REASON_NO_SLOT, $blockingItems);
            continue;
        }

        //見つかった時間へ動かす
        $movedItem = $item;
        $movedItem['start'] = $newStart;
        $movedItem['end'] = $newStart + $duration;
        $movedItem['moved'] = true;
        $placedItems[] = $movedItem;
        $moves[] = [
            'id' => $item['id'],
            'title' => $item['title'],
            'priority' => $item['priority'],
            'start_at' => $item['start_at'],
            'end_at' => $item['end_at'],
            'new_start_at' => formatPlannerTimestamp($movedItem['start']),
            'new_end_at' => formatPlannerTimestamp($movedItem['end']),
            'conflicts' => describePlannerConflicts($blockingItems),
        ];
    }

    return ['moves' => $moves, 'stacked' => $stacked];
}

//元の開始日時より後で、活動時間の中のいちばん早い空き時間を探して、開始日時（タイムスタンプ）を返す
//見つからなければ null を返す
//候補になる開始日時は「元の開始日時」「避ける予定の終了日時」「各日の活動時間の始まり」の3つだけ
//（いちばん早い空き時間は必ずこのどれかから始まる。それより少しでも早くすると、別の予定か活動時間の始まりにぶつかるため）
function findEarliestRebuildSlot(int $originalStart, int $duration, array $avoidItems, int $activeStartMinutes, int $activeEndMinutes): ?int
{
    $originalStartDateTime = (new DateTimeImmutable('@' . $originalStart))->setTimezone(plannerTimeZone());
    //元の開始日時から30日以内に始まる時間だけを探す
    $latestStart = $originalStartDateTime->add(new DateInterval(REBUILD_SEARCH_PERIOD))->getTimestamp();

    $candidates = [$originalStart];
    foreach ($avoidItems as $avoidItem) {
        $candidates[] = $avoidItem['end'];
    }
    //元の開始日の 0:00 から、30日後の日まで、毎日の活動時間の始まりを候補にする
    for ($day = $originalStartDateTime->setTime(0, 0); $day->getTimestamp() <= $latestStart; $day = $day->add(new DateInterval('P1D'))) {
        $candidates[] = $day->getTimestamp() + $activeStartMinutes * 60;
    }

    //元の開始日時より前と、30日より後の候補は捨て、早い順に並べる
    $candidates = array_unique(array_filter(
        $candidates,
        fn (int $candidate): bool => $candidate >= $originalStart && $candidate <= $latestStart
    ));
    sort($candidates);

    foreach ($candidates as $candidate) {
        if (!fitsInActiveHours($candidate, $duration, $activeStartMinutes, $activeEndMinutes)) {
            continue;
        }
        $overlapsAvoidItem = false;
        foreach ($avoidItems as $avoidItem) {
            if (plannerIntervalsOverlap($candidate, $candidate + $duration, $avoidItem['start'], $avoidItem['end'])) {
                $overlapsAvoidItem = true;
                break;
            }
        }
        if (!$overlapsAvoidItem) {
            return $candidate;
        }
    }
    return null;
}

//開始日時から予定の長さぶんが、その日の活動時間の中にまるごと入るか
//活動時間の終わりが 24:00（1440分）のときは、翌日の 0:00 までに終わればよい
function fitsInActiveHours(int $start, int $duration, int $activeStartMinutes, int $activeEndMinutes): bool
{
    $dayStart = (new DateTimeImmutable('@' . $start))->setTimezone(plannerTimeZone())->setTime(0, 0)->getTimestamp();
    return $start >= $dayStart + $activeStartMinutes * 60
        && $start + $duration <= $dayStart + $activeEndMinutes * 60;
}

//2つの時間が重なっているか
//片方の終了日時と、もう片方の開始日時が同じ（10:00 に終わって 10:00 に始まる）ときは重ならないとする
function plannerIntervalsOverlap(int $startA, int $endA, int $startB, int $endB): bool
{
    return $startA < $endB && $startB < $endA;
}

//DB の予定（1行）を、計算に使う形にする（日時はタイムスタンプ＝1970年からの秒数にして、足し算や比べっこをしやすくする）
function createPlannerItem(array $schedule): array
{
    return [
        'id' => (int) $schedule['id'],
        'title' => (string) $schedule['title'],
        'priority' => (int) $schedule['priority'],
        'start_at' => (string) $schedule['start_at'],
        'end_at' => (string) $schedule['end_at'],
        'start' => parsePlannerDateTime((string) $schedule['start_at']),
        'end' => parsePlannerDateTime((string) $schedule['end_at']),
        'in_progress' => false,
        'moved' => false,
    ];
}

//重ねたままにする予定を、案の表に出す形にする
function describeStackedItem(array $item, string $reason, array $conflictItems): array
{
    return [
        'id' => $item['id'],
        'title' => $item['title'],
        'priority' => $item['priority'],
        'start_at' => $item['start_at'],
        'end_at' => $item['end_at'],
        'reason' => $reason,
        'conflicts' => describePlannerConflicts($conflictItems),
    ];
}

//重なっていた予定を、案の表に出す形にする
//moved：動かした予定（押し出されたとき）。日時は動かした先の日時
//in_progress：進行中の予定
function describePlannerConflicts(array $items): array
{
    return array_map(
        fn (array $item): array => [
            'id' => $item['id'],
            'title' => $item['title'],
            'start_at' => formatPlannerTimestamp($item['start']),
            'end_at' => formatPlannerTimestamp($item['end']),
            'moved' => $item['moved'],
            'in_progress' => $item['in_progress'],
        ],
        $items
    );
}

//保存されている日時（日本時間の YYYY-MM-DD HH:MM:SS）を、タイムスタンプにする
function parsePlannerDateTime(string $storedValue): int
{
    $dateTime = DateTimeImmutable::createFromFormat('!' . STORED_DATE_TIME_FORMAT, $storedValue, plannerTimeZone());
    if ($dateTime === false) {
        throw new InvalidArgumentException('予定の日時の形が正しくありません: ' . $storedValue);
    }
    return $dateTime->getTimestamp();
}

//タイムスタンプを、保存の形（日本時間の YYYY-MM-DD HH:MM:SS）にする
function formatPlannerTimestamp(int $timestamp): string
{
    return (new DateTimeImmutable('@' . $timestamp))->setTimezone(plannerTimeZone())->format(STORED_DATE_TIME_FORMAT);
}

//作り直しで使うタイムゾーン（日本時間）
function plannerTimeZone(): DateTimeZone
{
    return new DateTimeZone('Asia/Tokyo');
}

//案の「指紋」（ハッシュ）を作る
//動かす予定（ID・今の日時・新しい日時）と活動時間が1つでも違えば、まったく違う文字列になる
//確定のときに案を計算し直して指紋を比べ、見せた案と同じものだけを反映するために使う
function createRebuildPlanFingerprint(array $plan, int $activeStartMinutes, int $activeEndMinutes): string
{
    $moves = array_map(
        fn (array $move): array => [$move['id'], $move['start_at'], $move['end_at'], $move['new_start_at'], $move['new_end_at']],
        $plan['moves']
    );
    $content = json_encode(
        ['active_hours' => [$activeStartMinutes, $activeEndMinutes], 'moves' => $moves],
        JSON_THROW_ON_ERROR
    );
    //SHA-256：中身から 64 文字の16進数を作るハッシュ関数
    return hash('sha256', $content);
}

//活動時間の入力（active_start・active_end。0:00 からの分）をチェックする
//正しければ ['start' => 分, 'end' => 分] を、正しくなければエラーメッセージの文字列を返す
//・30分単位で、始まりは 0:00〜23:30、終わりは 0:30〜24:00、始まり < 終わり
function validateActiveHoursInput(array $input): array|string
{
    $start = $input['active_start'] ?? null;
    $end = $input['active_end'] ?? null;
    if (!is_string($start) || !is_string($end)) {
        return '活動時間を選んでください。';
    }

    $startMinutes = filter_var($start, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => MINUTES_PER_DAY - ACTIVE_HOURS_STEP_MINUTES]]);
    $endMinutes = filter_var($end, FILTER_VALIDATE_INT, ['options' => ['min_range' => ACTIVE_HOURS_STEP_MINUTES, 'max_range' => MINUTES_PER_DAY]]);
    if (
        $startMinutes === false
        || $endMinutes === false
        || $startMinutes % ACTIVE_HOURS_STEP_MINUTES !== 0
        || $endMinutes % ACTIVE_HOURS_STEP_MINUTES !== 0
    ) {
        return '活動時間を正しく選んでください。';
    }

    if ($startMinutes >= $endMinutes) {
        return '活動時間の終わりは、始まりより後にしてください。';
    }

    return ['start' => $startMinutes, 'end' => $endMinutes];
}

//活動時間の始まりとして選べる時刻（0:00〜23:30 を30分ごと。0:00 からの分）
function listActiveStartOptions(): array
{
    return range(0, MINUTES_PER_DAY - ACTIVE_HOURS_STEP_MINUTES, ACTIVE_HOURS_STEP_MINUTES);
}

//活動時間の終わりとして選べる時刻（0:30〜24:00 を30分ごと。0:00 からの分）
function listActiveEndOptions(): array
{
    return range(ACTIVE_HOURS_STEP_MINUTES, MINUTES_PER_DAY, ACTIVE_HOURS_STEP_MINUTES);
}

//0:00 からの分を「6:00」「24:00」のような時刻の文字にする
function formatMinutesAsClock(int $minutes): string
{
    return sprintf('%d:%02d', intdiv($minutes, 60), $minutes % 60);
}
