`sessions`（ログインのセッション）の項目です。このテーブルは Laravel の標準のマイグレーションで作られていて、列にコメントはありません。そのため用途は、Laravel のセッションの仕組み（`SESSION_DRIVER=database`）から書きました。型と空の可否は開発用 DB の列定義です。

ブラウザ 1 つ（Cookie 1 つ）ごとに 1 行あり、ログイン状態や画面をまたいで残す値を入れます。

|項目名|型|空|用途|
|---|---|---|---|
|id|varchar(255)|不可|セッションの ID。ブラウザの Cookie（`laravel-session` など）に入る値と同じ|
|user_id|bigint|可|ログインしている利用者の ID。ログイン前は空。外部キーはないが索引あり|
|ip_address|varchar(45)|可|最後に使ったときの接続元の IP アドレス（IPv6 も入る長さ）|
|user_agent|text|可|ブラウザの種類（User-Agent）|
|payload|text|不可|セッションの中身（base64 で直列化したもの）。ログイン中の利用者、CSRF のトークン、画面をまたぐ一度だけのメッセージ（`session()->flash('status', …)`。例「〜を完全に破棄しました」）など|
|last_activity|integer|不可|最後に使った日時（UNIX 時刻の秒）。期限切れの判定と、古い行の掃除に使う。索引あり|

**設定（`.env`・`config/session.php`）**

|設定|値|意味|
|---|---|---|
|SESSION_DRIVER|database|セッションをこのテーブルに入れる|
|SESSION_LIFETIME|120|120 分使わないと切れる|
|SESSION_ENCRYPT|false|payload は暗号化しない（base64 なので、DB を見られると中身が読める）|
|expire_on_close|false|ブラウザを閉じても切れない|

期限切れの行は、ときどき（既定ではリクエストのおよそ 100 回に 2 回）Laravel が消します。

開発用 DB には今 1 行あり、利用者 1 人がログイン中です。

**`.docs/sql_chat.md` の SQL の一行目について**

`.docs/sql_chat.md` の一行目にある `select * from "sessions" where "id" = '…'` は、Laravel がリクエストのたびにセッションを読み込む SQL です。アプリのコードが書いたものではありません。