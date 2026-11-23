<?php

namespace App\Actions\Videos;

use App\Jobs\ExtractVideoAudio;
use App\Models\Video;
use RuntimeException;

/**
 * 音声（WAV）の取り出しをキューに入れる。取り出し中なら、重ねて入れない。
 */
class RequestAudioExtraction
{
    /**
     * @throws RuntimeException YouTube の動画でないとき・取り出し中のとき
     */
    public function handle(Video $video): void
    {
        if (! $video->canExtractAudio()) {
            throw new RuntimeException('音声を取り出せるのは YouTube の動画だけです。');
        }

        if ($video->isExtractingAudio()) {
            throw new RuntimeException('音声を取り出しています。終わるまでお待ちください。');
        }

        $video->update(['audio_status' => Video::AUDIO_QUEUED, 'audio_error' => null]);

        ExtractVideoAudio::dispatch($video);
    }
}
