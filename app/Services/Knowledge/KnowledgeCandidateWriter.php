<?php

namespace App\Services\Knowledge;

use App\Models\KnowledgeEdge;
use App\Models\KnowledgeNode;
use App\Models\KnowledgeRelationType;
use App\Models\KnowledgeRevision;
use App\Models\Video;
use App\Models\VideoAnalysis;
use App\Services\Analysis\AnalysisResult;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * 動画・分析の事実をノードとして記録し、AI が抽出した概念をノードとエッジの「候補」として出典付きで登録する。
 *
 * 候補の採用・修正・統合は人が知識画面で行う。ここでは確定させない。
 */
class KnowledgeCandidateWriter
{
    /**
     * 動画ノードを用意する。同じ動画のノードは一つだけ。
     */
    public function videoNode(Video $video): KnowledgeNode
    {
        $node = KnowledgeNode::query()->firstOrCreate(['video_id' => $video->id], [
            'node_type' => KnowledgeNode::TYPE_VIDEO,
            'title' => $video->title,
            'description' => $video->summary,
            'status' => KnowledgeNode::STATUS_CONFIRMED,
            'proposed_by' => KnowledgeNode::PROPOSED_BY_HUMAN,
            'confirmed_by' => $video->registered_by,
            'confirmed_at' => now(),
        ]);

        if ($node->wasRecentlyCreated) {
            $this->recordRevision($node, KnowledgeRevision::ACTION_CREATE, '動画の登録', $video->registered_by);
        }

        return $node;
    }

    /**
     * 分析ノードと、分析から抽出した概念の候補を登録する。
     */
    public function writeAnalysis(VideoAnalysis $analysis, AnalysisResult $result): void
    {
        DB::transaction(function () use ($analysis, $result) {
            $video = $analysis->video;
            $videoNode = $this->videoNode($video);

            // 動画ノードは登録時（分析の前）に作られるので、説明を最新の分析の要約にそろえる。
            if ($result->summary !== '' && $videoNode->description !== $result->summary) {
                $videoNode->update(['description' => $result->summary]);
            }

            $analysisNode = KnowledgeNode::query()->firstOrCreate(['video_analysis_id' => $analysis->id], [
                'node_type' => KnowledgeNode::TYPE_ANALYSIS,
                'title' => "「{$video->title}」の分析（第{$analysis->version}版）",
                'description' => $result->summary,
                'status' => KnowledgeNode::STATUS_CONFIRMED,
                'proposed_by' => KnowledgeNode::PROPOSED_BY_HUMAN,
                'confirmed_by' => $analysis->requested_by,
                'confirmed_at' => now(),
            ]);

            $this->edge($analysisNode, 'analyzes', $videoNode, [
                'status' => KnowledgeNode::STATUS_CONFIRMED,
                'proposed_by' => KnowledgeNode::PROPOSED_BY_HUMAN,
                'confirmed_by' => $analysis->requested_by,
                'confirmed_at' => now(),
            ]);

            $conceptNodes = [];

            foreach ($result->concepts as $concept) {
                $conceptNode = $this->conceptNode($concept['title'], $concept['description'], $video->owner_id);
                $conceptNodes[$concept['title']] = $conceptNode;

                $edge = $this->edge($conceptNode, 'extracted_from', $analysisNode, [
                    'status' => KnowledgeNode::STATUS_CANDIDATE,
                    'confidence' => $concept['confidence'],
                    'proposed_by' => KnowledgeNode::PROPOSED_BY_AI,
                ]);

                $point = $result->keyPoints[$concept['key_point'] ?? -1] ?? null;

                if ($edge->wasRecentlyCreated) {
                    $edge->sources()->create([
                        'video_id' => $video->id,
                        'video_analysis_id' => $analysis->id,
                        'start_seconds' => $point['start_seconds'] ?? null,
                        'end_seconds' => $point['end_seconds'] ?? null,
                        // Web ページは時刻の代わりに、本文からの引用を根拠として残す。
                        'excerpt' => filled($point['quote'] ?? null) ? "{$point['point']}\n「{$point['quote']}」" : ($point['point'] ?? null),
                    ]);
                }
            }

            foreach ($result->events as $event) {
                $this->writeEvent($event, $analysis, $analysisNode, $conceptNodes, $result->keyPoints);
            }
        });
    }

    /**
     * 分析で語られた出来事を、出来事の候補として登録する（public_docs/context_tables.md）。
     * 「記録された → 分析」と「関わる → 概念」の関係も候補でつなぐ。同じ名称・同じ日付の出来事があれば再利用する（分析をやり直したとき）。
     *
     * @param  array{title: string, description: string, kind: string, occurred_at: ?string, precision: ?string, key_point: int|null, concepts: list<string>}  $event
     * @param  array<string, KnowledgeNode>  $conceptNodes  名称 => この分析の概念
     * @param  list<array<string, mixed>>  $keyPoints
     */
    private function writeEvent(array $event, VideoAnalysis $analysis, KnowledgeNode $analysisNode, array $conceptNodes, array $keyPoints): void
    {
        $video = $analysis->video;

        $eventNode = KnowledgeNode::query()
            ->visibleTo($video->owner_id)
            ->where('node_type', KnowledgeNode::TYPE_EVENT)
            ->where('status', '!=', KnowledgeNode::STATUS_DEPRECATED)
            ->where('title', $event['title'])
            ->when($event['occurred_at'] === null, fn ($query) => $query->whereNull('occurred_at'), fn ($query) => $query->where('occurred_at', $event['occurred_at']))
            ->orderBy('id')
            ->first();

        if ($eventNode === null) {
            $eventNode = KnowledgeNode::query()->create([
                'node_type' => KnowledgeNode::TYPE_EVENT,
                'event_kind' => $event['kind'],
                'title' => $event['title'],
                'description' => $event['description'] ?: null,
                'occurred_at' => $event['occurred_at'],
                'occurred_precision' => $event['precision'],
                'status' => KnowledgeNode::STATUS_CANDIDATE,
                'proposed_by' => KnowledgeNode::PROPOSED_BY_AI,
                // 個人の情報源から抜き出した出来事は、本人だけのもの。
                'owner_id' => $video->owner_id,
            ]);

            $this->recordRevision($eventNode, KnowledgeRevision::ACTION_CREATE, 'AI が分析から抜き出した出来事', changedBy: null);
        }

        $recorded = $this->edge($eventNode, KnowledgeRelationType::KEY_RECORDED_IN, $analysisNode, [
            'status' => KnowledgeNode::STATUS_CANDIDATE,
            'proposed_by' => KnowledgeNode::PROPOSED_BY_AI,
        ]);

        $point = $keyPoints[$event['key_point'] ?? -1] ?? null;

        if ($recorded->wasRecentlyCreated) {
            $recorded->sources()->create([
                'video_id' => $video->id,
                'video_analysis_id' => $analysis->id,
                'start_seconds' => $point['start_seconds'] ?? null,
                'end_seconds' => $point['end_seconds'] ?? null,
                'excerpt' => filled($point['quote'] ?? null) ? "{$point['point']}\n「{$point['quote']}」" : ($point['point'] ?? $event['description'] ?: null),
            ]);
        }

        foreach ($event['concepts'] as $title) {
            $concept = $conceptNodes[$title] ?? null;

            // 統合済み・廃止の概念にはつながない（conceptNode は統合先を返すので、ふつうは有効な概念）。
            if ($concept !== null && $concept->status !== KnowledgeNode::STATUS_DEPRECATED) {
                $this->edge($eventNode, KnowledgeRelationType::KEY_INVOLVES, $concept, [
                    'status' => KnowledgeNode::STATUS_CANDIDATE,
                    'proposed_by' => KnowledgeNode::PROPOSED_BY_AI,
                ]);
            }
        }
    }

    /**
     * 同名の概念があれば再利用し（統合済みなら統合先）、なければ AI 提案の候補として作る。
     *
     * 個人の情報源（$ownerId あり）は、共有の概念と本人の概念を再利用し、新しい概念は本人だけのものにする。
     * 共有の情報源は共有の概念だけを再利用する（他の利用者の個人の概念につながないため）。
     */
    private function conceptNode(string $title, string $description, ?int $ownerId): KnowledgeNode
    {
        $sameTitle = KnowledgeNode::query()
            ->visibleTo($ownerId)
            ->where('node_type', KnowledgeNode::TYPE_CONCEPT)
            ->where('title', $title)
            ->orderBy('id')
            ->get();

        $existing = $sameTitle->firstWhere(fn (KnowledgeNode $node) => $node->status !== KnowledgeNode::STATUS_DEPRECATED)
            ?? $sameTitle->firstWhere(fn (KnowledgeNode $node) => $node->merged_into_id !== null)?->mergedInto;

        if ($existing !== null) {
            return $existing;
        }

        $node = KnowledgeNode::query()->create([
            'node_type' => KnowledgeNode::TYPE_CONCEPT,
            'title' => $title,
            'description' => $description,
            'status' => KnowledgeNode::STATUS_CANDIDATE,
            'proposed_by' => KnowledgeNode::PROPOSED_BY_AI,
            'owner_id' => $ownerId,
        ]);

        $this->recordRevision($node, KnowledgeRevision::ACTION_CREATE, 'AI が分析から抽出', changedBy: null);

        return $node;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function edge(KnowledgeNode $source, string $relation, KnowledgeNode $target, array $attributes): KnowledgeEdge
    {
        $relationType = KnowledgeRelationType::query()->where('key', $relation)->first()
            ?? throw new RuntimeException("関係の種類「{$relation}」がありません。KnowledgeRelationTypeSeeder を実行してください。");

        return KnowledgeEdge::query()->firstOrCreate([
            'source_node_id' => $source->id,
            'target_node_id' => $target->id,
            'relation_type_id' => $relationType->id,
        ], $attributes);
    }

    private function recordRevision(KnowledgeNode $node, string $action, string $reason, ?int $changedBy): void
    {
        $node->revisions()->create([
            'action' => $action,
            'after' => $node->only(['node_type', 'title', 'status']),
            'reason' => $reason,
            'changed_by' => $changedBy,
        ]);
    }
}
