<?php

namespace App\Services\Knowledge;

use App\Models\KnowledgeNode;
use App\Models\KnowledgeRelationType;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * 「グラフに質問する」で AI に渡す文脈。知識入りの graph.json（bin/knowledge-graph）を、質問に合うノードから 2 段までたどる。
 * graphify の query（WSL の CLI）はアプリのコンテナから呼べないので、同じ考え方（質問に合うノードを入口に、関係をたどる）を PHP で行う。
 *
 * - 入口：知識のノードは、質問と意味の近いもの（埋め込み）と、名称が質問にそのまま含まれるもの。
 *   コードのノードは（知識とコードのときだけ）、質問に書かれた英字の名前（クラス名・メソッド名など）と名前が合うもの。
 * - たどる関係：知識だけなら knowledge_ で始まる関係（候補・動画・分析も通る）。知識とコードなら、コードどうしの関係（imports・calls など）も。
 * - 渡す量には上限を設ける（MAX_NODES・MAX_EDGES。つながりの多いノードは MAX_NEIGHBORS まで）。
 * - graph.json は共有の知識だけ（個人の知識は入っていない）。
 */
class KnowledgeGraphQuery
{
    public const DEPTH = 2;

    /** 意味の近さで選ぶ知識の入口の上限と、名前で選ぶ入口の上限。 */
    public const MAX_KNOWLEDGE_ENTRIES = 10;

    public const MAX_NAME_ENTRIES = 10;

    public const MAX_NODES = 150;

    public const MAX_EDGES = 250;

    /** 1 つのノードからたどる関係の上限（User や基底クラスのように、つながりの多いノードで広がりすぎないように）。 */
    public const MAX_NEIGHBORS = 25;

    /** 知識のノードの説明を渡す長さの上限。 */
    public const MAX_DESCRIPTION = 120;

    private const KNOWLEDGE_PREFIX = 'http_localhost_knowledge_';

    public function __construct(private readonly KnowledgeEmbedder $embedder) {}

    /**
     * AI に渡す文脈と、文の中の参照（n1, n2 …）からノードを引く表。graph.json がない・入口が見つからないときは null。
     *
     * @return array{text: string, refs: array<string, array{label: string, type: string, file: ?string, location: ?string, knowledge_id: ?int}>, entries: int, nodes: int, edges: int}|null
     */
    public function context(User $user, string $question, bool $withCode, float $minSimilarity = KnowledgeChatContext::MIN_SIMILARITY): ?array
    {
        $graph = $this->load();

        if ($graph === null) {
            return null;
        }

        $entries = $this->entries($graph, $user, $question, $withCode, $minSimilarity);

        if ($entries === []) {
            return null;
        }

        [$nodeIds, $edges] = $this->traverse($graph, $entries, $withCode);

        return $this->describe($graph, $entries, $nodeIds, $edges);
    }

    /**
     * @return array{nodes: array<string, array<string, mixed>>, adjacency: array<string, list<int>>, edges: list<array<string, mixed>>}|null
     */
    private function load(): ?array
    {
        $path = (string) config('services.knowledge_graph.json');

        if (! is_file($path)) {
            return null;
        }

        $json = json_decode((string) file_get_contents($path), true);

        if (! is_array($json) || ! isset($json['nodes'])) {
            return null;
        }

        $nodes = [];

        foreach ($json['nodes'] as $node) {
            $nodes[(string) $node['id']] = $node;
        }

        $edges = array_values(array_filter($json['links'] ?? $json['edges'] ?? [], fn (array $edge) => isset($nodes[$edge['source']], $nodes[$edge['target']])));
        $adjacency = [];

        foreach ($edges as $index => $edge) {
            $adjacency[$edge['source']][] = $index;
            $adjacency[$edge['target']][] = $index;
        }

        return ['nodes' => $nodes, 'adjacency' => $adjacency, 'edges' => $edges];
    }

    /**
     * 入口のノードの id（graph.json の id）。質問に近い順。
     *
     * @return list<string>
     */
    private function entries(array $graph, User $user, string $question, bool $withCode, float $minSimilarity): array
    {
        $entries = [];

        // 意味の近い知識。graph.json にあるもの（共有の知識）だけ。
        if ($this->embedder->enabled()) {
            try {
                $ids = $this->embedder->similarTo($this->embedder->vectorFor($question), $minSimilarity)
                    ->visibleTo($user->id)
                    ->limit(self::MAX_KNOWLEDGE_ENTRIES * 2)
                    ->get()
                    ->pluck('id');

                foreach ($ids as $id) {
                    if (isset($graph['nodes'][self::KNOWLEDGE_PREFIX.$id]) && count($entries) < self::MAX_KNOWLEDGE_ENTRIES) {
                        $entries[] = self::KNOWLEDGE_PREFIX.$id;
                    }
                }
            } catch (Throwable $e) {
                Log::warning('グラフへの質問の入口を意味の近さで選べなかったため、名前だけで選びます。', ['user_id' => $user->id, 'error' => $e->getMessage()]);
            }
        }

        // 名前が質問に合うノード。知識は名称が質問に含まれるもの、コードは質問の英字の名前と同じ名前のもの。
        $words = collect(preg_split('/[^A-Za-z0-9_]+/', $question))
            ->filter(fn (string $word) => strlen($word) >= 3)
            ->map(fn (string $word) => strtolower($word))
            ->unique()
            ->all();
        $byName = [];

        foreach ($graph['nodes'] as $id => $node) {
            $id = (string) $id;
            $isKnowledge = str_starts_with($id, self::KNOWLEDGE_PREFIX);

            if ($isKnowledge) {
                $title = $this->title((string) ($node['label'] ?? ''));

                if (mb_strlen($title) >= 2 && str_contains($question, $title)) {
                    $byName[$id] = mb_strlen($title);
                }
            } elseif ($withCode && $words !== []) {
                $name = strtolower(preg_replace('/\(\)$/', '', Str::afterLast((string) ($node['label'] ?? ''), '.')));

                // シンボルの名前が合うか、ファイルのノード（行のないノード）でファイル名が合うか。
                $isFile = ($node['source_location'] ?? null) === null;
                $fileName = strtolower(pathinfo((string) ($node['source_file'] ?? ''), PATHINFO_FILENAME));

                if (in_array($name, $words, true) || ($isFile && in_array($fileName, $words, true))) {
                    $byName[$id] = strlen($name);
                }
            }
        }

        // 長い名前ほど質問に特有なので先に。
        arsort($byName);

        foreach (array_slice(array_keys($byName), 0, self::MAX_NAME_ENTRIES) as $id) {
            $entries[] = (string) $id;
        }

        return array_values(array_unique($entries));
    }

    /**
     * 入口から両方向に DEPTH 段までたどる。入口に近いものから、上限まで。
     *
     * @param  list<string>  $entries
     * @return array{0: list<string>, 1: list<array<string, mixed>>}
     */
    private function traverse(array $graph, array $entries, bool $withCode): array
    {
        $reached = array_fill_keys($entries, true);
        $edgeIndexes = [];
        $frontier = $entries;

        for ($step = 0; $step < self::DEPTH && $frontier !== []; $step++) {
            $next = [];

            foreach ($frontier as $id) {
                $taken = 0;

                foreach ($graph['adjacency'][$id] ?? [] as $index) {
                    $edge = $graph['edges'][$index];

                    if (! $withCode && ! str_starts_with((string) ($edge['relation'] ?? ''), 'knowledge_')) {
                        continue;
                    }

                    if ($taken >= self::MAX_NEIGHBORS || count($edgeIndexes) >= self::MAX_EDGES) {
                        break;
                    }

                    $other = $edge['source'] === $id ? $edge['target'] : $edge['source'];

                    if (! isset($reached[$other])) {
                        if (count($reached) >= self::MAX_NODES) {
                            continue;
                        }

                        $reached[$other] = true;
                        $next[] = $other;
                    }

                    $edgeIndexes[$index] = true;
                    $taken++;
                }
            }

            $frontier = $next;
        }

        return [array_keys($reached), array_map(fn (int $index) => $graph['edges'][$index], array_keys($edgeIndexes))];
    }

    /**
     * @param  list<string>  $entries
     * @param  list<string>  $nodeIds
     * @param  list<array<string, mixed>>  $edges
     * @return array{text: string, refs: array<string, array{label: string, type: string, file: ?string, location: ?string, knowledge_id: ?int}>, entries: int, nodes: int, edges: int}
     */
    private function describe(array $graph, array $entries, array $nodeIds, array $edges): array
    {
        $knowledgeIds = collect($nodeIds)
            ->filter(fn (string $id) => str_starts_with($id, self::KNOWLEDGE_PREFIX))
            ->map(fn (string $id) => (int) Str::after($id, self::KNOWLEDGE_PREFIX))
            ->values();
        $descriptions = KnowledgeNode::query()->whereIn('id', $knowledgeIds->all())->pluck('description', 'id');
        $relationLabels = KnowledgeRelationType::query()->pluck('label', 'key')->mapWithKeys(fn (string $label, string $key) => ['knowledge_'.$key => $label])->all();
        $relationLabels[KnowledgeGraphExporter::CODE_RELATION] = 'コードにある';

        $refs = [];
        $refOf = [];

        foreach ($nodeIds as $i => $id) {
            $node = $graph['nodes'][$id];
            $ref = 'n'.($i + 1);
            $knowledgeId = str_starts_with($id, self::KNOWLEDGE_PREFIX) ? (int) Str::after($id, self::KNOWLEDGE_PREFIX) : null;
            $refOf[$id] = $ref;
            $refs[$ref] = [
                'label' => $knowledgeId !== null ? (string) $node['label'] : '[コード] '.$node['label'],
                'type' => $knowledgeId !== null ? 'knowledge' : (string) ($node['file_type'] ?? 'code'),
                'file' => $knowledgeId !== null ? null : ($node['source_file'] ?? null),
                'location' => $knowledgeId !== null ? null : ($node['source_location'] ?? null),
                'knowledge_id' => $knowledgeId,
            ];
        }

        $line = function (string $id) use ($refs, $refOf, $descriptions): string {
            $ref = $refOf[$id];
            $node = $refs[$ref];
            $where = $node['file'] !== null ? '（'.$node['file'].($node['location'] ? ' '.$node['location'] : '').'）' : '';
            $description = $node['knowledge_id'] !== null && filled($descriptions[$node['knowledge_id']] ?? null)
                ? ' — '.Str::limit((string) $descriptions[$node['knowledge_id']], self::MAX_DESCRIPTION)
                : '';

            return "- {$ref}：{$node['label']}{$where}{$description}";
        };

        $entrySet = array_fill_keys($entries, true);
        $edgeLines = array_map(function (array $edge) use ($refOf, $relationLabels): string {
            $relation = (string) ($edge['relation'] ?? 'related');
            $confidence = ($edge['confidence'] ?? 'EXTRACTED') === 'EXTRACTED' ? '' : '（'.$edge['confidence'].'：推測）';

            return '- '.$refOf[$edge['source']].' —'.($relationLabels[$relation] ?? $relation).$confidence.'→ '.$refOf[$edge['target']];
        }, $edges);

        $text = implode("\n", [
            '## 入口のノード（質問に近いもの。id：名称（コードはファイルと行） — 説明）',
            implode("\n", array_map($line, $entries)),
            '',
            '## たどったノード',
            implode("\n", array_map($line, array_values(array_filter($nodeIds, fn (string $id) => ! isset($entrySet[$id]))))) ?: '（なし）',
            '',
            '## 関係（接続元 —関係→ 接続先）',
            implode("\n", $edgeLines) ?: '（なし）',
        ]);

        return ['text' => $text, 'refs' => $refs, 'entries' => count($entries), 'nodes' => count($nodeIds), 'edges' => count($edges)];
    }

    /** 知識のノードの名称から、先頭の [概念] などを除く。 */
    private function title(string $label): string
    {
        return trim((string) preg_replace('/^\[[^\]]+\]\s*/u', '', $label));
    }
}
