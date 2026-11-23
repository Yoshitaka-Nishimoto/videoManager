<?php

namespace Tests\Feature;

use App\Actions\Videos\PurgeVideo;
use App\Models\AiUsageLog;
use App\Models\KnowledgeEdge;
use App\Models\KnowledgeNode;
use App\Models\KnowledgeRelationType;
use App\Models\KnowledgeSource;
use App\Models\User;
use App\Models\Video;
use App\Models\VideoAnalysis;
use Database\Seeders\KnowledgeRelationTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class VideoPurgeTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake(config('remotion.disk'));
        $this->seed(KnowledgeRelationTypeSeeder::class);
        $this->user = User::factory()->create();
    }

    public function test_the_video_and_the_knowledge_only_from_it_are_purged(): void
    {
        [$video, $analysis, $videoNode, $analysisNode] = $this->analyzedVideo('破棄する動画');
        [$other, $otherAnalysis, , $otherAnalysisNode] = $this->analyzedVideo('残る動画');

        // この動画だけから抽出した概念（確認済みでも消す）。
        $onlyHere = KnowledgeNode::factory()->confirmed()->create(['node_type' => KnowledgeNode::TYPE_CONCEPT, 'title' => 'この動画だけの概念']);
        $this->extracted($onlyHere, $analysisNode, $analysis);
        // 他の動画からも抽出した概念（残す）。
        $shared = KnowledgeNode::factory()->confirmed()->create(['node_type' => KnowledgeNode::TYPE_CONCEPT, 'title' => '両方の動画の概念']);
        $sharedEdge = $this->extracted($shared, $analysisNode, $analysis);
        $this->extracted($shared, $otherAnalysisNode, $otherAnalysis);
        // 消える概念から作った設計判断（残す。関係だけ切れる）。
        $decision = KnowledgeNode::factory()->confirmed()->create(['node_type' => KnowledgeNode::TYPE_DECISION, 'title' => '残る設計判断']);
        $inspired = $this->edge($decision, 'inspired_by', $onlyHere);
        // 関係のない概念（残す）。
        $unrelated = KnowledgeNode::factory()->confirmed()->create(['node_type' => KnowledgeNode::TYPE_CONCEPT, 'title' => '関係のない概念']);

        $video->update(['cover_path' => "videos/covers/{$video->id}.png", 'cover_created_at' => now(), 'audio_path' => "videos/audio/voiceid_{$video->id}.wav", 'audio_status' => Video::AUDIO_COMPLETED, 'audio_extracted_at' => now()]);
        Storage::disk(config('remotion.disk'))->put($video->cover_path, 'PNG');
        Storage::disk('local')->put($video->audio_path, 'RIFF');
        $log = AiUsageLog::factory()->create(['usable_type' => $analysis->getMorphClass(), 'usable_id' => $analysis->id]);

        // 画面には、消えるものの件数を出す。
        Livewire::actingAs($this->user)
            ->test('pages::videos.show', ['video' => $video])
            ->assertSee('動画を完全に破棄')
            ->assertSee('この動画のほかに出典のない概念 1 個')
            ->assertSee('うち確認済み 1 個')
            ->call('purge')
            ->assertHasNoErrors()
            ->assertRedirect(route('videos.index'));

        // 動画・分析は論理削除ではなく、行ごと消える（登録し直しても復元しない）。
        $this->assertNull(Video::withTrashed()->find($video->id));
        $this->assertSame(0, VideoAnalysis::withTrashed()->where('video_id', $video->id)->count());
        Storage::disk(config('remotion.disk'))->assertMissing("videos/covers/{$video->id}.png");
        Storage::disk('local')->assertMissing("videos/audio/voiceid_{$video->id}.wav");

        foreach ([$videoNode, $analysisNode, $onlyHere] as $node) {
            $this->assertNull(KnowledgeNode::withoutGlobalScopes()->find($node->id), $node->title);
        }
        $this->assertNull(KnowledgeEdge::withoutGlobalScopes()->find($sharedEdge->id));
        $this->assertNull(KnowledgeEdge::withoutGlobalScopes()->find($inspired->id));
        $this->assertSame(0, KnowledgeSource::withoutGlobalScopes()->where('video_id', $video->id)->count());

        // 残るもの。
        $this->assertNotNull(KnowledgeNode::find($shared->id));
        $this->assertNotNull(KnowledgeNode::find($decision->id));
        $this->assertNotNull(KnowledgeNode::find($unrelated->id));
        $this->assertNotNull(Video::find($other->id));
        $this->assertSame(1, KnowledgeSource::where('video_id', $other->id)->count());
        $this->assertTrue($shared->outgoingEdges()->where('target_node_id', $otherAnalysisNode->id)->exists());
        // AI 使用量は残し、分析とのつながりだけ外す。
        $this->assertNull($log->refresh()->usable_id);

        $this->actingAs($this->user)->get(route('videos.index'))->assertSee('「破棄する動画」を完全に破棄しました');
    }

    public function test_a_web_page_can_be_purged_but_not_a_personal_file(): void
    {
        $page = Video::factory()->webPage('https://www.bing.com/videos/riverview/relatedvideo?q=test')->create(['title' => '破棄するページ']);
        VideoAnalysis::factory()->completed()->for($page)->create();

        Livewire::actingAs($this->user)
            ->test('pages::videos.show', ['video' => $page])
            ->assertSee('Web ページを完全に破棄')
            ->call('purge')
            ->assertHasNoErrors()
            ->assertRedirect(route('videos.index'));
        $this->assertNull(Video::withTrashed()->find($page->id));

        $file = Video::factory()->personalFile($this->user)->create();
        Livewire::actingAs($this->user)
            ->test('pages::videos.show', ['video' => $file])
            ->assertDontSee('Web ページを完全に破棄')
            ->assertDontSee('動画を完全に破棄');

        $this->expectException(RuntimeException::class);
        app(PurgeVideo::class)->handle($file, $this->user);
    }

    public function test_a_video_cannot_be_purged_while_analyzing(): void
    {

        $video = Video::factory()->create();
        VideoAnalysis::factory()->for($video)->create(['status' => VideoAnalysis::STATUS_RUNNING]);

        Livewire::actingAs($this->user)
            ->test('pages::videos.show', ['video' => $video])
            ->assertSee('分析・音声の取り出しが終わるまで破棄できません。')
            ->call('purge')
            ->assertHasErrors('purge');
        $this->assertNotNull(Video::find($video->id));
    }

    /**
     * @return array{Video, VideoAnalysis, KnowledgeNode, KnowledgeNode}
     */
    private function analyzedVideo(string $title): array
    {
        $video = Video::factory()->create(['title' => $title]);
        $analysis = VideoAnalysis::factory()->completed()->for($video)->create();
        $videoNode = KnowledgeNode::factory()->confirmed()->create(['node_type' => KnowledgeNode::TYPE_VIDEO, 'video_id' => $video->id, 'title' => $title]);
        $analysisNode = KnowledgeNode::factory()->confirmed()->create(['node_type' => KnowledgeNode::TYPE_ANALYSIS, 'video_analysis_id' => $analysis->id, 'title' => "{$title}の分析"]);
        $this->edge($analysisNode, 'analyzes', $videoNode);

        return [$video, $analysis, $videoNode, $analysisNode];
    }

    private function extracted(KnowledgeNode $concept, KnowledgeNode $analysisNode, VideoAnalysis $analysis): KnowledgeEdge
    {
        $edge = $this->edge($concept, 'extracted_from', $analysisNode);
        $edge->sources()->create(['video_id' => $analysis->video_id, 'video_analysis_id' => $analysis->id, 'excerpt' => '出典']);

        return $edge;
    }

    private function edge(KnowledgeNode $source, string $key, KnowledgeNode $target): KnowledgeEdge
    {
        return KnowledgeEdge::factory()->create([
            'source_node_id' => $source->id,
            'target_node_id' => $target->id,
            'relation_type_id' => KnowledgeRelationType::where('key', $key)->value('id'),
            'status' => KnowledgeNode::STATUS_CONFIRMED,
        ]);
    }
}
