<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * 書き出し準備：見本の静止画（remotion/fixtures/still-job.json）を render.mjs で書き出す。
 * 最初の書き出しで時間のかかるブラウザの用意（ensureBrowser）とコードのまとめ（.bundle-cache）を先に済ませ、
 * 書き出しの環境が動くことを確かめる。結果は production_renders ではなくキャッシュ（STATE_KEY）に残す。
 */
class PrepareRemotion implements ShouldQueue
{
    use Queueable;

    public const STATE_KEY = 'remotion.prepare';

    public const FIXTURE = 'fixtures/still-job.json';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_RUNNING = 'running';

    public const STATUS_DONE = 'done';

    public const STATUS_FAILED = 'failed';

    public int $tries = 1;

    public int $timeout;

    public function __construct()
    {
        $this->timeout = (int) config('remotion.timeout') + 60;

        // 書き出しと同じワーカー（queue:listen remotion）で動かし、書き出しと同時に重い処理をしない。
        $this->onConnection('remotion');
    }

    /**
     * 準備を依頼する。待ち・実行中なら新しく入れずに false。
     */
    public static function request(): bool
    {
        if (in_array(self::state()['status'] ?? null, [self::STATUS_QUEUED, self::STATUS_RUNNING], true)) {
            return false;
        }

        self::put(['status' => self::STATUS_QUEUED, 'requested_at' => now()->toIso8601String()]);
        dispatch(new self);

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public static function state(): array
    {
        return Cache::get(self::STATE_KEY, []);
    }

    public function handle(): void
    {
        self::put([...self::state(), 'status' => self::STATUS_RUNNING, 'started_at' => now()->toIso8601String()]);

        $result = Process::path(config('remotion.project_path'))
            ->timeout((int) config('remotion.timeout'))
            ->run([config('remotion.node_binary'), config('remotion.render_script'), self::FIXTURE]);

        $done = null;
        $error = null;
        $cached = false;

        foreach (preg_split('/\R/', $result->output()) as $line) {
            $message = json_decode(trim($line), true);

            match ($message['type'] ?? null) {
                'done' => $done = $message,
                'error' => $error = $message['message'] ?? null,
                'stage' => $cached = $cached || (($message['cached'] ?? false) === true),
                default => null,
            };
        }

        if (! $result->successful() || $done === null) {
            throw new RuntimeException($error ?? Str::limit(trim($result->errorOutput()) ?: "終了コード {$result->exitCode()} で終わりました。", 2000));
        }

        self::put([
            ...self::state(),
            'status' => self::STATUS_DONE,
            'finished_at' => now()->toIso8601String(),
            'render_ms' => $done['renderMs'] ?? null,
            'bundle_cached' => $cached,
            'output_path' => $done['outputPath'] ?? null,
            'remotion_version' => $done['remotionVersion'] ?? null,
            'error' => null,
        ]);
    }

    public function failed(?Throwable $exception): void
    {
        self::put([
            ...self::state(),
            'status' => self::STATUS_FAILED,
            'finished_at' => now()->toIso8601String(),
            'error' => Str::limit($exception?->getMessage() ?? '書き出し準備に失敗しました。', 2000),
        ]);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private static function put(array $state): void
    {
        Cache::forever(self::STATE_KEY, $state);
    }
}
