`knowledge_relation_types`（関係の種類）の項目です。型・空の可否・用途は、開発用 DB の列定義とコメントから取りました。

|項目名|型|空|用途|
|---|---|---|---|
|id|bigint|不可|関係の種類の ID。`knowledge_edges.relation_type_id` がこれを指す。エッジに使われている種類は削除できない（restrict）|
|key|varchar(64)|不可|関係キー（一意）。プログラムで種類を見分ける名前（`inspired_by`・`implements` など）。graph.json の関係名（`knowledge_<key>`）にも使う|
|label|varchar(255)|不可|表示名（接続元から見た名前）。「関係を追加」の選択肢と画面の表示、知識への質問で AI に渡す「—関係→」に使う|
|inverse_label|varchar(255)|不可|逆方向の表示名（接続先から見た名前）。知識の画面で、向こうから来る関係を表示するのに使う|
|description|text|可|説明。今の 8 種類はすべて空|
|allow_cycle|boolean|不可|循環を許すか。false なら、同じ種類の関係をたどって元のノードに戻る関係を作らせない|
|allowed_source_types|json|可|接続元にできるノードの種類。空ならどの種類でもよい。「関係を追加」の選択肢は、開いているノードを接続元にできる種類だけを出す|
|allowed_target_types|json|可|接続先にできるノードの種類。空ならどの種類でもよい|
|created_at|timestamp|可|作成日時|
|updated_at|timestamp|可|更新日時|

## 登録されている 8 種類

開発用 DB の中身です（[KnowledgeRelationTypeSeeder.php](vscode-webview://1hl8o19mkknaidqukta1uquvff2c8nh5902j84q4scls9q8q6vrf/database/seeders/KnowledgeRelationTypeSeeder.php) で登録したもの）。

|id|key|label|inverse_label|循環|接続元|接続先|
|---|---|---|---|---|---|---|
|1|extracted_from|分析から抽出した|抽出された知識|不可|概念・設計判断・実装|分析|
|2|analyzes|分析対象とする|分析された|不可|分析|動画|
|3|evidences|根拠となる|根拠を持つ|不可|動画・分析・概念|概念・設計判断|
|4|implements|実装する|実装される|不可|実装|概念・設計判断|
|5|prerequisite_of|前提となる|前提とする|不可|概念・設計判断・実装|概念・設計判断・実装|
|6|related_to|関連する|関連する|**可**|概念・設計判断・実装|概念・設計判断・実装|
|7|inspired_by|着想元とする|着想を与えた|不可|設計判断|概念|
|8|realizes|実現する|実現した動画|不可|動画|設計判断|

- `extracted_from` と `analyzes` は、分析のときにプログラムが自動で作ります。
- `inspired_by` と `implements` は、プログラムが key で探して使います。概念から設計判断を作るとき、設計判断から実装を作るときに使います。
- 循環を許しているのは `related_to` だけです。向きのない「関連する」なので、A↔B のどちら向きにつないでも構いません。