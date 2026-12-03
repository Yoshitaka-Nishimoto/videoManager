<?php

namespace App\Models;

use Database\Factories\KnowledgeRelationTypeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'key',
    'label',
    'inverse_label',
    'description',
    'allow_cycle',
    'allowed_source_types',
    'allowed_target_types',
])]
class KnowledgeRelationType extends Model
{
    /** @use HasFactory<KnowledgeRelationTypeFactory> */
    use HasFactory;

    /** 設計判断 → 着想元とする → 概念 */
    public const KEY_INSPIRED_BY = 'inspired_by';

    /** 実装 → 実装する → 概念・設計判断 */
    public const KEY_IMPLEMENTS = 'implements';

    /** 動画・分析・概念 → 根拠となる → 概念・設計判断 */
    public const KEY_EVIDENCES = 'evidences';

    /** 制作した動画 → 実現する → 設計判断 */
    public const KEY_REALIZES = 'realizes';

    /** 出来事 → きっかけになった → 出来事・設計判断（public_docs/context_tables.md） */
    public const KEY_CAUSED = 'caused';

    /** 設計判断・実装・出来事 → 結果として生んだ → 出来事 */
    public const KEY_RESULTED_IN = 'resulted_in';

    /** 出来事 → 関わる → 概念・設計判断・実装 */
    public const KEY_INVOLVES = 'involves';

    /** 出来事 → 記録された → 動画・分析 */
    public const KEY_RECORDED_IN = 'recorded_in';

    /** 因果の関係。元の日付 ≦ 先の日付でなければならない（両端に日付があるとき）。 */
    public const CAUSAL_KEYS = [self::KEY_CAUSED, self::KEY_RESULTED_IN];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'allow_cycle' => 'boolean',
            'allowed_source_types' => 'json:unicode',
            'allowed_target_types' => 'json:unicode',
        ];
    }

    /**
     * @return HasMany<KnowledgeEdge, $this>
     */
    public function edges(): HasMany
    {
        return $this->hasMany(KnowledgeEdge::class, 'relation_type_id');
    }
}
