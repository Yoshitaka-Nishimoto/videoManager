<?php

namespace App\Services\Knowledge;

use App\Models\KnowledgeCodeLink;
use App\Models\KnowledgeEdge;
use App\Models\KnowledgeNode;
use App\Models\KnowledgeRelationType;
use App\Models\KnowledgeRevision;
use App\Models\KnowledgeSource;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * 人が知識を確定・修正・統合する操作。どの操作も規則を確認し、変更履歴を残す。
 *
 * ノードとエッジは削除せず、不要になったものは「廃止」にする。
 */
class KnowledgeCurator
{
    /** 統合できるノードの種類。動画・分析ノードは事実の記録なので統合しない。 */
    private const MERGEABLE_TYPES = [
        KnowledgeNode::TYPE_CONCEPT,
        KnowledgeNode::TYPE_DECISION,
        KnowledgeNode::TYPE_IMPLEMENTATION,
    ];

    public function confirmNode(KnowledgeNode $node, User $user, ?string $reason = null): void
    {
        $this->ensureNotDeprecated($node);

        // 分析から抜き出した出来事の候補は、日付が分からないことがある。年表に並べられるよう、日付を入れてから採用する。
        if ($node->node_type === KnowledgeNode::TYPE_EVENT && $node->occurred_at === null) {
            throw new KnowledgeRuleViolation('日付のない出来事は採用できません。「修正」で日付を入れてから採用してください。');
        }

        $this->changeStatus($node, KnowledgeNode::STATUS_CONFIRMED, KnowledgeRevision::ACTION_CONFIRM, $user, $reason);
    }

    public function deprecateNode(KnowledgeNode $node, User $user, ?string $reason = null): void
    {
        $this->changeStatus($node, KnowledgeNode::STATUS_DEPRECATED, KnowledgeRevision::ACTION_DEPRECATE, $user, $reason);
    }

    public function updateNode(KnowledgeNode $node, string $title, ?string $description, User $user, ?string $reason = null): void
    {
        $this->ensureNotDeprecated($node);

        DB::transaction(function () use ($node, $title, $description, $user, $reason) {
            $before = $node->only(['title', 'description']);
            $node->update(['title' => $title, 'description' => $description]);
            $after = $node->only(['title', 'description']);

            if ($before !== $after) {
                $this->recordRevision($node, KnowledgeRevision::ACTION_UPDATE, $before, $after, $user, $reason);
            }
        });
    }

    /**
     * $from を $into に統合する。$from のエッジと出典は $into に付け替え、$from は廃止して統合先を記録する。
     */
    public function mergeNode(KnowledgeNode $from, KnowledgeNode $into, User $user, ?string $reason = null): void
    {
        if ($from->is($into)) {
            throw new KnowledgeRuleViolation('同じノードには統合できません。');
        }

        if (! in_array($from->node_type, self::MERGEABLE_TYPES, true) || $from->node_type !== $into->node_type) {
            throw new KnowledgeRuleViolation('統合できるのは、同じ種類の概念・設計判断・実装ノードだけです。');
        }

        $this->ensureNotDeprecated($from);
        $this->ensureNotDeprecated($into, '統合先のノードは廃止されています。');

        // 共有のノードを個人のノードに統合すると、共有の知識が他の利用者から見えなくなるため。
        if ($into->owner_id !== null && $from->owner_id !== $into->owner_id) {
            throw new KnowledgeRuleViolation('共有のノードは、個人のノードには統合できません。個人のノードを共有のノードに統合してください。');
        }

        DB::transaction(function () use ($from, $into, $user, $reason) {
            // 他の利用者の個人の関係・出典も付け替えるため、見える範囲で絞らずに扱う（持ち主はそのまま残る）。
            $edges = KnowledgeEdge::withoutGlobalScopes()
                ->where(fn ($query) => $query->where('source_node_id', $from->id)->orWhere('target_node_id', $from->id))
                ->get();

            foreach ($edges as $edge) {
                $this->moveEdge($edge, $from, $into, $user);
            }

            KnowledgeSource::withoutGlobalScopes()
                ->where('sourceable_type', $from->getMorphClass())
                ->where('sourceable_id', $from->id)
                ->update(['sourceable_id' => $into->id]);

            // 以前 $from に統合されていたノードも、新しい統合先を指すようにする。
            KnowledgeNode::withoutGlobalScopes()->where('merged_into_id', $from->id)->update(['merged_into_id' => $into->id]);

            $before = $from->only(['status', 'merged_into_id']);
            $from->update(['status' => KnowledgeNode::STATUS_DEPRECATED, 'merged_into_id' => $into->id]);
            $this->recordRevision($from, KnowledgeRevision::ACTION_MERGE, $before, $from->only(['status', 'merged_into_id']), $user, $reason);
            $this->recordRevision($into, KnowledgeRevision::ACTION_MERGE, null, ['merged_from_id' => $from->id, 'merged_from_title' => $from->title], $user, $reason);
        });
    }

    public function confirmEdge(KnowledgeEdge $edge, User $user, ?string $reason = null): void
    {
        if ($edge->status === KnowledgeNode::STATUS_DEPRECATED) {
            throw new KnowledgeRuleViolation('廃止された関係は採用できません。');
        }

        $this->changeStatus($edge, KnowledgeNode::STATUS_CONFIRMED, KnowledgeRevision::ACTION_CONFIRM, $user, $reason);
    }

    public function deprecateEdge(KnowledgeEdge $edge, User $user, ?string $reason = null): void
    {
        $this->changeStatus($edge, KnowledgeNode::STATUS_DEPRECATED, KnowledgeRevision::ACTION_DEPRECATE, $user, $reason);
    }

    /**
     * 人が関係を追加する。人が追加した関係は確認済みとして登録する。
     */
    public function addEdge(KnowledgeNode $source, KnowledgeRelationType $relationType, KnowledgeNode $target, User $user, ?string $reason = null): KnowledgeEdge
    {
        if ($source->is($target)) {
            throw new KnowledgeRuleViolation('ノード自身への関係は作れません。');
        }

        $this->ensureNotDeprecated($source);
        $this->ensureNotDeprecated($target, '接続先のノードは廃止されています。');

        if (! in_array($source->node_type, $relationType->allowed_source_types ?? [$source->node_type], true)
            || ! in_array($target->node_type, $relationType->allowed_target_types ?? [$target->node_type], true)) {
            throw new KnowledgeRuleViolation("「{$relationType->label}」は、この種類のノードの組み合わせには使えません。");
        }

        if ($source->owner_id !== null && $target->owner_id !== null && $source->owner_id !== $target->owner_id) {
            throw new KnowledgeRuleViolation('持ち主の違う個人のノードどうしは、関係でつなげません。');
        }

        $exists = KnowledgeEdge::withoutGlobalScopes()
            ->where('source_node_id', $source->id)
            ->where('target_node_id', $target->id)
            ->where('relation_type_id', $relationType->id)
            ->exists();

        if ($exists) {
            throw new KnowledgeRuleViolation('同じ関係がすでにあります（廃止済みを含む）。');
        }

        if (! $relationType->allow_cycle && $this->reachable($target, $source, $relationType)) {
            throw new KnowledgeRuleViolation("「{$relationType->label}」は循環を禁止しています。この関係を追加すると循環ができます。");
        }

        $this->ensureChronological($source, $target, $relationType);

        return DB::transaction(function () use ($source, $relationType, $target, $user, $reason) {
            $edge = KnowledgeEdge::query()->create([
                'source_node_id' => $source->id,
                'target_node_id' => $target->id,
                'relation_type_id' => $relationType->id,
                'status' => KnowledgeNode::STATUS_CONFIRMED,
                'proposed_by' => KnowledgeNode::PROPOSED_BY_HUMAN,
                'confirmed_by' => $user->id,
                'confirmed_at' => now(),
            ]);

            $this->recordRevision($edge, KnowledgeRevision::ACTION_CREATE, null, $edge->only(['source_node_id', 'target_node_id', 'relation_type_id', 'status']), $user, $reason);

            return $edge;
        });
    }

    /**
     * 概念から設計判断を作り、「着想元とする」関係で概念につなぐ。人が作ったものなので確認済みとして登録する。
     */
    public function createDecisionFromConcept(KnowledgeNode $concept, string $title, ?string $description, User $user, ?string $reason = null): KnowledgeNode
    {
        if ($concept->node_type !== KnowledgeNode::TYPE_CONCEPT) {
            throw new KnowledgeRuleViolation('設計判断を作れるのは、概念ノードからだけです。');
        }

        $this->ensureNotDeprecated($concept);

        $relationType = KnowledgeRelationType::query()->where('key', KnowledgeRelationType::KEY_INSPIRED_BY)->first()
            ?? throw new KnowledgeRuleViolation('関係の種類「着想元とする」がありません。KnowledgeRelationTypeSeeder を実行してください。');

        return DB::transaction(function () use ($concept, $title, $description, $user, $reason, $relationType) {
            // 個人の概念から作った設計判断は、名称から本人の状態が分かることがあるので、本人だけのものにする。
            $decision = KnowledgeNode::query()->create([
                'node_type' => KnowledgeNode::TYPE_DECISION,
                'title' => $title,
                'description' => $description,
                'status' => KnowledgeNode::STATUS_CONFIRMED,
                'proposed_by' => KnowledgeNode::PROPOSED_BY_HUMAN,
                'confirmed_by' => $user->id,
                'confirmed_at' => now(),
                'owner_id' => $concept->owner_id,
            ]);

            $this->recordRevision($decision, KnowledgeRevision::ACTION_CREATE, null, $decision->only(['node_type', 'title', 'description', 'status']), $user, $reason ?? "概念「{$concept->title}」から作成");
            $this->addEdge($decision, $relationType, $concept, $user, $reason);

            return $decision;
        });
    }

    /**
     * 動画から制作を作るための設計判断。動画から「根拠となる」でつながる設計判断（廃止を除く）があればそれを返し、
     * なければ動画の名称・説明から作る（「動画 → 根拠となる → 設計判断」）。
     * 動画の分析から抽出した確認済みの概念も「根拠となる」でつなぐ。制作は全員で共有するので、個人の動画からは作れない。
     */
    public function decisionForVideo(KnowledgeNode $video, User $user, ?string $reason = null): KnowledgeNode
    {
        if ($video->node_type !== KnowledgeNode::TYPE_VIDEO) {
            throw new KnowledgeRuleViolation('動画のノードからだけ作れます。');
        }

        if ($video->owner_id !== null) {
            throw new KnowledgeRuleViolation('制作は全員で共有するので、個人の動画からは作れません。');
        }

        $this->ensureNotDeprecated($video);

        $relationType = KnowledgeRelationType::query()->where('key', KnowledgeRelationType::KEY_EVIDENCES)->first()
            ?? throw new KnowledgeRuleViolation('関係の種類「根拠となる」がありません。KnowledgeRelationTypeSeeder を実行してください。');

        $existing = KnowledgeNode::query()
            ->visibleTo(null)
            ->where('node_type', KnowledgeNode::TYPE_DECISION)
            ->where('status', '!=', KnowledgeNode::STATUS_DEPRECATED)
            ->whereIn('id', KnowledgeEdge::query()
                ->where('source_node_id', $video->id)
                ->where('relation_type_id', $relationType->id)
                ->where('status', '!=', KnowledgeNode::STATUS_DEPRECATED)
                ->select('target_node_id'))
            ->latest('id')
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return DB::transaction(function () use ($video, $user, $reason, $relationType) {
            $decision = KnowledgeNode::query()->create([
                'node_type' => KnowledgeNode::TYPE_DECISION,
                'title' => mb_substr("「{$video->title}」を元に動画を作る", 0, 255),
                'description' => $video->description,
                'status' => KnowledgeNode::STATUS_CONFIRMED,
                'proposed_by' => KnowledgeNode::PROPOSED_BY_HUMAN,
                'confirmed_by' => $user->id,
                'confirmed_at' => now(),
                'owner_id' => null,
            ]);

            $this->recordRevision($decision, KnowledgeRevision::ACTION_CREATE, null, $decision->only(['node_type', 'title', 'description', 'status']), $user, $reason ?? "動画「{$video->title}」から作成");
            $this->addEdge($video, $relationType, $decision, $user, $reason);

            foreach ($this->confirmedConceptsOfVideo($video) as $concept) {
                $this->addEdge($concept, $relationType, $decision, $user, $reason);
            }

            return $decision;
        });
    }

    /**
     * 動画の分析（分析対象とする）から抽出した（分析から抽出した）、確認済みの共有の概念。
     *
     * @return Collection<int, KnowledgeNode>
     */
    private function confirmedConceptsOfVideo(KnowledgeNode $video): Collection
    {
        $typeId = fn (string $key) => KnowledgeRelationType::query()->where('key', $key)->value('id');

        $analysisIds = KnowledgeEdge::query()
            ->where('target_node_id', $video->id)
            ->where('relation_type_id', $typeId('analyzes'))
            ->where('status', '!=', KnowledgeNode::STATUS_DEPRECATED)
            ->select('source_node_id');

        return KnowledgeNode::query()
            ->visibleTo(null)
            ->where('node_type', KnowledgeNode::TYPE_CONCEPT)
            ->where('status', KnowledgeNode::STATUS_CONFIRMED)
            ->whereIn('id', KnowledgeEdge::query()
                ->whereIn('target_node_id', $analysisIds)
                ->where('relation_type_id', $typeId('extracted_from'))
                ->where('status', KnowledgeNode::STATUS_CONFIRMED)
                ->select('source_node_id'))
            ->orderBy('id')
            ->get();
    }

    /**
     * 設計判断の実装ノードを作り、「実装する」関係で設計判断につなぐ。人が作ったものなので確認済みとして登録する。
     */
    public function createImplementationFromDecision(KnowledgeNode $decision, string $title, ?string $description, User $user, ?string $reason = null): KnowledgeNode
    {
        if ($decision->node_type !== KnowledgeNode::TYPE_DECISION) {
            throw new KnowledgeRuleViolation('実装を作れるのは、設計判断ノードからだけです。');
        }

        $this->ensureNotDeprecated($decision);

        $relationType = KnowledgeRelationType::query()->where('key', KnowledgeRelationType::KEY_IMPLEMENTS)->first()
            ?? throw new KnowledgeRuleViolation('関係の種類「実装する」がありません。KnowledgeRelationTypeSeeder を実行してください。');

        return DB::transaction(function () use ($decision, $title, $description, $user, $reason, $relationType) {
            $implementation = KnowledgeNode::query()->create([
                'node_type' => KnowledgeNode::TYPE_IMPLEMENTATION,
                'title' => $title,
                'description' => $description,
                'status' => KnowledgeNode::STATUS_CONFIRMED,
                'proposed_by' => KnowledgeNode::PROPOSED_BY_HUMAN,
                'confirmed_by' => $user->id,
                'confirmed_at' => now(),
                'owner_id' => $decision->owner_id,
            ]);

            $this->recordRevision($implementation, KnowledgeRevision::ACTION_CREATE, null, $implementation->only(['node_type', 'title', 'description', 'status']), $user, $reason ?? "設計判断「{$decision->title}」から作成");
            $this->addEdge($implementation, $relationType, $decision, $user, $reason);

            return $implementation;
        });
    }

    /**
     * 日付付きの出来事を作る（public_docs/context_tables.md）。人が作ったものなので確認済みとして登録する。
     * $from を指定したときは、$from が出来事なら「$from → きっかけになった → 新しい出来事」、
     * 概念・設計判断・実装なら「新しい出来事 → 関わる → $from」でつなぐ。持ち主は $from と同じにする。
     */
    public function createEvent(
        string $kind,
        string $title,
        ?string $description,
        CarbonInterface $occurredAt,
        string $precision,
        ?CarbonInterface $occurredUntil,
        User $user,
        ?KnowledgeNode $from = null,
        ?string $reason = null,
    ): KnowledgeNode {
        [$occurredAt, $occurredUntil] = $this->normalizeOccurrence($kind, $occurredAt, $precision, $occurredUntil);

        $relationKey = null;

        if ($from !== null) {
            $this->ensureNotDeprecated($from);

            $relationKey = match ($from->node_type) {
                KnowledgeNode::TYPE_EVENT => KnowledgeRelationType::KEY_CAUSED,
                KnowledgeNode::TYPE_CONCEPT, KnowledgeNode::TYPE_DECISION, KnowledgeNode::TYPE_IMPLEMENTATION => KnowledgeRelationType::KEY_INVOLVES,
                default => throw new KnowledgeRuleViolation('出来事をつなげるのは、概念・設計判断・実装・出来事のノードだけです。'),
            };
        }

        $relationType = $relationKey === null ? null : (KnowledgeRelationType::query()->where('key', $relationKey)->first()
            ?? throw new KnowledgeRuleViolation('出来事の関係の種類がありません。KnowledgeRelationTypeSeeder を実行してください。'));

        return DB::transaction(function () use ($kind, $title, $description, $occurredAt, $precision, $occurredUntil, $user, $from, $reason, $relationType) {
            // 個人のノードから作った出来事は、本人だけのものにする（個人の知識の経緯が他の利用者に見えないように）。
            $event = KnowledgeNode::query()->create([
                'node_type' => KnowledgeNode::TYPE_EVENT,
                'event_kind' => $kind,
                'title' => $title,
                'description' => $description,
                'occurred_at' => $occurredAt,
                'occurred_until' => $occurredUntil,
                'occurred_precision' => $precision,
                'status' => KnowledgeNode::STATUS_CONFIRMED,
                'proposed_by' => KnowledgeNode::PROPOSED_BY_HUMAN,
                'confirmed_by' => $user->id,
                'confirmed_at' => now(),
                'owner_id' => $from?->owner_id,
            ]);

            $this->recordRevision($event, KnowledgeRevision::ACTION_CREATE, null, $this->occurrenceSnapshot($event, ['node_type', 'title', 'description', 'status']), $user, $reason ?? ($from !== null ? "「{$from->title}」から作成" : null));

            if ($relationType !== null) {
                $relationType->key === KnowledgeRelationType::KEY_CAUSED
                    ? $this->addEdge($from, $relationType, $event, $user, $reason)
                    : $this->addEdge($event, $relationType, $from, $user, $reason);
            }

            return $event;
        });
    }

    /**
     * ノードの日付（と出来事の種類）を変える。出来事では日付と種類は必須、設計判断・実装では空にできる。
     * 因果の関係（きっかけ・結果）の日付の順序が逆になる変更は保存しない。
     */
    public function updateOccurrence(
        KnowledgeNode $node,
        ?string $kind,
        ?CarbonInterface $occurredAt,
        ?string $precision,
        ?CarbonInterface $occurredUntil,
        User $user,
        ?string $reason = null,
    ): void {
        $this->ensureNotDeprecated($node);

        if (! in_array($node->node_type, [KnowledgeNode::TYPE_EVENT, KnowledgeNode::TYPE_DECISION, KnowledgeNode::TYPE_IMPLEMENTATION], true)) {
            throw new KnowledgeRuleViolation('日付を持てるのは、出来事・設計判断・実装のノードだけです。');
        }

        if ($occurredAt === null) {
            if ($node->node_type === KnowledgeNode::TYPE_EVENT) {
                throw new KnowledgeRuleViolation('出来事には日付が必要です。');
            }

            $values = ['occurred_at' => null, 'occurred_until' => null, 'occurred_precision' => null];
        } else {
            $kind = $node->node_type === KnowledgeNode::TYPE_EVENT ? $kind : null;
            [$occurredAt, $occurredUntil] = $this->normalizeOccurrence($kind, $occurredAt, (string) $precision, $occurredUntil, requireKind: $node->node_type === KnowledgeNode::TYPE_EVENT);
            $values = ['occurred_at' => $occurredAt, 'occurred_until' => $occurredUntil, 'occurred_precision' => $precision];
        }

        if ($node->node_type === KnowledgeNode::TYPE_EVENT) {
            $values['event_kind'] = $kind;
        }

        DB::transaction(function () use ($node, $values, $user, $reason) {
            $before = $this->occurrenceSnapshot($node);
            $node->fill($values);

            // 変えた日付で、つながっている因果の関係の順序を確かめる（保存する前に）。
            $edges = KnowledgeEdge::withoutGlobalScopes()
                ->where('status', '!=', KnowledgeNode::STATUS_DEPRECATED)
                ->where(fn ($query) => $query->where('source_node_id', $node->id)->orWhere('target_node_id', $node->id))
                ->whereHas('relationType', fn ($query) => $query->whereIn('key', KnowledgeRelationType::CAUSAL_KEYS))
                ->with(['relationType', 'sourceNode' => fn ($query) => $query->withoutGlobalScopes(), 'targetNode' => fn ($query) => $query->withoutGlobalScopes()])
                ->get();

            foreach ($edges as $edge) {
                $this->ensureChronological(
                    $edge->source_node_id === $node->id ? $node : $edge->sourceNode,
                    $edge->target_node_id === $node->id ? $node : $edge->targetNode,
                    $edge->relationType,
                );
            }

            $node->save();
            $after = $this->occurrenceSnapshot($node);

            if ($before !== $after) {
                $this->recordRevision($node, KnowledgeRevision::ACTION_UPDATE, $before, $after, $user, $reason);
            }
        });
    }

    /**
     * 実装ノードにコードの場所をつなぐ。人がつないだものなので確認済みとして登録する。
     */
    public function addCodeLink(KnowledgeNode $implementation, CodeLocation $location, User $user, ?string $note = null, ?string $reason = null): KnowledgeCodeLink
    {
        if ($implementation->node_type !== KnowledgeNode::TYPE_IMPLEMENTATION) {
            throw new KnowledgeRuleViolation('コードの場所をつなげるのは、実装ノードだけです。');
        }

        $this->ensureNotDeprecated($implementation);

        $exists = $implementation->codeLinks()
            ->where('path', $location->path)
            ->when($location->symbol === null, fn ($query) => $query->whereNull('symbol'), fn ($query) => $query->where('symbol', $location->symbol))
            ->exists();

        if ($exists) {
            throw new KnowledgeRuleViolation('同じコードの場所がすでにつながっています（廃止済みを含む）。');
        }

        return DB::transaction(function () use ($implementation, $location, $user, $note, $reason) {
            $link = $implementation->codeLinks()->create([
                'path' => $location->path,
                'symbol' => $location->symbol,
                'start_line' => $location->startLine,
                'end_line' => $location->endLine,
                'commit_sha' => $location->commitSha,
                'graphify_node_id' => $location->graphifyNodeId,
                'note' => $note,
                'status' => KnowledgeNode::STATUS_CONFIRMED,
                'proposed_by' => KnowledgeNode::PROPOSED_BY_HUMAN,
                'confirmed_by' => $user->id,
                'confirmed_at' => now(),
                'created_by' => $user->id,
            ]);

            $this->recordRevision($link, KnowledgeRevision::ACTION_CREATE, null, $link->only(['knowledge_node_id', 'path', 'symbol', 'start_line', 'end_line', 'status']), $user, $reason);

            return $link;
        });
    }

    public function confirmCodeLink(KnowledgeCodeLink $link, User $user, ?string $reason = null): void
    {
        if ($link->status === KnowledgeNode::STATUS_DEPRECATED) {
            throw new KnowledgeRuleViolation('廃止されたコードの場所は採用できません。');
        }

        $this->changeStatus($link, KnowledgeNode::STATUS_CONFIRMED, KnowledgeRevision::ACTION_CONFIRM, $user, $reason);
    }

    public function deprecateCodeLink(KnowledgeCodeLink $link, User $user, ?string $reason = null): void
    {
        $this->changeStatus($link, KnowledgeNode::STATUS_DEPRECATED, KnowledgeRevision::ACTION_DEPRECATE, $user, $reason);
    }

    /**
     * $from から同じ種類の有効な関係をたどって $to に着けるか。
     */
    private function reachable(KnowledgeNode $from, KnowledgeNode $to, KnowledgeRelationType $relationType): bool
    {
        $visited = [];
        $frontier = [$from->id];

        while ($frontier !== []) {
            if (in_array($to->id, $frontier, true)) {
                return true;
            }

            $visited = [...$visited, ...$frontier];

            // 循環は他の利用者の個人の関係も含めて判定する（見えない関係で循環ができないように）。
            $frontier = KnowledgeEdge::withoutGlobalScopes()
                ->where('relation_type_id', $relationType->id)
                ->where('status', '!=', KnowledgeNode::STATUS_DEPRECATED)
                ->whereIn('source_node_id', $frontier)
                ->whereNotIn('target_node_id', $visited)
                ->distinct()
                ->pluck('target_node_id')
                ->all();
        }

        return false;
    }

    private function moveEdge(KnowledgeEdge $edge, KnowledgeNode $from, KnowledgeNode $into, User $user): void
    {
        $sourceId = $edge->source_node_id === $from->id ? $into->id : $edge->source_node_id;
        $targetId = $edge->target_node_id === $from->id ? $into->id : $edge->target_node_id;
        $before = $edge->only(['source_node_id', 'target_node_id', 'status']);

        $duplicate = KnowledgeEdge::withoutGlobalScopes()
            ->where('source_node_id', $sourceId)
            ->where('target_node_id', $targetId)
            ->where('relation_type_id', $edge->relation_type_id)
            ->first();

        if ($sourceId === $targetId || $duplicate !== null) {
            // 統合先との間の関係、または統合先にすでにある関係は廃止する。出典は残っている関係へ移す。
            if ($duplicate !== null) {
                $edge->sources()->withoutGlobalScopes()->update(['sourceable_id' => $duplicate->id]);
            }

            $edge->update(['status' => KnowledgeNode::STATUS_DEPRECATED]);
        } else {
            $edge->update(['source_node_id' => $sourceId, 'target_node_id' => $targetId]);
        }

        $this->recordRevision($edge, KnowledgeRevision::ACTION_MERGE, $before, $edge->only(['source_node_id', 'target_node_id', 'status']), $user, "「{$from->title}」を「{$into->title}」に統合");
    }

    private function changeStatus(KnowledgeNode|KnowledgeEdge|KnowledgeCodeLink $model, string $status, string $action, User $user, ?string $reason): void
    {
        if ($model->status === $status) {
            return;
        }

        DB::transaction(function () use ($model, $status, $action, $user, $reason) {
            $before = ['status' => $model->status];

            $model->update([
                'status' => $status,
                ...($status === KnowledgeNode::STATUS_CONFIRMED ? ['confirmed_by' => $user->id, 'confirmed_at' => now()] : []),
            ]);

            $this->recordRevision($model, $action, $before, ['status' => $status], $user, $reason);
        });
    }

    /**
     * 出来事の種類・精度・期間を確かめ、日付を精度に合わせて切り下げる。
     *
     * @return array{0: CarbonInterface, 1: ?CarbonInterface}
     */
    private function normalizeOccurrence(?string $kind, CarbonInterface $occurredAt, string $precision, ?CarbonInterface $occurredUntil, bool $requireKind = true): array
    {
        if ($requireKind && ! array_key_exists((string) $kind, KnowledgeNode::eventKindLabels())) {
            throw new KnowledgeRuleViolation('出来事の種類を選んでください。');
        }

        if (! array_key_exists($precision, KnowledgeNode::precisionLabels())) {
            throw new KnowledgeRuleViolation('日付の精度を選んでください。');
        }

        $occurredAt = KnowledgeNode::truncateToPrecision($occurredAt, $precision);
        $occurredUntil = $occurredUntil === null ? null : KnowledgeNode::truncateToPrecision($occurredUntil, $precision);

        if ($occurredUntil !== null && $occurredUntil->lessThan($occurredAt)) {
            throw new KnowledgeRuleViolation('期間の終わりは、始まりより後にしてください。');
        }

        return [$occurredAt, $occurredUntil?->equalTo($occurredAt) ? null : $occurredUntil];
    }

    /**
     * 因果の関係（きっかけ・結果）で、元の日付が先の日付より後にならないか。両端に日付があるときだけ確かめる。
     * 精度が粗い日付（「2025年」など）は幅を持たせ、元のいちばん早い日時が先のいちばん遅い日時より後のときだけ逆転とみなす。
     */
    private function ensureChronological(KnowledgeNode $source, KnowledgeNode $target, KnowledgeRelationType $relationType): void
    {
        if (! in_array($relationType->key, KnowledgeRelationType::CAUSAL_KEYS, true) || $source->occurred_at === null || $target->occurred_at === null) {
            return;
        }

        $targetLatest = match ($target->occurred_precision) {
            KnowledgeNode::PRECISION_YEAR => $target->occurred_at->copy()->endOfYear(),
            KnowledgeNode::PRECISION_MONTH => $target->occurred_at->copy()->endOfMonth(),
            KnowledgeNode::PRECISION_DAY => $target->occurred_at->copy()->endOfDay(),
            default => $target->occurred_at->copy()->endOfMinute(),
        };

        if ($source->occurred_at->greaterThan($targetLatest)) {
            throw new KnowledgeRuleViolation(sprintf(
                '「%s」（%s）→「%s」→「%s」（%s）は、日付の順序が逆です。元の日付は先の日付より前にしてください。',
                $source->title,
                $source->occurredLabel(),
                $relationType->label,
                $target->title,
                $target->occurredLabel(),
            ));
        }
    }

    /**
     * 変更履歴に残す日付の列（日時は文字列にする）。
     *
     * @param  list<string>  $extra
     * @return array<string, mixed>
     */
    private function occurrenceSnapshot(KnowledgeNode $node, array $extra = []): array
    {
        return [
            ...$node->only($extra),
            'event_kind' => $node->event_kind,
            'occurred_at' => $node->occurred_at?->toDateTimeString(),
            'occurred_until' => $node->occurred_until?->toDateTimeString(),
            'occurred_precision' => $node->occurred_precision,
        ];
    }

    private function ensureNotDeprecated(KnowledgeNode $node, string $message = 'このノードは廃止されています。'): void
    {
        if ($node->status === KnowledgeNode::STATUS_DEPRECATED) {
            throw new KnowledgeRuleViolation($message);
        }
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function recordRevision(Model $model, string $action, ?array $before, ?array $after, User $user, ?string $reason): void
    {
        KnowledgeRevision::query()->create([
            'revisable_type' => $model->getMorphClass(),
            'revisable_id' => $model->getKey(),
            'action' => $action,
            'before' => $before,
            'after' => $after,
            'reason' => $reason,
            'changed_by' => $user->id,
        ]);
    }
}
