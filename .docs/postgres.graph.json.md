## 
[graph.json](vscode-webview://1hl8o19mkknaidqukta1uquvff2c8nh5902j84q4scls9q8q6vrf/graphify-out/postgres/graph.json) は、graphify が **ローカルの PostgreSQL（`127.0.0.1` の `laravel` DB）のスキーマを読んで作ったグラフ**です。テーブルや関数を「点（ノード）」、テーブル同士の関係を「線（リンク）」として保存しています。形式は NetworkX の node-link 形式です。

## 全体の形

```json
{
  "directed": false,        // 線に向きを持たせない
  "multigraph": false,      // 同じ2点の間に線は1本だけ
  "graph": { "schema_version": 1, "graphify_version": "0.9.100" },
  "nodes": [ ...122件 ],    // 点
  "links": [ ...162件 ],    // 線
  "hyperedges": [],         // 3点以上を結ぶ線（今回は0件）
  "built_at_commit": "e189bc6c..."  // どのコミットの時点で作ったか
}
```

## nodes（点）: 122件

```json
{
  "id": "postgresql_127_0_0_1_laravel_public_users",
  "label": "\"public\".\"users\"",
  "norm_label": "...",          // 検索用に整えた名前
  "community": 1,               // どのグループに属するか
  "file_type": "code",
  "source_file": "postgresql:/127.0.0.1/laravel",
  "source_location": "L4"       // 抽出元の何行目か（DB全体を表す点は null）
}
```

点は3種類あります。

- **DB 全体**: `laravel` の1件。木の根にあたります。
- **テーブル**: 30件。`"public"."users"` のような名前です。
- **関数**: 91件。名前が `()` で終わります。ほとんどは pgvector 拡張の関数（`cosine_distance`、`halfvec_add` など）です。

## links（線）: 162件

```json
{
  "source": "..._knowledge_code_links",
  "target": "..._users",
  "relation": "references",
  "confidence": "EXTRACTED", "confidence_score": 1.0,
  "weight": 1.0,
  "also_seen": [ ... ]   // 同じ関係が別の行でも見つかった場合だけ付く（6件）
}
```

`relation` は2種類です。

|relation|件数|意味|
|---|---|---|
|`contains`|121|`laravel` DB が各テーブル・関数を含む|
|`references`|41|外部キー。`source` のテーブルが `target` のテーブルを参照している|

`directed: false` なので、ファイル上は向きのない線として扱われます。ただし `references` の `source` から `target` へ読めば、外部キーの向きになります。

すべての線が `EXTRACTED` です。スキーマから直接読み取ったもので、AI の推測（`INFERRED`）は含まれていません。

## community（グループ）

[.graphify_labels.json](vscode-webview://1hl8o19mkknaidqukta1uquvff2c8nh5902j84q4scls9q8q6vrf/graphify-out/postgres/.graphify_labels.json) に、各グループの名前があります。

|番号|名前|主な中身|
|---|---|---|
|0|Laravel基盤とベクトル関数（103件）|`cache`、`failed_jobs` などの Laravel 標準テーブルと、pgvector の関数|
|1|ナレッジ・動画制作テーブル（17件）|`users`、`videos`、`knowledge_nodes`、`production_*`、`runway_*` など|
|2|ナレッジグラフの関係定義（2件）|`knowledge_edges`、`knowledge_relation_types`|

## 外部キーから読める主なつながり

- **中心は `users`**。ほとんどのテーブルが参照しています。
- **動画制作の流れ**: `video_productions` → `production_plans` → `production_scenes` → `runway_tasks` → `runway_task_outputs` → `videos`
- **ナレッジ**: `knowledge_edges` は `knowledge_nodes` と `knowledge_relation_types` を参照しています。`knowledge_nodes` は `videos` と `video_analyses` を参照しています。
- **自分自身を参照するテーブル**: `knowledge_nodes`、`knowledge_edges`、`production_plans`、`runway_tasks`。親子関係や派生元を持つためと考えられます。