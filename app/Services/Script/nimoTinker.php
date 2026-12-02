<?php

namespace App\Services\Script;

use App\Models\KnowledgeNode;
use App\Models\Video;
use App\Services\Knowledge\KnowledgeEmbedder;
use Illuminate\Support\Str;

/**
 * tinker で使う確認用の道具。
 *
 * 使い方（sail artisan tinker）：
 *   $t = app(App\Services\Script\nimoTinker::class);
 *   $t->showNode(82);          // ID 82 を表示（意味の近いノード 5 件つき）
 *   $t->showNode(82, 10, 16);  // 近いノード 10 件、ベクトルの先頭 16 個を表示
 */
class nimoTinker
{
    private const LINE = '────────────────────────────────────────────────────────────';

    public function __construct(private readonly KnowledgeEmbedder $embedder) {}

    /**
     * ノードに対して検索キーワードに一致するノードを表示する。
     */
    public function keySearch(string $keyword): void
    {
        $res = KnowledgeNode::withoutGlobalScopes()->where('description', 'like', "%{$keyword}%")->orderBy('id')->get();

        foreach ($res as $row) {
            $this->say("ID: {$row->id}");
            $this->say("type: {$row->node_type}");
            $this->say('emb:');
            foreach (explode("\n", $this->embedder->text($row)) as $text) {
                $this->say('  '.Str::limit($text, 1000));
            }
            $this->say(self::LINE);
        }
    }

    /**
     * 検索キーワードに一致する動画を表示する。
     */
    public function videoSearch(string $keyword): void
    {
        $res = Video::withoutGlobalScopes()->where('description', 'like', "%{$keyword}%")->orderBy('id')->get();

        foreach ($res as $row) {
            $this->say("ID: {$row->id}");
            $this->say("type: {$row->title}");
            // $this->say("概要: {$row->description}");
            $this->say(self::LINE);
        }
    }

    /**
     * 知識ノードの title と embedding を見やすく表示する。
     */
    public function showNode(int $id, int $neighbors = 5, int $head = 8): void
    {
        // 個人のノードも ID で見られるよう、持ち主による絞り込みを外す。
        $node = KnowledgeNode::withoutGlobalScopes()->find($id);

        if ($node === null) {
            $this->say("ID {$id} のノードはありません。");

            return;
        }

        $this->say(self::LINE);
        $this->say("■ ノード ID {$node->id}");
        $this->say("  名称　　：{$node->title}");
        $this->say("  種類　　：{$node->typeLabel()}（{$node->node_type}）");
        $this->say('  状態　　：'.KnowledgeNode::statusLabelFor($node->status));
        $this->say('  持ち主　：'.($node->owner_id === null ? '共有' : "利用者 {$node->owner_id}"));
        $this->say(self::LINE);

        // この文がベクトルに変換されている。
        $this->say('■ 埋め込みの元にした文');
        foreach (explode("\n", $this->embedder->text($node)) as $text) {
            $this->say('  '.Str::limit($text, 200));
        }
        $this->say(self::LINE);

        $this->say('■ 埋め込み（embedding）');
        $vector = $node->embedding;

        if ($vector === null) {
            $this->say('  まだ作られていません（埋め込みを作るコマンドを実行してください）。');
            $this->say(self::LINE);

            return;
        }

        $count = count($vector);
        $norm = sqrt(array_sum(array_map(fn (float $x) => $x * $x, $vector)));
        $first = implode(', ', array_map(fn (float $x) => sprintf('%.4f', $x), array_slice($vector, 0, $head)));

        $this->say("  モデル　　　：{$node->embedding_model}");
        $this->say("  次元数　　　：{$count}");
        $this->say('  作成日時　　：'.($node->embedded_at?->format('Y-m-d H:i:s') ?? '不明'));
        $this->say('  最新か　　　：'.($this->embedder->isStale($node) ? '古い（名称・説明などが変わったので作り直しが必要）' : '最新'));
        $this->say('  最小 / 最大 ：'.round(min($vector), 4).' / '.round(max($vector), 4));
        $this->say('  平均　　　　：'.round(array_sum($vector) / $count, 6));
        $this->say('  長さ（ノルム）：'.round($norm, 4));
        $this->say("  先頭 {$head} 個　：[{$first}, …]");
        $this->say(self::LINE);

        if ($neighbors <= 0) {
            return;
        }

        // このノードのベクトルで検索したとき、近い順に出るノード。
        $this->say('■ 意味の近いノード（類似度 1 に近いほど似ている）');
        $this->embedder->similarTo($vector, 0)
            ->withoutGlobalScopes()
            ->whereKeyNot($node->id)
            ->reorder()->orderByDesc('similarity')
            ->limit($neighbors)
            ->get()
            ->each(fn (KnowledgeNode $n) => $this->say(sprintf('  %.3f  ID %-5d [%s] %s', $n->similarity, $n->id, $n->typeLabel(), $n->title)));
        $this->say(self::LINE);
    }

    private function say(string $text): void
    {
        echo $text."\n";
    }
}
