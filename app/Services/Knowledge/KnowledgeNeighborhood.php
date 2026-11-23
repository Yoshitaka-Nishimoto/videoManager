<?php

namespace App\Services\Knowledge;

use App\Models\KnowledgeEdge;
use App\Models\KnowledgeNode;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * 入口のノードから、確認済みの関係（エッジ）を 1〜2 段たどって、周りの知識と関係を集める（知識への質問の Graph RAG）。
 *
 * - たどるのは確認済みの関係だけ。関係の向き（接続元 → 接続先）はそのまま残し、両方向にたどる。
 * - たどった先は概念・設計判断・実装だけ（動画・分析は出典なので入れない）。状態は入口と同じ条件で絞る。
 * - 本人が見られる関係・ノードだけ（visibleTo）。他の利用者の個人の知識は入れない。
 * - ジャンルでは絞らない（ジャンルで選んだ入口から、確認済みの関係でつながっているため）。
 */
class KnowledgeNeighborhood
{
    /** たどる段数。 */
    public const DEPTH = 2;

    /** 集める関係の上限（指示が長くなりすぎないように）。入口に近い関係から選ぶ。 */
    public const MAX_EDGES = 80;

    /** 1 段ごとに読み込む関係の上限（入口が多いときに、読み込みが膨らまないように）。 */
    public const FETCH_PER_HOP = 400;

    /** たどった先にできるノードの種類。 */
    public const NODE_TYPES = [KnowledgeNode::TYPE_CONCEPT, KnowledgeNode::TYPE_DECISION, KnowledgeNode::TYPE_IMPLEMENTATION];

    /**
     * @param  Collection<int, KnowledgeNode>  $entries  入口のノード（関係の深い順）
     * @param  string  $status  たどった先のノードの状態（KnowledgeNode::STATUS_*。KnowledgeChat::STATUS_ANY なら状態で絞らない）
     * @return array{nodes: Collection<int, KnowledgeNode>, edges: Collection<int, KnowledgeEdge>, known: Collection<int, KnowledgeNode>}
     *                                                                                                                                    たどって新しく見つけたノード（入口は含まない）、集めた関係（入口に近い順）、関係の両端になりうるすべてのノード（id => ノード）
     */
    public function around(User $user, Collection $entries, string $status = KnowledgeNode::STATUS_CONFIRMED, int $depth = self::DEPTH): array
    {
        /** @var Collection<int, KnowledgeNode> $known */
        $known = $entries->keyBy('id');
        $found = collect();
        $edges = collect();
        // 入口の順位。近い入口につながる関係から選ぶ。
        $rank = $entries->pluck('id')->flip();
        $frontier = $entries->pluck('id')->all();

        for ($hop = 1; $hop <= $depth && $frontier !== [] && $edges->count() < self::MAX_EDGES; $hop++) {
            $candidates = KnowledgeEdge::query()
                ->visibleTo($user->id)
                ->where('status', KnowledgeNode::STATUS_CONFIRMED)
                ->where(fn ($query) => $query->whereIn('source_node_id', $frontier)->orWhereIn('target_node_id', $frontier))
                ->whereNotIn('id', $edges->pluck('id')->all())
                ->with('relationType')
                ->orderBy('id')
                ->limit(self::FETCH_PER_HOP)
                ->get()
                ->sortBy(fn (KnowledgeEdge $edge) => min($rank[$edge->source_node_id] ?? PHP_INT_MAX, $rank[$edge->target_node_id] ?? PHP_INT_MAX))
                ->values();

            $newIds = $candidates
                ->flatMap(fn (KnowledgeEdge $edge) => [$edge->source_node_id, $edge->target_node_id])
                ->unique()
                ->reject(fn (int $id) => $known->has($id))
                ->values();

            $newNodes = $newIds->isEmpty() ? collect() : KnowledgeNode::query()
                ->visibleTo($user->id)
                ->whereIn('id', $newIds->all())
                ->whereIn('node_type', self::NODE_TYPES)
                ->when($status !== KnowledgeChat::STATUS_ANY, fn ($query) => $query->where('status', $status))
                ->get()
                ->keyBy('id');

            $next = [];

            foreach ($candidates as $edge) {
                if ($edges->count() >= self::MAX_EDGES) {
                    break;
                }

                // 両端が、入口・前の段・この段で見つけたノードのどれかであること。
                $ends = [$edge->source_node_id, $edge->target_node_id];

                if (collect($ends)->contains(fn (int $id) => ! $known->has($id) && ! $newNodes->has($id))) {
                    continue;
                }

                $edges->push($edge);

                foreach ($ends as $id) {
                    if (! $known->has($id)) {
                        $known[$id] = $newNodes[$id];
                        $found[$id] = $newNodes[$id];
                        $rank[$id] = $rank->count();
                        $next[] = $id;
                    }
                }
            }

            $frontier = $next;
        }

        return ['nodes' => $found->values(), 'edges' => $edges, 'known' => $known];
    }

    /**
     * 「A（種類、id）—関係→ B（種類、id）」の形の行にする。
     *
     * @param  Collection<int, KnowledgeEdge>  $edges
     * @param  Collection<int, KnowledgeNode>  $nodes  関係の両端のノード（id => ノード）
     */
    public static function describeEdges(Collection $edges, Collection $nodes): string
    {
        return $edges
            ->map(fn (KnowledgeEdge $edge) => '- '.self::describeNode($nodes[$edge->source_node_id])
                .' —'.($edge->relationType?->label ?? '関係する').'→ '
                .self::describeNode($nodes[$edge->target_node_id]))
            ->implode("\n");
    }

    private static function describeNode(KnowledgeNode $node): string
    {
        $status = $node->status === KnowledgeNode::STATUS_CONFIRMED ? '' : '、'.KnowledgeNode::statusLabelFor($node->status);

        return "{$node->title}（".KnowledgeNode::typeLabelFor($node->node_type)."、id {$node->id}{$status}）";
    }
}
