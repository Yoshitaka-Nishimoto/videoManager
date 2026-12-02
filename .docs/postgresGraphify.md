graphify のコマンドだけでは、同じようには更新できません。`bin/knowledge-graph update` の 4 つの手順のうち、**DB の知識を graph.json に加える手順だけは graphify ではなく Laravel のコマンド**だからです。

## bin/knowledge-graph update の中身

|手順|コマンド|実行するもの|
|---|---|---|
|① コードのグラフを作り直す|`graphify update .`|graphify（WSL）|
|② DB の知識を加えた graph.json を書き出す|`php artisan knowledge:graph`|**Laravel**（Sail のコンテナ。PostgreSQL を読む）|
|③ コミュニティを分け直し、レポートを作る|`graphify cluster-only graphify-out/knowledge --no-label`|graphify|
|④ ノードごとの graph.html を作る|`GRAPHIFY_OUT=graphify-out/knowledge/graphify-out graphify export html --graph graphify-out/knowledge/graphify-out/graph.json --node-limit 20000`|graphify|

graphify は DB の知識（`knowledge_nodes`・`knowledge_edges`・`knowledge_code_links`）を知らないので、② を代わりに行えません。

## プロジェクトのルートから手で行うなら

WSL の `~/video_manager` で、次の順に実行すれば同じ結果になります。② は Sail が起動していることが必要です。

```bash
graphify update .
./vendor/bin/sail artisan knowledge:graph
graphify cluster-only graphify-out/knowledge --no-label
GRAPHIFY_OUT=graphify-out/knowledge/graphify-out graphify export html \
  --graph graphify-out/knowledge/graphify-out/graph.json --node-limit 20000
```

`bin/knowledge-graph update` は、この 4 行をまとめたものです。ほかに、`docker compose` の警告を出さないための `WWWUSER`・`WWWGROUP` の設定と、graphify が入っているかの確認もしています。

## 一部だけ更新したいとき

|したいこと|必要な手順|
|---|---|
|DB の知識だけ変えた（コードは同じ）|②〜④（`bin/knowledge-graph` を引数なしで実行）|
|コードだけ変えて、元のグラフ（`graphify-out/graph.html`）だけ見たい|① だけ（`graphify update .`）|
|知識入りのグラフにもコードの変更を入れたい|①〜④（`bin/knowledge-graph update`）|

## 注意

Claude Code で `/graphify` と入力して動くのは、graphify のスキルです。スキルが作り直すのは元のグラフ（`graphify-out/`）だけで、知識入りのグラフは作りません。また、文書の意味の抽出に AI を使うので、トークンを使います。知識入りのグラフを新しくするには、`bin/knowledge-graph` を使ってください。