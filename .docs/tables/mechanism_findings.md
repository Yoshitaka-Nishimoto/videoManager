`mechanism_findings`（仕組みの前提条件・不足情報・判断点）の項目です。型・空の可否・用途は開発用 DB の列定義とコメントから取り、[plotdesign.md](vscode-webview://1hl8o19mkknaidqukta1uquvff2c8nh5902j84q4scls9q8q6vrf/public_docs/plotdesign.md) の説明を補いました。

仕組みのループの「③ 前提条件の確認」で AI が返すものを、1 件ずつ 1 行に残すテーブルです。

|項目名|型|空|用途|
|---|---|---|---|
|id|bigint|不可|項目の ID|
|mechanism_round_id|bigint（mechanism_rounds を参照）|不可|どの周で出たか。周を消すと一緒に消える（cascade）|
|kind|varchar(16)|不可|種類（下の表）。premise（前提条件）／missing（不足情報）／decision（判断点）|
|content|text|不可|内容（前提条件の文、足りない情報、選ぶ必要のあること）|
|basis|varchar(16)|可|前提条件の根拠の種類。knowledge（知識ノード）／web（Web のページ）／user（利用者の回答・目標の文）。根拠を示せない前提は、前提条件ではなく不足情報にする|
|knowledge_node_id|bigint（knowledge_nodes を参照）|可|根拠の知識ノード（basis = knowledge のとき）。ノードを消すと空になる|
|mechanism_source_id|bigint（mechanism_sources を参照）|可|根拠の Web（basis = web のとき）。消すと空になる|
|question|text|可|不足情報の質問（答えが利用者にしか分からないもの。予算・対象者・締め切り・好みなど）|
|candidates|jsonb|可|判断点の候補 2〜3 個。1 個ずつ label（名前）・detail（内容）・pros（利点）・cons（欠点）|
|recommended|smallint|可|勧める候補の番号（candidates の何番目か）|
|answer|text|可|利用者の回答、または選んだ候補。次の周の AI には「確定した前提」として渡し、上書きさせない|
|tentative|boolean|不可|「分からない」と答えたので、勧める候補を仮に採用したか。仮のものは結果報告で「仮の前提」として必ず挙げる|
|answered_at|timestamp|可|回答した日時|
|created_at|timestamp|可|作成日時|
|updated_at|timestamp|可|更新日時|

**kind の 3 種類**

|kind|意味|例（plotdesign.md）|使う項目|
|---|---|---|---|
|premise（前提条件）|根拠があり、確かだと言えること|動画の分析は Gemini が URL のまま見られる（根拠：知識「動画の分析」）|basis、knowledge_node_id か mechanism_source_id|
|missing（不足情報）|仕組みを作るのに必要だが、まだ分からないこと|何人分の量にするか（→ 質問）|question、answer、answered_at|
|decision（判断点）|やり方が複数あり、選ぶ必要があること|材料の名前のそろえ方：A 辞書で変換 / B AI に任せる / C 人が直す（→ 候補）|candidates、recommended、answer、tentative|

開発用 DB には今、19 行あり、すべて missing（不足情報）です。plotdesign.md の進め方では「④ 前提条件・質問・候補と回答画面」がまだ済んでいません。そのため、premise と decision の行、それに candidates・recommended・tentative の列は、まだ使われていません。今は、結果報告の「まだ足りない情報」への回答を、missing の行の question・answer に残しているだけです。