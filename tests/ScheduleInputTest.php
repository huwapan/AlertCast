<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

//テストする関数が入っているファイルを読み込む（関数だけのファイルなので、読み込んでも処理は動かない）
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'schedule-input.php';

//時間指定予定の入力チェック（src/schedule-input.php）のテスト
//・test から始まるメソッドが、1つのテストになる
//・assertSame(期待する値, 実際の値) で、2つが「型も含めて同じ」かを確かめる
final class ScheduleInputTest extends TestCase
{
    //正しい入力なら、保存する形に直した値の配列が返る
    public function testValidInputIsNormalized(): void
    {
        $result = validateTimeBlockInput([
            'title' => '  買い物  ',
            'start_at' => '2026-12-20T10:00',
            'end_at' => '2026-12-20T11:30',
            'priority' => '3',
        ]);

        $this->assertSame(
            [
                'title' => '買い物',                     //前後の空白を取る
                'start_at' => '2026-12-20 10:00:00',      //保存用の形にする
                'end_at' => '2026-12-20 11:30:00',
                'priority' => 3,                          //文字ではなく整数にする
                'allow_overlap' => 0,                     //チェックボックスが送られてこなければ印なし
            ],
            $result
        );
    }

    //「ほかの予定と重ねる」にチェックが入っていれば（値が '1'）、印あり（1）になる
    public function testAllowOverlapCheckedBecomesOne(): void
    {
        $result = validateTimeBlockInput([
            'title' => '旅行',
            'start_at' => '2026-12-26T09:00',
            'end_at' => '2026-12-28T18:00',
            'priority' => '2',
            'allow_overlap' => '1',
        ]);

        $this->assertIsArray($result);
        $this->assertSame(1, $result['allow_overlap']);
    }

    //優先度には上限がない（大きな数でも通る）
    public function testPriorityHasNoUpperLimit(): void
    {
        $result = validateTimeBlockInput([
            'title' => '大事な予定',
            'start_at' => '2026-12-20T10:00',
            'end_at' => '2026-12-20T11:00',
            'priority' => '1000000',
        ]);

        $this->assertIsArray($result);
        $this->assertSame(1000000, $result['priority']);
    }

    //正しくない入力なら、エラーメッセージ（文字列）が返る
    //入力のパターンは、下の invalidInputProvider() から1つずつ渡される（データプロバイダー）
    #[DataProvider('invalidInputProvider')]
    public function testInvalidInputReturnsErrorMessage(array $input, string $expectedMessage): void
    {
        $this->assertSame($expectedMessage, validateTimeBlockInput($input));
    }

    //正しくない入力のパターンと、そのときに返るはずのエラーメッセージの一覧
    //キー（「タイトルが空白だけ」など）は、失敗したときにどのパターンかを分かりやすくするための名前
    public static function invalidInputProvider(): array
    {
        $valid = [
            'title' => '買い物',
            'start_at' => '2026-12-20T10:00',
            'end_at' => '2026-12-20T11:00',
            'priority' => '1',
        ];

        return [
            'タイトルが空白だけ' => [
                array_merge($valid, ['title' => '   ']),
                'タイトルを入力してください。',
            ],
            'タイトルがない' => [
                array_diff_key($valid, ['title' => true]),
                'タイトルを入力してください。',
            ],
            '開始日時がない' => [
                array_diff_key($valid, ['start_at' => true]),
                '開始日時と終了日時を入力してください。',
            ],
            '存在しない日付（2月30日）' => [
                array_merge($valid, ['start_at' => '2026-02-30T10:00']),
                '開始日時と終了日時を正しく入力してください。',
            ],
            '日時の形が違う' => [
                array_merge($valid, ['end_at' => '2026/12/20 11:00']),
                '開始日時と終了日時を正しく入力してください。',
            ],
            '終了が開始と同じ' => [
                array_merge($valid, ['end_at' => '2026-12-20T10:00']),
                '終了日時は開始日時より後にしてください。',
            ],
            '終了が開始より前' => [
                array_merge($valid, ['end_at' => '2026-12-20T09:00']),
                '終了日時は開始日時より後にしてください。',
            ],
            '優先度が0' => [
                array_merge($valid, ['priority' => '0']),
                '優先度は1以上の整数で入力してください。',
            ],
            '優先度が小数' => [
                array_merge($valid, ['priority' => '1.5']),
                '優先度は1以上の整数で入力してください。',
            ],
            '優先度が文字' => [
                array_merge($valid, ['priority' => 'abc']),
                '優先度は1以上の整数で入力してください。',
            ],
            //チェックボックスの値は '1' だけ。ブラウザーの開発者ツールなどで書きかえられた値はエラーにする
            '重ねる印が0' => [
                array_merge($valid, ['allow_overlap' => '0']),
                '「ほかの予定と重ねる」の値が正しくありません。',
            ],
            '重ねる印が文字' => [
                array_merge($valid, ['allow_overlap' => 'yes']),
                '「ほかの予定と重ねる」の値が正しくありません。',
            ],
            '重ねる印が配列' => [
                array_merge($valid, ['allow_overlap' => ['1']]),
                '「ほかの予定と重ねる」の値が正しくありません。',
            ],
        ];
    }

    //フォームの日時を保存用の形に直す。正しくなければ null
    public function testParseLocalDateTime(): void
    {
        $this->assertSame('2026-12-20 09:05:00', parseLocalDateTime('2026-12-20T09:05'));
        $this->assertNull(parseLocalDateTime('2026-12-20T25:00'));
        $this->assertNull(parseLocalDateTime(''));
    }

    //保存されている日時を、入力欄の形に戻す。正しくなければ空文字
    public function testFormatForDateTimeInput(): void
    {
        $this->assertSame('2026-12-20T09:05', formatForDateTimeInput('2026-12-20 09:05:00'));
        $this->assertSame('', formatForDateTimeInput('壊れた値'));
    }
}
