<?php

namespace Tests\Feature;

use App\Models\KnowledgeCodeLink;
use App\Models\KnowledgeEdge;
use App\Models\KnowledgeNode;
use App\Models\KnowledgeRelationType;
use App\Models\KnowledgeSource;
use App\Models\User;
use App\Models\VideoProduction;
use Database\Seeders\KnowledgeRelationTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Concerns\BuildsFakeRepository;
use Tests\TestCase;

class KnowledgePagesTest extends TestCase
{
    use BuildsFakeRepository;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(KnowledgeRelationTypeSeeder::class);
        $this->actingAs(User::factory()->create());
    }

    public function test_the_knowledge_graph_url_is_not_taken_as_a_node_id(): void
    {
        // knowledge/{node} より前に置いているので、graph をノードの id として探さない。
        config(['services.knowledge_graph.html' => $this->fakeGraphHtml()]);

        $this->get('/knowledge/graph')->assertOk();
        $this->assertSame('knowledge.graph', request()->route()?->getName());
    }

    public function test_the_knowledge_graph_shows_only_what_is_reachable_from_the_node(): void
    {
        config(['services.knowledge_graph.html' => $this->fakeGraphHtml()]);

        // 1 → 2 → 3 は知識の関係。1 → code（実装 → コード）の先の code → other は、コードどうしなのでたどらない。4 はつながっていない。
        $html = $this->get('/knowledge/graph?node=1')->assertOk()->getContent();

        $this->assertStringContainsString('"http_localhost_knowledge_2"', $html);
        $this->assertStringContainsString('"http_localhost_knowledge_3"', $html);
        $this->assertStringContainsString('"app_code"', $html);
        $this->assertStringNotContainsString('"app_other"', $html);
        $this->assertStringNotContainsString('"http_localhost_knowledge_4"', $html);
        $this->assertStringContainsString('focusNode("http_localhost_knowledge_1")', $html);
        $this->assertStringContainsString('4 nodes &middot; 3 edges', $html);

        $html = $this->get('/knowledge/graph?node=1&depth=1')->assertOk()->getContent();
        $this->assertStringNotContainsString('"http_localhost_knowledge_3"', $html);

        $this->get('/knowledge/graph?node=99')->assertNotFound();
        $this->get('/knowledge/graph?node=abc')->assertSessionHasErrors('node');
    }

    public function test_the_knowledge_graph_can_show_the_same_range_as_the_ai(): void
    {
        $related = KnowledgeRelationType::where('key', 'related_to')->firstOrFail();
        $implements = KnowledgeRelationType::where('key', KnowledgeRelationType::KEY_IMPLEMENTS)->firstOrFail();
        $analyzes = KnowledgeRelationType::where('key', 'analyzes')->firstOrFail();
        $concept = fn (string $title) => KnowledgeNode::factory()->confirmed()->create(['node_type' => KnowledgeNode::TYPE_CONCEPT, 'title' => $title]);
        $edge = fn (KnowledgeNode $from, KnowledgeRelationType $type, KnowledgeNode $to, string $status = KnowledgeNode::STATUS_CONFIRMED) => KnowledgeEdge::factory()->create(['source_node_id' => $from->id, 'target_node_id' => $to->id, 'relation_type_id' => $type->id, 'status' => $status]);

        $entry = $concept('入口');
        $first = $concept('1段目');
        $second = KnowledgeNode::factory()->confirmed()->create(['node_type' => KnowledgeNode::TYPE_IMPLEMENTATION, 'title' => '2段目']);
        $third = $concept('3段目');
        $byCandidate = $concept('候補の関係の先');
        $analysis = KnowledgeNode::factory()->forAnalysis()->create();
        $viaAnalysis = $concept('分析の先');
        $edges = [
            $edge($entry, $related, $first),
            $edge($second, $implements, $first),
            $edge($second, $related, $third),
            $edge($entry, $related, $byCandidate, KnowledgeNode::STATUS_CANDIDATE),
            $edge($analysis, $analyzes, $entry),
            $edge($analysis, $analyzes, $viaAnalysis),
        ];

        $id = fn (KnowledgeNode $node) => 'http_localhost_knowledge_'.$node->id;
        config(['services.knowledge_graph.html' => $this->fakeGraphHtml(
            array_map($id, [$entry, $first, $second, $third, $byCandidate, $analysis, $viaAnalysis]),
            array_map(fn (KnowledgeEdge $e) => [$id($e->sourceNode), $id($e->targetNode), 'knowledge_'.$e->relationType->key], $edges),
        )]);

        // AI と同じ範囲：確認済みの関係を 2 段まで。候補の関係・分析のノードは通らない。
        $html = $this->get("/knowledge/graph?node={$entry->id}&mode=ai")->assertOk()->getContent();
        foreach ([$entry, $first, $second] as $node) {
            $this->assertStringContainsString('"'.$id($node).'"', $html);
        }
        foreach ([$third, $byCandidate, $analysis, $viaAnalysis] as $node) {
            $this->assertStringNotContainsString('"'.$id($node).'"', $html);
        }
        $this->assertStringContainsString('3 nodes &middot; 2 edges &middot; AI と同じ範囲', $html);

        // 関係のグラフ（mode なし）は、候補の関係や分析も通る。
        $html = $this->get("/knowledge/graph?node={$entry->id}")->assertOk()->getContent();
        $this->assertStringContainsString('"'.$id($byCandidate).'"', $html);
        $this->assertStringContainsString('"'.$id($viaAnalysis).'"', $html);

        $this->get("/knowledge/graph?node={$entry->id}&mode=other")->assertSessionHasErrors('mode');
    }

    /**
     * RAW_NODES・RAW_EDGES を 1 行ずつ持つ、graphify の graph.html と同じ形の小さなファイル。
     *
     * @param  list<string>|null  $nodeIds
     * @param  list<array{0: string, 1: string, 2: string}>|null  $edgeList  [接続元, 接続先, ラベル]
     */
    private function fakeGraphHtml(?array $nodeIds = null, ?array $edgeList = null): string
    {
        $nodeIds ??= ['http_localhost_knowledge_1', 'http_localhost_knowledge_2', 'http_localhost_knowledge_3', 'http_localhost_knowledge_4', 'app_code', 'app_other'];
        $edgeList ??= [
            ['http_localhost_knowledge_1', 'http_localhost_knowledge_2', 'knowledge_implements'],
            ['http_localhost_knowledge_3', 'http_localhost_knowledge_2', 'knowledge_related_to'],
            ['http_localhost_knowledge_1', 'app_code', 'knowledge_implemented_in'],
            ['app_code', 'app_other', 'calls'],
        ];
        $nodes = array_map(fn (string $id) => ['id' => $id, 'label' => $id], $nodeIds);
        $edges = array_map(fn (array $edge) => ['from' => $edge[0], 'to' => $edge[1], 'label' => $edge[2]], $edgeList);

        $path = tempnam(sys_get_temp_dir(), 'graph').'.html';
        file_put_contents($path, implode("\n", [
            '<html><body><div id="stats">6 nodes &middot; 4 edges</div><script>',
            'const RAW_NODES = '.json_encode($nodes).';',
            'const RAW_EDGES = '.json_encode($edges).';',
            '</script>',
            '</body></html>',
        ]));

        return $path;
    }

    public function test_guests_cannot_open_the_knowledge_graph(): void
    {
        auth()->logout();

        $this->get('/knowledge/graph')->assertRedirect('/login');
    }

    public function test_the_list_shows_candidates_first_and_filters_by_status(): void
    {
        KnowledgeNode::factory()->create(['title' => '候補の概念']);
        KnowledgeNode::factory()->confirmed()->create(['title' => '確定した概念']);

        $this->get('/knowledge')->assertOk()->assertSee('候補の概念')->assertDontSee('確定した概念');

        Livewire::test('pages::knowledge.index')
            ->set('status', KnowledgeNode::STATUS_CONFIRMED)
            ->assertSee('確定した概念')
            ->assertDontSee('候補の概念');
    }

    public function test_the_list_shows_a_concepts_description_and_source_video(): void
    {
        $concept = KnowledgeNode::factory()->create(['title' => '入力画像の品質確認', 'description' => '生成の前に入力画像を確かめる']);
        $analysis = KnowledgeNode::factory()->forAnalysis()->create();
        $edge = KnowledgeEdge::factory()->create([
            'source_node_id' => $concept->id,
            'target_node_id' => $analysis->id,
            'relation_type_id' => KnowledgeRelationType::where('key', 'extracted_from')->value('id'),
        ]);
        $source = KnowledgeSource::factory()->create([
            'sourceable_type' => $edge->getMorphClass(),
            'sourceable_id' => $edge->id,
            'start_seconds' => 62,
            'end_seconds' => 98,
        ]);
        $source->video->update(['title' => '品質確認の解説動画']);

        $this->get('/knowledge')
            ->assertOk()
            ->assertSee('生成の前に入力画像を確かめる')
            ->assertSee('品質確認の解説動画')
            ->assertSee(route('videos.show', $source->video_id))
            ->assertSee('1:02〜1:38');
    }

    public function test_the_list_shows_a_thumbnail_linking_to_the_source(): void
    {
        $videoNode = KnowledgeNode::factory()->forVideo()->create();
        $videoNode->video->update(['thumbnail_url' => 'https://i.ytimg.com/vi/aaa/hqdefault.jpg']);

        $analysisNode = KnowledgeNode::factory()->forAnalysis()->create();
        $analysisVideo = $analysisNode->videoAnalysis->video;
        $analysisVideo->update(['thumbnail_url' => 'https://i.ytimg.com/vi/bbb/hqdefault.jpg']);

        $concept = KnowledgeNode::factory()->create();
        $source = KnowledgeSource::factory()->create([
            'sourceable_type' => $concept->getMorphClass(),
            'sourceable_id' => $concept->id,
        ]);
        $source->video->update(['thumbnail_url' => 'https://i.ytimg.com/vi/ccc/hqdefault.jpg']);

        $deletedSource = KnowledgeNode::factory()->forVideo()->create();
        $deletedSource->video->update(['thumbnail_url' => 'https://i.ytimg.com/vi/ddd/hqdefault.jpg']);
        $deletedSource->video->delete();

        $this->get('/knowledge?status=')
            ->assertOk()
            ->assertSee('https://i.ytimg.com/vi/aaa/hqdefault.jpg')
            ->assertSee(route('videos.show', $videoNode->video_id))
            ->assertSee('https://i.ytimg.com/vi/bbb/hqdefault.jpg')
            ->assertSee(route('videos.show', $analysisVideo))
            ->assertSee('https://i.ytimg.com/vi/ccc/hqdefault.jpg')
            ->assertSee(route('videos.show', $source->video_id))
            ->assertDontSee('https://i.ytimg.com/vi/ddd/hqdefault.jpg');
    }

    public function test_the_list_filters_by_the_genre_of_productions(): void
    {
        $aiDecision = KnowledgeNode::factory()->decision()->create(['title' => 'AI の設計判断']);
        $investmentDecision = KnowledgeNode::factory()->decision()->create(['title' => '投資の設計判断']);
        VideoProduction::factory()->create(['decision_node_id' => $aiDecision->id, 'genre' => 'ai']);
        VideoProduction::factory()->create(['decision_node_id' => $investmentDecision->id, 'genre' => 'investment']);

        Livewire::test('pages::knowledge.index')
            ->set('status', '')
            ->set('genre', 'ai')
            ->assertSee('AI の設計判断')
            ->assertDontSee('投資の設計判断');
    }

    public function test_the_list_filters_concepts_by_the_genre_of_their_source_video(): void
    {
        $analysis = KnowledgeNode::factory()->forAnalysis()->create();
        $extractedFrom = KnowledgeRelationType::where('key', 'extracted_from')->value('id');

        foreach (['ai' => 'AI の概念', 'investment' => '投資の概念'] as $genre => $title) {
            $edge = KnowledgeEdge::factory()->create([
                'source_node_id' => KnowledgeNode::factory()->create(['title' => $title])->id,
                'target_node_id' => $analysis->id,
                'relation_type_id' => $extractedFrom,
            ]);
            KnowledgeSource::factory()->create([
                'sourceable_type' => $edge->getMorphClass(),
                'sourceable_id' => $edge->id,
            ])->video->update(['genre' => $genre]);
        }

        Livewire::test('pages::knowledge.index')
            ->set('genre', 'ai')
            ->assertSee('AI の概念')
            ->assertDontSee('投資の概念');
    }

    public function test_a_candidate_can_be_adopted_from_the_list(): void
    {
        $node = KnowledgeNode::factory()->create();

        Livewire::test('pages::knowledge.index')->call('confirm', $node->id);

        $this->assertSame(KnowledgeNode::STATUS_CONFIRMED, $node->refresh()->status);
    }

    public function test_the_detail_page_shows_sources_and_relations(): void
    {
        $concept = KnowledgeNode::factory()->create(['title' => '入力画像の品質確認']);
        $analysis = KnowledgeNode::factory()->forAnalysis()->create(['title' => '動画の分析（第1版）']);
        $edge = KnowledgeEdge::factory()->create([
            'source_node_id' => $concept->id,
            'target_node_id' => $analysis->id,
            'relation_type_id' => KnowledgeRelationType::where('key', 'extracted_from')->value('id'),
        ]);
        KnowledgeSource::factory()->create([
            'sourceable_type' => $edge->getMorphClass(),
            'sourceable_id' => $edge->id,
            'start_seconds' => 62,
            'end_seconds' => 98,
            'excerpt' => '品質確認の説明',
        ]);

        $this->get(route('knowledge.show', $concept))
            ->assertOk()
            ->assertSee('入力画像の品質確認')
            ->assertSee('分析から抽出した')
            ->assertSee('動画の分析（第1版）')
            ->assertSee('1:02〜1:38')
            ->assertSee('品質確認の説明');
    }

    public function test_a_deleted_video_is_shown_as_a_source_without_a_link(): void
    {
        $concept = KnowledgeNode::factory()->create();
        $source = KnowledgeSource::factory()->create([
            'sourceable_type' => $concept->getMorphClass(),
            'sourceable_id' => $concept->id,
        ]);
        $source->video->update(['title' => '削除した動画']);
        $source->video->delete();

        $this->get(route('knowledge.show', $concept))
            ->assertOk()
            ->assertSee('削除した動画')
            ->assertSee('（削除済み）')
            ->assertDontSee(route('videos.show', $source->video_id));
    }

    public function test_adopting_and_editing_on_the_detail_page(): void
    {
        $node = KnowledgeNode::factory()->create(['title' => '画像品質確認']);

        Livewire::test('pages::knowledge.show', ['node' => $node])
            ->set('reason', '動画で確認')
            ->call('confirm')
            ->call('edit')
            ->set('title', '入力画像の品質確認')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('入力画像の品質確認')
            ->assertSee('採用（動画で確認）');

        $this->assertSame('入力画像の品質確認', $node->refresh()->title);
        $this->assertSame(KnowledgeNode::STATUS_CONFIRMED, $node->status);
    }

    public function test_adding_a_relation_by_searching_for_the_target(): void
    {
        $implementation = KnowledgeNode::factory()->create(['node_type' => KnowledgeNode::TYPE_IMPLEMENTATION, 'title' => 'Runway 失敗防止']);
        $concept = KnowledgeNode::factory()->create(['title' => '入力画像の品質確認']);

        Livewire::test('pages::knowledge.show', ['node' => $implementation])
            // 接続先を検索して再描画しても、開いた「関係を追加」が閉じないように、details 自身の属性は Livewire に書き換えさせない。
            ->assertSeeHtml('<details wire:ignore.self')
            ->set('relationSearch', '品質')
            ->assertSee('入力画像の品質確認')
            ->set('relationTypeId', (string) KnowledgeRelationType::where('key', 'implements')->value('id'))
            ->set('relationTargetId', (string) $concept->id)
            ->call('addRelation')
            ->assertHasNoErrors();

        $this->assertTrue($implementation->outgoingEdges()->where('target_node_id', $concept->id)->exists());
    }

    public function test_a_rule_violation_is_shown_as_a_message(): void
    {
        [$a, $b] = KnowledgeNode::factory()->count(2)->create();

        Livewire::test('pages::knowledge.show', ['node' => $a])
            ->set('relationTypeId', (string) KnowledgeRelationType::where('key', 'implements')->value('id'))
            ->set('relationTargetId', (string) $b->id)
            ->call('addRelation')
            ->assertHasErrors('action');
    }

    public function test_merging_redirects_to_the_surviving_node(): void
    {
        $from = KnowledgeNode::factory()->create(['title' => '画像品質確認']);
        $into = KnowledgeNode::factory()->create(['title' => '入力画像の品質確認']);

        Livewire::test('pages::knowledge.show', ['node' => $from])
            ->set('mergeSearch', '入力画像')
            ->set('mergeTargetId', (string) $into->id)
            ->call('merge')
            ->assertRedirect(route('knowledge.show', $into));

        $this->assertSame($into->id, $from->refresh()->merged_into_id);
    }

    public function test_a_decision_can_be_created_from_a_concept_page(): void
    {
        $concept = KnowledgeNode::factory()->create(['title' => '入力画像の品質確認']);

        Livewire::test('pages::knowledge.show', ['node' => $concept])
            ->assertSee('この概念から設計判断を作る')
            ->set('decisionTitle', '生成前に入力画像を検査する')
            ->set('reason', '失敗を減らすため')
            ->call('createDecision')
            ->assertHasNoErrors();

        $decision = KnowledgeNode::where('node_type', KnowledgeNode::TYPE_DECISION)->sole();
        $this->assertSame('生成前に入力画像を検査する', $decision->title);
        $this->assertSame('失敗を減らすため', $decision->revisions()->sole()->reason);

        $this->get(route('knowledge.show', $concept))->assertSee('着想を与えた')->assertSee('生成前に入力画像を検査する');
    }

    public function test_creating_a_decision_redirects_to_it_and_requires_a_title(): void
    {
        $concept = KnowledgeNode::factory()->create();

        Livewire::test('pages::knowledge.show', ['node' => $concept])
            ->call('createDecision')
            ->assertHasErrors(['decisionTitle' => 'required']);

        $component = Livewire::test('pages::knowledge.show', ['node' => $concept])
            ->set('decisionTitle', '生成前に入力画像を検査する')
            ->call('createDecision');

        $component->assertRedirect(route('knowledge.show', KnowledgeNode::where('node_type', KnowledgeNode::TYPE_DECISION)->sole()));
    }

    public function test_the_create_decision_form_is_only_on_active_concepts(): void
    {
        $decision = KnowledgeNode::factory()->decision()->create();
        $deprecated = KnowledgeNode::factory()->create(['status' => KnowledgeNode::STATUS_DEPRECATED]);

        $this->get(route('knowledge.show', $decision))->assertOk()->assertDontSee('この概念から設計判断を作る');
        $this->get(route('knowledge.show', $deprecated))->assertOk()->assertDontSee('この概念から設計判断を作る');
    }

    public function test_an_edge_of_another_node_cannot_be_changed_from_this_page(): void
    {
        $node = KnowledgeNode::factory()->create();
        $unrelated = KnowledgeEdge::factory()->create();

        Livewire::test('pages::knowledge.show', ['node' => $node])
            ->call('deprecateEdge', $unrelated->id)
            ->assertNotFound();

        $this->assertSame(KnowledgeNode::STATUS_CANDIDATE, $unrelated->refresh()->status);
    }

    public function test_an_implementation_can_be_created_from_a_decision_page(): void
    {
        $decision = KnowledgeNode::factory()->decision()->create(['title' => '生成前に入力画像を検査する']);

        Livewire::test('pages::knowledge.show', ['node' => $decision])
            ->assertSee('この設計判断の実装を作る')
            ->call('createImplementation')
            ->assertHasErrors(['implementationTitle' => 'required'])
            ->set('implementationTitle', 'Runway の失敗防止：入力画像の検査')
            ->call('createImplementation')
            ->assertRedirect(route('knowledge.show', KnowledgeNode::where('node_type', KnowledgeNode::TYPE_IMPLEMENTATION)->sole()));

        $this->get(route('knowledge.show', KnowledgeNode::factory()->create()))->assertOk()->assertDontSee('この設計判断の実装を作る');
    }

    public function test_code_is_linked_by_choosing_a_suggested_file_and_symbol(): void
    {
        $this->buildFakeRepository();
        $implementation = KnowledgeNode::factory()->implementation()->create();

        Livewire::test('pages::knowledge.show', ['node' => $implementation])
            ->assertSee('コードの場所をつなぐ')
            ->set('codePath', 'checker')
            ->assertSee('app/Services/Runway/InputImageChecker.php')
            ->call('chooseCodePath', 'app/Services/Runway/InputImageChecker.php')
            ->assertSee('InputImageChecker::check')
            ->set('codeSymbol', 'InputImageChecker::check')
            ->set('codeNote', '解像度を確認している')
            ->call('addCodeLink')
            ->assertHasNoErrors()
            ->assertSet('codePath', '')
            ->assertSee('https://github.com/owner/repo/blob/'.self::FAKE_COMMIT.'/app/Services/Runway/InputImageChecker.php#L7', false);

        $link = $implementation->codeLinks()->sole();
        $this->assertSame([7, self::FAKE_COMMIT], [$link->start_line, $link->commit_sha]);
    }

    public function test_a_file_outside_the_repository_folders_is_shown_as_a_message(): void
    {
        $this->buildFakeRepository();
        $implementation = KnowledgeNode::factory()->implementation()->create();

        Livewire::test('pages::knowledge.show', ['node' => $implementation])
            ->set('codePath', 'vendor/laravel/Checker.php')
            ->call('addCodeLink')
            ->assertHasErrors('action');

        $this->assertSame(0, KnowledgeCodeLink::count());
    }

    public function test_a_concept_page_shows_the_code_of_implementations_of_its_decisions(): void
    {
        $concept = KnowledgeNode::factory()->create(['title' => '入力画像の品質確認']);
        $decision = KnowledgeNode::factory()->decision()->create();
        $implementation = KnowledgeNode::factory()->implementation()->create(['title' => 'Runway の失敗防止：入力画像の検査']);
        $retired = KnowledgeNode::factory()->implementation()->create(['title' => '廃止した実装', 'status' => KnowledgeNode::STATUS_DEPRECATED]);
        KnowledgeEdge::factory()->create(['source_node_id' => $decision->id, 'target_node_id' => $concept->id, 'relation_type_id' => $this->relation(KnowledgeRelationType::KEY_INSPIRED_BY)]);
        KnowledgeEdge::factory()->create(['source_node_id' => $implementation->id, 'target_node_id' => $decision->id, 'relation_type_id' => $this->relation(KnowledgeRelationType::KEY_IMPLEMENTS)]);
        KnowledgeEdge::factory()->create(['source_node_id' => $retired->id, 'target_node_id' => $decision->id, 'relation_type_id' => $this->relation(KnowledgeRelationType::KEY_IMPLEMENTS)]);
        KnowledgeCodeLink::factory()->for($implementation, 'node')->create(['path' => 'app/Services/Runway/InputImageChecker.php', 'symbol' => 'InputImageChecker::check']);
        KnowledgeCodeLink::factory()->for($implementation, 'node')->create(['path' => 'app/Old.php', 'status' => KnowledgeNode::STATUS_DEPRECATED]);

        foreach ([$concept, $decision] as $node) {
            $this->get(route('knowledge.show', $node))
                ->assertOk()
                ->assertSee('実装とコード')
                ->assertSee('Runway の失敗防止：入力画像の検査')
                ->assertSee('InputImageChecker::check')
                ->assertDontSee('app/Old.php');

            // 廃止した実装は「関係」の一覧には残るが、「実装とコード」には出さない。
            $implementations = Livewire::test('pages::knowledge.show', ['node' => $node])->instance()->implementations;
            $this->assertSame(['Runway の失敗防止：入力画像の検査'], $implementations->pluck('title')->all());
        }
    }

    public function test_code_links_are_adopted_or_deprecated_only_from_their_implementation(): void
    {
        $link = KnowledgeCodeLink::factory()->create();
        $other = KnowledgeNode::factory()->implementation()->create();

        Livewire::test('pages::knowledge.show', ['node' => $other])
            ->call('deprecateCodeLink', $link->id)
            ->assertNotFound();

        Livewire::test('pages::knowledge.show', ['node' => $link->node])
            ->call('confirmCodeLink', $link->id)
            ->assertSee('確認済み');

        $this->assertSame(KnowledgeNode::STATUS_CONFIRMED, $link->refresh()->status);
    }

    public function test_implementations_are_found_by_the_path_of_their_code_regardless_of_status(): void
    {
        $implementation = KnowledgeNode::factory()->implementation()->confirmed()->create(['title' => 'AI 呼び出しのモデル選択']);
        KnowledgeCodeLink::factory()->for($implementation, 'node')->create(['path' => 'app/Services/Ai/GeminiModels.php', 'symbol' => 'GeminiModels::attempt', 'graphify_node_id' => 'app_services_ai_geminimodels_geminimodels_attempt']);
        $retired = KnowledgeNode::factory()->implementation()->create(['title' => '古い実装']);
        KnowledgeCodeLink::factory()->for($retired, 'node')->create(['path' => 'app/Services/Ai/GeminiModels.php', 'status' => KnowledgeNode::STATUS_DEPRECATED]);

        Livewire::test('pages::knowledge.index')
            ->set('q', 'Services/Ai/GeminiModels')
            ->assertSee('状態にかかわらず表示しています')
            ->assertSee('AI 呼び出しのモデル選択')
            ->assertSee('コード：app/Services/Ai/GeminiModels.php GeminiModels::attempt')
            ->assertDontSee('古い実装')
            ->set('q', 'app_services_ai_geminimodels_geminimodels_attempt')
            ->set('status', '')
            ->assertSee('AI 呼び出しのモデル選択');
    }

    private function relation(string $key): int
    {
        return KnowledgeRelationType::where('key', $key)->value('id');
    }
}
