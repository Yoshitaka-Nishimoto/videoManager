<?php

namespace App\Services\YouTube;

use App\Models\Video;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * YouTube の動画から音声だけを取り出し、WAV（16 ビット PCM）にして local ディスクの videos/audio/voiceid_{id}.wav に保存する。
 * yt-dlp で音声だけを取得し（映像は取得しない）、ffmpeg で WAV にする。設定は config('services.video_audio')。
 */
class YouTubeAudioExtractor
{
    public const DIRECTORY = 'videos/audio';

    /**
     * @return string 保存した音声の、local ディスクの中のパス
     *
     * @throws RuntimeException yt-dlp・ffmpeg がない・失敗したとき
     */
    public function extract(Video $video): string
    {
        if (! $video->canExtractAudio()) {
            throw new RuntimeException('音声を取り出せるのは YouTube の動画だけです。');
        }

        $config = config('services.video_audio');
        $this->ensureYtDlp($config['yt_dlp']);

        $disk = Storage::disk('local');
        $work = 'tmp/audio/'.$video->id.'-'.Str::random(8);
        $disk->makeDirectory($work);

        try {
            $download = Process::timeout($config['timeout'])->run([
                $config['yt_dlp'],
                '--no-playlist',
                '--no-progress',
                '--js-runtimes', $config['js_runtimes'],
                '--format', 'bestaudio/best',
                '--output', $disk->path($work).'/source.%(ext)s',
                $video->url ?? 'https://www.youtube.com/watch?v='.$video->youtube_id,
            ]);
            $this->ensureSuccessful($download, 'YouTube から音声を取得できませんでした');

            $source = collect(File::glob($disk->path($work).'/source.*'))->first()
                ?? throw new RuntimeException('YouTube から音声を取得できませんでした（ファイルができませんでした）。');

            $path = self::DIRECTORY.'/'.$video->audioFileName();
            $disk->makeDirectory(self::DIRECTORY);
            // 変換の途中で失敗しても前の音声が壊れないよう、別の名前に書いてから置き換える。
            $partial = $disk->path($work).'/voice.wav';

            $convert = Process::timeout($config['timeout'])->run([
                $config['ffmpeg'],
                '-y',
                '-loglevel', 'error',
                '-i', $source,
                '-vn',
                '-ac', (string) $config['channels'],
                '-ar', (string) $config['sample_rate'],
                '-c:a', 'pcm_s16le',
                $partial,
            ]);
            $this->ensureSuccessful($convert, 'WAV に変換できませんでした');

            if (! File::exists($partial)) {
                throw new RuntimeException('WAV に変換できませんでした（ファイルができませんでした）。');
            }

            File::move($partial, $disk->path($path));

            return $path;
        } finally {
            $disk->deleteDirectory($work);
        }
    }

    private function ensureYtDlp(string $binary): void
    {
        // パスで指定したときだけ確かめる（名前だけなら PATH から探す）。
        if (str_contains($binary, '/') && ! is_executable($binary)) {
            throw new RuntimeException("yt-dlp がありません（{$binary}）。public_docs/video_audio.md の手順で入れてください。");
        }
    }

    private function ensureSuccessful(ProcessResult $result, string $message): void
    {
        if ($result->successful()) {
            return;
        }

        $detail = Str::limit(trim(collect(explode("\n", trim($result->errorOutput() ?: $result->output())))->take(-3)->implode(' ')), 500);

        throw new RuntimeException($message.($detail !== '' ? "：{$detail}" : '。'));
    }
}
