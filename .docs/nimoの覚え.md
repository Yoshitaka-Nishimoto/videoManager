win > wsl -d Ubuntu-26.04
Ubuntu > sail up -d
Ubuntu > sail artisan dev
## --pg_dump--------------------------------
pg_dump
sail exec pgsql pg_dump -U sail -d laravel -Fc > xxx.dump
. 戻す
pgsql pg_restore -U sail -d video --clean --if-exists  < xxx.dump 

sail exec -T pgsql pg_restore -U sail -d laravel --clean --if-exists < storage/app/backups/laravel_20261108_164458.dump

## ---sail artisan tinker で、ベクトル検索のやり方。-------------------------------
> sail artisan tinker で、ベクトル検索のやり方。
$user     = App\Models\User::find(4);
$embedder = app(App\Services\Knowledge\KnowledgeEmbedder::class);
$ctx      = app(App\Services\Knowledge\KnowledgeChatContext::class);

 ### ----
$question = 'goal について';   // ← 調べたい質問
$query = $embedder->similarTo($embedder->vectorFor($question), 0.7);
$query->visibleTo($user->id)->
    where('node_type', App\Models\KnowledgeNode::TYPE_CONCEPT)->
    inGenre('ai')->
    reorder()->orderByDesc('similarity')->
    limit(40)->
    get()->
    map(fn ($n) => [
        'id'         => $n->id,
        'status'     => $n->status,
        'similarity' => round($n->similarity, 3),
        'title'      => $n->title,
    ])->
    all();

## -----------------------------
Bash Check knowledge data and list page search code
IN
wsl.exe -d Ubuntu-26.04 -- bash -s <<'EOF' 2>&1 | grep -v WWW
cd ~/video_manager
docker compose exec -T pgsql psql -U sail -d laravel -c "select node_type, status, count(*), round(avg(length(coalesce(description,'')))) as avg_desc from knowledge_nodes group by 1,2 order by 1,2"
docker compose exec -T pgsql psql -U sail -d laravel -c "select title, left(description,80) from knowledge_nodes where node_type='concept' and status='confirmed' limit 5"
docker compose exec -T pgsql psql -U sail -d laravel -c "select count(*) as analyses, round(avg(length(coalesce(summary,'')))) as avg_summary from video_analyses"
docker compose exec -T pgsql psql -U sail -d laravel -c "\d knowledge_sources" | head -30
EOF
sed -n 60,140p "//wsl.localhost/Ubuntu-26.04/home/user/video_manager/resources/views/pages/knowledge/⚡index.blade.php"

OUT
   node_type    |  status   | count | avg_desc 
----------------+-----------+-------+----------
 analysis       | confirmed |    76 |      248
 ## -------------------
 アプリの中での扱い
アプリのコードで graphify の graph.json を読んでいるのは、コードのグラフ（graphify-out/graph.json）だけです。

使っている場所	何に使っているか
ExportKnowledgeGraph.php と KnowledgeGraphExporter.php	コードのグラフに、知識（概念 → 設計判断 → 実装）と、実装とコードの対応を加えて書き出します
CodeLocator.php:199	実装のノードをコードにつなぐときに、graph.json のノード ID を補います
スキーマのグラフ（graphify-out/postgres/）を読むコードはありません。
## ------------------------
変更した内容
方針の文書（実装より先に書きました）

design.md の「検索」に、次のことを書き足しました。
埋め込みだけでは見落とす理由（測った数値つき）
4つの一覧を順位で合わせる方法（RRF）
何をどう並べるか
knowledge_tables.md の「意味で検索」の説明を、新しい動きに合わせて直しました。
コード

KnowledgeSearch.php（新規）：次の4つの一覧を、それぞれの順位で合わせて並べます。

名称に一致
説明に一致
出典に一致（出典の抜き書き、出典の動画のタイトル・要約。関係の出典も含みます）
意味が近い（類似度0.6以上）
キーワードで一致したものは、類似度にかかわらず出ます。知識への質問にも使えるように、画面から分けて作りました。

KnowledgeEmbedder.php：類似度の列を加える withSimilarity() を足しました。similarTo() もこれを使うようにしました。

知識一覧の画面：

各ノードの下に「見つかった理由：名称に一致、出典に一致」のように表示します。
埋め込みを作れなかったときは、キーワードの一致だけで探します。前は名称の一致だけでした。
テスト

KnowledgeEmbeddingTest.php にテストを1つ足し、既存の2つを新しい動きに合わせて直しました。足したテストでは、次のことを確かめています。
名称・説明・出典（関係の出典も含む）の一致で見つかること
2つの一覧で見つかったものが、先に並ぶこと
他の人の個人の知識は出ないこと
意味だけが近いもの（下限未満）は出ないこと
テストは全体で256件通りました。16件はスキップです。設定のキャッシュがないことを確かめてから実行したので、開発用のデータベースは消えていません（ノード349件のまま）。
コミットに入れたのは、今回変更した次の5ファイルだけです。

KnowledgeEmbedder.php：概念の埋め込みの元の文に、出典の動画のタイトルを加えました。
KnowledgeSource.php：出典が増えたり消えたりしたら、その概念の埋め込みを作り直すようにしました。
design.md、knowledge_tables.md：方針と、作り直して測った結果です。
KnowledgeEmbeddingTest.php：追加したテストです。
## ---sail artisan tinker で、ノードの title と embedding を見る。-------------------------------
> 下を tinker に貼り付けてから、$showNode(82); のように ID を指定する。
// ---- 知識ノードの title と embedding を見やすく表示する ----
// 使い方：$showNode(123);          // ID 123 を表示（意味の近いノード 5 件つき）
//         $showNode(123, 10, 16);  // 近いノード 10 件、ベクトルの先頭 16 個を表示
$showNode = function (int $id, int $neighbors = 5, int $head = 8): void {
    $embedder = app(App\Services\Knowledge\KnowledgeEmbedder::class);
    $node = App\Models\KnowledgeNode::withoutGlobalScopes()->find($id);

    if ($node === null) {
        echo "ID {$id} のノードはありません。\n";
        return;
    }

    $line = str_repeat('─', 60)."\n";
    $v = $node->embedding;

    echo $line;
    echo "■ ノード ID {$node->id}\n";
    echo "  名称　　：{$node->title}\n";
    echo "  種類　　：{$node->typeLabel()}（{$node->node_type}）\n";
    echo "  状態　　：".App\Models\KnowledgeNode::statusLabelFor($node->status)."\n";
    echo '  持ち主　：'.($node->owner_id === null ? '共有' : "利用者 {$node->owner_id}")."\n";
    echo $line;

    // 埋め込みの元にした文（この文がベクトルに変換されている）
    echo "■ 埋め込みの元にした文\n";
    foreach (explode("\n", $embedder->text($node)) as $text) {
        echo '  '.Illuminate\Support\Str::limit($text, 200)."\n";
    }
    echo $line;

    echo "■ 埋め込み（embedding）\n";
    if ($v === null) {
        echo "  まだ作られていません（sail artisan で埋め込みを作るコマンドを実行してください）。\n";
        echo $line;
        return;
    }

    $count = count($v);
    $norm = sqrt(array_sum(array_map(fn ($x) => $x * $x, $v)));
    echo "  モデル　　　：{$node->embedding_model}\n";
    echo "  次元数　　　：{$count}\n";
    echo '  作成日時　　：'.($node->embedded_at?->format('Y-m-d H:i:s') ?? '不明')."\n";
    echo '  最新か　　　：'.($embedder->isStale($node) ? '古い（名称・説明などが変わったので作り直しが必要）' : '最新')."\n";
    echo '  最小 / 最大 ：'.round(min($v), 4).' / '.round(max($v), 4)."\n";
    echo '  平均　　　　：'.round(array_sum($v) / $count, 6)."\n";
    echo '  長さ（ノルム）：'.round($norm, 4)."\n";
    echo "  先頭 {$head} 個　：[".implode(', ', array_map(fn ($x) => sprintf('%.4f', $x), array_slice($v, 0, $head))).", …]\n";
    echo $line;

    // このノードのベクトルで検索したとき、近い順に出るノード
    if ($neighbors > 0) {
        echo "■ 意味の近いノード（類似度 1 に近いほど似ている）\n";
        $embedder->similarTo($v, 0)
            ->withoutGlobalScopes()
            ->whereKeyNot($node->id)
            ->reorder()->orderByDesc('similarity')
            ->limit($neighbors)
            ->get()
            ->each(fn ($n) => printf("  %.3f  ID %-5d [%s] %s\n", $n->similarity, $n->id, $n->typeLabel(), $n->title));
        echo $line;
    }
};
## 参考：knowledge_nodes SQL
select id,node_type ,title from knowledge_nodes where description like '%Addness%' order by id;
