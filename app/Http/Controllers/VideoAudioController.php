<?php

namespace App\Http\Controllers;

use App\Models\Video;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * 情報源の音声（WAV）を返す。保存先は非公開のディスクなので、ログインした人にだけこの経路で見せる。
 * 本人だけの情報源は、ルートモデルバインディング（Video の VisibleToCurrentUser）で他の人には 404 になる。
 * ?download=1 なら保存用（ファイル名は voiceid_{id}.wav）。
 */
class VideoAudioController extends Controller
{
    public function __invoke(Request $request, Video $video): BinaryFileResponse
    {
        $disk = Storage::disk('local');

        abort_unless($video->hasAudio() && $disk->exists($video->audio_path), 404);

        $response = response()->file($disk->path($video->audio_path), [
            'Content-Type' => 'audio/wav',
            'Cache-Control' => $request->filled('v') ? 'private, max-age=31536000, immutable' : 'private, no-cache',
        ]);

        if ($request->boolean('download')) {
            $response->setContentDisposition('attachment', $video->audioFileName());
        }

        return $response;
    }
}
