# お知らせ放送

個人向けのスケジュール管理アプリです。
機能要件は [docs/ProjectMemo.md](docs/ProjectMemo.md) を参照してください。
完成したときにどう操作して使うか（理想像）は [docs/app-vision.md](docs/app-vision.md) にまとめています。
開発の進め方と注意点（作業の流れ、テストのやり方、つまずきやすい点）は [docs/development-guide.md](docs/development-guide.md) にまとめています。新しく作業を始めるときは、この README のあとに [ロードマップ](planMD/app-development-roadmap.md) と合わせて読んでください。

## ディレクトリ構成
```text
public/                  ブラウザーに公開するページとアセット
  index.php              ホーム（今日の予定、完了通知、期限を超過した予定、長く放置されている予定）
  schedule-edit.html
  register-schedule.php  予定登録のHTTPエンドポイント
  complete-schedule.php  予定完了のHTTPエンドポイント
  delete-schedule-form.php  予定の削除フォーム（schedule-edit.html から移動）
  delete-schedule.php    予定削除のHTTPエンドポイント
  update-schedule-form.php  変更する予定を選ぶ一覧と変更フォーム（schedule-edit.html から移動）
  update-schedule.php    予定変更のHTTPエンドポイント
  reschedule-schedule-form.php  期限を超過した予定の再登録フォーム（ホームから移動）
  reschedule-schedule.php  予定再登録のHTTPエンドポイント
  rebuild-schedule-form.php  予定の作り直しのページ（活動時間の選択と案の表。schedule-edit.html から移動）
  rebuild-schedule.php   予定の作り直しを確定するHTTPエンドポイント
  show-table.php         優先度順の予定一覧（見るためのページ）
  assets/
    css/
src/                     PHPのアプリケーション処理
  Data.php               SQLite接続とマイグレーションの適用
  view.php               HTMLエスケープ、予定の状態の表示、メッセージ画面の共通関数
  schedule-input.php     時間指定予定の入力検証（登録・変更・再登録で共通）
  schedule-repository.php  時間指定予定をDBに保存する共通関数（登録と再登録で共通）
  schedule-create.php    時間指定予定の登録
  schedule-delete.php    予定の論理削除
  schedule-update.php    時間指定予定の変更
  schedule-complete.php  予定の完了の記録
  schedule-reschedule.php  期限を超過した予定の再登録
  schedule-reminder.php  ホームに出す予定（今日の予定・完了通知・期限超過・長く放置）と、再登録できる予定の取得
  schedule-planner.php   予定の作り直しの計算（DBを使わない関数で案を作る）、活動時間の入力検証、案の指紋
  schedule-rebuild.php   予定の作り直しの確定（案を計算し直して指紋を比べ、まとめて書きかえる）
database/migrations/     データベースの変更SQL（番号順に自動で適用）
docs/                    要件・設計メモ
planMD/                  機能ごとの実装計画書と、アプリ全体の開発ロードマップ
tests/                   PHPUnit のテスト（ファイル名は「〜Test.php」）
  scripts/               PHPUnit より前に書いた動作確認のスクリプト（1つずつ php で動かす。tests/scripts/README.md）
CLAUDE.md                Claude Code がこのリポジトリで作業を始めるときに自動で読む指示書
composer.json            Composer の設定（開発用の部品として PHPUnit を入れる）
composer.lock            Composer で入れた部品の版の記録（ほかの PC でも同じ版を入れるため）
phpunit.xml              PHPUnit の設定
```

## 現在の状態

時間指定予定を `schedule-edit.html` から登録し、SQLiteに保存できます。登録済みの時間指定予定は、優先度順で `show-table.php` に表示され、完了したかどうかも分かります（見るためのページで、操作はできません）。ホーム（`index.php`）には、今日にかかる予定が開始日時の早い順に表示されます。終了日時を過ぎてから1日以内で、まだ完了していない予定は「終わった予定があります。完了しましたか？」と通知されます。終了日時から1日たっても完了していない予定は「期限を超過した予定があります。忘れていませんか？」と表示され、3日たっても完了していない予定は「長く放置されている予定があります」に移ります（終了から何日たったかも出ます）。どれも「完了」ボタンを押すと `completed_at` に完了日時を記録します。期限を超過した予定と長く放置されている予定には、「再登録する」「削除する」のリンクも出ます。再登録では、再登録フォーム（`reschedule-schedule-form.php`）で新しい日時を決めて新しい予定として登録し直し、元の予定には `rescheduled_at` に再登録した日時を入れて「再登録済み」として残します。予定一覧では、元の予定の状態が「再登録済み」になり、新しい予定には再登録元の日時が出ます。予定を削除するときは、`schedule-edit.html` の「予定の破棄フォーム」から削除フォーム（`delete-schedule-form.php`）に移動し、予定を選んで削除します。削除は論理削除で、行は残したまま `deleted_at` に削除日時を記録し、一覧と削除フォームには表示しません。予定を変更するときは、`schedule-edit.html` の「予定の変更フォーム」から変更ページ（`update-schedule-form.php`）に移動し、予定を選んでタイトル・日時・優先度を直します。完了済みの予定も変更でき、完了の記録はそのまま残ります。登録・変更・再登録では「ほかの予定と重ねる」の印（`allow_overlap`）を付けられ、予定一覧の「重ねる」の列に ○ が出ます。`schedule-edit.html` の「予定の作り直し」（`rebuild-schedule-form.php`）では、時間が重なっている予定のうち優先度の低い予定を、活動時間（30分単位で選ぶ。初期値 6:00〜24:00）の中の空いている時間へ動かす案を表で見られます。「この案で確定」を押すと、案を計算し直して見せた案と同じか（指紋）を確かめてから、まとめて書きかえます。印のある予定・完了済みの予定・期限を超過した予定は動かしません。予定の復元や、終日予定・期限予定の登録は未実装です。

`src/Data.php` の `getDatabaseConnection()` をPHPから呼ぶと、`database/alertcast.sqlite` が作成され、`database/migrations/` のSQLファイルのうち未適用のものがファイル名の番号順に適用されます。適用済みのものは `schema_migrations` テーブルに記録されます。日時はすべて日本時間で、作成日時（`created_at`）・更新日時（`updated_at`）もプログラムから入れます。PHPの `pdo_sqlite` 拡張が必要です。ページはPHPで動くので、ファイルを直接開かずに、下の「ローカルでの起動」の方法で開いてください。

## ローカルでの起動

プロジェクトのルートディレクトリで次のコマンドを実行し、`http://127.0.0.1:8000` を開きます。

```powershell
php -S 127.0.0.1:8000 -t public
```

サーバーを動かしている間、そのターミナルはほかのコマンドを受け付けません（正常な状態です）。止めるときは `Ctrl + C` を押します。サーバーを動かしたままほかのコマンドを使うときは、別のターミナルを開いてください（VS Code ではターミナルの分割ボタンや `Ctrl + Shift + 5`）。

データベース（`database/alertcast.sqlite`）は Git に入れていません。そのため、PC ごとに別のデータベースになり、ほかの PC で登録した予定は出てきません。

## 実行環境の準備（Windows）

PHP 8.4.1 以上をインストールし、コマンドプロンプトまたはPowerShellから `php` コマンドを実行できるようにしてください（テストに使う PHPUnit 13 が PHP 8.4.1 以上を必要とするためです。開発に使っている PC は PHP 8.5.12）。PHPの設定ファイルとSQLite拡張は次の手順で確認できます。

1. `php --ini` を実行し、`Loaded Configuration File` に表示された `php.ini` を開きます。
2. `extension_dir` がPHPの `ext` フォルダーを指していることを確認します。
3. `;extension=pdo_sqlite` のように行頭に `;` がある場合は外して、`extension=pdo_sqlite` にします。PHPの `ext` フォルダーに `php_pdo_sqlite.dll` があることも確認してください。
4. PHPを使っているターミナルやWebサーバーを再起動します。
5. `php -m` を実行し、一覧に `pdo_sqlite` があることを確認します。さらに `php -r "var_export(PDO::getAvailableDrivers());"` の出力に `sqlite` があれば、PDOからSQLiteを利用できます。

拡張が見つからない場合は、実行中のPHPとバージョン・アーキテクチャなどが一致する配布物を使用してください。Webサーバー経由で実行する場合は、CLIとは別の `php.ini` が使われていないかも確認してください。

## テストの準備と動かし方（Windows）

テストには PHPUnit（PHP のテストを書いて動かすための道具）を使います。PHPUnit は Composer（PHP の部品を入れる道具）で入れます。PC ごとに一度だけ、次の準備をしてください。

1. `php.ini` を開き、次の3行の先頭の `;` を外します（直す前に `php.ini` の写しを取っておくと、元に戻せます）。
   - `extension=mbstring`（PHPUnit が使う）
   - `extension=openssl`（Composer が `https` で部品をダウンロードするのに使う）
   - `extension=zip`（Composer がダウンロードした部品を展開するのに使う）
2. `php -m` を実行し、一覧に `mbstring`・`openssl`・`zip` があることを確認します。
3. https://getcomposer.org/download/ から `Composer-Setup.exe` をダウンロードして実行します。「Install for me only」を選び、PHP の場所には `php.exe` を指定します。
4. 新しく開いたターミナルで `composer --version` を実行し、Composer の版が出ることを確認します（インストールの前から開いていたターミナルや VS Code では、再起動するまで `composer` が見つからないことがあります）。
5. プロジェクトのルートディレクトリで `composer install` を実行します。`composer.lock` に書かれた版の PHPUnit が `vendor/` に入ります（`vendor/` は Git に入れません）。

テストは、プロジェクトのルートディレクトリで次のコマンドを実行すると、`tests/` の中のテストがすべて動きます。

```powershell
composer test
```

すべて通ると `OK (57 tests, 89 assertions)` のように表示されます（数はテストを足すと増えます）。失敗したテストがあると `FAILURES!` と表示され、テストの名前と、期待した値（`Expected`）と実際の値（`Actual`）の違いが出ます。

## 今後の追加先

- データベースの変更SQLは `database/migrations/`（`006_...sql` のように次の番号を付ける）
- 機能ごとの実装計画書は `planMD/`（`009_...md` のように次の番号を付ける。`008` は優先度を入力の計画で使っている。`000a`〜`000c` は、Copilot で作っていたころの作業を Git の履歴と会話記録からあとで書き起こしたもの）。アプリ全体をどの順番で作るかは [planMD/app-development-roadmap.md](planMD/app-development-roadmap.md) にまとめている
- テストは `tests/`（PHPUnit。`〜Test.php` という名前のファイルに、`TestCase` を継承したクラスで書く）
- 画面の動作を担うJavaScriptは `public/assets/js/`
