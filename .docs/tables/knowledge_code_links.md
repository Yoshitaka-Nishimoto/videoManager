`knowledge_code_links`（実装とコードの対応）の項目です。型・空の可否・用途は開発用 DB の列定義とコメントから取り、そこに knowledge_tables.md の説明を補いました。

|項目名|型|空|用途|
|---|---|---|---|
|id|bigint|不可|対応の ID|
|knowledge_node_id|bigint（knowledge_nodes を参照）|不可|実装ノード。`node_type = implementation` のものだけで、確認は処理側で行う|
|path|varchar(255)|不可|リポジトリからの相対パス（例 `app/Services/Runway/InputImageChecker.php`）。索引あり（ファイルから知識を逆に引くため）|
|symbol|varchar(255)|可|クラス・メソッド名（例 `InputImageChecker::check`）。ファイル全体なら空|
|start_line|integer|可|開始行。目安なので、コードが変わるとずれる|
|end_line|integer|可|終了行。目安|
|commit_sha|varchar(40)|可|対応を記録したときのコミット。GitHub の固定リンクを作るのに使う|
|graphify_node_id|varchar(255)|可|graph.json のノード ID（例 `app_services_runway_inputimagechecker_check`）。graph.html で移動するための手がかりで、graph.json を作り直すと変わってよい|
|note|text|可|補足（このコードのどこが概念に当たるか）|
|status|varchar(16)|不可|状態。candidate（候補）／confirmed（確認済み）／deprecated（廃止）|
|proposed_by|varchar(16)|不可|提案元。ai／human|
|confirmed_by|bigint（users を参照）|可|確認した人|
|confirmed_at|timestamp|可|確認した日時|
|missing_since|timestamp|可|graph.json でパス・シンボルが見つからなくなった日時。見つかれば空に戻す|
|checked_at|timestamp|可|graph.json と最後に照合した日時|
|created_by|bigint（users を参照）|可|登録した人|
|created_at|timestamp|可|作成日時|
|updated_at|timestamp|可|更新日時|

**制約**

- 一意：`(knowledge_node_id, path, symbol)`。symbol が空の行も重複させない（NULLS NOT DISTINCT）。
- 削除の制限：`knowledge_node_id` は実装ノードの削除を止める（restrictOnDelete）。

**使われていない項目** `missing_since` と `checked_at` は、列とモデルの定義はありますが、値を入れる処理はまだありません。graph.json との照合は「未」のままなので、今はどちらも空です。