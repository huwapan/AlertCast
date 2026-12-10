# AlertCast（お知らせ放送）で作業するとき

このファイルは、Claude Code がこのリポジトリで作業を始めるときに自動で読む指示書です。どの PC でも、新しいセッションでも同じように進められるように、Git で共有しています。
決まりごとの本体は [docs/development-guide.md](docs/development-guide.md) に1か所でまとめています（食い違わないように、ここには写しません）。

## 最初に読むもの
1. [README.md](README.md)：ファイルの構成、起動の仕方、テストの準備
2. [planMD/app-development-roadmap.md](planMD/app-development-roadmap.md)：「今いるところ」と、次に作るもの
3. [docs/development-guide.md](docs/development-guide.md)：作業の流れ、決まりごと、テストのやり方、つまずきやすい点

## 特に守ること（くわしくは開発ガイド）
- push と PR は、ユーザーが確認してから行う。
- 本物の DB（`database/alertcast.sqlite`）を使うテストでは、テスト用の予定だけを作って、最後にそれだけを消す。DB の形を変える前には写しを取る。
- 決めたことは、会話や Claude の記憶だけに残さず、このリポジトリの文書（ロードマップ・計画書・開発ガイドなど）に書く。
- `docs/notes/AlertCastStudyNotes/`（ユーザーの Obsidian の保管庫）は読まない・検索しない。Git にも入れない。
