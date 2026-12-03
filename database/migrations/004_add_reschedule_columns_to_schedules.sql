-- 期限を超過した予定の「再登録」に使う列を追加する
-- 再登録では、元の予定を消さずに印を付けて残し、新しい予定を登録し直す

-- 元の予定：再登録した日時（YYYY-MM-DD HH:MM:SS）を入れる。NULL なら再登録していない
ALTER TABLE schedules ADD COLUMN rescheduled_at TEXT;

-- 新しく登録した予定：再登録元の予定の ID を入れる。NULL なら普通に登録した予定
ALTER TABLE schedules ADD COLUMN rescheduled_from_id INTEGER REFERENCES schedules (id);
