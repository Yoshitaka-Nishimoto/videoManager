<?php

namespace App\Models;

use App\Jobs\EmbedKnowledgeNodes;
use App\Models\Concerns\HasOwner;
use Carbon\CarbonInterface;
use Database\Factories\KnowledgeNodeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\AsVector;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

#[Fillable([
    'node_type',
    'title',
    'description',
    'occurred_at',
    'occurred_until',
    'occurred_precision',
    'event_kind',
    'status',
    'video_id',
    'video_analysis_id',
    'code_change_id',
    'merged_into_id',
    'embedding',
    'embedding_model',
    'embedding_hash',
    'embedded_at',
    'proposed_by',
    'confirmed_by',
    'confirmed_at',
    'owner_id',
])]
class KnowledgeNode extends Model
{
    /** @use HasFactory<KnowledgeNodeFactory> */
    use HasFactory, HasOwner;

    public const TYPE_VIDEO = 'video';

    public const TYPE_ANALYSIS = 'analysis';

    public const TYPE_CONCEPT = 'concept';

    public const TYPE_DECISION = 'decision';

    public const TYPE_IMPLEMENTATION = 'implementation';

    /** 日付付きの出来事（public_docs/context_tables.md）。 */
    public const TYPE_EVENT = 'event';

    public const EVENT_INCIDENT = 'incident';

    public const EVENT_DISCOVERY = 'discovery';

    public const EVENT_DELIBERATION = 'deliberation';

    public const EVENT_CHANGE = 'change';

    public const EVENT_OUTCOME = 'outcome';

    public const EVENT_MILESTONE = 'milestone';

    public const PRECISION_DATETIME = 'datetime';

    public const PRECISION_DAY = 'day';

    public const PRECISION_MONTH = 'month';

    public const PRECISION_YEAR = 'year';

    public const STATUS_CANDIDATE = 'candidate';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_DEPRECATED = 'deprecated';

    public const PROPOSED_BY_AI = 'ai';

    public const PROPOSED_BY_HUMAN = 'human';

    /** 仕組みが自動で作った候補（適用したコードの変更から作った出来事など）。 */
    public const PROPOSED_BY_SYSTEM = 'system';

    public static function proposedByLabelFor(?string $proposedBy): string
    {
        return match ($proposedBy) {
            self::PROPOSED_BY_AI => 'AI',
            self::PROPOSED_BY_SYSTEM => '自動',
            default => '人',
        };
    }

    /**
     * 名称・説明が変わったら、埋め込みを作り直す。
     */
    protected static function booted(): void
    {
        // 個人の情報源の動画・分析ノードは、情報源の持ち主だけが見られるようにする。
        static::creating(function (KnowledgeNode $node) {
            if ($node->owner_id !== null) {
                return;
            }

            $videoId = $node->video_id
                ?? ($node->video_analysis_id !== null ? VideoAnalysis::withTrashed()->whereKey($node->video_analysis_id)->value('video_id') : null);

            if ($videoId !== null) {
                $node->owner_id = Video::withoutGlobalScopes()->whereKey($videoId)->value('owner_id');
            }
        });

        // wasRecentlyCreated は作成後の保存でも true のままなので、作成と更新を分けて判定する。
        static::created(fn (KnowledgeNode $node) => EmbedKnowledgeNodes::dispatchFor([$node->id]));
        static::updated(function (KnowledgeNode $node) {
            if ($node->wasChanged(['title', 'description'])) {
                EmbedKnowledgeNodes::dispatchFor([$node->id]);
            }
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'embedding' => AsVector::class,
            'embedded_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'occurred_at' => 'datetime',
            'occurred_until' => 'datetime',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function typeLabels(): array
    {
        return [
            // 動画と Web ページの両方を含む。個々のノードは typeLabel() で「動画」「Web」に分けて表示する。
            self::TYPE_VIDEO => '情報源',
            self::TYPE_ANALYSIS => '分析',
            self::TYPE_CONCEPT => '概念',
            self::TYPE_DECISION => '設計判断',
            self::TYPE_IMPLEMENTATION => '実装',
            self::TYPE_EVENT => '出来事',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function eventKindLabels(): array
    {
        return [
            self::EVENT_INCIDENT => '問題',
            self::EVENT_DISCOVERY => '気づき',
            self::EVENT_DELIBERATION => '検討',
            self::EVENT_CHANGE => '変更',
            self::EVENT_OUTCOME => '結果',
            self::EVENT_MILESTONE => '節目',
        ];
    }

    public static function eventKindLabelFor(?string $kind): ?string
    {
        return $kind === null ? null : (self::eventKindLabels()[$kind] ?? $kind);
    }

    /**
     * @return array<string, string>
     */
    public static function precisionLabels(): array
    {
        return [
            self::PRECISION_DAY => '日',
            self::PRECISION_DATETIME => '日時',
            self::PRECISION_MONTH => '月',
            self::PRECISION_YEAR => '年',
        ];
    }

    /**
     * 日時を精度に合わせて切り下げる（月なら 1 日 0:00、年なら 1 月 1 日 0:00）。
     */
    public static function truncateToPrecision(CarbonInterface $at, string $precision): CarbonInterface
    {
        return match ($precision) {
            self::PRECISION_YEAR => $at->copy()->startOfYear(),
            self::PRECISION_MONTH => $at->copy()->startOfMonth(),
            self::PRECISION_DAY => $at->copy()->startOfDay(),
            default => $at->copy()->startOfMinute(),
        };
    }

    /**
     * 精度に合わせた日付の表示（例：2025年、2025-10、2025-10-04、2025-10-04 13:20）。
     */
    public static function formatOccurred(?CarbonInterface $at, ?string $precision): ?string
    {
        return $at?->format(match ($precision) {
            self::PRECISION_YEAR => 'Y年',
            self::PRECISION_MONTH => 'Y-m',
            self::PRECISION_DATETIME => 'Y-m-d H:i',
            default => 'Y-m-d',
        });
    }

    /**
     * このノードの日付の表示。期間があれば「始まり〜終わり」。日付がなければ null。
     */
    public function occurredLabel(): ?string
    {
        $from = self::formatOccurred($this->occurred_at, $this->occurred_precision);

        if ($from === null) {
            return null;
        }

        $until = self::formatOccurred($this->occurred_until, $this->occurred_precision);

        return $until === null || $until === $from ? $from : "{$from}〜{$until}";
    }

    public static function typeLabelFor(string $type): string
    {
        return self::typeLabels()[$type] ?? $type;
    }

    /**
     * このノードの種類の表示名。情報源のノードは、動画か Web ページかで分ける。
     */
    public function typeLabel(): string
    {
        return $this->node_type === self::TYPE_VIDEO && $this->video !== null
            ? $this->video->sourceLabel()
            : self::typeLabelFor($this->node_type);
    }

    /**
     * 選んだジャンルの知識に絞る。動画・分析ノードはその動画、概念などは出典（自身と廃止していない関係）の動画、
     * 設計判断は作った制作のジャンルで判定する。
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function inGenre(Builder $query, string $genre): void
    {
        $inGenre = fn ($q) => $q->where('genre', $genre);

        $query->where(fn ($q) => $q
            ->whereHas('video', $inGenre)
            ->orWhereHas('videoAnalysis.video', $inGenre)
            ->orWhereHas('sources.video', $inGenre)
            ->orWhereHas('outgoingEdges', fn ($edges) => $edges
                ->where('status', '!=', self::STATUS_DEPRECATED)
                ->whereHas('sources.video', $inGenre))
            ->orWhereHas('productions', $inGenre));
    }

    public static function statusLabelFor(string $status): string
    {
        return match ($status) {
            self::STATUS_CANDIDATE => '候補',
            self::STATUS_CONFIRMED => '確認済み',
            self::STATUS_DEPRECATED => '廃止',
            default => $status,
        };
    }

    /**
     * @return BelongsTo<Video, $this>
     */
    public function video(): BelongsTo
    {
        // 削除済みの動画からも分析や知識の根拠を辿れるよう含める。
        return $this->belongsTo(Video::class)->withTrashed();
    }

    /**
     * @return BelongsTo<VideoAnalysis, $this>
     */
    public function videoAnalysis(): BelongsTo
    {
        // 削除済みの分析からも知識の根拠を辿れるよう含める。
        return $this->belongsTo(VideoAnalysis::class)->withTrashed();
    }

    /**
     * @return BelongsTo<KnowledgeNode, $this>
     */
    public function mergedInto(): BelongsTo
    {
        return $this->belongsTo(self::class, 'merged_into_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    /**
     * Edges that start at this node.
     *
     * @return HasMany<KnowledgeEdge, $this>
     */
    public function outgoingEdges(): HasMany
    {
        return $this->hasMany(KnowledgeEdge::class, 'source_node_id');
    }

    /**
     * Edges that end at this node.
     *
     * @return HasMany<KnowledgeEdge, $this>
     */
    public function incomingEdges(): HasMany
    {
        return $this->hasMany(KnowledgeEdge::class, 'target_node_id');
    }

    /**
     * @return MorphMany<KnowledgeSource, $this>
     */
    public function sources(): MorphMany
    {
        return $this->morphMany(KnowledgeSource::class, 'sourceable');
    }

    /**
     * @return MorphMany<KnowledgeRevision, $this>
     */
    public function revisions(): MorphMany
    {
        return $this->morphMany(KnowledgeRevision::class, 'revisable');
    }

    /**
     * この実装ノードに対応するコードの場所。
     *
     * @return HasMany<KnowledgeCodeLink, $this>
     */
    public function codeLinks(): HasMany
    {
        return $this->hasMany(KnowledgeCodeLink::class);
    }

    /**
     * この出来事の元になった、適用したコードの変更。
     *
     * @return BelongsTo<CodeChange, $this>
     */
    public function codeChange(): BelongsTo
    {
        return $this->belongsTo(CodeChange::class);
    }

    /**
     * この設計判断から作る動画の制作。
     *
     * @return HasMany<VideoProduction, $this>
     */
    public function productions(): HasMany
    {
        return $this->hasMany(VideoProduction::class, 'decision_node_id');
    }
}
