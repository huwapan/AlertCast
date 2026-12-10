# 動作確認のスクリプト（PHPUnit より前に書いたもの）

PHPUnit を入れる前（2b まで）に、機能ごとの確認に使ったスクリプトです。もとは Claude Code が作業に使う一時フォルダーにありましたが、消えるおそれがあるので 2026-12-10 にここへ移しました。

- PHPUnit のテスト（`tests/〜Test.php`）とは別に、1つずつ `php` で動かします。PHPUnit は、ファイル名が `Test.php` で終わるものだけを読むので、ここのファイルは `composer test` では動きません。
- 結果は「OK / NG」で1行ずつ出て、最後に「すべてOK」か「N件 NG」（`test-allow-overlap-http.php` などは「ALL OK」）が出ます。

## 動かし方
プロジェクトのルートで実行します。画面（HTTP）のテストは、**先に別のターミナルでサーバーを動かしておきます**。

```powershell
# ターミナル1：サーバー（動かしたままにする）
php -S 127.0.0.1:8000 -t public

# ターミナル2：テスト
php tests/scripts/test-update-schedule.php
```

## 一覧
| ファイル | 確かめること | サーバー | 本物の DB |
|---|---|---|---|
| `test-complete.php` | 完了（002）：完了通知、完了ボタン、予定一覧の状態 | 要る | テスト予定を作って、最後に消す |
| `test-remind-home.php` | 想起（003）：今日の予定、期限超過 | 要る | テスト予定を作って、最後に消す |
| `test-update-schedule.php` | 変更（004）：変更フォーム、変更の処理 | 要る | テスト予定を作って、最後に消す |
| `test-neglected-home.php` | 長く放置（005）：期限超過と長く放置の分け方 | 要る | テスト予定を作って、最後に消す |
| `test-reschedule-http.php` | 破棄・再登録（006）：再登録フォーム、再登録の処理 | 要る | テスト予定を作って、最後に消す |
| `test-allow-overlap-http.php` | 「重ねる」の印（007）：登録・変更・再登録・予定一覧。3つのフォームの優先度の欄に、数字の向きが書いてあるか（008） | 要る | テスト予定を作って、最後に消す |
| `test-rebuild-form-http.php` | 作り直しのページ（007）：案の表、活動時間 | 要る | テスト予定を作って、最後に消す |
| `test-rebuild-confirm-http.php` | 作り直しの確定（007）：指紋、二重送信、本物の予定が変わらないこと | 要る | テスト予定を作って、最後に消す。案に本物の予定が入っていたら、確定のテストはしないで止まる |
| `test-schedule-input.php` | 入力チェック（004）。今は PHPUnit の `ScheduleInputTest.php` が同じことを確かめている | 要らない | 使わない |
| `test-reminder-functions.php` | 想起の関数（003） | 要らない | メモリ上の DB |
| `test-reminder-functions-005.php` | 想起の関数（005：期限超過と長く放置） | 要らない | メモリ上の DB |
| `test-reschedule-functions.php` | 再登録の関数（006。007 の「重ねる」の印に合わせた版） | 要らない | メモリ上の DB |

### マイグレーションの確認（`migrations/`）
マイグレーションを本物の DB に当てる前に、**DB の写し**で試したときの記録です。今の DB にはもう当たっているので、当てる前の DB の写しを引数で渡したときだけ動きます。新しいマイグレーションを試すときの見本にもなります。

| ファイル | 使い方 |
|---|---|
| `migrations/test-migration-003.php` | `php tests/scripts/migrations/test-migration-003.php <003 を当てる前の DB の写し>`（渡した写しを、さらに一時フォルダーへ写してから試す） |
| `migrations/test-migration-004.php` | `php tests/scripts/migrations/test-migration-004.php <004 を当てる前の DB の写し>`（同上） |
| `migrations/test-migration-005.php` | `php tests/scripts/migrations/test-migration-005.php <005 を当てる前の DB の写し>`（**渡した写しそのものが書きかわる**。本物の DB を渡すと止まる） |

- `test-neglected-home.php` と `test-reschedule-http.php` も、当てる前の DB の写しを引数で渡すと、マイグレーション 003・004 の確認を一緒に行う。渡さなければ、その確認だけを飛ばす。

## 注意
- 画面のテストは本物の DB を使います。テスト予定のタイトルは `TEST` などで始めて見分け、最後にそれだけを消します。新しくテストを書くときも、同じようにしてください（[docs/development-guide.md](../../docs/development-guide.md) の「テストと確認のやり方」）。
- DB の写し（`.sqlite`）は、本物の予定が入っているので、リポジトリには入れません。

## ここに移したときに直したこと（2026-12-10）
- フォルダーの場所（`C:/src/AlertCast` や一時フォルダー）が書き込まれていたところを、ファイル自身の場所から求める形（`dirname(__DIR__, 2)`）にした。
- DB の写しの場所は、引数で渡す形にした。
- `test-complete.php`：決まった日付で予定を作り、消さずに残す作り（DB を写しから戻す前提）だったので、日付を「今」から計算し、最後に予定を消すようにした。ホームの「今日の予定」の表に当たらないように、完了通知の部分だけで探すようにした。
- `test-neglected-home.php`：006 でホームの「長く放置」のリンクが変わった（「再登録する」と、`?id=番号` 付きの削除フォーム）のに合わせた。
- `migrations/test-migration-004.php`：今は 005 も一緒に当たるので、写しにもともとあった列だけを比べるようにした。
- `test-schedule-input.php`：入力チェックの答えに「重ねる」の印が増えたのに合わせた。
- 古い版の `test-reschedule-functions.php`（「重ねる」の印の前の版）は移さず、007 で直した版を移した。
