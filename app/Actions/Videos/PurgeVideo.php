<?php

namespace App\Actions\Videos;

use App\Jobs\EmbedKnowledgeNodes;
use App\Models\AiUsageLog;
use App\Models\KnowledgeCodeLink;
use App\Models\KnowledgeEdge;
use App\Models\KnowledgeNode;
use App\Models\KnowledgeRevision;
use App\Models\KnowledgeSource;
use App\Models\User;
use App\Models\Video;
use App\Models\VideoAnalysis;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * YouTube の動画・Web ページを完全に破棄する（論理削除ではなく、行を消す。元に戻せない。public_docs/video_purge.md）。
 *
 * 消すもの：動画、分析（全版）、表紙・音声のファイル、動画・分析ノード、それにつながる関係、この動画の出典、
 * この動画のほかに出典のない概念（確認済みでも）、消したノード・関係の変更履歴。
 * 残すもの：設計判断・実装（関係だけ切れる）、他の動画にも出典のある概念、AI 使用量の記録（分析とのつながりだけ外す）。
 * 制作・仕組み・Runway の出力が指していた動画は、外部キー（nullOnDelete）で空になる。
 */
class PurgeVideo
{
    /**
     * 破棄すると消えるものの件数（画面の確認用）。
     *
     * @return array{analyses: int, nodes: int, concepts: int, confirmed_concepts: int, edges: int, sources: int}
     */
    public function preview(Video $video): array
    {
        $plan = $this->plan($video);

        return [
            'analyses' => $plan['analysis_ids']->count(),
            'nodes' => $plan['node_ids']->count(),
            'concepts' => $plan['concepts']->count(),
            'confirmed_concepts' => $plan['concepts']->where('status', KnowledgeNode::STATUS_CONFIRMED)->count(),
            'edges' => $plan['edge_ids']->count(),
            'sources' => $plan['source_ids']->count(),
        ];
    }

    /**
     * @return array{analyses: int, nodes: int, concepts: int, confirmed_concepts: int, edges: int, sources: int} 消した件数
     *
     * @throws RuntimeException YouTube の動画でないとき・分析中・音声の取り出し中のとき
     */
    public function handle(Video $video, User $user): array
    {
        if (! $video->canPurge()) {
            throw new RuntimeException('完全に破棄できるのは YouTube の動画と Web ページだけです。');
        }

        if ($video->analyses()->get()->contains(fn (VideoAnalysis $analysis) => $analysis->isInProgress())) {
            throw new RuntimeException('分析中は破棄できません。分析が終わってから破棄してください。');
        }

        if ($video->isExtractingAudio()) {
            throw new RuntimeException('音声の取り出し中は破棄できません。終わってから破棄してください。');
        }

        $files = array_filter([
            [config('remotion.disk'), $video->cover_path],
            ['local', $video->audio_path],
        ], fn (array $file) => $file[1] !== null);

        $counts = DB::transaction(function () use ($video) {
            $plan = $this->plan($video);
            $nodeMorph = (new KnowledgeNode)->getMorphClass();
            $edgeMorph = (new KnowledgeEdge)->getMorphClass();

            // 消すノード・関係についていた出典も消す（出典は sourceable で、関係・ノードを指す）。
            $sourceIds = $plan['source_ids']
                ->merge(KnowledgeSource::withoutGlobalScopes()
                    ->where(fn ($query) => $query
                        ->where(fn ($q) => $q->where('sourceable_type', $nodeMorph)->whereIn('sourceable_id', $plan['node_ids']))
                        ->orWhere(fn ($q) => $q->where('sourceable_type', $edgeMorph)->whereIn('sourceable_id', $plan['edge_ids'])))
                    ->pluck('id'))
                ->unique();

            // 消した概念の名称は、つながっていた設計判断・実装の埋め込みの元の文に入っているので、残るノードは作り直す。
            $neighbors = KnowledgeEdge::withoutGlobalScopes()
                ->whereIn('id', $plan['edge_ids'])
                ->get(['source_node_id', 'target_node_id'])
                ->flatMap(fn (KnowledgeEdge $edge) => [$edge->source_node_id, $edge->target_node_id])
                ->diff($plan['node_ids'])
                ->unique()
                ->values();

            // イベント（出典の削除で埋め込みのジョブを入れる）を起こさないよう、クエリで消す。
            KnowledgeSource::withoutGlobalScopes()->whereIn('id', $sourceIds)->delete();
            KnowledgeRevision::query()
                ->where(fn ($query) => $query
                    ->where(fn ($q) => $q->where('revisable_type', $nodeMorph)->whereIn('revisable_id', $plan['node_ids']))
                    ->orWhere(fn ($q) => $q->where('revisable_type', $edgeMorph)->whereIn('revisable_id', $plan['edge_ids'])))
                ->delete();
            KnowledgeEdge::withoutGlobalScopes()->whereIn('id', $plan['edge_ids'])->delete();
            KnowledgeCodeLink::query()->whereIn('knowledge_node_id', $plan['node_ids'])->delete();
            KnowledgeNode::withoutGlobalScopes()->whereIn('id', $plan['node_ids'])->delete();

            // AI 使用量は費用の記録なので残し、消える分析とのつながりだけ外す。
            AiUsageLog::query()
                ->where('usable_type', (new VideoAnalysis)->getMorphClass())
                ->whereIn('usable_id', $plan['analysis_ids'])
                ->update(['usable_type' => null, 'usable_id' => null]);
            VideoAnalysis::withTrashed()->whereIn('id', $plan['analysis_ids'])->forceDelete();
            $video->forceDelete();

            EmbedKnowledgeNodes::dispatchFor($neighbors->all());

            return [
                'analyses' => $plan['analysis_ids']->count(),
                'nodes' => $plan['node_ids']->count(),
                'concepts' => $plan['concepts']->count(),
                'confirmed_concepts' => $plan['concepts']->where('status', KnowledgeNode::STATUS_CONFIRMED)->count(),
                'edges' => $plan['edge_ids']->count(),
                'sources' => $sourceIds->count(),
            ];
        });

        // ファイルは DB を消せてから消す（DB の削除が失敗したときに、ファイルだけ消えないように）。
        foreach ($files as [$disk, $path]) {
            Storage::disk($disk)->delete($path);
        }

        Log::info('情報源を完全に破棄しました。', ['video_id' => $video->id, 'youtube_id' => $video->youtube_id, 'user_id' => $user->id, ...$counts]);

        return $counts;
    }

    /**
     * 消すものを決める。
     *
     * @return array{analysis_ids: Collection<int, int>, node_ids: Collection<int, int>, concepts: Collection<int, KnowledgeNode>, edge_ids: Collection<int, int>, source_ids: Collection<int, int>}
     */
    private function plan(Video $video): array
    {
        $analysisIds = VideoAnalysis::withTrashed()->where('video_id', $video->id)->pluck('id');

        // 動画・分析ノード（この動画の事実の記録）。
        $factNodeIds = KnowledgeNode::withoutGlobalScopes()
            ->where(fn ($query) => $query->where('video_id', $video->id)->orWhereIn('video_analysis_id', $analysisIds))
            ->pluck('id');

        // この動画・分析を指す出典。
        $ownSources = KnowledgeSource::withoutGlobalScopes()
            ->where(fn ($query) => $query->where('video_id', $video->id)->orWhereIn('video_analysis_id', $analysisIds))
            ->get(['id', 'sourceable_type', 'sourceable_id']);

        $concepts = $this->conceptsOnlyFrom($factNodeIds, $ownSources);
        $nodeIds = $factNodeIds->merge($concepts->pluck('id'))->unique()->values();

        $edgeIds = KnowledgeEdge::withoutGlobalScopes()
            ->where(fn ($query) => $query->whereIn('source_node_id', $nodeIds)->orWhereIn('target_node_id', $nodeIds))
            ->pluck('id');

        return [
            'analysis_ids' => $analysisIds,
            'node_ids' => $nodeIds,
            'concepts' => $concepts,
            'edge_ids' => $edgeIds,
            'source_ids' => $ownSources->pluck('id'),
        ];
    }

    /**
     * この動画とつながっていて、ほかに出典（他の動画・分析・会話などの出典、他の動画・分析ノードとの関係）のない概念。
     *
     * @param  Collection<int, int>  $factNodeIds
     * @param  Collection<int, KnowledgeSource>  $ownSources
     * @return Collection<int, KnowledgeNode>
     */
    private function conceptsOnlyFrom(Collection $factNodeIds, Collection $ownSources): Collection
    {
        $nodeMorph = (new KnowledgeNode)->getMorphClass();
        $edgeMorph = (new KnowledgeEdge)->getMorphClass();

        // この動画とつながる概念：動画・分析ノードと関係でつながる概念と、この動画の出典が付いた概念（または概念から出る関係）。
        $factEdges = KnowledgeEdge::withoutGlobalScopes()
            ->where(fn ($query) => $query->whereIn('source_node_id', $factNodeIds)->orWhereIn('target_node_id', $factNodeIds))
            ->get(['source_node_id', 'target_node_id']);

        $sourcedEdgeIds = $ownSources->where('sourceable_type', $edgeMorph)->pluck('sourceable_id');

        $touched = $factEdges->flatMap(fn (KnowledgeEdge $edge) => [$edge->source_node_id, $edge->target_node_id])
            ->merge($ownSources->where('sourceable_type', $nodeMorph)->pluck('sourceable_id'))
            ->merge(KnowledgeEdge::withoutGlobalScopes()->whereIn('id', $sourcedEdgeIds)->pluck('source_node_id'))
            ->diff($factNodeIds)
            ->unique();

        $concepts = KnowledgeNode::withoutGlobalScopes()
            ->whereIn('id', $touched)
            ->where('node_type', KnowledgeNode::TYPE_CONCEPT)
            ->get();

        if ($concepts->isEmpty()) {
            return $concepts;
        }

        $conceptIds = $concepts->pluck('id');
        $ownSourceIds = $ownSources->pluck('id');

        // 残る出典：概念自身か、概念から出る関係についた、この動画のもの以外の出典。
        $outgoing = KnowledgeEdge::withoutGlobalScopes()->whereIn('source_node_id', $conceptIds)->get(['id', 'source_node_id', 'target_node_id']);
        $edgeOwner = $outgoing->pluck('source_node_id', 'id');

        $keptBySource = KnowledgeSource::withoutGlobalScopes()
            ->whereNotIn('id', $ownSourceIds)
            ->where(fn ($query) => $query
                ->where(fn ($q) => $q->where('sourceable_type', $nodeMorph)->whereIn('sourceable_id', $conceptIds))
                ->orWhere(fn ($q) => $q->where('sourceable_type', $edgeMorph)->whereIn('sourceable_id', $outgoing->pluck('id'))))
            ->get(['sourceable_type', 'sourceable_id'])
            ->map(fn (KnowledgeSource $source) => $source->sourceable_type === $nodeMorph ? $source->sourceable_id : $edgeOwner[$source->sourceable_id]);

        // 残る関係：他の動画・分析ノードとの関係（別の動画からも抽出された概念）。
        $otherFactNodeIds = KnowledgeNode::withoutGlobalScopes()
            ->whereIn('node_type', [KnowledgeNode::TYPE_VIDEO, KnowledgeNode::TYPE_ANALYSIS])
            ->whereNotIn('id', $factNodeIds)
            ->whereIn('id', KnowledgeEdge::withoutGlobalScopes()
                ->where(fn ($query) => $query->whereIn('source_node_id', $conceptIds)->orWhereIn('target_node_id', $conceptIds))
                ->get(['source_node_id', 'target_node_id'])
                ->flatMap(fn (KnowledgeEdge $edge) => [$edge->source_node_id, $edge->target_node_id]))
            ->pluck('id');

        $keptByFact = KnowledgeEdge::withoutGlobalScopes()
            ->where(fn ($query) => $query
                ->where(fn ($q) => $q->whereIn('source_node_id', $conceptIds)->whereIn('target_node_id', $otherFactNodeIds))
                ->orWhere(fn ($q) => $q->whereIn('target_node_id', $conceptIds)->whereIn('source_node_id', $otherFactNodeIds)))
            ->get(['source_node_id', 'target_node_id'])
            ->flatMap(fn (KnowledgeEdge $edge) => [$edge->source_node_id, $edge->target_node_id]);

        $kept = $keptBySource->merge($keptByFact)->unique();

        return $concepts->reject(fn (KnowledgeNode $node) => $kept->contains($node->id))->values();
    }
}
