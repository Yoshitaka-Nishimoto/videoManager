<?php

namespace Database\Seeders;

use App\Models\KnowledgeNode;
use App\Models\KnowledgeRelationType;
use Illuminate\Database\Seeder;

class KnowledgeRelationTypeSeeder extends Seeder
{
    /**
     * Seed the relation types that edges are allowed to use.
     *
     * Edges read "source → label → target".
     */
    public function run(): void
    {
        $knowledge = [KnowledgeNode::TYPE_CONCEPT, KnowledgeNode::TYPE_DECISION, KnowledgeNode::TYPE_IMPLEMENTATION];

        $types = [
            [
                'key' => 'extracted_from',
                'label' => '分析から抽出した',
                'inverse_label' => '抽出された知識',
                'description' => '概念・設計判断などが、どの分析から抽出されたかを示す。',
                'allowed_source_types' => $knowledge,
                'allowed_target_types' => [KnowledgeNode::TYPE_ANALYSIS],
            ],
            [
                'key' => 'analyzes',
                'label' => '分析対象とする',
                'inverse_label' => '分析された',
                'description' => '分析ノードと元動画ノードをつなぐ。',
                'allowed_source_types' => [KnowledgeNode::TYPE_ANALYSIS],
                'allowed_target_types' => [KnowledgeNode::TYPE_VIDEO],
            ],
            [
                'key' => 'evidences',
                'label' => '根拠となる',
                'inverse_label' => '根拠を持つ',
                'description' => '動画・分析・概念が、別の知識の根拠になっていることを示す。',
                'allowed_source_types' => [KnowledgeNode::TYPE_VIDEO, KnowledgeNode::TYPE_ANALYSIS, KnowledgeNode::TYPE_CONCEPT],
                'allowed_target_types' => [KnowledgeNode::TYPE_CONCEPT, KnowledgeNode::TYPE_DECISION],
            ],
            [
                'key' => KnowledgeRelationType::KEY_IMPLEMENTS,
                'label' => '実装する',
                'inverse_label' => '実装される',
                'description' => '実装ノードが、どの概念・設計判断を実装しているかを示す。',
                'allowed_source_types' => [KnowledgeNode::TYPE_IMPLEMENTATION],
                'allowed_target_types' => [KnowledgeNode::TYPE_CONCEPT, KnowledgeNode::TYPE_DECISION],
            ],
            [
                'key' => 'prerequisite_of',
                'label' => '前提となる',
                'inverse_label' => '前提とする',
                'description' => 'ある知識が、別の知識の前提であることを示す。循環は禁止。',
                'allowed_source_types' => $knowledge,
                'allowed_target_types' => $knowledge,
            ],
            [
                'key' => KnowledgeRelationType::KEY_INSPIRED_BY,
                'label' => '着想元とする',
                'inverse_label' => '着想を与えた',
                'description' => '設計判断が、どの概念から着想を得たかを示す。',
                'allowed_source_types' => [KnowledgeNode::TYPE_DECISION],
                'allowed_target_types' => [KnowledgeNode::TYPE_CONCEPT],
            ],
            [
                'key' => KnowledgeRelationType::KEY_REALIZES,
                'label' => '実現する',
                'inverse_label' => '実現した動画',
                'description' => '制作した動画が、どの設計判断を実現したものかを示す。',
                'allowed_source_types' => [KnowledgeNode::TYPE_VIDEO],
                'allowed_target_types' => [KnowledgeNode::TYPE_DECISION],
            ],
            [
                'key' => 'related_to',
                'label' => '関連する',
                'inverse_label' => '関連する',
                'description' => '向きを持たない緩い関連。循環を許可する。',
                'allow_cycle' => true,
                'allowed_source_types' => $knowledge,
                'allowed_target_types' => $knowledge,
            ],
            // 出来事（public_docs/context_tables.md）。因果の 2 つは、元の日付 ≦ 先の日付（KnowledgeCurator で確かめる）。
            [
                'key' => KnowledgeRelationType::KEY_CAUSED,
                'label' => 'きっかけになった',
                'inverse_label' => 'きっかけ',
                'description' => 'ある出来事が、別の出来事・設計判断のきっかけになったことを示す。循環は禁止。',
                'allowed_source_types' => [KnowledgeNode::TYPE_EVENT],
                'allowed_target_types' => [KnowledgeNode::TYPE_EVENT, KnowledgeNode::TYPE_DECISION],
            ],
            [
                'key' => KnowledgeRelationType::KEY_RESULTED_IN,
                'label' => '結果として生んだ',
                'inverse_label' => 'の結果',
                'description' => '設計判断・実装・出来事の結果として、出来事が起きたことを示す。循環は禁止。',
                'allowed_source_types' => [KnowledgeNode::TYPE_DECISION, KnowledgeNode::TYPE_IMPLEMENTATION, KnowledgeNode::TYPE_EVENT],
                'allowed_target_types' => [KnowledgeNode::TYPE_EVENT],
            ],
            [
                'key' => KnowledgeRelationType::KEY_INVOLVES,
                'label' => '関わる',
                'inverse_label' => '関わった出来事',
                'description' => '出来事が、どの概念・設計判断・実装に関わるかを示す。知識から物語に入る入口になる。',
                'allowed_source_types' => [KnowledgeNode::TYPE_EVENT],
                'allowed_target_types' => $knowledge,
            ],
            [
                'key' => KnowledgeRelationType::KEY_RECORDED_IN,
                'label' => '記録された',
                'inverse_label' => '記録した出来事',
                'description' => '出来事を、どの動画・分析で知ったかを示す。',
                'allowed_source_types' => [KnowledgeNode::TYPE_EVENT],
                'allowed_target_types' => [KnowledgeNode::TYPE_VIDEO, KnowledgeNode::TYPE_ANALYSIS],
            ],
        ];

        foreach ($types as $type) {
            KnowledgeRelationType::query()->updateOrCreate(
                ['key' => $type['key']],
                ['allow_cycle' => false, ...$type],
            );
        }
    }
}
