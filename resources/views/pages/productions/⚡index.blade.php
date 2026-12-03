<?php

use App\Jobs\PrepareRemotion;
use App\Models\VideoProduction;
use Illuminate\Support\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('制作')] class extends Component
{
    use WithPagination;

    /**
     * @return LengthAwarePaginator<int, VideoProduction>
     */
    #[Computed]
    public function productions(): LengthAwarePaginator
    {
        return VideoProduction::query()
            ->with(['latestPlan', 'decisionNode'])
            ->withCount('renders')
            ->latest('id')
            ->paginate(20);
    }

    /**
     * 書き出し準備：見本の静止画を書き出して、ブラウザの用意とコードのまとめを先に済ませる（PrepareRemotion）。
     */
    public function prepare(): void
    {
        // 待ち・実行中なら新しく入れない（ボタンも押せない状態にしている）。
        PrepareRemotion::request();

        unset($this->prepareState);
    }

    /**
     * @return array<string, mixed>
     */
    #[Computed]
    public function prepareState(): array
    {
        return PrepareRemotion::state();
    }
};
?>

<div class="space-y-6">
    <div class="flex items-center justify-between gap-4">
        <h1 class="text-xl font-semibold">制作</h1>
        <div class="flex items-center gap-3">
            <a href="{{ route('mechanisms.index') }}" wire:navigate class="text-sm text-[#706f6c] hover:underline dark:text-[#A1A09A]">仕組みの一覧</a>
            <a href="{{ route('productions.create') }}" wire:navigate class="rounded-sm bg-[#1b1b18] px-4 py-2 text-sm text-white hover:bg-black dark:bg-[#EDEDEC] dark:text-[#1b1b18]">制作を作る</a>
            <a href="{{ route('mechanisms.create') }}" wire:navigate class="rounded-sm border border-[#1b1b18] px-4 py-2 text-sm hover:bg-[#1b1b18] hover:text-white dark:border-[#EDEDEC] dark:hover:bg-[#EDEDEC] dark:hover:text-[#1b1b18]">仕組みを作る</a>
        </div>
    </div>

    @php($prepare = $this->prepareState)
    @php($preparing = in_array($prepare['status'] ?? null, [PrepareRemotion::STATUS_QUEUED, PrepareRemotion::STATUS_RUNNING], true))
    <section @if ($preparing) wire:poll.3s @endif class="space-y-1 rounded-sm border border-[#19140035] p-4 text-sm dark:border-[#3E3E3A]">
        <div class="flex flex-wrap items-center gap-3">
            <button type="button" wire:click="prepare" wire:loading.attr="disabled" @disabled($preparing) class="rounded-sm border border-[#19140035] px-3 py-1 hover:bg-[#f0f0ec] disabled:opacity-50 dark:border-[#3E3E3A] dark:hover:bg-[#1f1f1e]">書き出し準備</button>
            <span>
                @switch($prepare['status'] ?? null)
                    @case(PrepareRemotion::STATUS_QUEUED)
                        待っています（書き出しのワーカーが動いていると始まります）
                        @break
                    @case(PrepareRemotion::STATUS_RUNNING)
                        準備中…（初回やコードを変えた後は数分かかります）
                        @break
                    @case(PrepareRemotion::STATUS_DONE)
                        準備できました（{{ Carbon::parse($prepare['finished_at'])->format('Y-m-d H:i') }}、{{ number_format(($prepare['render_ms'] ?? 0) / 1000, 1) }} 秒、{{ ($prepare['bundle_cached'] ?? false) ? 'まとめたコードを使い回し' : 'コードをまとめ直し' }}）
                        @break
                    @case(PrepareRemotion::STATUS_FAILED)
                        <span class="text-red-600">失敗しました（{{ Carbon::parse($prepare['finished_at'])->format('Y-m-d H:i') }}）：{{ $prepare['error'] }}</span>
                        @break
                    @default
                        まだ準備していません
                @endswitch
            </span>
        </div>
        <p class="text-xs text-[#706f6c] dark:text-[#A1A09A]">見本の静止画（remotion/{{ PrepareRemotion::FIXTURE }}）を書き出して、ブラウザの用意とコードのまとめを先に済ませます。部品のコードを変えた後に押しておくと、次の書き出しが早く始まります。ワーカー：<code>php artisan queue:listen remotion --tries=1 --timeout=1900</code></p>
    </section>

    @if ($this->productions->isEmpty())
        <p class="text-sm text-[#706f6c] dark:text-[#A1A09A]">まだ制作がありません。「制作を作る」から、設計判断をもとに作れます。</p>
    @else
        <table class="w-full text-left text-sm">
            <thead class="border-b border-[#19140035] text-[#706f6c] dark:border-[#3E3E3A] dark:text-[#A1A09A]">
                <tr>
                    <th class="py-2 pr-4 font-normal">タイトル</th>
                    <th class="py-2 pr-4 font-normal">ジャンル</th>
                    <th class="py-2 pr-4 font-normal">設計判断</th>
                    <th class="py-2 pr-4 font-normal">比率</th>
                    <th class="py-2 pr-4 font-normal">最新の制作案</th>
                    <th class="py-2 font-normal">書き出し</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($this->productions as $production)
                    <tr wire:key="production-{{ $production->id }}" class="border-b border-[#19140015] align-top dark:border-[#3E3E3A]">
                        <td class="py-2 pr-4">
                            <a href="{{ route('productions.show', $production) }}" wire:navigate class="font-medium hover:underline">{{ $production->title }}</a>
                        </td>
                        <td class="py-2 pr-4">{{ $production->genreLabel() }}</td>
                        <td class="py-2 pr-4">{{ $production->decisionNode?->title ?? '—' }}</td>
                        <td class="py-2 pr-4">{{ $production->ratio }}</td>
                        <td class="py-2 pr-4">{{ $production->latestPlan ? "第{$production->latestPlan->version}版（{$production->latestPlan->statusLabel()}）" : '—' }}</td>
                        <td class="py-2">{{ $production->renders_count }} 件</td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        {{ $this->productions->links() }}
    @endif
</div>
