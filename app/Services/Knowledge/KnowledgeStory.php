<?php

namespace App\Services\Knowledge;

use App\Models\KnowledgeEdge;
use App\Models\KnowledgeNode;
use App\Models\KnowledgeRelationType;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * 入口の知識に関わる出来事を集め、因果（きっかけ・結果）をたどって、日付の順に並べる（public_docs/context_tables.md）。
 *
 * 1. 入口が出来事・設計判断・実装ならそれ自身、入口に「関わる」でつながる出来事から始める。
 * 2. 「きっかけになった」「結果として生んだ」を前後に DEPTH 段までたどる（確認済みの関係だけ）。
 * 3. 日付の順に並べる。同じ日付は因果の元 → 先の順。日付のない設計判断・実装は、つながる出来事の直後に置く。
 *
 * 本人が見られるノード・関係だけ（visibleTo）。廃止したノードは入れない。
 */
class KnowledgeStory
{
    public const DEPTH = 3;

    /** 並べるノードの上限（指示・画面が長くなりすぎないように）。 */
    public const MAX_NODES = 40;

    /** 物語に並ぶノードの種類。 */
    public const NODE_TYPES = [KnowledgeNode::TYPE_EVENT, KnowledgeNode::TYPE_DECISION, KnowledgeNode::TYPE_IMPLEMENTATION];

    /** AI に渡す説明の長さの上限。 */
    public const MAX_DESCRIPTION = 160;

    /** 質問から選ぶ入口の上限（意味の近さで選ぶもの・名称で選ぶもの、それぞれ）。 */
    public const MAX_ENTRIES = 10;

    /** 入口にできるノードの種類（動画・分析は出典なので入口にしない）。 */
    public const ENTRY_TYPES = [KnowledgeNode::TYPE_CONCEPT, KnowledgeNode::TYPE_DECISION, KnowledgeNode::TYPE_IMPLEMENTATION, KnowledgeNode::TYPE_EVENT];

    public function __construct(private readonly KnowledgeEmbedder $embedder) {}

    /**
     * 「グラフに質問する」の〇物語で AI に渡す年表と、文の中の参照（n1, n2 …）からノードを引く表。
     * 入口は、質問と意味の近い知識・出来事と、名称が質問にそのまま含まれるもの。出来事が見つからなければ null。
     *
     * @return array{text: string, refs: array<string, array{label: string, type: string, file: null, location: null, knowledge_id: int}>, entries: int, nodes: int, edges: int}|null
     */
    public function context(User $user, string $question, float $minSimilarity = KnowledgeChatContext::MIN_SIMILARITY): ?array
    {
        $entries = $this->entries($user, $question, $minSimilarity);
        $story = $this->around($user, $entries);

        if ($story['nodes']->isEmpty()) {
            return null;
        }

        ['text' => $timeline, 'refs' => $refs] = self::describe($story);
        $nodes = $story['nodes']->merge($story['involves']->flatten())->keyBy('id');

        $text = "## 年表（日付の順。確認済みの出来事と、きっかけ・結果の関係）\n".$timeline;

        return [
            'text' => $text,
            'refs' => collect($refs)
                ->mapWithKeys(fn (string $ref, int $id) => [$ref => [
                    'label' => self::heading($nodes[$id]),
                    'type' => KnowledgeNode::typeLabelFor($nodes[$id]->node_type),
                    'file' => null,
                    'location' => null,
                    'knowledge_id' => $id,
                ]])
                ->all(),
            'entries' => $entries->count(),
            'nodes' => $story['nodes']->count(),
            'edges' => $story['edges']->count(),
        ];
    }

    /**
     * 質問に合う入口のノード（本人が見られる、廃止していないもの）。意味の近い順、そのあとに名称の合うもの。
     *
     * @return Collection<int, KnowledgeNode>
     */
    public function entries(User $user, string $question, float $minSimilarity = KnowledgeChatContext::MIN_SIMILARITY): Collection
    {
        $entries = collect();

        if ($this->embedder->enabled()) {
            try {
                $entries = $this->embedder->similarTo($this->embedder->vectorFor($question), $minSimilarity)
                    ->visibleTo($user->id)
                    ->whereIn('node_type', self::ENTRY_TYPES)
                    ->limit(self::MAX_ENTRIES)
                    ->get()
                    ->toBase();
            } catch (Throwable $e) {
                Log::warning('物語の入口を意味の近さで選べなかったため、名称だけで選びます。', ['user_id' => $user->id, 'error' => $e->getMessage()]);
            }
        }

        $byName = KnowledgeNode::query()
            ->visibleTo($user->id)
            ->whereIn('node_type', self::ENTRY_TYPES)
            ->where('status', '!=', KnowledgeNode::STATUS_DEPRECATED)
            ->whereNotIn('id', $entries->pluck('id')->all())
            ->get(['id', 'node_type', 'title', 'status', 'owner_id'])
            ->filter(fn (KnowledgeNode $node) => mb_strlen($node->title) >= 2 && str_contains($question, $node->title))
            ->sortByDesc(fn (KnowledgeNode $node) => mb_strlen($node->title))
            ->take(self::MAX_ENTRIES);

        return $entries->merge($byName)->values();
    }

    /**
     * @param  Collection<int, KnowledgeNode>  $entries  入口のノード
     * @param  string  $status  並べるノードの状態（KnowledgeNode::STATUS_*。KnowledgeChat::STATUS_ANY なら廃止以外すべて）
     * @return array{nodes: Collection<int, KnowledgeNode>, edges: Collection<int, KnowledgeEdge>, involves: Collection<int, Collection<int, KnowledgeNode>>}
     *                                                                                                                                                        日付の順のノード、たどった因果の関係、ノード id => 関わる知識
     */
    public function around(User $user, Collection $entries, string $status = KnowledgeNode::STATUS_CONFIRMED, int $depth = self::DEPTH): array
    {
        $empty = ['nodes' => collect(), 'edges' => collect(), 'involves' => collect()];
        $entryIds = $entries->pluck('id')->all();

        if ($entryIds === []) {
            return $empty;
        }

        $involvedEventIds = $this->confirmedEdges($user, [KnowledgeRelationType::KEY_INVOLVES])
            ->whereIn('target_node_id', $entryIds)
            ->pluck('source_node_id')
            ->all();

        $startIds = collect([
            ...$entries->filter(fn (KnowledgeNode $node) => in_array($node->node_type, self::NODE_TYPES, true))->pluck('id'),
            ...$involvedEventIds,
        ])->unique()->values()->all();

        $known = $this->nodes($user, $startIds, $status)->keyBy('id');

        if ($known->isEmpty()) {
            return $empty;
        }

        $edges = collect();
        $frontier = $known->keys()->all();

        for ($hop = 1; $hop <= $depth && $frontier !== [] && $known->count() < self::MAX_NODES; $hop++) {
            $candidates = $this->confirmedEdges($user, KnowledgeRelationType::CAUSAL_KEYS)
                ->where(fn ($query) => $query->whereIn('source_node_id', $frontier)->orWhereIn('target_node_id', $frontier))
                ->whereNotIn('id', $edges->pluck('id')->all())
                ->with('relationType')
                ->orderBy('id')
                ->limit(self::MAX_NODES * 4)
                ->get();

            $newIds = $candidates
                ->flatMap(fn (KnowledgeEdge $edge) => [$edge->source_node_id, $edge->target_node_id])
                ->unique()
                ->reject(fn (int $id) => $known->has($id))
                ->take(self::MAX_NODES - $known->count())
                ->values()
                ->all();

            $newNodes = $this->nodes($user, $newIds, $status)->keyBy('id');
            $next = [];

            foreach ($candidates as $edge) {
                foreach ([$edge->source_node_id, $edge->target_node_id] as $id) {
                    if (! $known->has($id) && $newNodes->has($id)) {
                        $known[$id] = $newNodes[$id];
                        $next[] = $id;
                    }
                }

                if ($known->has($edge->source_node_id) && $known->has($edge->target_node_id)) {
                    $edges->push($edge);
                }
            }

            $frontier = $next;
        }

        $edges = $edges->unique('id')->values();

        // 出来事が 1 つもなければ物語にならない（設計判断・実装だけが並ぶ）。
        if (! $known->contains(fn (KnowledgeNode $node) => $node->node_type === KnowledgeNode::TYPE_EVENT)) {
            return $empty;
        }

        return [
            'nodes' => $this->order($known, $edges),
            'edges' => $edges,
            'involves' => $this->involves($user, $known->keys()->all()),
        ];
    }

    /**
     * AI に渡す年表の文。ノードは「n1」などの参照で書き、参照からノードを引く表も返す。
     *
     * @param  array{nodes: Collection<int, KnowledgeNode>, edges: Collection<int, KnowledgeEdge>, involves: Collection<int, Collection<int, KnowledgeNode>>}  $story
     * @param  array<int, string>  $refs  ノード id => 参照（足りないものはここで足す）
     * @return array{text: string, refs: array<int, string>}
     */
    public static function describe(array $story, array $refs = []): array
    {
        $ref = function (KnowledgeNode $node) use (&$refs): string {
            return $refs[$node->id] ??= 'n'.(count($refs) + 1);
        };
        $name = fn (KnowledgeNode $node) => "{$ref($node)} ".self::heading($node);

        $lines = [];

        foreach ($story['nodes'] as $node) {
            $line = '- '.$name($node);

            if ($node->description) {
                $line .= ' — '.Str::limit(preg_replace('/\s+/u', ' ', $node->description), self::MAX_DESCRIPTION);
            }

            $lines[] = $line;

            $involves = $story['involves']->get($node->id, collect());

            if ($involves->isNotEmpty()) {
                $lines[] = '    関わる：'.$involves->map(fn (KnowledgeNode $other) => "{$ref($other)} [".KnowledgeNode::typeLabelFor($other->node_type)."] {$other->title}")->implode('、');
            }

            foreach ($story['edges']->where('source_node_id', $node->id) as $edge) {
                $target = $story['nodes']->firstWhere('id', $edge->target_node_id);

                if ($target !== null) {
                    $lines[] = "    {$edge->relationType->label} → {$ref($target)}";
                }
            }
        }

        return ['text' => implode("\n", $lines), 'refs' => $refs];
    }

    /**
     * 「2026-10-04 [問題] 名称」の形の見出し。日付のないノードは種類だけ。
     */
    public static function heading(KnowledgeNode $node): string
    {
        $kind = $node->node_type === KnowledgeNode::TYPE_EVENT
            ? KnowledgeNode::eventKindLabelFor($node->event_kind) ?? KnowledgeNode::typeLabelFor($node->node_type)
            : KnowledgeNode::typeLabelFor($node->node_type);

        return trim(($node->occurredLabel() ?? '日付なし')." [{$kind}] {$node->title}");
    }

    /**
     * 日付の順に並べる。同じ日付は因果の元 → 先の順（関係の段数）、その次は id の順。
     * 日付のないノードは、因果でつながるノードのうちいちばん早い日付の直後、つながりもなければ最後に置く。
     *
     * @param  Collection<int, KnowledgeNode>  $nodes  id => ノード
     * @param  Collection<int, KnowledgeEdge>  $edges
     * @return Collection<int, KnowledgeNode>
     */
    private function order(Collection $nodes, Collection $edges): Collection
    {
        // 因果の段数（元が 0、その先が 1 …）。循環はないはずだが、念のため回数を制限する。
        $level = $nodes->map(fn () => 0)->all();

        for ($i = 0; $i < $nodes->count(); $i++) {
            $changed = false;

            foreach ($edges as $edge) {
                if ($level[$edge->target_node_id] <= $level[$edge->source_node_id]) {
                    $level[$edge->target_node_id] = $level[$edge->source_node_id] + 1;
                    $changed = true;
                }
            }

            if (! $changed) {
                break;
            }
        }

        $sortTime = $nodes->map(function (KnowledgeNode $node) use ($nodes, $edges) {
            if ($node->occurred_at !== null) {
                return $node->occurred_at->getTimestamp();
            }

            $neighbors = $edges
                ->filter(fn (KnowledgeEdge $edge) => in_array($node->id, [$edge->source_node_id, $edge->target_node_id], true))
                ->map(fn (KnowledgeEdge $edge) => $nodes[$edge->source_node_id === $node->id ? $edge->target_node_id : $edge->source_node_id]->occurred_at?->getTimestamp())
                ->filter();

            return $neighbors->isEmpty() ? PHP_INT_MAX : $neighbors->min();
        });

        return $nodes
            ->sortBy([
                fn (KnowledgeNode $a, KnowledgeNode $b) => $sortTime[$a->id] <=> $sortTime[$b->id],
                // 同じ時刻なら、日付のあるノードを先に（日付のないものは「直後」に置く）。
                fn (KnowledgeNode $a, KnowledgeNode $b) => ($a->occurred_at === null) <=> ($b->occurred_at === null),
                fn (KnowledgeNode $a, KnowledgeNode $b) => $level[$a->id] <=> $level[$b->id],
                fn (KnowledgeNode $a, KnowledgeNode $b) => $a->id <=> $b->id,
            ])
            ->values();
    }

    /**
     * 物語のノードが「関わる」知識（ノード id => 知識）。
     *
     * @param  list<int>  $nodeIds
     * @return Collection<int, Collection<int, KnowledgeNode>>
     */
    private function involves(User $user, array $nodeIds): Collection
    {
        $edges = $this->confirmedEdges($user, [KnowledgeRelationType::KEY_INVOLVES])
            ->whereIn('source_node_id', $nodeIds)
            ->orderBy('id')
            ->get();

        $targets = $edges->isEmpty() ? collect() : KnowledgeNode::query()
            ->visibleTo($user->id)
            ->whereIn('id', $edges->pluck('target_node_id')->unique()->all())
            ->where('status', '!=', KnowledgeNode::STATUS_DEPRECATED)
            ->get()
            ->keyBy('id');

        return $edges
            ->filter(fn (KnowledgeEdge $edge) => $targets->has($edge->target_node_id))
            ->groupBy('source_node_id')
            ->map(fn (Collection $group) => $group->map(fn (KnowledgeEdge $edge) => $targets[$edge->target_node_id])->values());
    }

    /**
     * @param  list<string>  $keys
     * @return Builder<KnowledgeEdge>
     */
    private function confirmedEdges(User $user, array $keys)
    {
        return KnowledgeEdge::query()
            ->visibleTo($user->id)
            ->where('status', KnowledgeNode::STATUS_CONFIRMED)
            ->whereHas('relationType', fn ($query) => $query->whereIn('key', $keys));
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, KnowledgeNode>
     */
    private function nodes(User $user, array $ids, string $status): Collection
    {
        if ($ids === []) {
            return collect();
        }

        return KnowledgeNode::query()
            ->visibleTo($user->id)
            ->whereIn('id', $ids)
            ->whereIn('node_type', self::NODE_TYPES)
            ->where('status', '!=', KnowledgeNode::STATUS_DEPRECATED)
            ->when($status !== KnowledgeChat::STATUS_ANY, fn ($query) => $query->where('status', $status))
            ->get()
            ->toBase();
    }
}
