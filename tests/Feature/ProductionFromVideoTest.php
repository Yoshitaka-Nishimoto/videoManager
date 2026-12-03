<?php

namespace Tests\Feature;

use App\Models\KnowledgeEdge;
use App\Models\KnowledgeNode;
use App\Models\KnowledgeRelationType;
use App\Models\User;
use App\Models\Video;
use App\Models\VideoAnalysis;
use Database\Seeders\KnowledgeRelationTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * 動画から制作を作るとき、設計判断（動画 → 根拠となる → 設計判断）を自動で用意する。
 */
class ProductionFromVideoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(KnowledgeRelationTypeSeeder::class);
    }

    public function test_the_video_page_creates_a_decision_and_opens_the_production_form(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        [$video, $videoNode, $confirmedConcept, $candidateConcept] = $this->analyzedVideo();

        Livewire::test('pages::videos.show', ['video' => $video])
            ->assertSee('この動画から制作を作る')
            ->call('createProduction')
            ->assertRedirect(route('productions.create', ['decision' => $this->decisionOf($videoNode)->id]));

        $decision = $this->decisionOf($videoNode);
        $this->assertSame('「焼ニラ饅頭」を元に動画を作る', $decision->title);
        $this->assertSame('ニラとひき肉を焼売の皮で包んで焼く。', $decision->description);
        $this->assertSame(KnowledgeNode::STATUS_CONFIRMED, $decision->status);
        $this->assertNull($decision->owner_id);

        $evidences = KnowledgeRelationType::query()->where('key', KnowledgeRelationType::KEY_EVIDENCES)->value('id');
        $sources = KnowledgeEdge::query()->where('target_node_id', $decision->id)->where('relation_type_id', $evidences)->pluck('source_node_id')->all();
        $this->assertEqualsCanonicalizing([$videoNode->id, $confirmedConcept->id], $sources, '確認済みの概念だけつなぐ');
        $this->assertNotContains($candidateConcept->id, $sources);

        // 制作を作る画面の候補に出て、名称と説明が入る。
        Livewire::test('pages::productions.create', ['decisionId' => $decision->id])
            ->assertSee('「焼ニラ饅頭」を元に動画を作る')
            ->assertSet('title', '「焼ニラ饅頭」を元に動画を作る')
            ->assertSet('brief', 'ニラとひき肉を焼売の皮で包んで焼く。');
    }

    public function test_the_same_decision_is_reused_the_second_time(): void
    {
        $this->actingAs(User::factory()->create());
        [$video, $videoNode] = $this->analyzedVideo();

        Livewire::test('pages::knowledge.show', ['node' => $videoNode])
            ->assertSee('この動画から制作を作る')
            ->call('createProductionFromVideo');
        Livewire::test('pages::videos.show', ['video' => $video])->call('createProduction');

        $this->assertSame(1, KnowledgeNode::query()->where('node_type', KnowledgeNode::TYPE_DECISION)->count());
    }

    public function test_a_deprecated_decision_is_not_reused(): void
    {
        $this->actingAs(User::factory()->create());
        [$video, $videoNode] = $this->analyzedVideo();

        Livewire::test('pages::videos.show', ['video' => $video])->call('createProduction');
        $this->decisionOf($videoNode)->update(['status' => KnowledgeNode::STATUS_DEPRECATED]);
        Livewire::test('pages::videos.show', ['video' => $video])->call('createProduction');

        $this->assertSame(2, KnowledgeNode::query()->where('node_type', KnowledgeNode::TYPE_DECISION)->count());
        $this->assertSame(KnowledgeNode::STATUS_CONFIRMED, $this->decisionOf($videoNode)->status);
    }

    public function test_personal_videos_do_not_offer_a_production(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $video = Video::factory()->create(['owner_id' => $user->id]);
        KnowledgeNode::factory()->forVideo($video)->create(['owner_id' => $user->id]);

        Livewire::test('pages::videos.show', ['video' => $video])
            ->assertDontSee('この動画から制作を作る');
    }

    /**
     * 分析済みの動画（動画 ← 分析対象とする ← 分析 ← 分析から抽出した ← 概念 2 件（確認済み・候補））。
     *
     * @return array{0: Video, 1: KnowledgeNode, 2: KnowledgeNode, 3: KnowledgeNode}
     */
    private function analyzedVideo(): array
    {
        $video = Video::factory()->create(['title' => '焼ニラ饅頭']);
        $videoNode = KnowledgeNode::factory()->forVideo($video)->create([
            'title' => '焼ニラ饅頭',
            'description' => 'ニラとひき肉を焼売の皮で包んで焼く。',
        ]);
        $analysisNode = KnowledgeNode::factory()->forAnalysis(VideoAnalysis::factory()->create(['video_id' => $video->id]))->create();
        $confirmed = KnowledgeNode::factory()->confirmed()->create(['title' => '焼売の皮の代用活用']);
        $candidate = KnowledgeNode::factory()->create(['title' => 'ジッパー袋調理']);

        $this->edge($analysisNode, 'analyzes', $videoNode);
        $this->edge($confirmed, 'extracted_from', $analysisNode);
        $this->edge($candidate, 'extracted_from', $analysisNode, KnowledgeNode::STATUS_CANDIDATE);

        return [$video, $videoNode, $confirmed, $candidate];
    }

    private function edge(KnowledgeNode $source, string $key, KnowledgeNode $target, string $status = KnowledgeNode::STATUS_CONFIRMED): void
    {
        KnowledgeEdge::factory()->create([
            'source_node_id' => $source->id,
            'target_node_id' => $target->id,
            'relation_type_id' => KnowledgeRelationType::query()->where('key', $key)->value('id'),
            'status' => $status,
        ]);
    }

    private function decisionOf(KnowledgeNode $videoNode): KnowledgeNode
    {
        return KnowledgeNode::query()
            ->where('node_type', KnowledgeNode::TYPE_DECISION)
            ->whereIn('id', KnowledgeEdge::query()->where('source_node_id', $videoNode->id)->select('target_node_id'))
            ->latest('id')
            ->firstOrFail();
    }
}
