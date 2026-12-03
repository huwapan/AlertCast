<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

//テストする関数が入っているファイルを読み込む（どれも関数だけのファイルなので、読み込んでも処理は動かない）
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Data.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'schedule-planner.php';

//予定の作り直しの計算（src/schedule-planner.php）のテスト
//例は planMD/007_rebuild-schedule.md の「例」と同じ
final class SchedulePlannerTest extends TestCase
{
    //たいていの例で使う「今」（例の予定より前の日時）
    private const NOW = '2026-12-15 09:00:00';
    //活動時間の初期値（6:00〜24:00）
    private const DEFAULT_HOURS = [DEFAULT_ACTIVE_START_MINUTES, DEFAULT_ACTIVE_END_MINUTES];

    //テスト用の予定（DB の1行と同じ形）を作る
    private static function schedule(
        int $id,
        string $title,
        string $startAt,
        string $endAt,
        int $priority,
        int $allowOverlap = 0,
        ?string $completedAt = null
    ): array {
        return [
            'id' => $id,
            'title' => $title,
            'start_at' => $startAt,
            'end_at' => $endAt,
            'priority' => $priority,
            'allow_overlap' => $allowOverlap,
            'completed_at' => $completedAt,
        ];
    }

    //日本時間の日時を作る
    private static function at(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('Asia/Tokyo'));
    }

    //案を、比べやすい形にする
    //・動かす予定：タイトル => [新しい開始日時, 新しい終了日時]
    //・重ねたままにする予定：タイトル => 理由
    private static function summarize(array $plan): array
    {
        $moves = [];
        foreach ($plan['moves'] as $move) {
            $moves[$move['title']] = [$move['new_start_at'], $move['new_end_at']];
        }
        $stacked = [];
        foreach ($plan['stacked'] as $stackedSchedule) {
            $stacked[$stackedSchedule['title']] = $stackedSchedule['reason'];
        }
        ksort($moves);
        ksort($stacked);
        return ['moves' => $moves, 'stacked' => $stacked];
    }

    //いろいろな場面で、案が期待どおりになるか（場面は下の rebuildScenarioProvider() から1つずつ渡される）
    #[DataProvider('rebuildScenarioProvider')]
    public function testRebuildScenario(array $schedules, string $now, array $activeHours, array $expectedMoves, array $expectedStacked): void
    {
        $plan = planScheduleRebuild($schedules, self::at($now), $activeHours[0], $activeHours[1]);

        ksort($expectedMoves);
        ksort($expectedStacked);
        $this->assertSame(['moves' => $expectedMoves, 'stacked' => $expectedStacked], self::summarize($plan));
    }

    //場面の一覧：[予定, 今, 活動時間, 期待する「動かす予定」, 期待する「重ねたままにする予定」]
    public static function rebuildScenarioProvider(): array
    {
        return [
            '重なりがなければ何も動かない' => [
                [
                    self::schedule(1, 'A', '2026-12-20 10:00:00', '2026-12-20 11:00:00', 1),
                    self::schedule(2, 'B', '2026-12-20 13:00:00', '2026-12-20 14:00:00', 1),
                ],
                self::NOW, self::DEFAULT_HOURS, [], [],
            ],
            'ちょうど続いているだけなら重ならない' => [
                [
                    self::schedule(1, 'A', '2026-12-20 10:00:00', '2026-12-20 11:00:00', 2),
                    self::schedule(2, 'B', '2026-12-20 11:00:00', '2026-12-20 12:00:00', 1),
                ],
                self::NOW, self::DEFAULT_HOURS, [], [],
            ],
            '① 押し出す（例の A・B・C）' => [
                [
                    self::schedule(1, 'A', '2026-12-20 10:00:00', '2026-12-20 11:00:00', 3),
                    self::schedule(2, 'B', '2026-12-20 10:30:00', '2026-12-20 11:30:00', 2),
                    self::schedule(3, 'C', '2026-12-20 11:30:00', '2026-12-20 12:30:00', 1),
                ],
                self::NOW, self::DEFAULT_HOURS,
                [
                    'B' => ['2026-12-20 11:00:00', '2026-12-20 12:00:00'],
                    'C' => ['2026-12-20 12:00:00', '2026-12-20 13:00:00'],
                ],
                [],
            ],
            '① 同じ優先度なら押し出さない（例の D・E・F）' => [
                [
                    self::schedule(1, 'D', '2026-12-20 14:00:00', '2026-12-20 15:00:00', 2),
                    self::schedule(2, 'E', '2026-12-20 14:30:00', '2026-12-20 15:30:00', 2),
                    self::schedule(3, 'F', '2026-12-20 15:00:00', '2026-12-20 16:00:00', 2),
                ],
                self::NOW, self::DEFAULT_HOURS,
                ['E' => ['2026-12-20 16:00:00', '2026-12-20 17:00:00']],
                [],
            ],
            '同じ優先度・同じ開始なら、登録が早い（ID が小さい）ほうが残る' => [
                [
                    self::schedule(2, '後から登録', '2026-12-20 10:00:00', '2026-12-20 11:00:00', 1),
                    self::schedule(1, '先に登録', '2026-12-20 10:00:00', '2026-12-20 11:00:00', 1),
                ],
                self::NOW, self::DEFAULT_HOURS,
                ['後から登録' => ['2026-12-20 11:00:00', '2026-12-20 12:00:00']],
                [],
            ],
            '前には動かさない（元の開始日時より後だけを探す）' => [
                [
                    self::schedule(1, 'A', '2026-12-20 10:00:00', '2026-12-20 11:00:00', 2),
                    self::schedule(2, 'B', '2026-12-20 10:30:00', '2026-12-20 11:00:00', 1),
                ],
                self::NOW, self::DEFAULT_HOURS,
                ['B' => ['2026-12-20 11:00:00', '2026-12-20 11:30:00']],
                [],
            ],
            '活動時間の終わりを越えるなら、次の日の始まりへ（例の G・H）' => [
                [
                    self::schedule(1, 'G', '2026-12-20 23:00:00', '2026-12-21 00:00:00', 1),
                    self::schedule(2, 'H', '2026-12-20 23:30:00', '2026-12-20 23:45:00', 2),
                ],
                self::NOW, self::DEFAULT_HOURS,
                ['G' => ['2026-12-21 06:00:00', '2026-12-21 07:00:00']],
                [],
            ],
            '活動時間を変えると、動かす先も変わる（9:00〜17:30）' => [
                [
                    self::schedule(1, 'A', '2026-12-20 16:30:00', '2026-12-20 17:30:00', 2),
                    self::schedule(2, 'B', '2026-12-20 17:00:00', '2026-12-20 17:30:00', 1),
                ],
                self::NOW, [540, 1050],
                ['B' => ['2026-12-21 09:00:00', '2026-12-21 09:30:00']],
                [],
            ],
            '重ならない予定は、活動時間の外でも動かない' => [
                [
                    self::schedule(1, '夜中の予定', '2026-12-20 02:00:00', '2026-12-20 03:00:00', 1),
                ],
                self::NOW, self::DEFAULT_HOURS, [], [],
            ],
            '② 進行中の予定より高ければ重ね、低ければ動く（例の会議・電話・買い物）' => [
                [
                    self::schedule(1, '会議', '2026-12-22 10:00:00', '2026-12-22 12:00:00', 2),
                    self::schedule(2, '電話', '2026-12-22 11:00:00', '2026-12-22 11:30:00', 3),
                    self::schedule(3, '買い物', '2026-12-22 11:30:00', '2026-12-22 12:30:00', 1),
                ],
                '2026-12-22 10:15:00', self::DEFAULT_HOURS,
                ['買い物' => ['2026-12-22 12:00:00', '2026-12-22 13:00:00']],
                ['電話' => STACK_REASON_IN_PROGRESS],
            ],
            '② 進行中の予定と同じ優先度なら、これからの予定が動く' => [
                [
                    self::schedule(1, '会議', '2026-12-22 10:00:00', '2026-12-22 12:00:00', 2),
                    self::schedule(2, '作業', '2026-12-22 11:00:00', '2026-12-22 11:30:00', 2),
                ],
                '2026-12-22 10:15:00', self::DEFAULT_HOURS,
                ['作業' => ['2026-12-22 12:00:00', '2026-12-22 12:30:00']],
                [],
            ],
            '③ 印のある予定は動かさず、押し出さない（例の学園祭・受付当番）' => [
                [
                    self::schedule(1, '学園祭', '2026-12-27 11:00:00', '2026-12-27 16:00:00', 5, 1),
                    self::schedule(2, '受付当番', '2026-12-27 13:00:00', '2026-12-27 14:00:00', 3),
                ],
                self::NOW, self::DEFAULT_HOURS, [], [],
            ],
            '③ 印のある予定は、優先度が低くても動かない' => [
                [
                    self::schedule(1, '学園祭', '2026-12-27 11:00:00', '2026-12-27 16:00:00', 1, 1),
                    self::schedule(2, '受付当番', '2026-12-27 13:00:00', '2026-12-27 14:00:00', 3),
                ],
                self::NOW, self::DEFAULT_HOURS, [], [],
            ],
            '④ 完了済みの予定は時間をふさがない' => [
                [
                    self::schedule(1, '早めに終えた予定', '2026-12-20 10:00:00', '2026-12-20 11:00:00', 5, 0, '2026-12-14 20:00:00'),
                    self::schedule(2, '買い物', '2026-12-20 10:00:00', '2026-12-20 11:00:00', 1),
                ],
                self::NOW, self::DEFAULT_HOURS, [], [],
            ],
            '⑤ 活動時間より長い予定は、入れる場所がないので重ねる' => [
                [
                    self::schedule(1, 'A', '2026-12-20 10:00:00', '2026-12-20 11:00:00', 3),
                    self::schedule(2, '20時間の予定', '2026-12-20 10:30:00', '2026-12-21 06:30:00', 1),
                ],
                self::NOW, self::DEFAULT_HOURS,
                [],
                ['20時間の予定' => STACK_REASON_NO_SLOT],
            ],
            '⑤ 入れられない予定も、優先度の低い予定を押し出す（A・X・Y）' => [
                [
                    self::schedule(1, 'A', '2026-12-20 10:00:00', '2026-12-20 11:00:00', 3),
                    self::schedule(2, 'X', '2026-12-20 10:30:00', '2026-12-21 06:30:00', 2),
                    self::schedule(3, 'Y', '2026-12-20 11:00:00', '2026-12-20 12:00:00', 1),
                ],
                self::NOW, self::DEFAULT_HOURS,
                ['Y' => ['2026-12-21 06:30:00', '2026-12-21 07:30:00']],
                ['X' => STACK_REASON_NO_SLOT],
            ],
            'もう終わった予定は対象外' => [
                [
                    self::schedule(1, '終わった予定', '2026-12-10 10:00:00', '2026-12-10 11:00:00', 1),
                    self::schedule(2, '先の予定', '2026-12-20 10:00:00', '2026-12-20 11:00:00', 1),
                ],
                self::NOW, self::DEFAULT_HOURS, [], [],
            ],
        ];
    }

    //動かす予定には、今の日時と「重なっていた予定」も入る。押し出されたときは、相手が「動かした予定」と分かる
    public function testMoveDescribesOriginalTimeAndConflicts(): void
    {
        $plan = planScheduleRebuild(
            [
                self::schedule(1, 'A', '2026-12-20 10:00:00', '2026-12-20 11:00:00', 3),
                self::schedule(2, 'B', '2026-12-20 10:30:00', '2026-12-20 11:30:00', 2),
                self::schedule(3, 'C', '2026-12-20 11:30:00', '2026-12-20 12:30:00', 1),
            ],
            self::at(self::NOW),
            DEFAULT_ACTIVE_START_MINUTES,
            DEFAULT_ACTIVE_END_MINUTES
        );

        //決めた順（優先度の高い順）に並ぶ
        $this->assertSame(['B', 'C'], array_column($plan['moves'], 'title'));

        $moveC = $plan['moves'][1];
        $this->assertSame('2026-12-20 11:30:00', $moveC['start_at']);
        $this->assertSame('2026-12-20 12:30:00', $moveC['end_at']);
        //C は、動いてきた B（11:00〜12:00）に押し出された
        $this->assertSame(
            [[
                'id' => 2,
                'title' => 'B',
                'start_at' => '2026-12-20 11:00:00',
                'end_at' => '2026-12-20 12:00:00',
                'moved' => true,
                'in_progress' => false,
            ]],
            $moveC['conflicts']
        );
    }

    //重ねたままにする予定（進行中）には、重なっている進行中の予定が入る
    public function testStackedInProgressDescribesInProgressConflict(): void
    {
        $plan = planScheduleRebuild(
            [
                self::schedule(1, '会議', '2026-12-22 10:00:00', '2026-12-22 12:00:00', 2),
                self::schedule(2, '電話', '2026-12-22 11:00:00', '2026-12-22 11:30:00', 3),
            ],
            self::at('2026-12-22 10:15:00'),
            DEFAULT_ACTIVE_START_MINUTES,
            DEFAULT_ACTIVE_END_MINUTES
        );

        $this->assertCount(1, $plan['stacked']);
        $conflict = $plan['stacked'][0]['conflicts'][0];
        $this->assertSame('会議', $conflict['title']);
        $this->assertTrue($conflict['in_progress']);
        $this->assertFalse($conflict['moved']);
    }

    //30日の境目：30日後の同じ時刻までに空きがあれば動き、なければ「入れられない」
    public function testSearchLimitIsThirtyDaysFromOriginalStart(): void
    {
        //活動時間を 6:00〜7:00 の1時間にして、毎朝 6:00〜7:00 に優先度の高い予定を入れておく
        $makeSchedules = function (int $blockedDays): array {
            $schedules = [self::schedule(1, '朝の予定', '2026-12-20 06:00:00', '2026-12-20 07:00:00', 1)];
            for ($day = 0; $day < $blockedDays; $day++) {
                $date = self::at('2026-12-20')->modify('+' . $day . ' days')->format('Y-m-d');
                $schedules[] = self::schedule(100 + $day, '毎朝の用事' . $day, $date . ' 06:00:00', $date . ' 07:00:00', 2);
            }
            return $schedules;
        };

        //12/20〜1/18 の30日間がふさがっている → 30日後の 1/19 6:00 に入る
        $plan = planScheduleRebuild($makeSchedules(30), self::at(self::NOW), 360, 420);
        $this->assertSame(['朝の予定' => ['2027-01-19 06:00:00', '2027-01-19 07:00:00']], self::summarize($plan)['moves']);

        //1/19 もふさがっている → 30日以内に空きがないので「入れられない」
        $plan = planScheduleRebuild($makeSchedules(31), self::at(self::NOW), 360, 420);
        $this->assertSame([], $plan['moves']);
        $this->assertSame(['朝の予定' => STACK_REASON_NO_SLOT], self::summarize($plan)['stacked']);
    }

    //指紋：同じ案なら同じ文字列、動かす予定や活動時間が1つでも違えば違う文字列
    public function testFingerprintChangesWhenPlanOrHoursChange(): void
    {
        $schedules = [
            self::schedule(1, 'A', '2026-12-20 10:00:00', '2026-12-20 11:00:00', 3),
            self::schedule(2, 'B', '2026-12-20 10:30:00', '2026-12-20 11:30:00', 2),
        ];
        $plan = planScheduleRebuild($schedules, self::at(self::NOW), 360, 1440);
        $fingerprint = createRebuildPlanFingerprint($plan, 360, 1440);

        //SHA-256 は 64 文字の16進数
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $fingerprint);
        //同じ予定・同じ活動時間なら、何度作っても同じ
        $this->assertSame($fingerprint, createRebuildPlanFingerprint(planScheduleRebuild($schedules, self::at(self::NOW), 360, 1440), 360, 1440));

        //A の時間が変わって、B の行き先が変わると違う
        $changedSchedules = $schedules;
        $changedSchedules[0]['end_at'] = '2026-12-20 11:30:00';
        $changedPlan = planScheduleRebuild($changedSchedules, self::at(self::NOW), 360, 1440);
        $this->assertNotSame($fingerprint, createRebuildPlanFingerprint($changedPlan, 360, 1440));

        //活動時間が違うと違う（案の中身が同じでも）
        $this->assertNotSame($fingerprint, createRebuildPlanFingerprint($plan, 420, 1440));
    }

    //活動時間の入力チェック：正しい入力
    #[DataProvider('validActiveHoursProvider')]
    public function testValidActiveHours(string $start, string $end, array $expected): void
    {
        $this->assertSame($expected, validateActiveHoursInput(['active_start' => $start, 'active_end' => $end]));
    }

    public static function validActiveHoursProvider(): array
    {
        return [
            '初期値（6:00〜24:00）' => ['360', '1440', ['start' => 360, 'end' => 1440]],
            'いちばん短い（0:00〜0:30）' => ['0', '30', ['start' => 0, 'end' => 30]],
            'いちばん遅い始まり（23:30〜24:00）' => ['1410', '1440', ['start' => 1410, 'end' => 1440]],
            '30分の時刻（9:00〜17:30）' => ['540', '1050', ['start' => 540, 'end' => 1050]],
        ];
    }

    //活動時間の入力チェック：正しくない入力
    #[DataProvider('invalidActiveHoursProvider')]
    public function testInvalidActiveHours(array $input, string $expectedMessage): void
    {
        $this->assertSame($expectedMessage, validateActiveHoursInput($input));
    }

    public static function invalidActiveHoursProvider(): array
    {
        return [
            '選ばれていない' => [[], '活動時間を選んでください。'],
            '数字ではない' => [['active_start' => 'six', 'active_end' => '1440'], '活動時間を正しく選んでください。'],
            '30分単位ではない' => [['active_start' => '345', 'active_end' => '1440'], '活動時間を正しく選んでください。'],
            '始まりが 24:00' => [['active_start' => '1440', 'active_end' => '1440'], '活動時間を正しく選んでください。'],
            '終わりが 0:00' => [['active_start' => '0', 'active_end' => '0'], '活動時間を正しく選んでください。'],
            '終わりが 24:00 より後' => [['active_start' => '360', 'active_end' => '1470'], '活動時間を正しく選んでください。'],
            '始まりと終わりが同じ' => [['active_start' => '600', 'active_end' => '600'], '活動時間の終わりは、始まりより後にしてください。'],
            '終わりが始まりより前（日をまたぐ）' => [['active_start' => '1320', 'active_end' => '360'], '活動時間の終わりは、始まりより後にしてください。'],
        ];
    }

    //選べる時刻と、時刻の文字
    public function testActiveHourOptionsAndClockFormat(): void
    {
        $this->assertCount(48, listActiveStartOptions());
        $this->assertSame(0, listActiveStartOptions()[0]);
        $this->assertSame(1410, listActiveStartOptions()[47]);
        $this->assertSame(30, listActiveEndOptions()[0]);
        $this->assertSame(1440, listActiveEndOptions()[47]);

        $this->assertSame('6:00', formatMinutesAsClock(360));
        $this->assertSame('17:30', formatMinutesAsClock(1050));
        $this->assertSame('24:00', formatMinutesAsClock(1440));
    }

    //DB から取り出す関数：削除済み・再登録済み・終わった予定だけを除く（完了済み・印あり・進行中は取り出す）
    public function testFetchRebuildTargetSchedulesExcludesDeletedRescheduledAndEnded(): void
    {
        $connection = new PDO('sqlite::memory:');
        $connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $connection->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        applyDatabaseMigrations($connection, dirname(__DIR__));

        $insert = $connection->prepare(
            "INSERT INTO schedules (title, schedule_type, start_at, end_at, priority, allow_overlap, completed_at, deleted_at, rescheduled_at, created_at, updated_at)
             VALUES (:title, 'time_block', :start_at, :end_at, 1, :allow_overlap, :completed_at, :deleted_at, :rescheduled_at, '2026-12-01 00:00:00', '2026-12-01 00:00:00')"
        );
        $rows = [
            ['ふつう', '2026-12-20 10:00:00', '2026-12-20 11:00:00', 0, null, null, null],
            ['進行中', '2026-12-15 08:00:00', '2026-12-15 10:00:00', 0, null, null, null],
            ['完了済み', '2026-12-20 12:00:00', '2026-12-20 13:00:00', 0, '2026-12-14 10:00:00', null, null],
            ['印あり', '2026-12-20 14:00:00', '2026-12-20 15:00:00', 1, null, null, null],
            ['削除済み', '2026-12-20 16:00:00', '2026-12-20 17:00:00', 0, null, '2026-12-14 10:00:00', null],
            ['再登録済み', '2026-12-01 10:00:00', '2026-12-01 11:00:00', 0, null, null, '2026-12-03 10:00:00'],
            ['終わった', '2026-12-10 10:00:00', '2026-12-10 11:00:00', 0, null, null, null],
        ];
        foreach ($rows as [$title, $startAt, $endAt, $allowOverlap, $completedAt, $deletedAt, $rescheduledAt]) {
            $insert->execute([
                'title' => $title, 'start_at' => $startAt, 'end_at' => $endAt, 'allow_overlap' => $allowOverlap,
                'completed_at' => $completedAt, 'deleted_at' => $deletedAt, 'rescheduled_at' => $rescheduledAt,
            ]);
        }

        $fetched = fetchRebuildTargetSchedules($connection, self::at(self::NOW));
        $this->assertSame(['ふつう', '進行中', '完了済み', '印あり'], array_column($fetched, 'title'));
    }
}
