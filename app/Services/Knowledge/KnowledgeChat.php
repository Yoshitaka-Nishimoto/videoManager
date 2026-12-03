<?php

namespace App\Services\Knowledge;

use App\Ai\Agents\GraphAssistant;
use App\Ai\Agents\KnowledgeAssistant;
use App\Models\AiUsageLog;
use App\Models\KnowledgeNode;
use App\Models\User;
use App\Services\Ai\TextAi;
use App\Services\AiUsage\AiUsageRecorder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Models\ConversationMessage;
use Laravel\Ai\Responses\AgentResponse;

/**
 * 知識への質問。本人の会話だけを続け、回答のおすすめの概念は、本人が見られる、質問したときに選んだ状態の概念だけを表示する。
 * 根拠の概念の状態は、ジャンルを絞らないときだけ選べる（ジャンルを絞るときは確認済みだけ）。
 * AI とモデルは文章の分析と同じ（TextAi。TEXT_AI_PROVIDER=openai なら OpenAI）。
 */
class KnowledgeChat
{
    /** 回答のメッセージの meta に残す、根拠に選んだ概念の類似度（id => 0〜1）のキー。 */
    public const SIMILARITIES_META_KEY = 'concept_similarities';

    /** 回答のメッセージの meta に残す、根拠にした概念の状態のキー。ないとき（以前の回答）は確認済み。 */
    public const STATUS_META_KEY = 'concept_status';

    /** 「グラフに質問する」の回答のメッセージの meta に残す、たどった範囲と回答で挙げたノードのキー。 */
    public const GRAPH_META_KEY = 'graph';

    /** 知識への質問の会話に残す相手（知識への質問と、グラフへの質問）。 */
    public const AGENTS = [KnowledgeAssistant::class, GraphAssistant::class];

    /** 「グラフに質問する」の範囲：知識の関係だけ／知識とコードの関係／出来事の年表（物語）。 */
    public const SCOPE_KNOWLEDGE = 'knowledge';

    public const SCOPE_CODE = 'code';

    public const SCOPE_STORY = 'story';

    /** 範囲 => 表示名（質問欄の選択肢の順）。 */
    public const GRAPH_SCOPES = [self::SCOPE_KNOWLEDGE => '知識', self::SCOPE_CODE => 'コード', self::SCOPE_STORY => '物語'];

    /** 「状態なし」：状態で絞らず、すべての状態の概念を根拠にする。 */
    public const STATUS_ANY = 'any';

    /** 根拠にできる概念の状態（質問欄の選択肢の順）。 */
    public const STATUSES = [self::STATUS_ANY, KnowledgeNode::STATUS_CONFIRMED, KnowledgeNode::STATUS_CANDIDATE, KnowledgeNode::STATUS_DEPRECATED];

    public function __construct(
        private readonly KnowledgeChatContext $context,
        private readonly AiUsageRecorder $usage,
        private readonly ConversationStore $store,
        private readonly KnowledgeGraphQuery $graphQuery,
        private readonly KnowledgeStory $story,
    ) {}

    /**
     * 質問して、会話の ID を返す。$conversationId が本人の会話でなければ、新しい会話にする。
     *
     * @param  float  $minSimilarity  根拠の概念を意味の近さで選ぶときの類似度の下限
     * @param  string  $status  根拠にする概念の状態（self::STATUSES）。ジャンルを指定したときは確認済みにする
     */
    public function ask(User $user, ?string $conversationId, string $question, ?string $genre = null, float $minSimilarity = KnowledgeChatContext::MIN_SIMILARITY, string $status = KnowledgeNode::STATUS_CONFIRMED): string
    {
        if ($conversationId !== null && ! $this->belongsTo($user, $conversationId)) {
            $conversationId = null;
        }

        $status = self::effectiveStatus($genre, $status);
        $context = $this->context->build($user, $genre, $question, $minSimilarity, $status);
        $text = TextAi::fromConfig();

        /** @var AgentResponse $response */
        [$response] = $this->usage->within(AiUsageLog::FEATURE_CHAT, null, fn () => $text->models()->attempt(
            fn (?string $model) => (new KnowledgeAssistant($context['text']))
                ->continueOrStart($conversationId, $user)
                ->prompt($question, provider: $text->provider, model: $model),
            purpose: '質問への回答',
            context: ['user_id' => $user->id],
        ));

        $this->rememberContext($response->conversationId, $context['similarities'], $status);

        return $response->conversationId;
    }

    /**
     * 「グラフに質問する」：知識の関係をたどった部分を根拠に答え、同じ会話に続けて残す。会話の ID を返す。
     * 知識・コードは知識入りの graph.json（KnowledgeGraphQuery）、物語は DB の出来事の年表（KnowledgeStory）を使う。
     * 回答で挙げたノード（名称・コードのファイルと行・知識の id）は、回答のメッセージの meta（GRAPH_META_KEY）に残す。
     *
     * @param  string  $scope  たどる範囲（self::GRAPH_SCOPES）
     *
     * @throws KnowledgeGraphQueryException graph.json がない・質問に合うノードや出来事が見つからないとき
     */
    public function askGraph(User $user, ?string $conversationId, string $question, string $scope, float $minSimilarity = KnowledgeChatContext::MIN_SIMILARITY): string
    {
        if ($conversationId !== null && ! $this->belongsTo($user, $conversationId)) {
            $conversationId = null;
        }

        if ($scope === self::SCOPE_STORY) {
            $context = $this->story->context($user, $question, $minSimilarity);

            if ($context === null) {
                throw new KnowledgeGraphQueryException('質問に関わる出来事が見つかりませんでした。知識の詳細画面で出来事を記録するか、類似度を下げてお試しください。');
            }
        } else {
            if (! is_file((string) config('services.knowledge_graph.json'))) {
                throw new KnowledgeGraphQueryException('graph.json がまだありません。bin/knowledge-graph で作ってください。');
            }

            $context = $this->graphQuery->context($user, $question, $scope === self::SCOPE_CODE, $minSimilarity);

            if ($context === null) {
                throw new KnowledgeGraphQueryException('質問に合うノードがグラフに見つかりませんでした。概念の名称やクラス名を質問に入れるか、類似度を下げてお試しください。');
            }
        }

        $text = TextAi::fromConfig();
        $withCode = $scope === self::SCOPE_CODE;

        /** @var AgentResponse $response */
        [$response] = $this->usage->within(AiUsageLog::FEATURE_CHAT, null, fn () => $text->models()->attempt(
            fn (?string $model) => (new GraphAssistant($context['text'], $scope))
                ->continueOrStart($conversationId, $user)
                ->prompt($question, provider: $text->provider, model: $model),
            purpose: 'グラフへの質問への回答',
            context: ['user_id' => $user->id],
        ));

        $message = $this->latestAnswer($response->conversationId);
        $output = json_decode((string) $message?->content, true);
        $nodes = collect(is_array($output) ? ($output['nodes'] ?? []) : [])
            ->filter(fn ($node) => is_array($node) && isset($context['refs'][$node['ref'] ?? '']))
            ->unique('ref')
            ->map(fn (array $node) => [...$context['refs'][$node['ref']], 'reason' => trim((string) ($node['reason'] ?? ''))])
            ->values()
            ->all();

        $message?->forceFill(['meta' => [...($message->meta ?? []), self::GRAPH_META_KEY => [
            'scope' => $scope,
            'with_code' => $withCode,
            'entries' => $context['entries'],
            'nodes' => $context['nodes'],
            'edges' => $context['edges'],
            'refs' => $nodes,
        ]]])->save();

        return $response->conversationId;
    }

    private function latestAnswer(string $conversationId): ?ConversationMessage
    {
        return ConversationMessage::query()
            ->where('conversation_id', $conversationId)
            ->where('role', 'assistant')
            ->latest('created_at')
            ->latest('id')
            ->first();
    }

    /**
     * 根拠にする概念の状態。ジャンルを指定したとき・知らない状態のときは確認済み。
     */
    public static function effectiveStatus(?string $genre, string $status): string
    {
        return ($genre === null || $genre === '') && in_array($status, self::STATUSES, true) ? $status : KnowledgeNode::STATUS_CONFIRMED;
    }

    /**
     * 根拠にする概念の状態の表示名。
     */
    public static function statusLabel(string $status): string
    {
        return $status === self::STATUS_ANY ? '状態なし' : KnowledgeNode::statusLabelFor($status);
    }

    /**
     * 根拠に選んだ概念の類似度と状態を、回答（会話の最新の assistant のメッセージ）の meta に残す。
     * 類似度はおすすめの概念の横に表示するため、状態はおすすめの概念をその状態のものに絞るため。
     *
     * @param  array<int, float>  $similarities
     */
    private function rememberContext(string $conversationId, array $similarities, string $status): void
    {
        $message = $this->latestAnswer($conversationId);

        $message?->forceFill(['meta' => [...($message->meta ?? []), self::SIMILARITIES_META_KEY => $similarities, self::STATUS_META_KEY => $status]])->save();
    }

    /**
     * 本人の、知識への質問・グラフへの質問の最新の会話。
     */
    public function latestConversationId(User $user): ?string
    {
        return ConversationMessage::query()
            ->where('participant_type', Conversation::participantType($user))
            ->where('participant_id', $user->getKey())
            ->whereIn('agent', self::AGENTS)
            ->latest('created_at')
            ->latest('id')
            ->value('conversation_id');
    }

    /** 質問の履歴に出す件数の上限。 */
    public const HISTORY_LIMIT = 50;

    /**
     * 本人がこれまでにした知識への質問・グラフへの質問（すべての会話）。新しい順。
     *
     * @return list<array{id: string, text: string, asked_at: ?Carbon}>
     */
    public function questionHistory(User $user, int $limit = self::HISTORY_LIMIT): array
    {
        return ConversationMessage::query()
            ->where('participant_type', Conversation::participantType($user))
            ->where('participant_id', $user->getKey())
            ->whereIn('agent', self::AGENTS)
            ->where('role', 'user')
            ->latest('created_at')
            ->latest('id')
            ->limit($limit)
            ->get(['id', 'content', 'created_at'])
            ->map(fn (ConversationMessage $message) => ['id' => $message->id, 'text' => trim((string) $message->content), 'asked_at' => $message->created_at])
            ->filter(fn (array $question) => $question['text'] !== '')
            ->values()
            ->all();
    }

    /**
     * 本人の質問の履歴の 1 件の文と、その質問をした会話の ID。本人の質問でなければ null。
     *
     * @return array{text: string, conversation_id: string}|null
     */
    public function historyQuestion(User $user, string $messageId): ?array
    {
        $message = ConversationMessage::query()
            ->whereKey($messageId)
            ->where('participant_type', Conversation::participantType($user))
            ->where('participant_id', $user->getKey())
            ->whereIn('agent', self::AGENTS)
            ->where('role', 'user')
            ->first(['content', 'conversation_id']);

        if ($message === null || ! $this->belongsTo($user, $message->conversation_id)) {
            return null;
        }

        return ['text' => trim((string) $message->content), 'conversation_id' => $message->conversation_id];
    }

    public function belongsTo(User $user, string $conversationId): bool
    {
        return $this->store->conversationBelongsTo($conversationId, Conversation::participantType($user), $user->getKey());
    }

    /**
     * 会話のやりとり。回答はおすすめの概念（本人が見られる、質問したときに選んだ状態の概念だけ）を付けて返す。
     * おすすめの概念は、根拠に選んだときの類似度の高い順に並べる（類似度のない概念は、AI が返した順で後ろに）。
     *
     * @return list<array{role: string, text: string, status: ?string, graph: ?array{scope: string, with_code: bool, nodes: int, edges: int, refs: list<array{label: string, type: string, file: ?string, location: ?string, knowledge_id: ?int, reason: string, node: ?KnowledgeNode}>}, concepts: list<array{node: KnowledgeNode, reason: string, similarity: ?float}>}>
     *                                                                                                                                                                                                                                                                                                                                                                     graph はグラフへの質問の回答だけ
     *                                                                                                                                                                                                                                                                                                                                                                     status は回答の根拠にした概念の状態（質問は null）
     */
    public function messages(User $user, string $conversationId): array
    {
        if (! $this->belongsTo($user, $conversationId)) {
            return [];
        }

        $messages = ConversationMessage::query()
            ->where('conversation_id', $conversationId)
            ->whereIn('role', ['user', 'assistant'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(fn (ConversationMessage $message) => $message->role === 'user'
                ? ['role' => 'user', 'text' => (string) $message->content, 'concepts' => [], 'similarities' => [], 'status' => null, 'graph' => null]
                : [
                    'role' => 'assistant',
                    ...$this->decodeAnswer((string) $message->content),
                    'similarities' => (array) ($message->meta[self::SIMILARITIES_META_KEY] ?? []),
                    'status' => (string) ($message->meta[self::STATUS_META_KEY] ?? KnowledgeNode::STATUS_CONFIRMED),
                    'graph' => is_array($message->meta[self::GRAPH_META_KEY] ?? null) ? $message->meta[self::GRAPH_META_KEY] : null,
                ])
            ->filter(fn (array $message) => $message['text'] !== '' || $message['concepts'] !== [])
            ->values();

        $nodes = $this->visibleConcepts($user, $messages->flatMap(fn (array $message) => array_column($message['concepts'], 'id')));
        // グラフの回答で挙げた知識（種類は問わない）。本人が見られるものだけリンクにする。
        $graphIds = $messages->flatMap(fn (array $message) => array_filter(array_column($message['graph']['refs'] ?? [], 'knowledge_id')))->unique()->values();
        $graphNodes = $graphIds->isEmpty() ? collect() : KnowledgeNode::query()->visibleTo($user->id)->whereIn('id', $graphIds->all())->get()->keyBy('id');

        return $messages
            ->map(fn (array $message) => [
                'role' => $message['role'],
                'text' => $message['text'],
                'status' => $message['status'],
                'graph' => $message['graph'] === null ? null : [
                    // 範囲を残す前の回答は、コードもたどったかどうかで判定する。
                    'scope' => (string) ($message['graph']['scope'] ?? (($message['graph']['with_code'] ?? false) ? self::SCOPE_CODE : self::SCOPE_KNOWLEDGE)),
                    'with_code' => (bool) ($message['graph']['with_code'] ?? false),
                    'nodes' => (int) ($message['graph']['nodes'] ?? 0),
                    'edges' => (int) ($message['graph']['edges'] ?? 0),
                    'refs' => collect($message['graph']['refs'] ?? [])
                        ->map(fn (array $ref) => [...$ref, 'node' => isset($ref['knowledge_id']) ? $graphNodes->get($ref['knowledge_id']) : null])
                        ->all(),
                ],
                'concepts' => collect($message['concepts'])
                    ->filter(fn (array $concept) => $nodes->has($concept['id']) && in_array($message['status'], [self::STATUS_ANY, $nodes[$concept['id']]->status], true))
                    ->unique('id')
                    ->map(fn (array $concept) => [
                        'node' => $nodes[$concept['id']],
                        'reason' => $concept['reason'],
                        'similarity' => isset($message['similarities'][$concept['id']]) ? (float) $message['similarities'][$concept['id']] : null,
                    ])
                    ->sortByDesc('similarity')
                    ->values()
                    ->all(),
            ])
            ->all();
    }

    /**
     * 回答（構造化出力の JSON）を、文章とおすすめの概念に分ける。JSON でなければ、そのまま文章として扱う。
     *
     * @return array{text: string, concepts: list<array{id: int, reason: string}>}
     */
    private function decodeAnswer(string $content): array
    {
        $output = json_decode($content, true);

        if (! is_array($output)) {
            return ['text' => trim($content), 'concepts' => []];
        }

        return [
            'text' => trim((string) ($output['answer'] ?? '')),
            'concepts' => collect($output['concepts'] ?? [])
                ->filter(fn ($concept) => is_array($concept) && is_numeric($concept['id'] ?? null))
                ->map(fn (array $concept) => ['id' => (int) $concept['id'], 'reason' => trim((string) ($concept['reason'] ?? ''))])
                ->values()
                ->all(),
        ];
    }

    /**
     * @param  Collection<int, int>  $ids
     * @return Collection<int, KnowledgeNode>
     */
    private function visibleConcepts(User $user, Collection $ids): Collection
    {
        if ($ids->isEmpty()) {
            return collect();
        }

        return KnowledgeNode::query()
            ->visibleTo($user->id)
            ->where('node_type', KnowledgeNode::TYPE_CONCEPT)
            ->whereIn('id', $ids->unique()->all())
            ->get()
            ->keyBy('id');
    }
}
