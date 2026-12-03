<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

//テストする関数が入っているファイルを読み込む（どれも関数だけのファイルなので、読み込んでも処理は動かない）
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Data.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'schedule-repository.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'schedule-reminder.php';

//予定の保存（src/schedule-repository.php）と、DB の列の決まり（マイグレーション）のテスト
//本物の DB は使わず、テストごとにメモリ上に新しい DB を作る（テストが終わると消える）
final class ScheduleRepositoryTest extends TestCase
{
    private PDO $connection;

    //setUp() は、各テストの前に毎回呼ばれる。テストどうしが影響し合わないように、毎回まっさらな DB を作る
    protected function setUp(): void
    {
        $this->connection = new PDO('sqlite::memory:');
        $this->connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->connection->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->connection->exec('PRAGMA foreign_keys = ON');
        //database/migrations の SQL をすべて当てて、本物と同じ形のテーブルを作る
        applyDatabaseMigrations($this->connection, dirname(__DIR__));
    }

    //保存したい予定（validateTimeBlockInput() が返す形）を作る
    private function makeSchedule(int $allowOverlap): array
    {
        return [
            'title' => '旅行',
            'start_at' => '2026-12-26 09:00:00',
            'end_at' => '2026-12-28 18:00:00',
            'priority' => 2,
            'allow_overlap' => $allowOverlap,
        ];
    }

    //保存した予定を ID で取り出す
    private function fetchStoredSchedule(int $id): array
    {
        $statement = $this->connection->prepare('SELECT * FROM schedules WHERE id = :id');
        $statement->execute(['id' => $id]);
        return $statement->fetch();
    }

    //「ほかの予定と重ねる」の印あり・なしが、そのとおりに保存される
    public function testInsertStoresAllowOverlap(): void
    {
        $withMarkId = insertTimeBlockSchedule($this->connection, $this->makeSchedule(1), '2026-12-03 10:00:00');
        $withoutMarkId = insertTimeBlockSchedule($this->connection, $this->makeSchedule(0), '2026-12-03 10:00:00');

        $this->assertSame(1, $this->fetchStoredSchedule($withMarkId)['allow_overlap']);
        $this->assertSame(0, $this->fetchStoredSchedule($withoutMarkId)['allow_overlap']);
    }

    //保存した予定の、ほかの列も正しく入っている
    public function testInsertStoresOtherColumns(): void
    {
        $id = insertTimeBlockSchedule($this->connection, $this->makeSchedule(0), '2026-12-03 10:00:00');
        $stored = $this->fetchStoredSchedule($id);

        $this->assertSame('旅行', $stored['title']);
        $this->assertSame('time_block', $stored['schedule_type']);
        $this->assertSame('2026-12-26 09:00:00', $stored['start_at']);
        $this->assertSame('2026-12-28 18:00:00', $stored['end_at']);
        $this->assertSame(2, $stored['priority']);
        $this->assertNull($stored['rescheduled_from_id']);
        $this->assertSame('2026-12-03 10:00:00', $stored['created_at']);
        $this->assertSame('2026-12-03 10:00:00', $stored['updated_at']);
    }

    //印の列には 0 と 1 しか入らない（マイグレーション 005 の CHECK 制約）
    public function testAllowOverlapAcceptsOnlyZeroOrOne(): void
    {
        $id = insertTimeBlockSchedule($this->connection, $this->makeSchedule(0), '2026-12-03 10:00:00');

        //この次の行で PDOException（DB のエラー）が起きることを期待する。起きなければテストは失敗する
        $this->expectException(PDOException::class);
        $this->connection->exec('UPDATE schedules SET allow_overlap = 2 WHERE id = ' . $id);
    }

    //再登録できる予定を取り出すとき、印も一緒に取り出す（再登録フォームに元の印を入れておくため）
    public function testFetchOverdueScheduleByIdIncludesAllowOverlap(): void
    {
        //終了から1日以上たった、期限を超過した予定を保存する
        $schedule = $this->makeSchedule(1);
        $schedule['start_at'] = '2026-12-01 09:00:00';
        $schedule['end_at'] = '2026-12-01 10:00:00';
        $id = insertTimeBlockSchedule($this->connection, $schedule, '2026-11-30 10:00:00');

        $now = new DateTimeImmutable('2026-12-03 10:00:00', new DateTimeZone('Asia/Tokyo'));
        $overdue = fetchOverdueScheduleById($this->connection, $id, $now);

        $this->assertIsArray($overdue);
        $this->assertSame(1, $overdue['allow_overlap']);
    }
}
