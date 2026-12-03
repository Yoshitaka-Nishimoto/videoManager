<?php

namespace App\Services\Knowledge;

use App\Models\KnowledgeEdge;
use App\Models\KnowledgeNode;
use App\Models\User;

/**
 * 知識入りの graph.html（bin/knowledge-graph）を、指定したノードの周りだけに絞る。
 *
 * graph.html は、ノードとエッジを「const RAW_NODES = [...];」「const RAW_EDGES = [...];」の 1 行ずつで持っている。
 * その 2 行を絞った JSON に置き換え、開いたときに起点のノードを選んだ状態にする。
 *
 * 絞り方は 2 つ。
 * - around：graph.html の知識の関係（ラベルが knowledge_ で始まるエッジ）を両方向にたどる。候補の関係・動画・分析も通る。
 *   コードのノードは「実装 → コード」の先として出すが、コードどうしの関係（imports・calls など）はたどらない。
 * - asAi：知識への質問で AI に渡す範囲（KnowledgeNeighborhood）と同じノード・関係だけを残す。
 */
class KnowledgeGraphView
{
    /** たどる段数の既定値と上限。 */
    public const DEPTH = 2;

    public const MAX_DEPTH = 5;

    private const NODES_PREFIX = 'const RAW_NODES = ';

    private const EDGES_PREFIX = 'const RAW_EDGES = ';

    /** 出来事のノードのラベルの先頭（KnowledgeGraphExporter が付ける）。 */
    public const EVENT_LABEL_PREFIX = '[出来事]';

    /** 出来事のノードの色と大きさ。graphify のコミュニティの色（Tableau 10）と重ならない色にする。 */
    public const EVENT_COLOR = '#F5C518';

    public const EVENT_BORDER = '#9A7B00';

    public const EVENT_SIZE = 22;

    /**
     * graph.html の出来事のノードを、コミュニティの色ではなく出来事の色・大きさにする（bin/knowledge-graph で作ったあとに一度かける）。
     * 形が違う graph.html は null。何度かけても同じ結果になる。
     */
    public function colorEvents(string $html): ?string
    {
        $graph = $this->parse($html);

        if ($graph === null) {
            return null;
        }

        $lines = $graph['lines'];
        $lines[$graph['nodesLine']] = self::NODES_PREFIX.$this->encode($this->colorEventNodes($graph['nodes'])).';';

        return implode("\n", $lines);
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     * @return list<array<string, mixed>>
     */
    private function colorEventNodes(array $nodes): array
    {
        return array_map(function (array $node) {
            if (! str_starts_with((string) ($node['label'] ?? ''), self::EVENT_LABEL_PREFIX)) {
                return $node;
            }

            $node['color'] = [
                'background' => self::EVENT_COLOR,
                'border' => self::EVENT_BORDER,
                'highlight' => ['background' => '#ffffff', 'border' => self::EVENT_BORDER],
            ];
            if ((float) ($node['size'] ?? 0) < self::EVENT_SIZE) {
                $node['size'] = self::EVENT_SIZE;
            }

            return $node;
        }, $nodes);
    }

    public function __construct(private readonly KnowledgeNeighborhood $neighborhood) {}

    /** graph.html での知識ノードの id（graphify が Source から付け直した id）。 */
    public static function graphId(int $nodeId): string
    {
        return 'http_localhost_knowledge_'.$nodeId;
    }

    /**
     * 起点のノードから、graph.html の知識の関係で $depth 段までたどれる部分だけの graph.html。起点が graph.html にないときは null。
     */
    public function around(string $html, int $nodeId, int $depth = self::DEPTH): ?string
    {
        $depth = max(1, min(self::MAX_DEPTH, $depth));
        $graph = $this->parse($html);
        $start = self::graphId($nodeId);

        if ($graph === null || ! isset($graph['ids'][$start])) {
            return null;
        }

        $reached = $this->reach($graph['edges'], $start, $depth);
        $nodes = array_values(array_filter($graph['nodes'], fn (array $node) => isset($reached[$node['id']])));
        $edges = array_values(array_filter($graph['edges'], fn (array $edge) => isset($reached[$edge['from']], $reached[$edge['to']])));

        return $this->render($graph, $nodes, $edges, $start, '起点から '.$depth.' 段');
    }

    /**
     * 知識への質問で、このノードを入口にしたとき AI に渡す範囲（KnowledgeNeighborhood）と同じノード・関係だけの graph.html。
     * 起点が graph.html にないとき・本人が見られないときは null。
     * graph.html にない知識（個人の知識・作った後に増えた知識）は表示できないので、その件数を上の欄に出す。
     *
     * @param  string  $status  たどった先のノードの状態（KnowledgeChat::STATUSES）
     */
    public function asAi(string $html, User $user, int $nodeId, string $status = KnowledgeNode::STATUS_CONFIRMED): ?string
    {
        $graph = $this->parse($html);
        $start = self::graphId($nodeId);
        $entry = KnowledgeNode::query()->visibleTo($user->id)->find($nodeId);

        if ($graph === null || $entry === null || ! isset($graph['ids'][$start])) {
            return null;
        }

        $around = $this->neighborhood->around($user, collect([$entry]), $status);
        $wantedNodes = [$start => true];

        foreach ($around['nodes'] as $node) {
            $wantedNodes[self::graphId($node->id)] = true;
        }

        $wantedEdges = $around['edges']
            ->mapWithKeys(fn (KnowledgeEdge $edge) => [$this->edgeKey(self::graphId($edge->source_node_id), self::graphId($edge->target_node_id), 'knowledge_'.$edge->relationType?->key) => true])
            ->all();

        $nodes = array_values(array_filter($graph['nodes'], fn (array $node) => isset($wantedNodes[$node['id']])));
        $edges = array_values(array_filter($graph['edges'], fn (array $edge) => isset($wantedEdges[$this->edgeKey($edge['from'], $edge['to'], (string) ($edge['label'] ?? ''))])));

        $missing = (count($wantedNodes) - count($nodes)) + (count($wantedEdges) - count($edges));
        $note = 'AI と同じ範囲（'.KnowledgeNeighborhood::DEPTH.' 段、'.KnowledgeChat::statusLabel($status).'）'
            .($missing > 0 ? ' &middot; graph.html にない '.$missing.' 件は表示できません' : '');

        return $this->render($graph, $nodes, $edges, $start, $note);
    }

    /**
     * @param  array{lines: list<string>, nodesLine: int, edgesLine: int}  $graph
     * @param  list<array<string, mixed>>  $nodes
     * @param  list<array<string, mixed>>  $edges
     */
    private function render(array $graph, array $nodes, array $edges, string $start, string $note): string
    {
        $lines = $graph['lines'];
        // 色をかける前に作った graph.html でも、絞った表示では出来事の色にする。
        $lines[$graph['nodesLine']] = self::NODES_PREFIX.$this->encode($this->colorEventNodes($nodes)).';';
        $lines[$graph['edgesLine']] = self::EDGES_PREFIX.$this->encode($edges).';';
        $html = implode("\n", $lines);

        $html = preg_replace(
            '/<div id="stats">.*?<\/div>/',
            '<div id="stats">'.count($nodes).' nodes &middot; '.count($edges).' edges &middot; '.$note.'</div>',
            $html,
            1,
        );

        // 配置が落ち着いたら、起点のノードを選んで説明を出す。
        $focus = '<script>network.once("stabilizationIterationsDone", () => focusNode('.$this->encode($start).'));</script>';

        return str_replace('</body>', $focus."\n</body>", $html);
    }

    /**
     * graph.html のノード・エッジと、それを持つ行。形が違うときは null。
     *
     * @return array{lines: list<string>, nodesLine: int, edgesLine: int, nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>, ids: array<string, true>}|null
     */
    private function parse(string $html): ?array
    {
        $lines = explode("\n", $html);
        $nodesLine = $this->lineStartingWith($lines, self::NODES_PREFIX);
        $edgesLine = $this->lineStartingWith($lines, self::EDGES_PREFIX);

        if ($nodesLine === null || $edgesLine === null) {
            return null;
        }

        $nodes = $this->decode($lines[$nodesLine], self::NODES_PREFIX);

        return [
            'lines' => $lines,
            'nodesLine' => $nodesLine,
            'edgesLine' => $edgesLine,
            'nodes' => $nodes,
            'edges' => $this->decode($lines[$edgesLine], self::EDGES_PREFIX),
            'ids' => array_fill_keys(array_column($nodes, 'id'), true),
        ];
    }

    private function edgeKey(string $from, string $to, string $label): string
    {
        return $from."\n".$to."\n".$label;
    }

    /**
     * 知識の関係を両方向にたどって、$depth 段までに着くノードの id（id => true）。
     *
     * @param  list<array<string, mixed>>  $edges
     * @return array<string, true>
     */
    private function reach(array $edges, string $start, int $depth): array
    {
        $neighbors = [];

        foreach ($edges as $edge) {
            if (! str_starts_with((string) ($edge['label'] ?? ''), 'knowledge_')) {
                continue;
            }

            $neighbors[$edge['from']][] = $edge['to'];
            $neighbors[$edge['to']][] = $edge['from'];
        }

        $reached = [$start => true];
        $frontier = [$start];

        for ($step = 0; $step < $depth && $frontier !== []; $step++) {
            $next = [];

            foreach ($frontier as $id) {
                foreach ($neighbors[$id] ?? [] as $neighbor) {
                    if (! isset($reached[$neighbor])) {
                        $reached[$neighbor] = true;
                        $next[] = $neighbor;
                    }
                }
            }

            $frontier = $next;
        }

        return $reached;
    }

    /**
     * @param  list<string>  $lines
     */
    private function lineStartingWith(array $lines, string $prefix): ?int
    {
        foreach ($lines as $index => $line) {
            if (str_starts_with($line, $prefix)) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function decode(string $line, string $prefix): array
    {
        return json_decode(rtrim(substr($line, strlen($prefix)), "; \r"), true, flags: JSON_THROW_ON_ERROR);
    }

    /** script の中に置くので、< > & は \u 形式にして </script> で閉じないようにする。 */
    private function encode(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR);
    }
}
