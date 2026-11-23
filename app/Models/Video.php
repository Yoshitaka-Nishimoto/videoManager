<?php

namespace App\Models;

use App\Models\Concerns\HasOwner;
use Database\Factories\VideoFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

#[Fillable([
    'source_type',
    'youtube_id',
    'url',
    'storage_path',
    'title',
    'channel_title',
    'description',
    'pasted_text',
    'pasted_text_updated_at',
    'pasted_images',
    'genre',
    'user_rating',
    'summary',
    'duration_seconds',
    'published_at',
    'thumbnail_url',
    'cover_path',
    'cover_content',
    'cover_created_at',
    'audio_status',
    'audio_path',
    'audio_error',
    'audio_extracted_at',
    'view_count',
    'like_count',
    'comment_count',
    'statistics_fetched_at',
    'registered_by',
    'owner_id',
])]
class Video extends Model
{
    /** @use HasFactory<VideoFactory> */
    use HasFactory, HasOwner, SoftDeletes;

    public const SOURCE_YOUTUBE = 'youtube';

    /** 公式サイト・GitHub などの Web ページ。本文を取得して分析する。 */
    public const SOURCE_WEB = 'web';

    /** 利用者がアップロードした個人のファイル（血液検査の結果の CSV など）。持ち主だけが見られる。 */
    public const SOURCE_FILE = 'file';

    public const SOURCE_RUNWAY = 'runway';

    public const SOURCE_REMOTION = 'remotion';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'duration_seconds' => 'integer',
            'user_rating' => 'integer',
            'published_at' => 'datetime',
            'view_count' => 'integer',
            'like_count' => 'integer',
            'comment_count' => 'integer',
            'statistics_fetched_at' => 'datetime',
            'pasted_text_updated_at' => 'datetime',
            'pasted_images' => 'array',
            'cover_content' => 'array',
            'cover_created_at' => 'datetime',
            'audio_extracted_at' => 'datetime',
        ];
    }

    /** 音声の取り出しの状態（audio_status）。 */
    public const AUDIO_QUEUED = 'queued';

    public const AUDIO_RUNNING = 'running';

    public const AUDIO_COMPLETED = 'completed';

    public const AUDIO_FAILED = 'failed';

    /**
     * 音声を取り出せる情報源か（YouTube の動画だけ）。
     */
    public function canExtractAudio(): bool
    {
        return $this->youtube_id !== null;
    }

    /**
     * 完全に破棄できる情報源か（YouTube の動画と Web ページ。個人のファイルは対象外）。
     */
    public function canPurge(): bool
    {
        return $this->youtube_id !== null || $this->isWebPage();
    }

    public function hasAudio(): bool
    {
        return $this->audio_path !== null;
    }

    public function isExtractingAudio(): bool
    {
        return in_array($this->audio_status, [self::AUDIO_QUEUED, self::AUDIO_RUNNING], true);
    }

    /**
     * 音声のファイル名（保存先とダウンロードで同じ名前）。
     */
    public function audioFileName(): string
    {
        return "voiceid_{$this->id}.wav";
    }

    /**
     * 音声の URL。取り出し直すと URL が変わるよう、取り出した日時を付ける。
     */
    public function audioUrl(bool $download = false): ?string
    {
        if (! $this->hasAudio()) {
            return null;
        }

        return route('videos.audio', array_filter([
            'video' => $this,
            'v' => $this->audio_extracted_at?->timestamp,
            'download' => $download ? 1 : null,
        ]));
    }

    /**
     * 表紙（静止画）を作ってあるか。
     */
    public function hasCover(): bool
    {
        return $this->cover_path !== null;
    }

    /**
     * 表紙の画像の URL。作り直すと URL が変わるよう、作った日時を付ける（古い画像がブラウザに残らないように）。
     */
    public function coverUrl(bool $download = false): ?string
    {
        if (! $this->hasCover()) {
            return null;
        }

        return route('videos.cover', array_filter([
            'video' => $this,
            'v' => $this->cover_created_at?->timestamp,
            'download' => $download ? 1 : null,
        ]));
    }

    /**
     * ジャンルの表示名（選択肢は VideoProduction::GENRES）。未設定なら空。
     */
    public function genreLabel(): ?string
    {
        return $this->genre === null ? null : (VideoProduction::GENRES[$this->genre] ?? $this->genre);
    }

    /**
     * 再生回数などの数を「1.2万」「345万」「1.1億」の形で表す。取得できていなければ「—」。
     */
    public static function formatCount(?int $count): string
    {
        return match (true) {
            $count === null => '—',
            $count >= 100_000_000 => self::trimDecimal($count / 100_000_000).'億',
            $count >= 10_000 => self::trimDecimal($count / 10_000).'万',
            default => number_format($count),
        };
    }

    private static function trimDecimal(float $value): string
    {
        return rtrim(rtrim(number_format($value, $value < 10 ? 1 : 0, '.', ''), '0'), '.');
    }

    /**
     * @return HasMany<VideoAnalysis, $this>
     */
    public function analyses(): HasMany
    {
        return $this->hasMany(VideoAnalysis::class);
    }

    /**
     * @return HasOne<VideoAnalysis, $this>
     */
    public function latestAnalysis(): HasOne
    {
        return $this->hasOne(VideoAnalysis::class)->latestOfMany('version');
    }

    public function isWebPage(): bool
    {
        return $this->source_type === self::SOURCE_WEB;
    }

    /**
     * 利用者が本文を貼り付けた Web ページか（分析では URL から取得せずに、貼り付けた本文を使う）。
     */
    public function hasPastedText(): bool
    {
        return $this->isWebPage() && filled($this->pasted_text);
    }

    public function isFile(): bool
    {
        return $this->source_type === self::SOURCE_FILE;
    }

    /**
     * 再生時間のない、文章として読む情報源（Web ページ・ファイル）か。
     */
    public function isDocument(): bool
    {
        return $this->isWebPage() || $this->isFile();
    }

    /**
     * 情報源の種類の表示名。
     */
    public function sourceLabel(): string
    {
        return match (true) {
            $this->isWebPage() => 'Web',
            $this->isFile() => 'ファイル',
            default => '動画',
        };
    }

    /**
     * Web ページの引用箇所へ移動する URL（ブラウザのテキストフラグメント）。引用がなければページの URL。
     */
    public function urlForQuote(?string $quote): ?string
    {
        if ($this->url === null || blank($quote)) {
            return $this->url;
        }

        // 長い引用は一致しにくいので、先頭の一部だけで探す。
        $text = Str::limit(preg_replace('/\s+/u', ' ', trim($quote)), 60, '');

        return Str::before($this->url, '#').'#:~:text='.rawurlencode($text);
    }

    /**
     * 動画の指定時刻から再生する URL。
     */
    public function urlAt(?int $seconds): ?string
    {
        if ($this->youtube_id === null) {
            return $this->url;
        }

        return 'https://www.youtube.com/watch?v='.$this->youtube_id.($seconds ? '&t='.$seconds.'s' : '');
    }

    /**
     * 秒数を「1:02:03」「2:03」の形で表す。
     */
    public static function formatSeconds(?int $seconds): string
    {
        if ($seconds === null) {
            return '—';
        }

        return $seconds >= 3600
            ? sprintf('%d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60)
            : sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function registeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registered_by');
    }
}
