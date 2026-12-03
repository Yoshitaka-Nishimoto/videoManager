<?php

use App\Http\Controllers\KnowledgeGraphController;
use App\Models\KnowledgeNode;
use App\Models\VideoProduction;
use App\Services\Knowledge\KnowledgeChat;
use App\Services\Knowledge\KnowledgeChatContext;
use App\Services\Knowledge\KnowledgeGraphQueryException;
use App\Services\Knowledge\KnowledgeNeighborhood;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Reactive;
use Livewire\Component;

/**
 * 知識一覧の「確認済み」に置く、知識への質問欄。確認済みの概念と本人の個人のデータから答え、おすすめの概念へのリンクを出す。
 */
new class extends Component
{
    /** 知識一覧で選んでいるジャンル。指定があれば、根拠をそのジャンルに絞る。 */
    #[Reactive]
    public string $genre = '';

    #[Locked]
    public ?string $conversationId = null;

    public string $question = '';

    /** 根拠の概念を意味の近さで選ぶときの類似度の下限（KnowledgeChatContext::LOWEST_SIMILARITY〜1）。 */
    public float $minSimilarity = KnowledgeChatContext::MIN_SIMILARITY;

    /** 根拠にする概念の状態（KnowledgeChat::STATUSES）。選べるのは「すべてのジャンル」のときだけで、ジャンルを選んでいるときは確認済み。 */
    public string $status = KnowledgeNode::STATUS_CONFIRMED;

    public function mount(KnowledgeChat $chat): void
    {
        $this->conversationId = $chat->latestConversationId(auth()->user());
    }

    public function ask(KnowledgeChat $chat): void
    {
        $this->validate([
            'question' => ['required', 'string', 'max:2000'],
            'minSimilarity' => ['required', 'numeric', 'between:'.KnowledgeChatContext::LOWEST_SIMILARITY.',1'],
            'status' => ['required', Rule::in(KnowledgeChat::STATUSES)],
        ], attributes: ['question' => '質問', 'minSimilarity' => '類似度', 'status' => '概念の状態']);

        try {
            $this->conversationId = $chat->ask(auth()->user(), $this->conversationId, trim($this->question), $this->genre ?: null, $this->minSimilarity, $this->conceptStatus());
            $this->reset('question');
        } catch (Throwable $e) {
            Log::warning('知識への質問に答えられませんでした。', ['user_id' => auth()->id(), 'error' => $e->getMessage()]);
            $this->addError('question', 'AI から回答を得られませんでした（'.$e->getMessage().'）。時間をおいて、もう一度お試しください。');
        }

        unset($this->messages);
    }

    /** 「グラフに質問する」でたどる範囲（KnowledgeChat::GRAPH_SCOPES）。知識：知識の関係だけ、コード：コードどうしの関係も、物語：出来事の年表。 */
    public string $graphScope = KnowledgeChat::SCOPE_CODE;

    /**
     * 「グラフに質問する」：知識の関係をたどった部分を根拠に答える（KnowledgeChat::askGraph）。同じ会話に続ける。
     */
    public function askGraph(KnowledgeChat $chat): void
    {
        $this->validate([
            'question' => ['required', 'string', 'max:2000'],
            'minSimilarity' => ['required', 'numeric', 'between:'.KnowledgeChatContext::LOWEST_SIMILARITY.',1'],
            'graphScope' => ['required', Rule::in(array_keys(KnowledgeChat::GRAPH_SCOPES))],
        ], attributes: ['question' => '質問', 'minSimilarity' => '類似度']);

        try {
            $this->conversationId = $chat->askGraph(auth()->user(), $this->conversationId, trim($this->question), $this->graphScope, $this->minSimilarity);
            $this->reset('question');
        } catch (KnowledgeGraphQueryException $e) {
            $this->addError('question', $e->getMessage());
        } catch (Throwable $e) {
            Log::warning('グラフへの質問に答えられませんでした。', ['user_id' => auth()->id(), 'error' => $e->getMessage()]);
            $this->addError('question', 'AI から回答を得られませんでした（'.$e->getMessage().'）。時間をおいて、もう一度お試しください。');
        }

        unset($this->messages);
    }

    /** 質問の履歴を開いているか。 */
    public bool $showHistory = false;

    public function toggleHistory(): void
    {
        $this->showHistory = ! $this->showHistory;
        unset($this->history);
    }

    /**
     * 履歴の質問を質問欄に入れ（送りはしない）、その質問をした会話に切り替えて、前回の回答を表示する。
     */
    public function useHistory(KnowledgeChat $chat, string $messageId): void
    {
        $history = $chat->historyQuestion(auth()->user(), $messageId);

        if ($history === null) {
            return;
        }

        $this->conversationId = $history['conversation_id'];
        $this->question = $history['text'];
        $this->showHistory = false;
        $this->resetErrorBag('question');
        unset($this->messages);
    }

    /**
     * @return list<array{id: string, text: string, asked_at: ?\Illuminate\Support\Carbon}>
     */
    #[Computed]
    public function history(): array
    {
        return $this->showHistory ? app(KnowledgeChat::class)->questionHistory(auth()->user()) : [];
    }

    public function newConversation(): void
    {
        $this->conversationId = null;
        $this->reset('question');
        $this->resetErrorBag();
        unset($this->messages);
    }

    /**
     * 根拠にする概念の状態。ジャンルを選んでいるときは確認済み。
     */
    public function conceptStatus(): string
    {
        return KnowledgeChat::effectiveStatus($this->genre, $this->status);
    }

    /**
     * @return list<array{role: string, text: string, concepts: list<array{node: \App\Models\KnowledgeNode, reason: string}>}>
     */
    #[Computed]
    public function messages(): array
    {
        return $this->conversationId === null ? [] : app(KnowledgeChat::class)->messages(auth()->user(), $this->conversationId);
    }
};
?>

<section class="space-y-3 rounded-lg border border-[#19140035] p-4 dark:border-[#3E3E3A]">
    <div class="flex items-center gap-3">
        <h2 class="text-sm font-semibold">知識に質問する</h2>
        <span class="text-xs text-[#706f6c] dark:text-[#A1A09A]">
            {{ $this->conceptStatus() === KnowledgeChat::STATUS_ANY ? 'すべての状態' : KnowledgeNode::statusLabelFor($this->conceptStatus()) }}の概念{{ $genre !== '' ? '（'.(VideoProduction::GENRES[$genre] ?? $genre).'）' : '' }}と、あなたの個人のデータから答えます
        </span>
        <button type="button" wire:click="toggleHistory" aria-expanded="{{ $showHistory ? 'true' : 'false' }}" class="ml-auto whitespace-nowrap rounded-sm border border-[#19140035] px-2 py-0.5 text-xs hover:bg-[#f0f0ec] dark:border-[#3E3E3A] dark:hover:bg-[#1f1f1e]">質問履歴</button>
        @if ($conversationId !== null)
            <button type="button" wire:click="newConversation" class="whitespace-nowrap rounded-sm border border-[#19140035] px-2 py-0.5 text-xs hover:bg-[#f0f0ec] dark:border-[#3E3E3A] dark:hover:bg-[#1f1f1e]">新しい会話</button>
        @endif
    </div>

    @if ($showHistory)
        <div class="rounded-sm border border-[#19140035] dark:border-[#3E3E3A]">
            <p class="border-b border-[#19140035] px-3 py-1 text-xs text-[#706f6c] dark:border-[#3E3E3A] dark:text-[#A1A09A]">これまでの質問（新しい順、最大 {{ KnowledgeChat::HISTORY_LIMIT }} 件）。行をクリックすると、質問欄に入ります</p>
            @if ($this->history === [])
                <p class="px-3 py-2 text-xs text-[#706f6c] dark:text-[#A1A09A]">まだ質問はありません。</p>
            @else
                <ul class="max-h-64 divide-y divide-[#19140015] overflow-y-auto text-sm dark:divide-[#3E3E3A]">
                    @foreach ($this->history as $item)
                        <li wire:key="history-{{ $item['id'] }}">
                            <button type="button" wire:click="useHistory('{{ $item['id'] }}')" class="flex w-full items-baseline gap-3 px-3 py-1.5 text-left hover:bg-[#f0f0ec] dark:hover:bg-[#1f1f1e]">
                                <span class="whitespace-nowrap font-mono text-xs text-[#706f6c] dark:text-[#A1A09A]">{{ $item['asked_at']?->timezone(config('app.timezone'))->format('Y-m-d H:i') }}</span>
                                <span class="line-clamp-2">{{ $item['text'] }}</span>
                            </button>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    @endif

    @if ($this->messages !== [])
        <div class="max-h-[32rem] space-y-3 overflow-y-auto text-sm">
            @foreach ($this->messages as $index => $message)
                @if ($message['role'] === 'user')
                    <p wire:key="chat-{{ $index }}" class="ml-auto w-fit max-w-[85%] whitespace-pre-line rounded-lg bg-[#f0f0ec] px-3 py-2 dark:bg-[#1f1f1e]">{{ $message['text'] }}</p>
                @else
                    <div wire:key="chat-{{ $index }}" class="max-w-[95%] space-y-2">
                        @if ($message['graph'] !== null)
                            <p class="text-xs text-[#706f6c] dark:text-[#A1A09A]">
                                <span class="rounded-full bg-indigo-100 px-2 py-0.5 text-indigo-900 dark:bg-indigo-950 dark:text-indigo-200">グラフから回答（{{ KnowledgeChat::GRAPH_SCOPES[$message['graph']['scope']] ?? $message['graph']['scope'] }}）</span>
                                {{ $message['graph']['scope'] === KnowledgeChat::SCOPE_STORY ? '年表' : 'たどった範囲' }}：{{ $message['graph']['nodes'] }} ノード・{{ $message['graph']['edges'] }} 関係
                            </p>
                        @endif
                        <p class="whitespace-pre-line leading-relaxed">{{ $message['text'] }}</p>
                        @if (($message['graph']['refs'] ?? []) !== [])
                            <ul class="space-y-1 border-l-2 border-indigo-600 pl-3 text-xs">
                                @foreach ($message['graph']['refs'] as $refIndex => $ref)
                                    <li wire:key="chat-{{ $index }}-ref-{{ $refIndex }}">
                                        @if ($ref['node'] !== null)
                                            <a href="{{ route('knowledge.show', $ref['node']) }}" wire:navigate class="font-medium hover:underline">{{ $ref['label'] }}</a>
                                            @unless ($ref['node']->isPersonal())
                                                {{-- graph.html は共有の知識だけ（物語では個人の出来事も挙がる）。 --}}
                                                <a href="{{ route('knowledge.graph', ['node' => $ref['node']->id]) }}" target="_blank" rel="noopener" class="ml-1 whitespace-nowrap text-blue-700 hover:underline dark:text-blue-400">関係のグラフを開く ↗</a>
                                            @endunless
                                        @else
                                            <span class="font-medium">{{ $ref['label'] }}</span>
                                            @if ($ref['file'])
                                                <span class="font-mono text-[#706f6c] dark:text-[#A1A09A]">{{ $ref['file'] }}{{ $ref['location'] ? ' '.$ref['location'] : '' }}</span>
                                            @endif
                                        @endif
                                        @if ($ref['reason'] !== '')
                                            <span class="text-[#706f6c] dark:text-[#A1A09A]">— {{ $ref['reason'] }}</span>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                        @if ($message['concepts'] !== [])
                            <ul class="space-y-1 border-l-2 border-green-700 pl-3 text-xs">
                                @foreach ($message['concepts'] as $concept)
                                    <li wire:key="chat-{{ $index }}-concept-{{ $concept['node']->id }}">
                                        <a href="{{ route('knowledge.show', $concept['node']) }}" wire:navigate class="font-medium hover:underline">{{ $concept['node']->title }}</a>
                                        @if ($concept['similarity'] !== null)
                                            <span class="whitespace-nowrap font-mono text-blue-700 dark:text-blue-400" title="根拠に選んだときの、質問・個人のデータとの意味の近さ（0〜1）">:{{ number_format($concept['similarity'], 2) }}</span>
                                        @endif
                                        @if ($concept['node']->isPersonal())
                                            <span class="ml-1 whitespace-nowrap rounded-full bg-amber-100 px-2 py-0.5 text-amber-900 dark:bg-amber-950 dark:text-amber-200">本人だけ</span>
                                        @else
                                            {{-- graph.html は共有の知識だけなので、個人の概念には出さない。段数は質問でたどる段数と同じ。 --}}
                                            <a href="{{ route('knowledge.graph', ['node' => $concept['node']->id, 'depth' => KnowledgeNeighborhood::DEPTH]) }}" target="_blank" rel="noopener" class="ml-1 whitespace-nowrap text-blue-700 hover:underline dark:text-blue-400" title="この概念から関係を {{ KnowledgeNeighborhood::DEPTH }} 段までたどったグラフを開く（候補の関係・動画・分析も通る）">関係のグラフを開く ↗</a>
                                            <a href="{{ route('knowledge.graph', ['node' => $concept['node']->id, 'mode' => KnowledgeGraphController::MODE_AI, 'status' => $message['status']]) }}" target="_blank" rel="noopener" class="ml-1 whitespace-nowrap text-blue-700 hover:underline dark:text-blue-400" title="この概念を入口にしたとき、AI に渡す関係と同じ範囲のグラフを開く">AI と同じ範囲 ↗</a>
                                        @endif
                                        @if ($concept['reason'] !== '')
                                            <span class="text-[#706f6c] dark:text-[#A1A09A]">— {{ $concept['reason'] }}</span>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                @endif
            @endforeach
        </div>
    @endif

    <form wire:submit="ask" class="space-y-2">
        <textarea
            wire:model="question"
            rows="2"
            placeholder="例：血液検査の内容から、おすすめの概念を教えてください"
            aria-label="質問"
            class="w-full rounded-sm border border-[#19140035] bg-white px-3 py-2 text-sm dark:border-[#3E3E3A] dark:bg-[#161615]"
        ></textarea>
        @error('question')
            <p class="text-sm text-red-600">{{ $message }}</p>
        @enderror
        @error('minSimilarity')
            <p class="text-sm text-red-600">{{ $message }}</p>
        @enderror
        @error('status')
            <p class="text-sm text-red-600">{{ $message }}</p>
        @enderror
        <div class="flex items-center gap-3">
            <button type="submit" wire:loading.attr="disabled" wire:target="ask, askGraph" class="rounded-sm border border-[#1b1b18] bg-[#1b1b18] px-4 py-1 text-sm text-white disabled:opacity-50 dark:border-[#EDEDEC] dark:bg-[#EDEDEC] dark:text-[#1b1b18]">質問する</button>
            {{-- 「知識」「コード」は知識入りの graph.json（bin/knowledge-graph）を、「物語」は出来事の年表（KnowledgeStory）をたどって答える。 --}}
            <button type="button" wire:click="askGraph" wire:loading.attr="disabled" wire:target="ask, askGraph" class="rounded-sm border border-indigo-700 px-3 py-1 text-sm text-indigo-800 hover:bg-indigo-50 disabled:opacity-50 dark:border-indigo-400 dark:text-indigo-200 dark:hover:bg-indigo-950" title="知識入りのグラフ（graph.json）を質問に合うノードから 2 段までたどるか、物語なら出来事を日付の順に並べて答えます">グラフに質問する</button>
            <div role="radiogroup" aria-label="グラフでたどる範囲" class="flex items-center gap-2 text-xs text-[#706f6c] dark:text-[#A1A09A]">
                <label class="flex items-center gap-1" title="知識の関係（概念・設計判断・実装・動画・分析）だけをたどる">
                    <input type="radio" wire:model="graphScope" value="knowledge">
                    知識
                </label>
                <label class="flex items-center gap-1" title="知識の関係に加えて、コードどうしの関係（読み込む・呼び出すなど）もたどる">
                    <input type="radio" wire:model="graphScope" value="code">
                    コード
                </label>
                <label class="flex items-center gap-1" title="質問に関わる出来事を、きっかけ・結果の関係でたどり、日付の順に並べた年表で答える">
                    <input type="radio" wire:model="graphScope" value="story">
                    物語
                </label>
            </div>
            <label class="flex items-center gap-1 text-xs text-[#706f6c] dark:text-[#A1A09A]" title="根拠にする概念の、質問との意味の近さ（0〜1）の下限。高いほど関係の深い概念だけに絞ります">
                類似度
                <input
                    type="number"
                    wire:model="minSimilarity"
                    min="{{ KnowledgeChatContext::LOWEST_SIMILARITY }}"
                    max="1"
                    step="0.05"
                    class="w-16 rounded-sm border border-[#19140035] bg-white px-1 py-0.5 text-right text-xs text-[#1b1b18] dark:border-[#3E3E3A] dark:bg-[#161615] dark:text-[#EDEDEC]"
                >
                以上
            </label>
            {{-- ジャンルを選んでいるときは、確認済みの概念だけを根拠にする（状態は選べない）。 --}}
            @if ($genre === '')
                <label class="flex items-center gap-1 text-xs text-[#706f6c] dark:text-[#A1A09A]" title="根拠にする概念の状態。状態なしは、確認済み・候補・廃止のすべてを使います。候補はまだ人が確認していない概念です">
                    概念の状態
                    <select
                        wire:model.live="status"
                        aria-label="根拠にする概念の状態"
                        class="rounded-sm border border-[#19140035] bg-white px-1 py-0.5 text-xs text-[#1b1b18] dark:border-[#3E3E3A] dark:bg-[#161615] dark:text-[#EDEDEC]"
                    >
                        @foreach (KnowledgeChat::STATUSES as $value)
                            <option value="{{ $value }}">{{ KnowledgeChat::statusLabel($value) }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
            <x-ai-thinking wire:loading.inline-flex wire:target="ask, askGraph" label="AI が回答を考えています…" />
        </div>
    </form>
</section>
