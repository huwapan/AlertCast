-- 「ほかの予定と重ねる」の印の列を追加する
-- 旅行や合宿のように、その間にほかの予定も入る予定に付ける印
-- 予定の作り直し（planMD/007）では、印のある予定を動かさず、ほかの予定も押し出さない

-- 0 なら印なし、1 なら印あり。今ある予定は、すべて 0（印なし）になる
ALTER TABLE schedules ADD COLUMN allow_overlap INTEGER NOT NULL DEFAULT 0 CHECK (allow_overlap IN (0, 1));
