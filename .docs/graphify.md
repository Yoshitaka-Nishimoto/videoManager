WSL のプロジェクトのルート（`~/video_manager`）で、次のコマンドを実行します。

```bash
graphify update .
```

AST でコードを読むだけなので、AI は使わず、費用もかかりません。

## 更新されるもの

|対象|内容|
|---|---|
|`graphify-out/graph.json`|コードのグラフ|
|`graphify-out/graph.html`|グラフの画面|
|`graphify-out/GRAPH_REPORT.md`|レポート|
|`graphify-out/manifest.json`・`cache/`|変わったファイルだけを読み直すための記録|
|`graphify-out/日付/`|作り直す前の版の控え（自動）|

## 変わらないもの

- `graphify-out/knowledge/`（知識入りのグラフ）
- `graphify-out/postgres/`（DB スキーマのグラフ）

`.graphifyignore` で `/graphify-out` を除いているので、graphify はこれらを読まず、書き換えもしません。

## 必要なときだけ使うもの

- **消したコードを確実に反映したい**：ファイルの削除や大きな作り替えのあとは、次のコマンドで読み直しを強制します。
    
    ```bash
    graphify update . --force
    ```
    
- **ノード数が 5,000 を超えたとき**：今のコードのグラフは 4,065 ノードです。これが 5,000 を超えると、`graph.html` がコミュニティ単位のまとめた表示になります。ノードごとの表示にしたいときは、続けて次を実行します。
    
    ```bash
    graphify export html --graph graphify-out/graph.json --node-limit 20000
    ```
    

コードの変更を知識入りのグラフにも入れたいときは、このあとに `bin/knowledge-graph`（引数なし）を実行してください。