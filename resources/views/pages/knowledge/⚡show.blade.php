<?php

use App\Models\KnowledgeCodeLink;
use App\Models\KnowledgeEdge;
use App\Models\KnowledgeNode;
use App\Models\KnowledgeRelationType;
use App\Models\KnowledgeRevision;
use App\Models\KnowledgeSource;
use App\Models\Video;
use App\Services\Knowledge\CodeLocator;
use App\Services\Knowledge\KnowledgeChat;
use App\Services\Knowledge\KnowledgeCurator;
use App\Services\Knowledge\KnowledgeRuleViolation;
use App\Services\Knowledge\KnowledgeStory;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('知識の詳細')] class extends Component
{
    public KnowledgeNode $node;

    /** 操作の理由（変更履歴に残す）。 */
    public string $reason = '';

    public bool $editing = false;

    public string $title = '';

    public string $description = '';

    public string $relationTypeId = '';

    public string $relationSearch = '';

    public string $relationTargetId = '';

    public string $mergeSearch = '';

    public string $mergeTargetId = '';

    public string $decisionTitle = '';

    public string $decisionDescription = '';

    public string $implementationTitle = '';

    public string $implementationDescription = '';

    public string $codePath = '';

    public string $codeSymbol = '';

    public string $codeStartLine = '';

    public string $codeEndLine = '';

    public string $codeNote = '';

    /** 修正するときの日付（出来事・設計判断・実装）。入力の形は精度による（年：2025、月：2025-10、日：2025-10-04、日時：2025-10-04T13:20）。 */
    public string $occurredKind = '';

    public string $occurredPrecision = KnowledgeNode::PRECISION_DAY;

    public string $occurredDate = '';

    public string $occurredUntil = '';

    /** 新しい出来事。 */
    public string $eventKind = KnowledgeNode::EVENT_INCIDENT;

    public string $eventTitle = '';

    public string $eventDescription = '';

    public string $eventPrecision = KnowledgeNode::PRECISION_DAY;

    public string $eventDate = '';

    public string $eventUntil = '';

    public function confirm(KnowledgeCurator $curator): void
    {
        $this->run(fn () => $curator->confirmNode($this->node, auth()->user(), $this->reasonOrNull()));
    }

    public function deprecate(KnowledgeCurator $curator): void
    {
        $this->run(fn () => $curator->deprecateNode($this->node, auth()->user(), $this->reasonOrNull()));
    }

    public function edit(): void
    {
        $this->title = $this->node->title;
        $this->description = (string) $this->node->description;
        $this->occurredKind = (string) $this->node->event_kind;
        $this->occurredPrecision = $this->node->occurred_precision ?? KnowledgeNode::PRECISION_DAY;
        $this->occurredDate = self::inputValue($this->node->occurred_at, $this->occurredPrecision);
        $this->occurredUntil = self::inputValue($this->node->occurred_until, $this->occurredPrecision);
        $this->editing = true;
    }

    public function save(KnowledgeCurator $curator): void
    {
        $this->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string|max:5000',
            ...($this->canHaveDate ? [
                'occurredPrecision' => ['required', Rule::in(array_keys(KnowledgeNode::precisionLabels()))],
                'occurredDate' => [$this->node->node_type === KnowledgeNode::TYPE_EVENT ? 'required' : 'nullable', 'string', 'max:20'],
                'occurredUntil' => 'nullable|string|max:20',
            ] : []),
            ...($this->node->node_type === KnowledgeNode::TYPE_EVENT ? ['occurredKind' => ['required', Rule::in(array_keys(KnowledgeNode::eventKindLabels()))]] : []),
        ], attributes: ['title' => '名称', 'description' => '説明', 'occurredPrecision' => '日付の精度', 'occurredDate' => '日付', 'occurredUntil' => '期間の終わり', 'occurredKind' => '出来事の種類']);

        $this->run(function () use ($curator) {
            DB::transaction(function () use ($curator) {
                $curator->updateNode($this->node, $this->title, $this->description ?: null, auth()->user(), $this->reasonOrNull());

                if ($this->canHaveDate) {
                    $curator->updateOccurrence(
                        $this->node,
                        $this->occurredKind ?: null,
                        self::parseDate($this->occurredDate, $this->occurredPrecision),
                        $this->occurredPrecision,
                        self::parseDate($this->occurredUntil, $this->occurredPrecision),
                        auth()->user(),
                        $this->reasonOrNull(),
                    );
                }
            });
            $this->editing = false;
        });
    }

    /**
     * この知識に関わる出来事（出来事なら、この出来事がきっかけで起きた出来事）を記録する。
     */
    public function createEvent(KnowledgeCurator $curator): void
    {
        $this->validate([
            'eventKind' => ['required', Rule::in(array_keys(KnowledgeNode::eventKindLabels()))],
            'eventTitle' => 'required|string|max:255',
            'eventDescription' => 'nullable|string|max:5000',
            'eventPrecision' => ['required', Rule::in(array_keys(KnowledgeNode::precisionLabels()))],
            'eventDate' => 'required|string|max:20',
            'eventUntil' => 'nullable|string|max:20',
        ], attributes: ['eventKind' => '出来事の種類', 'eventTitle' => '出来事の名称', 'eventDescription' => '出来事の説明', 'eventPrecision' => '日付の精度', 'eventDate' => '日付', 'eventUntil' => '期間の終わり']);

        $this->run(function () use ($curator) {
            $event = $curator->createEvent(
                $this->eventKind,
                $this->eventTitle,
                $this->eventDescription ?: null,
                self::parseDate($this->eventDate, $this->eventPrecision),
                $this->eventPrecision,
                self::parseDate($this->eventUntil, $this->eventPrecision),
                auth()->user(),
                $this->node,
                $this->reasonOrNull(),
            );

            $this->reset('eventKind', 'eventTitle', 'eventDescription', 'eventPrecision', 'eventDate', 'eventUntil');
            session()->flash('status', "出来事「{$event->title}」（{$event->occurredLabel()}）を記録し、「{$this->node->title}」につなぎました。");
        });
    }

    /** 精度を変えたら、入力した日付は形が合わなくなるので消す。 */
    public function updatedEventPrecision(): void
    {
        $this->reset('eventDate', 'eventUntil');
    }

    public function updatedOccurredPrecision(): void
    {
        $this->reset('occurredDate', 'occurredUntil');
    }

    /**
     * 入力欄の日付を読む。空なら null。形が合わなければ KnowledgeRuleViolation。
     */
    public static function parseDate(string $value, string $precision): ?CarbonInterface
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        $formats = match ($precision) {
            KnowledgeNode::PRECISION_YEAR => ['!Y'],
            KnowledgeNode::PRECISION_MONTH => ['!Y-m'],
            KnowledgeNode::PRECISION_DATETIME => ['!Y-m-d\TH:i', '!Y-m-d\TH:i:s', '!Y-m-d H:i'],
            default => ['!Y-m-d'],
        };

        foreach ($formats as $format) {
            try {
                $date = Carbon::createFromFormat($format, $value);
            } catch (Throwable) {
                continue;
            }

            // 2025-13 のようにあふれた値は、別の日付に読み替えられるので受け付けない。
            if ($date !== null && $date->format(ltrim($format, '!')) === $value) {
                return $date;
            }
        }

        throw new KnowledgeRuleViolation("日付「{$value}」を読めません。精度「".KnowledgeNode::precisionLabels()[$precision]."」の形で入れてください。");
    }

    /**
     * 精度に合わせた入力欄の値。
     */
    public static function inputValue(?CarbonInterface $at, string $precision): string
    {
        return $at?->format(match ($precision) {
            KnowledgeNode::PRECISION_YEAR => 'Y',
            KnowledgeNode::PRECISION_MONTH => 'Y-m',
            KnowledgeNode::PRECISION_DATETIME => 'Y-m-d\TH:i',
            default => 'Y-m-d',
        }) ?? '';
    }

    public function confirmEdge(KnowledgeEdge $edge, KnowledgeCurator $curator): void
    {
        $this->ensureConnected($edge);
        $this->run(fn () => $curator->confirmEdge($edge, auth()->user(), $this->reasonOrNull()));
    }

    public function deprecateEdge(KnowledgeEdge $edge, KnowledgeCurator $curator): void
    {
        $this->ensureConnected($edge);
        $this->run(fn () => $curator->deprecateEdge($edge, auth()->user(), $this->reasonOrNull()));
    }

    public function addRelation(KnowledgeCurator $curator): void
    {
        $this->validate([
            'relationTypeId' => 'required|exists:knowledge_relation_types,id',
            'relationTargetId' => 'required|exists:knowledge_nodes,id',
        ], attributes: ['relationTypeId' => '関係の種類', 'relationTargetId' => '接続先']);

        $this->run(function () use ($curator) {
            $curator->addEdge(
                $this->node,
                KnowledgeRelationType::findOrFail($this->relationTypeId),
                KnowledgeNode::findOrFail($this->relationTargetId),
                auth()->user(),
                $this->reasonOrNull(),
            );
            $this->reset('relationTypeId', 'relationSearch', 'relationTargetId');
        });
    }

    public function merge(KnowledgeCurator $curator): void
    {
        $this->validate(['mergeTargetId' => 'required|exists:knowledge_nodes,id'], attributes: ['mergeTargetId' => '統合先']);

        $this->run(function () use ($curator) {
            $into = KnowledgeNode::findOrFail($this->mergeTargetId);
            $curator->mergeNode($this->node, $into, auth()->user(), $this->reasonOrNull());

            session()->flash('status', "「{$this->node->title}」を統合しました。");
            $this->redirectRoute('knowledge.show', $into, navigate: true);
        });
    }

    public function createDecision(KnowledgeCurator $curator): void
    {
        $this->validate([
            'decisionTitle' => 'required|string|max:255',
            'decisionDescription' => 'nullable|string|max:5000',
        ], attributes: ['decisionTitle' => '設計判断の名称', 'decisionDescription' => '設計判断の説明']);

        $this->run(function () use ($curator) {
            $decision = $curator->createDecisionFromConcept($this->node, $this->decisionTitle, $this->decisionDescription ?: null, auth()->user(), $this->reasonOrNull());

            session()->flash('status', "設計判断「{$decision->title}」を作り、「{$this->node->title}」につなぎました。");
            $this->redirectRoute('knowledge.show', $decision, navigate: true);
        });
    }

    /**
     * 動画から制作を作る。設計判断（動画 → 根拠となる → 設計判断）がなければ自動で作り、制作を作る画面へ進む。
     */
    public function createProductionFromVideo(KnowledgeCurator $curator): void
    {
        $this->run(function () use ($curator) {
            $decision = $curator->decisionForVideo($this->node, auth()->user(), $this->reasonOrNull());

            $this->redirectRoute('productions.create', ['decision' => $decision->id], navigate: true);
        });
    }

    public function createImplementation(KnowledgeCurator $curator): void
    {
        $this->validate([
            'implementationTitle' => 'required|string|max:255',
            'implementationDescription' => 'nullable|string|max:5000',
        ], attributes: ['implementationTitle' => '実装の名称', 'implementationDescription' => '実装の説明']);

        $this->run(function () use ($curator) {
            $implementation = $curator->createImplementationFromDecision($this->node, $this->implementationTitle, $this->implementationDescription ?: null, auth()->user(), $this->reasonOrNull());

            session()->flash('status', "実装「{$implementation->title}」を作り、「{$this->node->title}」につなぎました。続けてコードの場所をつないでください。");
            $this->redirectRoute('knowledge.show', $implementation, navigate: true);
        });
    }

    public function chooseCodePath(string $path): void
    {
        $this->codePath = $path;
        $this->codeSymbol = '';
        unset($this->pathCandidates, $this->symbolCandidates);
    }

    public function addCodeLink(KnowledgeCurator $curator, CodeLocator $locator): void
    {
        $this->validate([
            'codePath' => 'required|string|max:255',
            'codeSymbol' => 'nullable|string|max:255',
            'codeStartLine' => 'nullable|integer|min:1',
            'codeEndLine' => 'nullable|integer|min:1',
            'codeNote' => 'nullable|string|max:2000',
        ], attributes: ['codePath' => 'ファイル', 'codeSymbol' => 'クラス・メソッド', 'codeStartLine' => '開始行', 'codeEndLine' => '終了行', 'codeNote' => '補足']);

        $this->run(function () use ($curator, $locator) {
            $location = $locator->locate(
                $this->codePath,
                $this->codeSymbol,
                $this->codeStartLine === '' ? null : (int) $this->codeStartLine,
                $this->codeEndLine === '' ? null : (int) $this->codeEndLine,
            );
            $curator->addCodeLink($this->node, $location, auth()->user(), trim($this->codeNote) ?: null, $this->reasonOrNull());
            $this->reset('codePath', 'codeSymbol', 'codeStartLine', 'codeEndLine', 'codeNote');
        });
    }

    public function confirmCodeLink(KnowledgeCodeLink $link, KnowledgeCurator $curator): void
    {
        $this->ensureOwnCodeLink($link);
        $this->run(fn () => $curator->confirmCodeLink($link, auth()->user(), $this->reasonOrNull()));
    }

    public function deprecateCodeLink(KnowledgeCodeLink $link, KnowledgeCurator $curator): void
    {
        $this->ensureOwnCodeLink($link);
        $this->run(fn () => $curator->deprecateCodeLink($link, auth()->user(), $this->reasonOrNull()));
    }

    /**
     * 実装ノードにつながっているコードの場所（廃止済みを含む）。
     *
     * @return Collection<int, KnowledgeCodeLink>
     */
    #[Computed]
    public function codeLinks(): Collection
    {
        return $this->node->codeLinks()
            ->orderByRaw("case status when 'candidate' then 0 when 'confirmed' then 1 else 2 end")
            ->orderBy('path')
            ->orderBy('start_line')
            ->get();
    }

    /**
     * 概念・設計判断を実装している実装ノードと、そのコードの場所。
     * 概念の場合は、その概念を着想元とする設計判断の実装も含める（概念 → 設計判断 → 実装 → コード）。
     *
     * @return Collection<int, KnowledgeNode>
     */
    #[Computed]
    public function implementations(): Collection
    {
        if (! in_array($this->node->node_type, [KnowledgeNode::TYPE_CONCEPT, KnowledgeNode::TYPE_DECISION], true)) {
            return new Collection;
        }

        $activeEdges = fn (string $key) => KnowledgeEdge::query()
            ->where('status', '!=', KnowledgeNode::STATUS_DEPRECATED)
            ->whereRelation('relationType', 'key', $key);

        $targets = [$this->node->id];

        if ($this->node->node_type === KnowledgeNode::TYPE_CONCEPT) {
            $targets = [...$targets, ...$activeEdges(KnowledgeRelationType::KEY_INSPIRED_BY)->where('target_node_id', $this->node->id)->pluck('source_node_id')];
        }

        return KnowledgeNode::query()
            ->whereIn('id', $activeEdges(KnowledgeRelationType::KEY_IMPLEMENTS)->whereIn('target_node_id', $targets)->select('source_node_id'))
            ->where('node_type', KnowledgeNode::TYPE_IMPLEMENTATION)
            ->where('status', '!=', KnowledgeNode::STATUS_DEPRECATED)
            ->with(['codeLinks' => fn ($query) => $query->where('status', '!=', KnowledgeNode::STATUS_DEPRECATED)->orderBy('path')->orderBy('start_line')])
            ->orderBy('title')
            ->get();
    }

    #[Computed]
    public function githubRepository(): ?string
    {
        return app(CodeLocator::class)->githubRepositoryUrl();
    }

    /**
     * 入力中のパスに合うファイルの候補。実在するファイルを入力し終えたら出さない。
     *
     * @return list<string>
     */
    #[Computed]
    public function pathCandidates(): array
    {
        $locator = app(CodeLocator::class);

        return $locator->normalize($this->codePath) !== null ? [] : $locator->suggestPaths($this->codePath);
    }

    /**
     * 選んだファイルにあるクラス・メソッド・関数。
     *
     * @return list<array{symbol: string, line: int}>
     */
    #[Computed]
    public function symbolCandidates(): array
    {
        return app(CodeLocator::class)->symbolsIn($this->codePath);
    }

    /**
     * 年表：このノードに関わる出来事を、きっかけ・結果の関係でたどって日付の順に並べたもの（public_docs/context_tables.md）。
     *
     * @return array{nodes: \Illuminate\Support\Collection<int, KnowledgeNode>, edges: \Illuminate\Support\Collection<int, KnowledgeEdge>, involves: \Illuminate\Support\Collection<int, \Illuminate\Support\Collection<int, KnowledgeNode>>}
     */
    #[Computed]
    public function story(): array
    {
        return app(KnowledgeStory::class)->around(auth()->user(), collect([$this->node]), KnowledgeChat::STATUS_ANY);
    }

    /** 日付を持てるノードか（出来事・設計判断・実装）。 */
    #[Computed]
    public function canHaveDate(): bool
    {
        return in_array($this->node->node_type, [KnowledgeNode::TYPE_EVENT, KnowledgeNode::TYPE_DECISION, KnowledgeNode::TYPE_IMPLEMENTATION], true);
    }

    /** 出来事を記録できるか（概念・設計判断・実装・出来事から）。 */
    #[Computed]
    public function canCreateEvent(): bool
    {
        return in_array($this->node->node_type, [KnowledgeNode::TYPE_CONCEPT, KnowledgeNode::TYPE_DECISION, KnowledgeNode::TYPE_IMPLEMENTATION, KnowledgeNode::TYPE_EVENT], true)
            && $this->node->status !== KnowledgeNode::STATUS_DEPRECATED;
    }

    #[Computed]
    public function canCreateImplementation(): bool
    {
        return $this->node->node_type === KnowledgeNode::TYPE_DECISION
            && $this->node->status !== KnowledgeNode::STATUS_DEPRECATED;
    }

    #[Computed]
    public function canLinkCode(): bool
    {
        return $this->node->node_type === KnowledgeNode::TYPE_IMPLEMENTATION
            && $this->node->status !== KnowledgeNode::STATUS_DEPRECATED;
    }

    /**
     * 根拠：このノード自身の出典と、このノードから出る関係の出典。
     *
     * @return Collection<int, KnowledgeSource>
     */
    #[Computed]
    public function sources(): Collection
    {
        $edgeIds = $this->node->outgoingEdges()->pluck('id');

        return KnowledgeSource::query()
            ->where(fn ($query) => $query
                ->where(fn ($q) => $q->where('sourceable_type', $this->node->getMorphClass())->where('sourceable_id', $this->node->id))
                ->orWhere(fn ($q) => $q->where('sourceable_type', (new KnowledgeEdge)->getMorphClass())->whereIn('sourceable_id', $edgeIds)))
            ->with(['video', 'videoAnalysis', 'conversationMessage.conversation'])
            ->latest('id')
            ->get();
    }

    /**
     * 関係：このノードから出る関係と、このノードへ入る関係。
     *
     * @return Collection<int, KnowledgeEdge>
     */
    #[Computed]
    public function edges(): Collection
    {
        return KnowledgeEdge::query()
            ->where('source_node_id', $this->node->id)
            ->orWhere('target_node_id', $this->node->id)
            ->with(['sourceNode', 'targetNode', 'relationType'])
            ->orderByRaw("case status when 'candidate' then 0 when 'confirmed' then 1 else 2 end")
            ->orderByDesc('confidence')
            ->get();
    }

    /**
     * @return Collection<int, KnowledgeRelationType>
     */
    #[Computed]
    public function relationTypes(): Collection
    {
        return KnowledgeRelationType::query()->orderBy('id')->get()
            ->filter(fn (KnowledgeRelationType $type) => in_array($this->node->node_type, $type->allowed_source_types ?? [$this->node->node_type], true))
            ->values();
    }

    /**
     * @return Collection<int, KnowledgeNode>
     */
    #[Computed]
    public function relationCandidates(): Collection
    {
        return $this->searchNodes($this->relationSearch);
    }

    /**
     * @return Collection<int, KnowledgeNode>
     */
    #[Computed]
    public function mergeCandidates(): Collection
    {
        return $this->searchNodes($this->mergeSearch, sameType: true);
    }

    /**
     * @return Collection<int, KnowledgeRevision>
     */
    #[Computed]
    public function revisions(): Collection
    {
        return $this->node->revisions()->with('changedBy')->latest('id')->limit(20)->get();
    }

    #[Computed]
    public function canMerge(): bool
    {
        return in_array($this->node->node_type, [KnowledgeNode::TYPE_CONCEPT, KnowledgeNode::TYPE_DECISION, KnowledgeNode::TYPE_IMPLEMENTATION], true)
            && $this->node->status !== KnowledgeNode::STATUS_DEPRECATED;
    }

    #[Computed]
    public function canCreateDecision(): bool
    {
        return $this->node->node_type === KnowledgeNode::TYPE_CONCEPT
            && $this->node->status !== KnowledgeNode::STATUS_DEPRECATED;
    }

    /**
     * @return Collection<int, KnowledgeNode>
     */
    private function searchNodes(string $search, bool $sameType = false): Collection
    {
        if (mb_strlen(trim($search)) < 1) {
            return new Collection;
        }

        return KnowledgeNode::query()
            ->whereKeyNot($this->node->id)
            ->where('status', '!=', KnowledgeNode::STATUS_DEPRECATED)
            ->when($sameType, fn ($query) => $query->where('node_type', $this->node->node_type))
            ->whereLike('title', '%'.trim($search).'%')
            ->orderBy('title')
            ->limit(8)
            ->get();
    }

    private function ensureConnected(KnowledgeEdge $edge): void
    {
        abort_unless(in_array($this->node->id, [$edge->source_node_id, $edge->target_node_id], true), 404);
    }

    private function ensureOwnCodeLink(KnowledgeCodeLink $link): void
    {
        abort_unless($link->knowledge_node_id === $this->node->id, 404);
    }

    private function reasonOrNull(): ?string
    {
        return trim($this->reason) === '' ? null : trim($this->reason);
    }

    private function run(callable $action): void
    {
        try {
            $action();
            $this->reason = '';
        } catch (KnowledgeRuleViolation $e) {
            $this->addError('action', $e->getMessage());
        }

        $this->node->refresh();
        unset($this->sources, $this->edges, $this->revisions, $this->canMerge, $this->canCreateDecision, $this->canCreateImplementation, $this->canLinkCode, $this->codeLinks, $this->implementations, $this->story, $this->canCreateEvent);
    }
};
?>

@php
    $muted = 'text-[#706f6c] dark:text-[#A1A09A]';
    $card = 'rounded-sm border border-[#19140035] p-4 dark:border-[#3E3E3A]';
    $input = 'w-full rounded-sm border border-[#19140035] bg-white px-3 py-1.5 text-sm dark:border-[#3E3E3A] dark:bg-[#161615]';
    $button = 'rounded-sm border border-[#19140035] px-3 py-1 text-sm hover:bg-[#f0f0ec] disabled:opacity-50 dark:border-[#3E3E3A] dark:hover:bg-[#1f1f1e]';
    // 日付の入力欄の種類（精度による）。
    $dateInputType = fn (string $precision) => match ($precision) {
        KnowledgeNode::PRECISION_YEAR => 'number',
        KnowledgeNode::PRECISION_MONTH => 'month',
        KnowledgeNode::PRECISION_DATETIME => 'datetime-local',
        default => 'date',
    };
@endphp

<div class="space-y-6">
    <div class="flex items-center justify-between">
        <a href="{{ route('knowledge.index') }}" wire:navigate class="text-sm {{ $muted }} hover:underline">← 知識一覧</a>
        @unless ($node->isPersonal())
            {{-- graph.html は共有の知識だけなので、個人のノードには出さない。 --}}
            <span class="flex gap-4">
                <a href="{{ route('knowledge.graph', ['node' => $node->id]) }}" target="_blank" rel="noopener" class="text-sm {{ $muted }} hover:underline">関係のグラフを開く ↗</a>
                <a href="{{ route('knowledge.graph', ['node' => $node->id, 'mode' => 'ai']) }}" target="_blank" rel="noopener" class="text-sm {{ $muted }} hover:underline" title="知識への質問でこのノードを入口にしたとき、AI に渡す関係と同じ範囲（確認済み）">AI と同じ範囲 ↗</a>
            </span>
        @endunless
    </div>

    @if (session('status'))
        <p class="rounded-sm bg-green-50 px-4 py-2 text-sm text-green-800 dark:bg-green-950 dark:text-green-200">{{ session('status') }}</p>
    @endif
    @error('action')
        <p class="rounded-sm bg-red-50 px-4 py-2 text-sm text-red-700 dark:bg-red-950 dark:text-red-200">{{ $message }}</p>
    @enderror

    <div class="grid gap-6 lg:grid-cols-[1fr_1.4fr_1fr]">
        {{-- 左側：根拠 --}}
        <section class="space-y-3 lg:order-1">
            <h2 class="font-semibold">根拠</h2>
            @forelse ($this->sources as $source)
                <div wire:key="source-{{ $source->id }}" class="{{ $card }} space-y-1 text-sm">
                    @if ($source->video?->trashed())
                        <p class="line-clamp-2 font-medium">{{ $source->video->title }} <span class="text-xs {{ $muted }}">（削除済み）</span></p>
                    @elseif ($source->video)
                        <a href="{{ route('videos.show', $source->video) }}" wire:navigate class="line-clamp-2 font-medium hover:underline">{{ $source->video->title }}</a>
                    @endif
                    @if ($source->videoAnalysis)
                        <p class="text-xs {{ $muted }}">分析 第{{ $source->videoAnalysis->version }}版</p>
                    @endif
                    @if ($source->start_seconds !== null && $source->video)
                        <a href="{{ $source->video->urlAt($source->start_seconds) }}" target="_blank" rel="noopener" class="font-mono text-xs text-blue-700 hover:underline dark:text-blue-400">
                            {{ Video::formatSeconds($source->start_seconds) }}〜{{ Video::formatSeconds($source->end_seconds) }}
                        </a>
                    @endif
                    @if ($source->conversationMessage)
                        <p class="text-xs {{ $muted }}">会話「{{ $source->conversationMessage->conversation?->title }}」より</p>
                    @endif
                    @if ($source->excerpt)
                        <p class="whitespace-pre-line text-xs">{{ $source->excerpt }}</p>
                    @endif
                </div>
            @empty
                <p class="text-sm {{ $muted }}">根拠はまだ記録されていません。</p>
            @endforelse
        </section>

        {{-- 中央：選んだノード --}}
        <section class="space-y-4 lg:order-2">
            <div class="{{ $card }} space-y-3">
                <div class="flex flex-wrap items-center gap-2 text-xs">
                    <span class="{{ $muted }}">{{ $node->typeLabel() }}</span>
                    @if ($node->event_kind)
                        <span class="rounded-full bg-sky-100 px-2 py-0.5 text-sky-900 dark:bg-sky-950 dark:text-sky-200">{{ KnowledgeNode::eventKindLabelFor($node->event_kind) }}</span>
                    @endif
                    @if ($node->occurredLabel())
                        <span class="font-mono" title="出来事が起きた日付（精度：{{ KnowledgeNode::precisionLabels()[$node->occurred_precision] ?? $node->occurred_precision }}）">{{ $node->occurredLabel() }}</span>
                    @endif
                    <x-knowledge.status-badge :status="$node->status" />
                    @if ($node->isPersonal())
                        <span class="rounded-full bg-amber-100 px-2 py-0.5 text-amber-900 dark:bg-amber-950 dark:text-amber-200" title="個人の情報源から作った知識です。あなただけが見られます">本人だけ</span>
                    @endif
                    <span class="{{ $muted }}">提案：{{ KnowledgeNode::proposedByLabelFor($node->proposed_by) }}</span>
                </div>

                @if ($editing)
                    <form wire:submit="save" class="space-y-2">
                        <input type="text" wire:model="title" aria-label="名称" class="{{ $input }}">
                        @error('title') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                        <textarea wire:model="description" rows="4" aria-label="説明" class="{{ $input }}"></textarea>
                        @error('description') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                        @if ($this->canHaveDate)
                            <div class="space-y-2 text-sm">
                                @if ($node->node_type === KnowledgeNode::TYPE_EVENT)
                                    <select wire:model="occurredKind" aria-label="出来事の種類" class="{{ $input }}">
                                        @foreach (KnowledgeNode::eventKindLabels() as $kind => $label)
                                            <option value="{{ $kind }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                    @error('occurredKind') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                                @endif
                                <div class="flex flex-wrap items-center gap-2">
                                    <select wire:model.live="occurredPrecision" aria-label="日付の精度" class="rounded-sm border border-[#19140035] bg-white px-2 py-1.5 text-sm dark:border-[#3E3E3A] dark:bg-[#161615]">
                                        @foreach (KnowledgeNode::precisionLabels() as $precision => $label)
                                            <option value="{{ $precision }}">精度：{{ $label }}</option>
                                        @endforeach
                                    </select>
                                    <input type="{{ $dateInputType($occurredPrecision) }}" @if ($occurredPrecision === KnowledgeNode::PRECISION_YEAR) min="1900" max="2100" placeholder="年" @endif wire:model="occurredDate" aria-label="日付" class="rounded-sm border border-[#19140035] bg-white px-2 py-1 text-sm dark:border-[#3E3E3A] dark:bg-[#161615]">
                                    〜
                                    <input type="{{ $dateInputType($occurredPrecision) }}" @if ($occurredPrecision === KnowledgeNode::PRECISION_YEAR) min="1900" max="2100" placeholder="年" @endif wire:model="occurredUntil" aria-label="期間の終わり" class="rounded-sm border border-[#19140035] bg-white px-2 py-1 text-sm dark:border-[#3E3E3A] dark:bg-[#161615]">
                                </div>
                                <p class="text-xs {{ $muted }}">{{ $node->node_type === KnowledgeNode::TYPE_EVENT ? '日付は必須。' : '日付は任意（いつ決めたか・作ったか）。空にすると日付を外します。' }}期間の終わりは、続いた出来事だけ入れます。</p>
                                @error('occurredPrecision') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                                @error('occurredDate') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                                @error('occurredUntil') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                        @endif
                        <div class="flex gap-2">
                            <button type="submit" class="{{ $button }}">保存</button>
                            <button type="button" wire:click="$set('editing', false)" class="{{ $button }}">やめる</button>
                        </div>
                    </form>
                @else
                    <h1 class="text-xl font-semibold">{{ $node->title }}</h1>
                    @if ($node->description)
                        <p class="text-sm leading-relaxed">{{ $node->description }}</p>
                    @endif
                @endif

                @if ($node->mergedInto)
                    <p class="text-sm">統合先：<a href="{{ route('knowledge.show', $node->mergedInto) }}" wire:navigate class="underline">{{ $node->mergedInto->title }}</a></p>
                @endif
                @if ($node->video && ! $node->video->trashed())
                    <p class="text-sm"><a href="{{ route('videos.show', $node->video) }}" wire:navigate class="underline">動画の詳細を開く</a></p>
                @endif

                <div class="space-y-2 border-t border-[#19140015] pt-3 dark:border-[#3E3E3A]">
                    <input type="text" wire:model="reason" placeholder="理由（任意・変更履歴に残ります）" aria-label="理由" class="{{ $input }}">
                    <div class="flex flex-wrap gap-2">
                        @if ($node->status !== KnowledgeNode::STATUS_CONFIRMED && $node->status !== KnowledgeNode::STATUS_DEPRECATED)
                            <button type="button" wire:click="confirm" class="rounded-sm border border-green-700 px-3 py-1 text-sm text-green-800 hover:bg-green-50 dark:text-green-300 dark:hover:bg-green-950">採用</button>
                        @endif
                        @if ($node->status !== KnowledgeNode::STATUS_DEPRECATED)
                            <button type="button" wire:click="edit" class="{{ $button }}">修正</button>
                            <button type="button" wire:click="deprecate" wire:confirm="このノードを廃止しますか？" class="{{ $button }}">廃止</button>
                        @endif
                    </div>
                </div>
            </div>

            @if ($this->story['nodes']->isNotEmpty())
                {{-- 年表：関わる出来事を、きっかけ・結果の関係でたどって日付の順に（KnowledgeStory）。 --}}
                <section class="{{ $card }} space-y-2">
                    <h2 class="text-sm font-semibold">年表 <span class="text-xs font-normal {{ $muted }}">{{ $this->story['nodes']->count() }} 件・日付の順</span></h2>
                    <ol class="space-y-2 border-l-2 border-sky-600 pl-3 text-sm">
                        @foreach ($this->story['nodes'] as $storyNode)
                            <li wire:key="story-{{ $storyNode->id }}" class="space-y-0.5">
                                <p>
                                    <span class="font-mono text-xs {{ $muted }}">{{ $storyNode->occurredLabel() ?? '日付なし' }}</span>
                                    <span class="text-xs {{ $muted }}">[{{ $storyNode->node_type === KnowledgeNode::TYPE_EVENT ? KnowledgeNode::eventKindLabelFor($storyNode->event_kind) : KnowledgeNode::typeLabelFor($storyNode->node_type) }}]</span>
                                    @if ($storyNode->is($node))
                                        <span class="font-semibold">{{ $storyNode->title }}</span>
                                    @else
                                        <a href="{{ route('knowledge.show', $storyNode) }}" wire:navigate class="font-medium hover:underline">{{ $storyNode->title }}</a>
                                    @endif
                                    @if ($storyNode->status !== KnowledgeNode::STATUS_CONFIRMED)
                                        <x-knowledge.status-badge :status="$storyNode->status" />
                                    @endif
                                </p>
                                @foreach ($this->story['edges']->where('source_node_id', $storyNode->id) as $storyEdge)
                                    @php($storyTarget = $this->story['nodes']->firstWhere('id', $storyEdge->target_node_id))
                                    @if ($storyTarget)
                                        <p wire:key="story-edge-{{ $storyEdge->id }}" class="text-xs {{ $muted }}">└ {{ $storyEdge->relationType->label }} → {{ $storyTarget->title }}</p>
                                    @endif
                                @endforeach
                                @if ($this->story['involves']->has($storyNode->id))
                                    <p class="text-xs {{ $muted }}">関わる：{{ $this->story['involves'][$storyNode->id]->pluck('title')->implode('、') }}</p>
                                @endif
                            </li>
                        @endforeach
                    </ol>
                </section>
            @endif

            @if ($this->canCreateEvent)
                <details wire:ignore.self class="{{ $card }}">
                    <summary class="cursor-pointer text-sm font-semibold">{{ $node->node_type === KnowledgeNode::TYPE_EVENT ? 'この出来事がきっかけで起きた出来事を記録' : 'この知識に関わる出来事を記録' }}</summary>
                    <form wire:submit="createEvent" class="mt-3 space-y-2 text-sm">
                        <p class="{{ $muted }}">
                            @if ($node->node_type === KnowledgeNode::TYPE_EVENT)
                                「{{ $node->title }}」→「きっかけになった」→ 新しい出来事 の関係で登録します。日付はこの出来事より後にします。
                            @else
                                新しい出来事 →「関わる」→「{{ $node->title }}」の関係で登録します。
                            @endif
                        </p>
                        <select wire:model="eventKind" aria-label="出来事の種類" class="{{ $input }}">
                            @foreach (KnowledgeNode::eventKindLabels() as $kind => $label)
                                <option value="{{ $kind }}">{{ $label }}</option>
                            @endforeach
                        </select>
                        @error('eventKind') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                        <input type="text" wire:model="eventTitle" placeholder="出来事の名称（例：知識グラフで関係が多すぎて読めない）" aria-label="出来事の名称" class="{{ $input }}">
                        @error('eventTitle') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                        <textarea wire:model="eventDescription" rows="3" placeholder="説明（任意）：何が起き、なぜそうしたか" aria-label="出来事の説明" class="{{ $input }}"></textarea>
                        @error('eventDescription') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                        <div class="flex flex-wrap items-center gap-2">
                            <select wire:model.live="eventPrecision" aria-label="日付の精度" class="rounded-sm border border-[#19140035] bg-white px-2 py-1.5 text-sm dark:border-[#3E3E3A] dark:bg-[#161615]">
                                @foreach (KnowledgeNode::precisionLabels() as $precision => $label)
                                    <option value="{{ $precision }}">精度：{{ $label }}</option>
                                @endforeach
                            </select>
                            <input type="{{ $dateInputType($eventPrecision) }}" @if ($eventPrecision === KnowledgeNode::PRECISION_YEAR) min="1900" max="2100" placeholder="年" @endif wire:model="eventDate" aria-label="日付" class="rounded-sm border border-[#19140035] bg-white px-2 py-1 text-sm dark:border-[#3E3E3A] dark:bg-[#161615]">
                            〜
                            <input type="{{ $dateInputType($eventPrecision) }}" @if ($eventPrecision === KnowledgeNode::PRECISION_YEAR) min="1900" max="2100" placeholder="年" @endif wire:model="eventUntil" aria-label="期間の終わり" class="rounded-sm border border-[#19140035] bg-white px-2 py-1 text-sm dark:border-[#3E3E3A] dark:bg-[#161615]">
                        </div>
                        <p class="text-xs {{ $muted }}">日付は出来事が起きた日（記録する日ではありません）。はっきりしなければ精度を「月」「年」に。期間の終わりは、続いた出来事だけ入れます。</p>
                        @error('eventPrecision') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                        @error('eventDate') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                        @error('eventUntil') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                        <button type="submit" class="{{ $button }}">記録</button>
                    </form>
                </details>
            @endif

            @if ($node->status !== KnowledgeNode::STATUS_DEPRECATED)
                <details wire:ignore.self class="{{ $card }}">
                    <summary class="cursor-pointer text-sm font-semibold">関係を追加</summary>
                    <form wire:submit="addRelation" class="mt-3 space-y-2 text-sm">
                        <p class="{{ $muted }}">「{{ $node->title }}」→ 関係 → 接続先</p>
                        <select wire:model="relationTypeId" aria-label="関係の種類" class="{{ $input }}">
                            <option value="">関係の種類を選ぶ</option>
                            @foreach ($this->relationTypes as $type)
                                <option wire:key="type-{{ $type->id }}" value="{{ $type->id }}">{{ $type->label }}</option>
                            @endforeach
                        </select>
                        @error('relationTypeId') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                        <input type="search" wire:model.live.debounce.300ms="relationSearch" placeholder="接続先のノードを名称で検索" aria-label="接続先を検索" class="{{ $input }}">
                        @foreach ($this->relationCandidates as $candidate)
                            <label wire:key="relation-candidate-{{ $candidate->id }}" class="flex items-center gap-2">
                                <input type="radio" wire:model="relationTargetId" value="{{ $candidate->id }}">
                                <span class="text-xs {{ $muted }}">{{ KnowledgeNode::typeLabelFor($candidate->node_type) }}</span>
                                {{ $candidate->title }}
                            </label>
                        @endforeach
                        @error('relationTargetId') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                        <button type="submit" class="{{ $button }}">追加</button>
                    </form>
                </details>
            @endif

            @if ($node->node_type === KnowledgeNode::TYPE_DECISION && $node->status !== KnowledgeNode::STATUS_DEPRECATED)
                <a href="{{ route('productions.create', ['decision' => $node->id]) }}" wire:navigate class="{{ $card }} block text-sm font-semibold hover:underline">この設計判断から制作を作る →</a>
            @endif

            @if ($node->node_type === KnowledgeNode::TYPE_VIDEO && $node->owner_id === null && $node->status !== KnowledgeNode::STATUS_DEPRECATED)
                <div class="{{ $card }} space-y-1">
                    <button type="button" wire:click="createProductionFromVideo" class="text-sm font-semibold hover:underline">この動画から制作を作る →</button>
                    <p class="text-xs {{ $muted }}">制作の元になる設計判断がなければ、動画の名称と説明から自動で作ります（2 回目からは同じ設計判断を使います）。</p>
                </div>
            @endif

            @if ($this->canCreateImplementation)
                <details wire:ignore.self class="{{ $card }}">
                    <summary class="cursor-pointer text-sm font-semibold">この設計判断の実装を作る</summary>
                    <form wire:submit="createImplementation" class="mt-3 space-y-2 text-sm">
                        <p class="{{ $muted }}">新しい実装 →「実装する」→「{{ $node->title }}」の関係で登録します。作ったあと、実装の画面でコードの場所をつなぎます。</p>
                        <input type="text" wire:model="implementationTitle" placeholder="実装の名称（例：Runway の失敗防止：入力画像の検査）" aria-label="実装の名称" class="{{ $input }}">
                        @error('implementationTitle') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                        <textarea wire:model="implementationDescription" rows="3" placeholder="説明（任意）：どの機能で、どう実現したか" aria-label="実装の説明" class="{{ $input }}"></textarea>
                        @error('implementationDescription') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                        <button type="submit" class="{{ $button }}">作成</button>
                    </form>
                </details>
            @endif

            @if ($this->canLinkCode)
                <details wire:ignore.self class="{{ $card }}" @if ($this->codeLinks->isEmpty()) open @endif>
                    <summary class="cursor-pointer text-sm font-semibold">コードの場所をつなぐ</summary>
                    <form wire:submit="addCodeLink" class="mt-3 space-y-2 text-sm">
                        <input type="search" wire:model.live.debounce.300ms="codePath" placeholder="ファイルをパスの一部で検索（例：Runway）" aria-label="ファイル" class="{{ $input }} font-mono">
                        @error('codePath') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                        @foreach ($this->pathCandidates as $candidate)
                            <button type="button" wire:key="path-{{ $candidate }}" wire:click="chooseCodePath(@js($candidate))" class="block w-full break-all text-left font-mono text-xs hover:underline">{{ $candidate }}</button>
                        @endforeach

                        <input type="text" wire:model="codeSymbol" list="code-symbols" placeholder="クラス・メソッド（任意。空ならファイル全体）" aria-label="クラス・メソッド" class="{{ $input }} font-mono">
                        <datalist id="code-symbols">
                            @foreach ($this->symbolCandidates as $candidate)
                                <option wire:key="symbol-{{ $candidate['symbol'] }}-{{ $candidate['line'] }}" value="{{ $candidate['symbol'] }}">L{{ $candidate['line'] }}</option>
                            @endforeach
                        </datalist>
                        @error('codeSymbol') <p class="text-xs text-red-600">{{ $message }}</p> @enderror

                        <div class="flex gap-2">
                            <input type="number" min="1" wire:model="codeStartLine" placeholder="開始行（任意）" aria-label="開始行" class="{{ $input }}">
                            <input type="number" min="1" wire:model="codeEndLine" placeholder="終了行（任意）" aria-label="終了行" class="{{ $input }}">
                        </div>
                        @error('codeStartLine') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                        @error('codeEndLine') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                        <p class="text-xs {{ $muted }}">開始行を空にしてクラス・メソッドを選ぶと、その行を自動で入れます。登録したときのコミットも記録します。</p>

                        <textarea wire:model="codeNote" rows="2" placeholder="補足（任意）：このコードのどこが設計判断に当たるか" aria-label="補足" class="{{ $input }}"></textarea>
                        @error('codeNote') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                        <button type="submit" class="{{ $button }}">つなぐ</button>
                    </form>
                </details>
            @endif

            @if ($this->canCreateDecision)
                <details wire:ignore.self class="{{ $card }}">
                    <summary class="cursor-pointer text-sm font-semibold">この概念から設計判断を作る</summary>
                    <form wire:submit="createDecision" class="mt-3 space-y-2 text-sm">
                        <p class="{{ $muted }}">新しい設計判断 →「着想元とする」→「{{ $node->title }}」の関係で登録します。</p>
                        <input type="text" wire:model="decisionTitle" placeholder="設計判断の名称（例：生成前に入力画像を検査する）" aria-label="設計判断の名称" class="{{ $input }}">
                        @error('decisionTitle') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                        <textarea wire:model="decisionDescription" rows="3" placeholder="説明（任意）：何を、なぜそう決めたか" aria-label="設計判断の説明" class="{{ $input }}"></textarea>
                        @error('decisionDescription') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                        <button type="submit" class="{{ $button }}">作成</button>
                    </form>
                </details>
            @endif

            @if ($this->canMerge)
                <details wire:ignore.self class="{{ $card }}">
                    <summary class="cursor-pointer text-sm font-semibold">別のノードに統合</summary>
                    <form wire:submit="merge" class="mt-3 space-y-2 text-sm">
                        <p class="{{ $muted }}">このノードの関係と根拠を統合先に移し、このノードは廃止します。</p>
                        <input type="search" wire:model.live.debounce.300ms="mergeSearch" placeholder="統合先を名称で検索（同じ種類のみ）" aria-label="統合先を検索" class="{{ $input }}">
                        @foreach ($this->mergeCandidates as $candidate)
                            <label wire:key="merge-candidate-{{ $candidate->id }}" class="flex items-center gap-2">
                                <input type="radio" wire:model="mergeTargetId" value="{{ $candidate->id }}">
                                {{ $candidate->title }}
                                <x-knowledge.status-badge :status="$candidate->status" />
                            </label>
                        @endforeach
                        @error('mergeTargetId') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                        <button type="submit" wire:confirm="統合すると元に戻せません。統合しますか？" class="{{ $button }}">統合</button>
                    </form>
                </details>
            @endif

            <section class="{{ $card }} space-y-2">
                <h2 class="text-sm font-semibold">変更履歴</h2>
                @forelse ($this->revisions as $revision)
                    <p wire:key="revision-{{ $revision->id }}" class="text-xs">
                        <span class="{{ $muted }}">{{ $revision->created_at?->format('Y-m-d H:i') }}</span>
                        {{ $revision->changedBy?->name ?? 'AI' }}：{{ $revision->actionLabel() }}{{ $revision->reason ? "（{$revision->reason}）" : '' }}
                    </p>
                @empty
                    <p class="text-xs {{ $muted }}">履歴はありません。</p>
                @endforelse
            </section>
        </section>

        {{-- 右側：関連するノード --}}
        <section class="space-y-3 lg:order-3">
            @if ($node->node_type === KnowledgeNode::TYPE_IMPLEMENTATION)
                <h2 class="font-semibold">コードの場所</h2>
                @forelse ($this->codeLinks as $link)
                    <div wire:key="code-link-{{ $link->id }}" class="{{ $card }} space-y-2 text-sm">
                        <x-knowledge.code-link :link="$link" :repository="$this->githubRepository" />
                        <div class="flex flex-wrap items-center gap-2">
                            <x-knowledge.status-badge :status="$link->status" />
                            @if ($link->status === KnowledgeNode::STATUS_CANDIDATE)
                                <button type="button" wire:click="confirmCodeLink({{ $link->id }})" class="rounded-sm border border-green-700 px-2 py-0.5 text-xs text-green-800 hover:bg-green-50 dark:text-green-300 dark:hover:bg-green-950">採用</button>
                            @endif
                            @if ($link->status !== KnowledgeNode::STATUS_DEPRECATED)
                                <button type="button" wire:click="deprecateCodeLink({{ $link->id }})" class="rounded-sm border border-[#19140035] px-2 py-0.5 text-xs hover:bg-[#f0f0ec] dark:border-[#3E3E3A] dark:hover:bg-[#1f1f1e]">廃止</button>
                            @endif
                        </div>
                    </div>
                @empty
                    <p class="text-sm {{ $muted }}">コードの場所はまだつながっていません。</p>
                @endforelse
            @elseif (in_array($node->node_type, [KnowledgeNode::TYPE_CONCEPT, KnowledgeNode::TYPE_DECISION], true))
                <h2 class="font-semibold">実装とコード</h2>
                @forelse ($this->implementations as $implementation)
                    <div wire:key="implementation-{{ $implementation->id }}" class="{{ $card }} space-y-2 text-sm">
                        <a href="{{ route('knowledge.show', $implementation) }}" wire:navigate class="block font-medium hover:underline">
                            <span class="text-xs {{ $muted }}">実装</span>
                            {{ $implementation->title }}
                        </a>
                        @forelse ($implementation->codeLinks as $link)
                            <x-knowledge.code-link wire:key="implementation-link-{{ $link->id }}" :link="$link" :repository="$this->githubRepository" class="border-t border-[#19140015] pt-2 dark:border-[#3E3E3A]" />
                        @empty
                            <p class="text-xs {{ $muted }}">コードの場所はまだつながっていません。</p>
                        @endforelse
                    </div>
                @empty
                    <p class="text-sm {{ $muted }}">実装はまだありません。</p>
                @endforelse
            @endif

            <h2 class="font-semibold">関係</h2>
            @forelse ($this->edges as $edge)
                @php($outgoing = $edge->source_node_id === $node->id)
                @php($other = $outgoing ? $edge->targetNode : $edge->sourceNode)
                <div wire:key="edge-{{ $edge->id }}" class="{{ $card }} space-y-1 text-sm">
                    <p class="text-xs {{ $muted }}">{{ $outgoing ? $edge->relationType->label : $edge->relationType->inverse_label }}</p>
                    <a href="{{ route('knowledge.show', $other) }}" wire:navigate class="block font-medium hover:underline">
                        <span class="text-xs {{ $muted }}">{{ KnowledgeNode::typeLabelFor($other->node_type) }}</span>
                        {{ $other->title }}
                    </a>
                    <div class="flex flex-wrap items-center gap-2">
                        <x-knowledge.status-badge :status="$edge->status" />
                        @if ($edge->confidence !== null)
                            <span class="text-xs {{ $muted }}">確信度 {{ number_format((float) $edge->confidence * 100) }}%</span>
                        @endif
                        @if ($edge->status === KnowledgeNode::STATUS_CANDIDATE)
                            <button type="button" wire:click="confirmEdge({{ $edge->id }})" class="rounded-sm border border-green-700 px-2 py-0.5 text-xs text-green-800 hover:bg-green-50 dark:text-green-300 dark:hover:bg-green-950">採用</button>
                        @endif
                        @if ($edge->status !== KnowledgeNode::STATUS_DEPRECATED)
                            <button type="button" wire:click="deprecateEdge({{ $edge->id }})" class="rounded-sm border border-[#19140035] px-2 py-0.5 text-xs hover:bg-[#f0f0ec] dark:border-[#3E3E3A] dark:hover:bg-[#1f1f1e]">廃止</button>
                        @endif
                    </div>
                </div>
            @empty
                <p class="text-sm {{ $muted }}">関係はまだありません。</p>
            @endforelse
        </section>
    </div>
</div>
