<?php

use App\Actions\Videos\AnalysisAlreadyRunningException;
use App\Actions\Videos\CreateVideoCover;
use App\Actions\Videos\PurgeVideo;
use App\Actions\Videos\RefreshVideoStatistics;
use App\Actions\Videos\RequestAudioExtraction;
use App\Actions\Videos\RequestVideoAnalysis;
use App\Actions\Videos\SavePastedText;
use App\Models\KnowledgeEdge;
use App\Models\KnowledgeNode;
use App\Models\Video;
use App\Models\VideoAnalysis;
use App\Models\VideoProduction;
use App\Services\Knowledge\KnowledgeCurator;
use App\Services\Knowledge\KnowledgeRuleViolation;
use App\Services\Web\PastedHtmlConverter;
use App\Services\YouTube\YouTubeException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('情報源の詳細')] class extends Component
{
    public Video $video;

    public string $genre = '';

    /** Web ページの題名（取得できないページは「ChatGPT」などになるので直せる）。 */
    public string $title = '';

    /**
     * 新しく貼り付ける本文。保存したら空に戻す（長い本文を、画面の操作のたびに送り合わないように）。
     * 保存済みの本文は $video->pasted_text で表示する。
     */
    public string $pastedText = '';

    /**
     * リッチテキストの入力欄に貼った本文の HTML。保存のときに文章（リンク・画像の URL 付き）にして $pastedText にする
     * （PastedHtmlConverter）。入力欄はブラウザ側で書き換えるので、保存のときだけ送る。
     */
    public string $pastedHtml = '';

    /** 送れる HTML の最大文字数（Livewire の送信の上限 1MB に収める）。 */
    public const PASTED_HTML_MAX = 900_000;

    /** 貼り付けられる本文の最大文字数。AI に渡すのは先頭の WebPageClient::MAX_TEXT_LENGTH 文字まで。 */
    public const PASTED_TEXT_MAX = 300_000;

    /** 表紙（静止画）の見出しと副題。前に作った表紙があればその内容、なければ題名とサイト名・チャンネル名。 */
    public string $coverHeading = '';

    public string $coverSubheading = '';

    public function mount(CreateVideoCover $cover): void
    {
        $this->genre = (string) $this->video->genre;
        $this->title = (string) $this->video->title;

        $content = $cover->defaultContent($this->video);
        $this->coverHeading = $content['heading'];
        $this->coverSubheading = (string) $content['subheading'];
    }

    /**
     * 表紙（静止画）を Windows の静止画のサーバーで作る。数秒かかるので、終わるまで待つ。
     */
    public function createCover(CreateVideoCover $cover): void
    {
        $this->validate([
            'coverHeading' => ['required', 'string', 'max:100'],
            'coverSubheading' => ['nullable', 'string', 'max:80'],
        ], attributes: ['coverHeading' => '見出し', 'coverSubheading' => '副題']);

        try {
            $cover->handle($this->video, $this->coverHeading, $this->coverSubheading);
        } catch (\RuntimeException $e) {
            report($e);
            $this->addError('cover', $e->getMessage());

            return;
        }

        session()->now('status', '表紙を作りました。');
    }

    /**
     * 題名と、貼り付けた本文を保存する。本文が空なら、保存済みの本文はそのまま残す。
     */
    public function savePastedText(SavePastedText $save, PastedHtmlConverter $converter): void
    {
        $this->validate(['pastedHtml' => ['nullable', 'string', 'max:'.self::PASTED_HTML_MAX]], attributes: ['pastedHtml' => '本文']);

        if (filled($this->pastedHtml)) {
            $this->pastedText = $converter->toText($this->pastedHtml, $this->video->url);
        }

        $this->validate([
            'title' => ['required', 'string', 'max:250'],
            'pastedText' => ['nullable', 'string', 'min:50', 'max:'.self::PASTED_TEXT_MAX],
        ], attributes: ['title' => '題名', 'pastedText' => '本文']);

        $save->handle($this->video, trim($this->title), filled($this->pastedText) ? $this->pastedText : $this->video->pasted_text, auth()->user());

        $this->pastedText = '';
        $this->pastedHtml = '';
        $this->dispatch('pasted-text-saved');
        session()->now('status', $this->video->hasPastedText() ? '保存しました。「分析する」を押すと、貼り付けた本文で分析します。' : '保存しました。');
    }

    /**
     * 貼り付けた本文を消し、URL から本文を取得する方法に戻す。
     */
    public function clearPastedText(SavePastedText $save): void
    {
        $save->handle($this->video, $this->video->title, null, auth()->user());

        session()->now('status', '貼り付けた本文を消しました。次の分析からは URL から本文を取得します。');
    }

    /**
     * ジャンルは選んだらすぐ保存する。空を選ぶと未設定に戻す。
     */
    public function updatedGenre(): void
    {
        $this->validate(['genre' => ['nullable', Rule::in(array_keys(VideoProduction::GENRES))]], attributes: ['genre' => 'ジャンル']);

        $this->video->update(['genre' => $this->genre ?: null]);
    }

    public function analyze(RequestVideoAnalysis $request): void
    {
        try {
            $request->handle($this->video, auth()->user());
        } catch (AnalysisAlreadyRunningException $e) {
            $this->addError('analysis', $e->getMessage());
        }

        unset($this->analyses);
    }

    /**
     * YouTube の動画から音声（WAV）を取り出す。数分かかることがあるので、キューで動かし、終わるまで画面を更新する。
     */
    /**
     * この情報源から制作を作る。知識の動画ノードから設計判断を自動で用意し（KnowledgeCurator::decisionForVideo）、制作を作る画面へ進む。
     */
    public function createProduction(KnowledgeCurator $curator): void
    {
        $node = $this->videoNode ?? abort(404);

        try {
            $decision = $curator->decisionForVideo($node, auth()->user());
        } catch (KnowledgeRuleViolation $e) {
            $this->addError('production', $e->getMessage());

            return;
        }

        $this->redirectRoute('productions.create', ['decision' => $decision->id], navigate: true);
    }

    /**
     * 制作の元にできる、知識の動画ノード（共有で廃止されていないもの）。個人の情報源は制作に使えないので null。
     */
    #[Computed]
    public function videoNode(): ?KnowledgeNode
    {
        if ($this->video->owner_id !== null) {
            return null;
        }

        return KnowledgeNode::query()
            ->visibleTo(null)
            ->where('node_type', KnowledgeNode::TYPE_VIDEO)
            ->where('video_id', $this->video->id)
            ->where('status', '!=', KnowledgeNode::STATUS_DEPRECATED)
            ->first();
    }

    public function extractAudio(RequestAudioExtraction $request): void
    {
        try {
            $request->handle($this->video);
        } catch (\RuntimeException $e) {
            $this->addError('audio', $e->getMessage());
        }
    }

    /**
     * YouTube の動画・Web ページを完全に破棄する（元に戻せない）。この動画の分析・知識・ファイルも消し、情報源一覧に戻る。
     */
    public function purge(PurgeVideo $purge): void
    {
        try {
            $counts = $purge->handle($this->video, auth()->user());
        } catch (\RuntimeException $e) {
            $this->addError('purge', $e->getMessage());

            return;
        }

        session()->flash('status', "「{$this->video->title}」を完全に破棄しました（分析 {$counts['analyses']} 版、概念 {$counts['concepts']} 個、関係 {$counts['edges']} 本）。");
        $this->redirectRoute('videos.index', navigate: true);
    }

    /**
     * 破棄すると消えるものの件数（確認用）。
     *
     * @return array{analyses: int, nodes: int, concepts: int, confirmed_concepts: int, edges: int, sources: int}
     */
    #[Computed]
    public function purgePreview(): array
    {
        return app(PurgeVideo::class)->preview($this->video);
    }

    public function refreshStatistics(RefreshVideoStatistics $refresh): void
    {
        try {
            $refresh->handle($this->video);
        } catch (YouTubeException $e) {
            $this->addError('statistics', $e->getMessage());
        }
    }

    /**
     * @return Collection<int, VideoAnalysis>
     */
    #[Computed]
    public function analyses(): Collection
    {
        return $this->video->analyses()
            ->with(['requestedBy', 'aiUsageLogs' => fn ($query) => $query->orderBy('id')])
            ->orderByDesc('version')
            ->get();
    }

    #[Computed]
    public function isAnalyzing(): bool
    {
        return $this->analyses->contains(fn (VideoAnalysis $analysis) => $analysis->isInProgress());
    }

    #[Computed]
    public function latestCompleted(): ?VideoAnalysis
    {
        return $this->analyses->firstWhere('status', VideoAnalysis::STATUS_COMPLETED);
    }

    /**
     * 最新の分析から抽出された概念の候補（エッジ）と、その出典。
     *
     * @return Collection<int, KnowledgeEdge>
     */
    #[Computed]
    public function concepts(): Collection
    {
        $analysisNode = $this->latestCompleted?->knowledgeNode;

        if ($analysisNode === null) {
            return new Collection;
        }

        return $analysisNode->incomingEdges()
            ->whereRelation('relationType', 'key', 'extracted_from')
            ->with(['sourceNode', 'sources'])
            ->orderByDesc('confidence')
            ->get();
    }
};
?>

<div class="space-y-8" @if ($this->isAnalyzing || $video->isExtractingAudio()) wire:poll.2s @endif>
    <div>
        <a href="{{ route('videos.index') }}" wire:navigate class="text-sm text-[#706f6c] hover:underline dark:text-[#A1A09A]">← 情報源一覧</a>
    </div>

    @if (session('status'))
        <p class="rounded-sm bg-green-50 px-4 py-2 text-sm text-green-800 dark:bg-green-950 dark:text-green-200">{{ session('status') }}</p>
    @endif

    <section class="grid gap-6 md:grid-cols-[320px_1fr]">
        @if ($video->thumbnail_url)
            <img src="{{ $video->thumbnail_url }}" alt="" class="aspect-video w-full rounded-sm object-cover">
        @endif

        <div class="space-y-3">
            <h1 class="text-xl font-semibold">{{ $video->title }}</h1>
            <dl class="grid grid-cols-[max-content_1fr] gap-x-4 gap-y-1 text-sm">
                <dt class="text-[#706f6c] dark:text-[#A1A09A]">種類</dt>
                <dd>{{ $video->sourceLabel() }}</dd>
                <dt class="text-[#706f6c] dark:text-[#A1A09A]">公開範囲</dt>
                <dd>
                    @if ($video->isPersonal())
                        <span class="rounded-full bg-amber-100 px-2 py-0.5 text-xs text-amber-900 dark:bg-amber-950 dark:text-amber-200">本人だけ</span>
                        <span class="text-xs text-[#706f6c] dark:text-[#A1A09A]">この情報源と、その分析・知識はあなただけが見られます</span>
                    @else
                        全員で共有
                    @endif
                </dd>
                @unless ($video->isFile())
                    <dt class="text-[#706f6c] dark:text-[#A1A09A]">{{ $video->isWebPage() ? 'サイト' : 'チャンネル' }}</dt>
                    <dd>{{ $video->channel_title ?? '—' }}</dd>
                @endunless
                <dt class="text-[#706f6c] dark:text-[#A1A09A]">ジャンル</dt>
                <dd>
                    <select wire:model.live="genre" aria-label="ジャンル" class="rounded-sm border border-[#19140035] bg-white px-2 py-0.5 dark:border-[#3E3E3A] dark:bg-[#161615]">
                        <option value="">未設定</option>
                        @foreach (VideoProduction::GENRES as $key => $name)
                            <option wire:key="genre-{{ $key }}" value="{{ $key }}">{{ $name }}</option>
                        @endforeach
                    </select>
                    @error('genre') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                </dd>
                @unless ($video->isDocument())
                    <dt class="text-[#706f6c] dark:text-[#A1A09A]">再生時間</dt>
                    <dd>{{ Video::formatSeconds($video->duration_seconds) }}</dd>
                @endunless
                @if ($video->isFile())
                    <dt class="text-[#706f6c] dark:text-[#A1A09A]">登録日</dt>
                    <dd>{{ $video->created_at?->format('Y-m-d H:i') }}</dd>
                @else
                    <dt class="text-[#706f6c] dark:text-[#A1A09A]">公開日</dt>
                    <dd>{{ $video->published_at?->format('Y-m-d') ?? '—' }}</dd>
                @endif
                @if ($video->isWebPage() && $video->description)
                    <dt class="text-[#706f6c] dark:text-[#A1A09A]">説明</dt>
                    <dd>{{ $video->description }}</dd>
                @endif
                @if ($video->url !== null)
                    <dt class="text-[#706f6c] dark:text-[#A1A09A]">{{ $video->isWebPage() ? 'URL' : 'YouTube' }}</dt>
                    <dd><a href="{{ $video->url }}" target="_blank" rel="noopener" class="break-all text-blue-700 hover:underline dark:text-blue-400">{{ $video->url }}</a></dd>
                @endif
                @if ($video->youtube_id)
                    <dt class="text-[#706f6c] dark:text-[#A1A09A]">統計</dt>
                    <dd class="space-y-1">
                        <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
                            <span title="{{ $video->view_count !== null ? number_format($video->view_count) : '' }}">再生 {{ Video::formatCount($video->view_count) }} 回</span>
                            <span title="{{ $video->like_count !== null ? number_format($video->like_count) : '非公開' }}">高評価 {{ Video::formatCount($video->like_count) }}</span>
                            <span title="{{ $video->comment_count !== null ? number_format($video->comment_count) : '無効' }}">コメント {{ Video::formatCount($video->comment_count) }}</span>
                            <button
                                type="button"
                                wire:click="refreshStatistics"
                                wire:loading.attr="disabled"
                                wire:target="refreshStatistics"
                                class="rounded-sm border border-[#19140035] px-2 py-0.5 text-xs hover:border-[#1915014a] disabled:opacity-50 dark:border-[#3E3E3A] dark:hover:border-[#62605b]"
                            >
                                <span wire:loading.remove wire:target="refreshStatistics">統計を更新</span>
                                <span wire:loading wire:target="refreshStatistics">取得中…</span>
                            </button>
                        </div>
                        <p class="text-xs text-[#706f6c] dark:text-[#A1A09A]">
                            {{ $video->statistics_fetched_at ? $video->statistics_fetched_at->format('Y-m-d H:i').' 時点' : 'まだ取得していません' }}
                        </p>
                        @error('statistics')
                            <p class="text-xs text-red-600">{{ $message }}</p>
                        @enderror
                    </dd>
                @endif
            </dl>
        </div>
    </section>

    <section class="space-y-3">
        <h2 class="text-lg font-semibold">表紙（静止画）</h2>
        <p class="text-sm text-[#706f6c] dark:text-[#A1A09A]">
            見出し・副題と、種類・ジャンル・最新の分析の話題から、1920×1080 の表紙の画像を Windows で作ります（動画の場面と同じ Remotion の部品で描きます）。
        </p>

        <div class="grid gap-6 md:grid-cols-[1fr_480px]">
            <form wire:submit="createCover" class="space-y-2">
                <label class="block text-sm">
                    <span class="text-[#706f6c] dark:text-[#A1A09A]">見出し</span>
                    <input type="text" wire:model="coverHeading" maxlength="100" class="mt-1 w-full rounded-sm border border-[#19140035] bg-white px-3 py-1.5 dark:border-[#3E3E3A] dark:bg-[#161615]">
                </label>
                @error('coverHeading') <p class="text-xs text-red-600">{{ $message }}</p> @enderror

                <label class="block text-sm">
                    <span class="text-[#706f6c] dark:text-[#A1A09A]">副題（空なら出さない）</span>
                    <input type="text" wire:model="coverSubheading" maxlength="80" class="mt-1 w-full rounded-sm border border-[#19140035] bg-white px-3 py-1.5 dark:border-[#3E3E3A] dark:bg-[#161615]">
                </label>
                @error('coverSubheading') <p class="text-xs text-red-600">{{ $message }}</p> @enderror

                <button
                    type="submit"
                    wire:loading.attr="disabled"
                    wire:target="createCover"
                    class="rounded-sm bg-[#1b1b18] px-5 py-2 text-sm text-white hover:bg-black disabled:opacity-50 dark:bg-[#EDEDEC] dark:text-[#1b1b18]"
                >
                    <span wire:loading.remove wire:target="createCover">{{ $video->hasCover() ? '表紙（静止画）を作り直す' : '表紙（静止画）を作成' }}</span>
                    <span wire:loading wire:target="createCover">作成中…（Windows で描いています）</span>
                </button>
                @error('cover') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
            </form>

            @if ($video->hasCover())
                <div class="space-y-1">
                    <a href="{{ $video->coverUrl() }}" target="_blank" rel="noopener">
                        <img src="{{ $video->coverUrl() }}" alt="表紙" class="aspect-video w-full rounded-sm border border-[#19140035] object-cover dark:border-[#3E3E3A]">
                    </a>
                    <p class="flex flex-wrap items-center gap-x-3 text-xs text-[#706f6c] dark:text-[#A1A09A]">
                        <span>{{ $video->cover_created_at?->format('Y-m-d H:i') }} に作成</span>
                        <a href="{{ $video->coverUrl(download: true) }}" class="text-blue-700 hover:underline dark:text-blue-400">ダウンロード</a>
                    </p>
                </div>
            @endif
        </div>
    </section>

    @if ($video->canExtractAudio())
        <section class="space-y-3">
            <h2 class="text-lg font-semibold">音声（WAV）</h2>
            <p class="text-sm text-[#706f6c] dark:text-[#A1A09A]">
                YouTube の動画から音声だけを取り出し、{{ $video->audioFileName() }}（{{ number_format(config('services.video_audio.sample_rate')) }} Hz・{{ config('services.video_audio.channels') === 1 ? 'モノラル' : 'ステレオ' }}・16 ビット）として保存します。長い動画は数分かかります。
            </p>

            <div class="flex flex-wrap items-center gap-3">
                <button
                    type="button"
                    wire:click="extractAudio"
                    wire:loading.attr="disabled"
                    wire:target="extractAudio"
                    @disabled($video->isExtractingAudio())
                    class="rounded-sm bg-[#1b1b18] px-5 py-2 text-sm text-white hover:bg-black disabled:opacity-50 dark:bg-[#EDEDEC] dark:text-[#1b1b18]"
                >
                    @if ($video->isExtractingAudio())
                        取り出し中…
                    @else
                        {{ $video->hasAudio() ? '音声を取り出し直す' : '音声を取り出す（WAV）' }}
                    @endif
                </button>
                @if ($video->audio_status === Video::AUDIO_QUEUED)
                    <span class="text-xs text-[#706f6c] dark:text-[#A1A09A]">順番を待っています（キューのワーカーが動いていないと始まりません）</span>
                @endif
            </div>
            @error('audio') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
            @if ($video->audio_status === Video::AUDIO_FAILED)
                <p class="text-sm text-red-600">取り出せませんでした：{{ $video->audio_error }}</p>
            @endif

            @if ($video->hasAudio())
                <div class="space-y-1">
                    <audio controls preload="none" src="{{ $video->audioUrl() }}" class="w-full max-w-xl"></audio>
                    <p class="flex flex-wrap items-center gap-x-3 text-xs text-[#706f6c] dark:text-[#A1A09A]">
                        <span>{{ $video->audio_extracted_at?->format('Y-m-d H:i') }} に取り出し</span>
                        <a href="{{ $video->audioUrl(download: true) }}" class="text-blue-700 hover:underline dark:text-blue-400">{{ $video->audioFileName() }} をダウンロード</a>
                    </p>
                </div>
            @endif
        </section>
    @endif

    @if ($video->isWebPage())
        <section class="space-y-3">
            <h2 class="text-lg font-semibold">本文を貼り付ける</h2>
            <p class="text-sm text-[#706f6c] dark:text-[#A1A09A]">
                ログインが必要なページ（ChatGPT・Claude・Gemini などの AI モデルとの会話）や、JavaScript で本文を表示するページは、URL から本文を取得できません。
                ページを開いて本文を選択・コピーし（会話なら全体を選択するか、各サービスの「コピー」「書き出し」を使う）、ここに貼り付けると、その本文で分析します。
            </p>

            @if ($video->hasPastedText())
                <div class="rounded-sm border border-[#19140035] p-3 text-sm dark:border-[#3E3E3A]">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <p>
                            貼り付けた本文：{{ number_format(mb_strlen($video->pasted_text)) }} 文字（{{ $video->pasted_text_updated_at?->format('Y-m-d H:i') }}）。分析では URL から取得せず、この本文を使います。
                        </p>
                        <button
                            type="button"
                            wire:click="clearPastedText"
                            wire:confirm="貼り付けた本文を消しますか？これまでの分析の版に残した本文は消えません。"
                            class="rounded-sm border border-[#19140035] px-2 py-0.5 text-xs hover:border-[#1915014a] dark:border-[#3E3E3A] dark:hover:border-[#62605b]"
                        >
                            本文を消す
                        </button>
                    </div>
                    @if (! empty($video->pasted_images))
                        <p class="mt-1 text-xs text-[#706f6c] dark:text-[#A1A09A]">本文中の画像 {{ count($video->pasted_images) }} 枚を、元のページから表示します（「保存する」を押すと取り直します）。</p>
                    @endif
                    @if (mb_strlen($video->pasted_text) > \App\Services\Web\WebPageClient::MAX_TEXT_LENGTH)
                        <p class="mt-1 text-xs text-amber-700 dark:text-amber-400">長いため、AI には先頭の {{ number_format(\App\Services\Web\WebPageClient::MAX_TEXT_LENGTH) }} 文字だけを渡します。</p>
                    @endif
                    <details class="mt-2">
                        <summary class="cursor-pointer text-xs text-[#706f6c] dark:text-[#A1A09A]">貼り付けた本文を表示</summary>
                        <x-source-text :text="$video->pasted_text" :images="$video->pasted_images ?? []" class="mt-1" />
                    </details>
                </div>
            @endif

            <form wire:submit="savePastedText" class="space-y-2">
                <label class="block text-sm">
                    <span class="text-[#706f6c] dark:text-[#A1A09A]">題名</span>
                    <input type="text" wire:model="title" maxlength="250" class="mt-1 w-full rounded-sm border border-[#19140035] bg-white px-3 py-1.5 dark:border-[#3E3E3A] dark:bg-[#161615]">
                </label>
                @error('title') <p class="text-xs text-red-600">{{ $message }}</p> @enderror

                {{--
                    リッチテキストの入力欄。ページから写すとリンク・画像もそのまま貼れる。貼るときに余計な属性・スクリプトを除き
                    （resources/js/rich-paste.js）、保存のときに HTML を送って、サーバーで文章にする（PastedHtmlConverter）。
                --}}
                <div
                    class="block text-sm"
                    x-data="{
                        tooLarge: false,
                        sync() {
                            const html = $refs.editor.textContent.trim() === '' && ! $refs.editor.querySelector('img') ? '' : $refs.editor.innerHTML;
                            this.tooLarge = html.length > {{ $this::PASTED_HTML_MAX }};
                            $wire.$set('pastedHtml', this.tooLarge ? '' : html, false);
                        },
                        paste(event) {
                            const html = event.clipboardData.getData('text/html');
                            const text = event.clipboardData.getData('text/plain');
                            event.preventDefault();
                            html ? document.execCommand('insertHTML', false, window.cleanPastedHtml(html)) : document.execCommand('insertText', false, text);
                            this.sync();
                        },
                    }"
                    x-on:pasted-text-saved.window="$refs.editor.innerHTML = ''; tooLarge = false"
                >
                    <span id="pasted-text-label" class="text-[#706f6c] dark:text-[#A1A09A]">{{ $video->hasPastedText() ? '本文を貼り直す（空のままなら今の本文を使う）' : '本文' }}</span>
                    <div wire:ignore>
                        <div
                            x-ref="editor"
                            contenteditable="true"
                            role="textbox"
                            aria-multiline="true"
                            aria-labelledby="pasted-text-label"
                            data-placeholder="ページの本文や AI との会話を貼り付けてください（50 文字以上）。リンクと画像もそのまま貼れます"
                            x-on:paste="paste($event)"
                            x-on:input="sync()"
                            class="rich-paste mt-1 max-h-[32rem] min-h-40 w-full overflow-auto break-words rounded-sm border border-[#19140035] bg-white px-3 py-1.5 text-xs dark:border-[#3E3E3A] dark:bg-[#161615]"
                        ></div>
                    </div>
                    <p x-show="tooLarge" x-cloak class="mt-1 text-xs text-red-600">本文が大きすぎて送れません。いくつかに分けて、要る部分だけを貼り付けてください。</p>
                </div>
                @error('pastedHtml') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                @error('pastedText') <p class="text-xs text-red-600">{{ $message }}</p> @enderror

                <button type="submit" wire:loading.attr="disabled" wire:target="savePastedText" class="rounded-sm border border-[#19140035] px-4 py-1.5 text-sm hover:border-[#1915014a] disabled:opacity-50 dark:border-[#3E3E3A] dark:hover:border-[#62605b]">
                    保存する
                </button>
            </form>
        </section>
    @endif

    <section class="space-y-3">
        <div class="flex items-center justify-between gap-4">
            <h2 class="text-lg font-semibold">分析</h2>
            <button
                type="button"
                wire:click="analyze"
                @disabled($this->isAnalyzing)
                class="rounded-sm bg-[#1b1b18] px-5 py-2 text-sm text-white hover:bg-black disabled:opacity-50 dark:bg-[#EDEDEC] dark:text-[#1b1b18]"
            >
                {{ $this->analyses->isEmpty() ? '分析する' : '再分析する' }}
            </button>
        </div>
        @error('analysis')
            <p class="text-sm text-red-600">{{ $message }}</p>
        @enderror

        @if ($this->analyses->isEmpty())
            <p class="text-sm text-[#706f6c] dark:text-[#A1A09A]">まだ分析していません。「分析する」を押すと、分析ジョブがキューに入ります。</p>
        @else
            <table class="w-full text-left text-sm">
                <thead class="border-b border-[#19140035] text-[#706f6c] dark:border-[#3E3E3A] dark:text-[#A1A09A]">
                    <tr>
                        <th class="py-2 pr-4 font-normal">版</th>
                        <th class="py-2 pr-4 font-normal">状態</th>
                        <th class="py-2 pr-4 font-normal">モデル</th>
                        <th class="py-2 pr-4 font-normal">依頼者</th>
                        <th class="py-2 font-normal">完了日時</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($this->analyses as $analysis)
                        <tr wire:key="analysis-{{ $analysis->id }}" class="border-b border-[#19140015] align-top dark:border-[#3E3E3A]">
                            <td class="py-2 pr-4">第{{ $analysis->version }}版</td>
                            <td class="py-2 pr-4">
                                {{ $analysis->statusLabel() }}
                                @if ($analysis->isInProgress())
                                    <span class="ml-2 inline-block h-1.5 w-24 overflow-hidden rounded-full bg-[#e5e5e0] align-middle dark:bg-[#3E3E3A]">
                                        <span class="block h-full bg-[#1b1b18] transition-all dark:bg-[#EDEDEC]" style="width: {{ $analysis->progress }}%"></span>
                                    </span>
                                    <span class="ml-1 text-xs">{{ $analysis->progress }}%</span>
                                    @if ($analysis->status === VideoAnalysis::STATUS_RUNNING)
                                        <x-ai-thinking class="mt-1 flex" label="AI が分析しています…" />
                                    @endif
                                @endif
                                @if ($analysis->error_message)
                                    <p class="text-xs text-red-600">{{ $analysis->error_message }}</p>
                                @endif
                                {{-- 混雑などで代わりのモデルに切り替えたときは、試した順に結果を出す。 --}}
                                @if ($analysis->aiUsageLogs->count() > 1 || $analysis->aiUsageLogs->contains('succeeded', false))
                                    <details class="mt-1 text-xs">
                                        <summary class="cursor-pointer text-[#706f6c] dark:text-[#A1A09A]">試したモデル（{{ $analysis->aiUsageLogs->count() }}件）</summary>
                                        <ol class="mt-1 list-decimal space-y-0.5 pl-5">
                                            @foreach ($analysis->aiUsageLogs as $log)
                                                <li wire:key="analysis-{{ $analysis->id }}-attempt-{{ $log->id }}">
                                                    <span class="text-[#706f6c] dark:text-[#A1A09A]">{{ $log->created_at->format('H:i:s') }}</span>
                                                    {{ $log->model }}：
                                                    @if ($log->succeeded)
                                                        <span class="text-green-700 dark:text-green-500">成功</span>
                                                    @else
                                                        <span class="text-red-600">失敗</span>
                                                        <span class="text-[#706f6c] dark:text-[#A1A09A]">{{ $log->error_message }}</span>
                                                    @endif
                                                </li>
                                            @endforeach
                                        </ol>
                                    </details>
                                @endif
                            </td>
                            <td class="py-2 pr-4">{{ $analysis->model ?? '—' }}</td>
                            <td class="py-2 pr-4">{{ $analysis->requestedBy?->name ?? '—' }}</td>
                            <td class="py-2">{{ $analysis->analyzed_at?->format('Y-m-d H:i') ?? '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </section>

    @if ($this->latestCompleted)
        @php($content = $this->latestCompleted->content ?? [])

        <section class="space-y-3">
            <h2 class="text-lg font-semibold">要約（第{{ $this->latestCompleted->version }}版）</h2>
            <p class="text-sm leading-relaxed">{{ $this->latestCompleted->summary }}</p>
            @if (! empty($content['topics']))
                <p class="flex flex-wrap gap-2 text-xs">
                    @foreach ($content['topics'] as $topic)
                        <span wire:key="topic-{{ $loop->index }}" class="rounded-full border border-[#19140035] px-2 py-0.5 dark:border-[#3E3E3A]">{{ $topic }}</span>
                    @endforeach
                </p>
            @endif
        </section>

        @if (! empty($content['key_points']))
            <section class="space-y-3">
                <h2 class="text-lg font-semibold">要点</h2>
                <ul class="space-y-1 text-sm">
                    @foreach ($content['key_points'] as $point)
                        <li wire:key="point-{{ $loop->index }}">
                            @if (($point['start_seconds'] ?? null) !== null)
                                <a href="{{ $video->urlAt($point['start_seconds']) }}" target="_blank" rel="noopener" class="font-mono text-blue-700 hover:underline dark:text-blue-400">
                                    {{ Video::formatSeconds($point['start_seconds']) }}〜{{ Video::formatSeconds($point['end_seconds']) }}
                                </a>
                            @endif
                            {{ $point['point'] }}
                            @if (filled($point['quote'] ?? null) && $video->url !== null)
                                <a href="{{ $video->urlForQuote($point['quote']) }}" target="_blank" rel="noopener" class="mt-0.5 block border-l-2 border-[#19140035] pl-2 text-xs text-[#706f6c] hover:underline dark:border-[#3E3E3A] dark:text-[#A1A09A]">「{{ $point['quote'] }}」</a>
                            @elseif (filled($point['quote'] ?? null))
                                <span class="mt-0.5 block border-l-2 border-[#19140035] pl-2 text-xs text-[#706f6c] dark:border-[#3E3E3A] dark:text-[#A1A09A]">「{{ $point['quote'] }}」</span>
                            @endif
                        </li>
                    @endforeach
                </ul>
                @if ($video->isWebPage())
                    <p class="text-xs text-[#706f6c] dark:text-[#A1A09A]">引用を押すと、ページのその箇所を開きます（ブラウザが対応している場合）。</p>
                @endif
            </section>
        @endif

        @if ($this->latestCompleted->source_text !== null)
            <section class="space-y-2">
                <h2 class="text-lg font-semibold">{{ $video->isFile() ? '分析に使ったデータ' : '分析に使った本文' }}</h2>
                <p class="text-xs text-[#706f6c] dark:text-[#A1A09A]">
                    @if ($this->latestCompleted->source_url !== null)
                        {{ $this->latestCompleted->source_fetched_at?->format('Y-m-d H:i') }} に
                        <a href="{{ $this->latestCompleted->source_url }}" target="_blank" rel="noopener" class="break-all text-blue-700 hover:underline dark:text-blue-400">{{ $this->latestCompleted->source_url }}</a>
                        から取得（{{ number_format(mb_strlen($this->latestCompleted->source_text)) }} 文字）
                    @elseif ($video->isWebPage())
                        {{ $this->latestCompleted->source_fetched_at?->format('Y-m-d H:i') }} の分析で、貼り付けた本文を使用（{{ number_format(mb_strlen($this->latestCompleted->source_text)) }} 文字）
                    @else
                        {{ $this->latestCompleted->source_fetched_at?->format('Y-m-d H:i') }} にファイルから読み取り（値のない行は除いています）
                    @endif
                </p>
                <details class="rounded-sm border border-[#19140035] dark:border-[#3E3E3A]">
                    <summary class="cursor-pointer px-3 py-2 text-sm">{{ $video->isFile() ? 'データを表示' : '本文を表示' }}</summary>
                    <x-source-text :text="$this->latestCompleted->source_text" :images="$video->isWebPage() ? ($video->pasted_images ?? []) : []" class="border-t border-[#19140035] px-3 py-2 dark:border-[#3E3E3A]" />
                </details>
            </section>
        @endif

        <section class="space-y-3">
            <h2 class="text-lg font-semibold">抽出された概念（候補）</h2>
            @if ($this->concepts->isEmpty())
                <p class="text-sm text-[#706f6c] dark:text-[#A1A09A]">概念は抽出されていません。</p>
            @else
                <ul class="space-y-3">
                    @foreach ($this->concepts as $edge)
                        <li wire:key="concept-{{ $edge->id }}" class="rounded-sm border border-[#19140035] p-3 text-sm dark:border-[#3E3E3A]">
                            <div class="flex flex-wrap items-center gap-2">
                                <a href="{{ route('knowledge.show', $edge->sourceNode) }}" wire:navigate class="font-medium hover:underline">{{ $edge->sourceNode->title }}</a>
                                <span class="rounded-full bg-[#f0f0ec] px-2 py-0.5 text-xs dark:bg-[#1f1f1e]">ノード：{{ KnowledgeNode::statusLabelFor($edge->sourceNode->status) }}</span>
                                <span class="rounded-full bg-[#f0f0ec] px-2 py-0.5 text-xs dark:bg-[#1f1f1e]">関係：{{ KnowledgeNode::statusLabelFor($edge->status) }}</span>
                                @if ($edge->confidence !== null)
                                    <span class="text-xs text-[#706f6c] dark:text-[#A1A09A]">確信度 {{ number_format((float) $edge->confidence * 100) }}%</span>
                                @endif
                            </div>
                            @if ($edge->sourceNode->description)
                                <p class="mt-1 text-[#706f6c] dark:text-[#A1A09A]">{{ $edge->sourceNode->description }}</p>
                            @endif
                            @foreach ($edge->sources as $source)
                                <p wire:key="source-{{ $source->id }}" class="mt-1 text-xs">
                                    出典：
                                    @if ($source->start_seconds !== null)
                                        <a href="{{ $video->urlAt($source->start_seconds) }}" target="_blank" rel="noopener" class="font-mono text-blue-700 hover:underline dark:text-blue-400">
                                            {{ Video::formatSeconds($source->start_seconds) }}〜{{ Video::formatSeconds($source->end_seconds) }}
                                        </a>
                                    @endif
                                    <span class="whitespace-pre-line">{{ $source->excerpt }}</span>
                                </p>
                            @endforeach
                        </li>
                    @endforeach
                </ul>
                <p class="text-xs text-[#706f6c] dark:text-[#A1A09A]">概念名を押すと知識画面が開き、候補の採用・修正・統合ができます。</p>
            @endif
        </section>
    @endif

    @if ($this->videoNode)
        <section class="space-y-1 rounded-sm border border-[#19140035] p-4 dark:border-[#3E3E3A]">
            <button type="button" wire:click="createProduction" class="text-sm font-semibold hover:underline">この{{ $video->isWebPage() ? 'Web ページ' : '動画' }}から制作を作る →</button>
            <p class="text-xs text-[#706f6c] dark:text-[#A1A09A]">制作の元になる設計判断がなければ、名称と説明から自動で作ります（2 回目からは同じ設計判断を使います）。</p>
            @error('production') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
        </section>
    @endif

    @if ($video->canPurge())
        <section class="space-y-3 rounded-sm border border-red-300 p-4 dark:border-red-900">
            <h2 class="text-lg font-semibold text-red-700 dark:text-red-400">{{ $video->isWebPage() ? 'Web ページ' : '動画' }}を完全に破棄</h2>
            <p class="text-sm text-[#706f6c] dark:text-[#A1A09A]">
                この{{ $video->isWebPage() ? 'Web ページ' : '動画' }}を、分析と知識ごと消します。<strong>元に戻せません</strong>（同じ URL を登録し直しても、分析・知識は戻りません）。
            </p>
            @php($preview = $this->purgePreview)
            <ul class="list-disc pl-5 text-sm">
                <li>分析 {{ $preview['analyses'] }} 版と、表紙・音声のファイル</li>
                <li>
                    この{{ $video->isWebPage() ? 'Web ページ' : '動画' }}のほかに出典のない概念 {{ $preview['concepts'] }} 個
                    @if ($preview['confirmed_concepts'] > 0)
                        <span class="text-red-700 dark:text-red-400">（うち確認済み {{ $preview['confirmed_concepts'] }} 個）</span>
                    @endif
                </li>
                <li>動画・分析のノードを含むノード {{ $preview['nodes'] }} 個、関係 {{ $preview['edges'] }} 本、出典 {{ $preview['sources'] }} 件</li>
            </ul>
            <p class="text-xs text-[#706f6c] dark:text-[#A1A09A]">他の情報源にも出典のある概念、設計判断・実装、AI 使用量の記録は残します（消した概念との関係だけ切れます）。</p>
            <button
                type="button"
                wire:click="purge"
                wire:confirm="「{{ $video->title }}」を完全に破棄しますか？分析 {{ $preview['analyses'] }} 版・概念 {{ $preview['concepts'] }} 個（確認済み {{ $preview['confirmed_concepts'] }} 個）・関係 {{ $preview['edges'] }} 本も消え、元に戻せません。"
                wire:loading.attr="disabled"
                wire:target="purge"
                @disabled($this->isAnalyzing || $video->isExtractingAudio())
                class="rounded-sm bg-red-700 px-5 py-2 text-sm text-white hover:bg-red-800 disabled:opacity-50"
            >
                <span wire:loading.remove wire:target="purge">{{ $video->isWebPage() ? 'Web ページ' : '動画' }}を完全に破棄</span>
                <span wire:loading wire:target="purge">破棄しています…</span>
            </button>
            @if ($this->isAnalyzing || $video->isExtractingAudio())
                <p class="text-xs text-[#706f6c] dark:text-[#A1A09A]">分析・音声の取り出しが終わるまで破棄できません。</p>
            @endif
            @error('purge') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
        </section>
    @endif
</div>
