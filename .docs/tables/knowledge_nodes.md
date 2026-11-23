`knowledge_nodes`（知識ノード）の項目です。並びは DB の列の順で、型・空の可否・用途は開発用 DB の列定義とコメントから取りました。用途には knowledge_tables.md と、これまでに読んだコードの使い方を補っています。

|項目名|型|空|用途|
|---|---|---|---|
|id|bigint|不可|ノードの ID|
|node_type|varchar(32)|不可|ノードの種類。video（情報源）／analysis（分析）／concept（概念）／decision（設計判断）／implementation（実装）。索引あり|
|title|varchar(255)|不可|名称。graph.html では `[概念] 名称` のように種類を付けて表示する|
|description|text|可|説明。動画ノードは最新の分析の要約でそろえる|
|status|varchar(16)|不可|状態。candidate（候補）／confirmed（確認済み）／deprecated（廃止）。索引あり|
|video_id|bigint（videos を参照）|可|動画ノードが表す情報源。1 つの情報源にノードは 1 つ（一意）。情報源の削除を止める（restrict）|
|video_analysis_id|bigint（video_analyses を参照）|可|分析ノードが表す分析の版。一意。分析の削除を止める（restrict）|
|merged_into_id|bigint（knowledge_nodes を参照）|可|統合先のノード。統合された側は廃止になり、ここに統合先を入れる。統合先を消すと空になる|
|embedding|vector(1536)|可|意味の埋め込みベクトル（gemini-embedding-2）。意味で検索・重複の候補・知識への質問に使う。HNSW 索引（コサイン距離）|
|proposed_by|varchar(16)|不可|提案元。ai（分析から AI が抽出）／human（人が作成）|
|confirmed_by|bigint（users を参照）|可|確認した人|
|confirmed_at|timestamp|可|確認した日時|
|created_at|timestamp|可|作成日時|
|updated_at|timestamp|可|更新日時|
|embedding_model|varchar(64)|可|埋め込みを作ったモデル|
|embedding_hash|varchar(64)|可|埋め込みの元にした文のハッシュ（モデル・次元数を含む）。変わったら作り直す|
|embedded_at|timestamp|可|埋め込みを作った日時|
|owner_id|bigint（users を参照）|可|持ち主。値があれば、その利用者だけが見られる（個人の情報源から作ったノードなど）。空なら全員で共有|

**埋め込みの元にする文**（`KnowledgeEmbedder::text`）

|種類|元にする文|
|---|---|
|動画|名称 ＋ 要約|
|分析|名称 ＋ その版の要約|
|概念|名称 ＋ 説明 ＋ 出典の動画のタイトル（最大 5 本）|
|設計判断|名称 ＋ 説明 ＋ 着想元の概念の名称|
|実装|名称 ＋ 説明 ＋ 実装する設計判断・概念の名称 ＋ つないだコードのパス・シンボル|

**このテーブルを指すほかのテーブル**

- 削除を止めるもの（restrict）：`knowledge_edges`（接続元・接続先）、`knowledge_code_links`、`video_productions.decision_node_id`
- 消すと空になるもの（nullOnDelete）：仕組み（`mechanisms`・`mechanism_*`）