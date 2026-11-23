<?php

namespace App\Jobs;

use App\Models\Video;
use App\Services\YouTube\YouTubeAudioExtractor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use Throwable;

/**
 * YouTube の動画から音声（WAV）を取り出して保存する（YouTubeAudioExtractor）。長い動画は数分かかるので、キューで動かす。
 */
class ExtractVideoAudio implements ShouldQueue
{
    use Queueable;

    /** 失敗の多くは動画側の理由（非公開・地域制限など）なので、自動ではやり直さない。画面から取り出し直す。 */
    public int $tries = 1;

    public function __construct(public Video $video)
    {
        // 取得と変換のそれぞれに打ち切りがあるので、その合計より少し長くする。
        $this->timeout = (int) config('services.video_audio.timeout') * 2 + 60;
    }

    public function handle(YouTubeAudioExtractor $extractor): void
    {
        $this->video->update(['audio_status' => Video::AUDIO_RUNNING, 'audio_error' => null]);

        $path = $extractor->extract($this->video);

        $this->video->update([
            'audio_status' => Video::AUDIO_COMPLETED,
            'audio_path' => $path,
            'audio_extracted_at' => now(),
        ]);
    }

    public function failed(?Throwable $exception): void
    {
        $this->video->update([
            'audio_status' => Video::AUDIO_FAILED,
            'audio_error' => $exception !== null ? Str::limit($exception->getMessage(), 1000) : '音声を取り出せませんでした。',
        ]);
    }
}
