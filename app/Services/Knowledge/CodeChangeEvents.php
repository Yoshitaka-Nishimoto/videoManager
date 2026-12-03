<?php

namespace App\Services\Knowledge;

use App\Models\CodeChange;
use App\Models\KnowledgeCodeLink;
use App\Models\KnowledgeEdge;
use App\Models\KnowledgeNode;
use App\Models\KnowledgeRelationType;
use App\Models\KnowledgeRevision;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * 適用したコードの変更（code_changes）から、「変更」の出来事の候補を作る（public_docs/context_tables.md）。
 *
 * - 日付は変更を適用した日時（精度：日時）。説明は変更の理由と、増えた・消えたクラスやメソッド。
 * - 変更したファイルにつながる実装ノード（knowledge_code_links の path が同じ）へ「関わる」の候補をつなぐ。
 * - 同じ変更から出来事を二つ作らない（knowledge_nodes.code_change_id）。
 * - 候補として作る（proposed_by = system）。採用・修正・廃止は人が知識画面で行う。
 */
class CodeChangeEvents
{
    /** 名称に入れる理由の長さ。 */
    private const TITLE_REASON_LENGTH = 60;

    /**
     * 変更の出来事の候補を作って返す。適用していない変更は null、作り済みならその出来事を返す。
     */
    public function propose(CodeChange $change): ?KnowledgeNode
    {
        if (! $change->isApplied()) {
            return null;
        }

        $existing = KnowledgeNode::withoutGlobalScopes()->where('code_change_id', $change->id)->first();

        if ($existing !== null) {
            return $existing;
        }

        $involves = KnowledgeRelationType::query()->where('key', KnowledgeRelationType::KEY_INVOLVES)->first()
            ?? throw new RuntimeException('関係の種類「関わる」がありません。KnowledgeRelationTypeSeeder を実行してください。');

        return DB::transaction(function () use ($change, $involves) {
            $event = KnowledgeNode::query()->create([
                'node_type' => KnowledgeNode::TYPE_EVENT,
                'event_kind' => KnowledgeNode::EVENT_CHANGE,
                'title' => Str::limit(basename($change->path).' を変更：'.Str::of($change->reason)->squish()->limit(self::TITLE_REASON_LENGTH), 250),
                'description' => $this->description($change),
                'occurred_at' => KnowledgeNode::truncateToPrecision($change->created_at ?? now(), KnowledgeNode::PRECISION_DATETIME),
                'occurred_precision' => KnowledgeNode::PRECISION_DATETIME,
                'code_change_id' => $change->id,
                'status' => KnowledgeNode::STATUS_CANDIDATE,
                'proposed_by' => KnowledgeNode::PROPOSED_BY_SYSTEM,
            ]);

            $event->revisions()->create([
                'action' => KnowledgeRevision::ACTION_CREATE,
                'after' => $event->only(['node_type', 'event_kind', 'title', 'status', 'code_change_id']),
                'reason' => "適用したコードの変更（{$change->path}）から作成",
                'changed_by' => null,
            ]);

            // 変更したファイルにつながる実装。他の利用者の個人の実装にはつながない（共有の出来事から個人の知識が見えないように）。
            $implementationIds = KnowledgeCodeLink::query()
                ->where('path', $change->path)
                ->where('status', '!=', KnowledgeNode::STATUS_DEPRECATED)
                ->pluck('knowledge_node_id')
                ->unique();

            $implementations = KnowledgeNode::withoutGlobalScopes()
                ->whereIn('id', $implementationIds)
                ->where('node_type', KnowledgeNode::TYPE_IMPLEMENTATION)
                ->where('status', '!=', KnowledgeNode::STATUS_DEPRECATED)
                ->whereNull('owner_id')
                ->get();

            foreach ($implementations as $implementation) {
                KnowledgeEdge::query()->create([
                    'source_node_id' => $event->id,
                    'target_node_id' => $implementation->id,
                    'relation_type_id' => $involves->id,
                    'status' => KnowledgeNode::STATUS_CANDIDATE,
                    'proposed_by' => KnowledgeNode::PROPOSED_BY_SYSTEM,
                ]);
            }

            return $event;
        });
    }

    /**
     * 適用したすべての変更のうち、出来事のないものから候補を作る。作った数を返す。
     */
    public function proposeMissing(): int
    {
        $created = 0;

        CodeChange::query()
            ->where('status', CodeChange::STATUS_APPLIED)
            ->whereNotIn('id', KnowledgeNode::withoutGlobalScopes()->whereNotNull('code_change_id')->select('code_change_id'))
            ->orderBy('id')
            ->each(function (CodeChange $change) use (&$created) {
                $this->propose($change);
                $created++;
            });

        return $created;
    }

    private function description(CodeChange $change): string
    {
        $lines = [trim($change->reason), "ファイル：{$change->path}"];

        if (filled($change->symbols_added)) {
            $lines[] = '増えたもの：'.implode('、', $change->symbols_added);
        }

        if (filled($change->symbols_removed)) {
            $lines[] = '消えたもの：'.implode('、', $change->symbols_removed);
        }

        return implode("\n", $lines);
    }
}
