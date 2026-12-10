<?php
declare(strict_types=1);

// schedule-input.php の関数を、DBを使わずに確かめる
// 今は PHPUnit の tests/ScheduleInputTest.php が同じ確認（と「重ねる」の印の確認）をしている。これは 004 のときの記録
require_once dirname(__DIR__, 2) . '/src/schedule-input.php';

$failures = 0;
function check(string $label, mixed $actual, mixed $expected): void
{
    global $failures;
    if ($actual === $expected) {
        echo "OK  {$label}\n";
        return;
    }
    $failures++;
    echo "NG  {$label}\n    expected: " . var_export($expected, true) . "\n    actual:   " . var_export($actual, true) . "\n";
}

$valid = ['title' => '  犬の散歩  ', 'start_at' => '2026-11-26T14:40', 'end_at' => '2026-11-26T15:30', 'priority' => '2'];
check('正しい入力は保存する値になる（タイトルの前後の空白は消える）', validateTimeBlockInput($valid), [
    'title' => '犬の散歩', 'start_at' => '2026-11-26 14:40:00', 'end_at' => '2026-11-26 15:30:00', 'priority' => 2,
    'allow_overlap' => 0,   // 007 で「ほかの予定と重ねる」の印が増えた（送られてこなければ 0）
]);
check('タイトルが空', validateTimeBlockInput(['title' => '   '] + $valid), 'タイトルを入力してください。');
check('タイトルがない', validateTimeBlockInput(array_diff_key($valid, ['title' => 0])), 'タイトルを入力してください。');
check('タイトルが配列', validateTimeBlockInput(['title' => ['a']] + $valid), 'タイトルを入力してください。');
check('開始日時がない', validateTimeBlockInput(array_diff_key($valid, ['start_at' => 0])), '開始日時と終了日時を入力してください。');
check('日時の形が違う', validateTimeBlockInput(['start_at' => '2026/11/26 14:40'] + $valid), '開始日時と終了日時を正しく入力してください。');
check('存在しない日付', validateTimeBlockInput(['start_at' => '2026-02-30T10:00'] + $valid), '開始日時と終了日時を正しく入力してください。');
check('終了が開始と同じ', validateTimeBlockInput(['end_at' => '2026-11-26T14:40'] + $valid), '終了日時は開始日時より後にしてください。');
check('終了が開始より前', validateTimeBlockInput(['end_at' => '2026-11-26T14:00'] + $valid), '終了日時は開始日時より後にしてください。');
check('優先度が0', validateTimeBlockInput(['priority' => '0'] + $valid), '優先度は1以上の整数で入力してください。');
check('優先度が小数', validateTimeBlockInput(['priority' => '1.5'] + $valid), '優先度は1以上の整数で入力してください。');
check('優先度がない', validateTimeBlockInput(array_diff_key($valid, ['priority' => 0])), '優先度は1以上の整数で入力してください。');

check('保存の形をフォームの形に戻す', formatForDateTimeInput('2026-11-26 14:40:00'), '2026-11-26T14:40');
check('秒は落とす', formatForDateTimeInput('2026-11-26 14:40:30'), '2026-11-26T14:40');
check('形が違うときは空文字', formatForDateTimeInput('2026-11-26'), '');
check('戻した値はもう一度チェックに通る', parseLocalDateTime(formatForDateTimeInput('2026-11-26 14:40:00')), '2026-11-26 14:40:00');

echo $failures === 0 ? "\nすべてOK\n" : "\n{$failures}件 NG\n";
exit($failures === 0 ? 0 : 1);
