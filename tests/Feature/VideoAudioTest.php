<?php

namespace Tests\Feature;

use App\Jobs\ExtractVideoAudio;
use App\Models\User;
use App\Models\Video;
use App\Services\YouTube\YouTubeAudioExtractor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class VideoAudioTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        // 実行できるファイルなら何でもよい（コマンドは Process::fake で差し替える）。
        config(['services.video_audio.yt_dlp' => PHP_BINARY, 'services.video_audio.ffmpeg' => 'ffmpeg']);
        $this->user = User::factory()->create();
    }

    public function test_the_button_queues_the_extraction_only_for_youtube_videos(): void
    {
        Queue::fake();
        $video = Video::factory()->create();

        Livewire::actingAs($this->user)
            ->test('pages::videos.show', ['video' => $video])
            ->assertSee('音声を取り出す（WAV）')
            ->assertSee("voiceid_{$video->id}.wav")
            ->call('extractAudio')
            ->assertHasNoErrors()
            ->assertSee('取り出し中…')
            // 取り出し中は重ねて入れない。
            ->call('extractAudio')
            ->assertHasErrors('audio');

        $this->assertSame(Video::AUDIO_QUEUED, $video->refresh()->audio_status);
        Queue::assertPushed(ExtractVideoAudio::class, 1);

        // Web ページには出さない。
        Livewire::actingAs($this->user)
            ->test('pages::videos.show', ['video' => Video::factory()->webPage()->create()])
            ->assertDontSee('音声を取り出す（WAV）');
    }

    public function test_the_audio_is_downloaded_with_yt_dlp_and_saved_as_wav(): void
    {
        $video = Video::factory()->create(['youtube_id' => 'abcdefghijk', 'url' => 'https://www.youtube.com/watch?v=abcdefghijk']);

        Process::fake(function (PendingProcess $process) {
            $command = $process->command;

            if ($command[0] === PHP_BINARY) {
                // yt-dlp：--output のひな形の拡張子を付けて、音声だけのファイルを作る。
                File::put(str_replace('%(ext)s', 'webm', $command[array_search('--output', $command, true) + 1]), 'AUDIO');
            } else {
                // ffmpeg：最後の引数が書き出し先。
                File::put(end($command), 'RIFFWAVE');
            }

            return Process::result();
        });

        (new ExtractVideoAudio($video))->handle(app(YouTubeAudioExtractor::class));

        $video->refresh();
        $this->assertSame(Video::AUDIO_COMPLETED, $video->audio_status);
        $this->assertSame("videos/audio/voiceid_{$video->id}.wav", $video->audio_path);
        $this->assertSame('RIFFWAVE', Storage::disk('local')->get($video->audio_path));
        // 作業用のフォルダは残さない。
        $this->assertSame([], Storage::disk('local')->directories('tmp/audio'));

        Process::assertRan(fn (PendingProcess $process) => $process->command[0] === PHP_BINARY
            && in_array('https://www.youtube.com/watch?v=abcdefghijk', $process->command, true)
            && in_array('bestaudio/best', $process->command, true)
            && in_array('--no-playlist', $process->command, true));
        Process::assertRan(fn (PendingProcess $process) => $process->command[0] === 'ffmpeg'
            && in_array('pcm_s16le', $process->command, true)
            && in_array('44100', $process->command, true));

        // 画面で再生とダウンロードができる。ダウンロードのファイル名は voiceid_{id}.wav。
        Livewire::actingAs($this->user)
            ->test('pages::videos.show', ['video' => $video])
            ->assertSee('音声を取り出し直す')
            ->assertSeeHtml('src="'.e($video->audioUrl()).'"');
        $this->actingAs($this->user)->get(route('videos.audio', $video))
            ->assertOk()
            ->assertHeader('Content-Type', 'audio/wav');
        $this->actingAs($this->user)->get(route('videos.audio', ['video' => $video, 'download' => 1]))
            ->assertOk()
            ->assertDownload("voiceid_{$video->id}.wav");
    }

    public function test_a_failure_is_shown_with_the_reason(): void
    {
        $video = Video::factory()->create();
        Process::fake(fn () => Process::result(errorOutput: "ERROR: [youtube] abc: Video unavailable\n", exitCode: 1));

        $job = new ExtractVideoAudio($video);

        try {
            $job->handle(app(YouTubeAudioExtractor::class));
            $this->fail('失敗するはず');
        } catch (RuntimeException $e) {
            $job->failed($e);
        }

        $video->refresh();
        $this->assertSame(Video::AUDIO_FAILED, $video->audio_status);
        $this->assertStringContainsString('Video unavailable', $video->audio_error);
        $this->assertNull($video->audio_path);

        Livewire::actingAs($this->user)
            ->test('pages::videos.show', ['video' => $video])
            ->assertSee('取り出せませんでした：')
            ->assertSee('Video unavailable');
    }

    public function test_a_missing_yt_dlp_is_reported_with_the_setup_document(): void
    {
        config(['services.video_audio.yt_dlp' => '/nonexistent/yt-dlp']);

        $this->expectExceptionMessage('public_docs/video_audio.md');

        app(YouTubeAudioExtractor::class)->extract(Video::factory()->create());
    }

    public function test_others_cannot_get_the_audio_of_a_personal_source(): void
    {
        $owner = User::factory()->create();
        $video = Video::factory()->create(['owner_id' => $owner->id, 'audio_path' => 'videos/audio/voiceid_1.wav', 'audio_extracted_at' => now()]);
        Storage::disk('local')->put('videos/audio/voiceid_1.wav', 'RIFF');

        $this->actingAs($this->user)->get(route('videos.audio', $video))->assertNotFound();
        $this->actingAs($owner)->get(route('videos.audio', $video))->assertOk();
    }
}
