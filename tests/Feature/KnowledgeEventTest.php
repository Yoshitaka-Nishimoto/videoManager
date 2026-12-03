<?php

namespace Tests\Feature;

use App\Ai\Agents\GraphAssistant;
use App\Ai\Agents\VideoAnalyst;
use App\Models\CodeChange;
use App\Models\KnowledgeCodeLink;
use App\Models\KnowledgeEdge;
use App\Models\KnowledgeNode;
use App\Models\KnowledgeRelationType;
use App\Models\KnowledgeRevision;
use App\Models\User;
use App\Models\Video;
use App\Models\VideoAnalysis;
use App\Services\Analysis\AnalysisResult;
use App\Services\Analysis\GeminiVideoAnalyzer;
use App\Services\Knowledge\KnowledgeCandidateWriter;
use App\Services\Knowledge\KnowledgeChat;
use App\Services\Knowledge\KnowledgeCurator;
use App\Services\Knowledge\KnowledgeGraphView;
use App\Services\Knowledge\KnowledgeRuleViolation;
use App\Services\Knowledge\KnowledgeStory;
use Database\Seeders\KnowledgeRelationTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Ai\Models\ConversationMessage;
use Laravel\Ai\Prompts\AgentPrompt;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * 出来事（コンテキストグラフ）：日付付きの出来事、因果の関係の日付の順序、年表（public_docs/context_tables.md）。
 */
class KnowledgeEventTest extends TestCase
{
    use RefreshDatabase;

    private KnowledgeCurator $curator;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.knowledge_embeddings.enabled' => false]);
        $this->seed(KnowledgeRelationTypeSeeder::class);
        $this->curator = app(KnowledgeCurator::class);
        $this->user = User::factory()->create();
    }

    public function test_an_event_is_created_from_a_concept_with_a_date_truncated_to_its_precision(): void
    {
        $concept = KnowledgeNode::factory()->confirmed()->create(['title' => '知識グラフ', 'owner_id' => $this->user->id]);

        $event = $this->curator->createEvent(
            KnowledgeNode::EVENT_INCIDENT, '関係が多すぎて読めない', null,
            Carbon::parse('2026-10-18 13:20'), KnowledgeNode::PRECISION_MONTH, null, $this->user, $concept, '画面で困った',
        );

        $this->assertSame(KnowledgeNode::TYPE_EVENT, $event->node_type);
        $this->assertSame(KnowledgeNode::STATUS_CONFIRMED, $event->status);
        $this->assertSame('2026-10-01 00:00:00', $event->occurred_at->toDateTimeString());
        $this->assertSame('2026-10', $event->occurredLabel());
        // 個人の概念から作った出来事は本人だけのもの。
        $this->assertSame($this->user->id, $event->owner_id);

        $edge = KnowledgeEdge::withoutGlobalScopes()->where('source_node_id', $event->id)->sole();
        $this->assertSame(KnowledgeRelationType::KEY_INVOLVES, $edge->relationType->key);
        $this->assertSame($concept->id, $edge->target_node_id);

        $revision = $event->revisions()->where('action', KnowledgeRevision::ACTION_CREATE)->sole();
        $this->assertSame('2026-10-01 00:00:00', $revision->after['occurred_at']);
        $this->assertSame('画面で困った', $revision->reason);
    }

    public function test_an_event_caused_by_another_must_not_be_earlier(): void
    {
        $cause = KnowledgeNode::factory()->confirmed()->event('2026-10-05')->create(['title' => '検討した']);

        $next = $this->curator->createEvent(KnowledgeNode::EVENT_CHANGE, '変更した', null, Carbon::parse('2026-10-22'), KnowledgeNode::PRECISION_DAY, null, $this->user, $cause);
        $this->assertSame(KnowledgeRelationType::KEY_CAUSED, KnowledgeEdge::where('source_node_id', $cause->id)->sole()->relationType->key);

        try {
            $this->curator->createEvent(KnowledgeNode::EVENT_CHANGE, '前に変更した', null, Carbon::parse('2026-10-01'), KnowledgeNode::PRECISION_DAY, null, $this->user, $cause);
            $this->fail('日付の逆転を受け付けた');
        } catch (KnowledgeRuleViolation $e) {
            $this->assertStringContainsString('日付の順序が逆です', $e->getMessage());
        }

        // 失敗した出来事は残らない。
        $this->assertFalse(KnowledgeNode::where('title', '前に変更した')->exists());
        $this->assertSame(2, KnowledgeNode::where('node_type', KnowledgeNode::TYPE_EVENT)->count());
        $this->assertNotNull($next);
    }

    public function test_causal_relations_compare_coarse_dates_as_ranges(): void
    {
        $caused = KnowledgeRelationType::where('key', KnowledgeRelationType::KEY_CAUSED)->sole();
        $inYear = KnowledgeNode::factory()->confirmed()->event('2026-01-01', precision: KnowledgeNode::PRECISION_YEAR)->create();
        $march = KnowledgeNode::factory()->confirmed()->event('2026-03-01')->create();
        $lastYear = KnowledgeNode::factory()->confirmed()->event('2025-12-31')->create();

        // 「2026年」の中に 3/1 も入るので、どちらの向きも逆転とはみなさない。
        $this->curator->addEdge($march, $caused, $inYear, $this->user);
        $this->curator->addEdge($inYear, $caused, KnowledgeNode::factory()->confirmed()->event('2026-06-01')->create(), $this->user);

        $this->expectException(KnowledgeRuleViolation::class);
        $this->curator->addEdge($march, $caused, $lastYear, $this->user);
    }

    public function test_changing_a_date_checks_the_causal_order_and_events_need_a_date(): void
    {
        $caused = KnowledgeRelationType::where('key', KnowledgeRelationType::KEY_CAUSED)->sole();
        $first = KnowledgeNode::factory()->confirmed()->event('2026-10-04')->create();
        $second = KnowledgeNode::factory()->confirmed()->event('2026-10-05')->create();
        $this->curator->addEdge($first, $caused, $second, $this->user);

        try {
            $this->curator->updateOccurrence($first, KnowledgeNode::EVENT_INCIDENT, Carbon::parse('2026-10-10'), KnowledgeNode::PRECISION_DAY, null, $this->user);
            $this->fail('日付の逆転を受け付けた');
        } catch (KnowledgeRuleViolation) {
            $this->assertSame('2026-10-04', $first->refresh()->occurred_at->toDateString());
        }

        $this->curator->updateOccurrence($first, KnowledgeNode::EVENT_DISCOVERY, Carbon::parse('2026-10-03'), KnowledgeNode::PRECISION_DAY, null, $this->user, '日付を直した');
        $this->assertSame('2026-10-03', $first->refresh()->occurred_at->toDateString());
        $this->assertSame(KnowledgeNode::EVENT_DISCOVERY, $first->event_kind);
        $this->assertSame('2026-10-04 00:00:00', $first->revisions()->latest('id')->first()->before['occurred_at']);

        $this->expectException(KnowledgeRuleViolation::class);
        $this->curator->updateOccurrence($first, KnowledgeNode::EVENT_DISCOVERY, null, null, null, $this->user);
    }

    public function test_a_decision_date_is_optional(): void
    {
        $decision = KnowledgeNode::factory()->confirmed()->decision()->create();

        $this->curator->updateOccurrence($decision, null, Carbon::parse('2026-10-05'), KnowledgeNode::PRECISION_DAY, null, $this->user);
        $this->assertSame('2026-10-05', $decision->refresh()->occurredLabel());
        $this->assertNull($decision->event_kind);

        $this->curator->updateOccurrence($decision, null, null, null, null, $this->user);
        $this->assertNull($decision->refresh()->occurred_at);
    }

    public function test_the_story_follows_causes_and_is_ordered_by_date(): void
    {
        [$concept, $incident, $deliberation, $decision, $outcome] = $this->story();
        $others = User::factory()->create();
        $this->relate(KnowledgeNode::factory()->confirmed()->event('2026-10-06')->create(['owner_id' => $others->id, 'title' => '他の人の出来事']), KnowledgeRelationType::KEY_INVOLVES, $concept);
        $this->relate(KnowledgeNode::factory()->event('2026-10-07')->create(['status' => KnowledgeNode::STATUS_DEPRECATED, 'title' => '廃止した出来事']), KnowledgeRelationType::KEY_INVOLVES, $concept);

        $story = app(KnowledgeStory::class)->around($this->user, collect([$concept]));

        // 日付のない設計判断は、つながる出来事のいちばん早い日付（検討：10-05）の直後に置く。
        $this->assertSame(
            [$incident->id, $deliberation->id, $decision->id, $outcome->id],
            $story['nodes']->pluck('id')->all(),
        );
        $this->assertCount(3, $story['edges']);
        $this->assertSame([$concept->id], $story['involves'][$incident->id]->pluck('id')->all());

        $text = KnowledgeStory::describe($story)['text'];
        $this->assertStringContainsString('2026-10-04 [問題] 関係が多すぎて読めない', $text);
        // n1：問題、n2：関わる概念、n3：検討。
        $this->assertStringContainsString('関わる：n2 [概念] 知識グラフ', $text);
        $this->assertStringContainsString('きっかけになった → n3', $text);
        $this->assertStringContainsString('日付なし [設計判断] 2 段までに絞る', $text);
        $this->assertStringNotContainsString('他の人の出来事', $text);
        $this->assertStringNotContainsString('廃止した出来事', $text);

        // 出来事のない知識からは物語にならない。
        $this->assertTrue(app(KnowledgeStory::class)->around($this->user, collect([KnowledgeNode::factory()->confirmed()->create()]))['nodes']->isEmpty());
    }

    public function test_an_event_can_be_recorded_and_seen_in_the_timeline_on_the_detail_page(): void
    {
        $concept = KnowledgeNode::factory()->confirmed()->create(['title' => '知識グラフ']);
        $this->actingAs($this->user);

        $page = Livewire::test('pages::knowledge.show', ['node' => $concept])
            ->assertSee('この知識に関わる出来事を記録')
            ->set('eventPrecision', KnowledgeNode::PRECISION_MONTH)
            ->set('eventKind', KnowledgeNode::EVENT_DISCOVERY)
            ->set('eventTitle', 'コンテキストグラフを知った')
            ->set('eventDate', '2026-13')
            ->call('createEvent')
            ->assertSee('日付「2026-13」を読めません');

        $page->set('eventDate', '2026-12')
            ->call('createEvent')
            ->assertHasNoErrors()
            ->assertSee('年表')
            ->assertSee('2026-12')
            ->assertSee('コンテキストグラフを知った');

        $event = KnowledgeNode::where('title', 'コンテキストグラフを知った')->sole();
        $this->assertSame(KnowledgeNode::PRECISION_MONTH, $event->occurred_precision);
        $this->assertSame('2026-12-01', $event->occurred_at->toDateString());

        // 出来事の画面では、日付と種類を直せる。
        Livewire::test('pages::knowledge.show', ['node' => $event])
            ->assertSee('この出来事がきっかけで起きた出来事を記録')
            ->call('edit')
            ->assertSet('occurredDate', '2026-12')
            ->set('occurredPrecision', KnowledgeNode::PRECISION_DAY)
            ->set('occurredDate', '2026-12-02')
            ->set('occurredKind', KnowledgeNode::EVENT_MILESTONE)
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('節目');

        $this->assertSame('2026-12-02', $event->refresh()->occurredLabel());
    }

    public function test_the_graph_can_be_asked_as_a_story(): void
    {
        [$concept] = $this->story();
        $this->actingAs($this->user);

        GraphAssistant::fake([
            ['answer' => '10月4日に関係が多すぎる問題が起き、翌日に検討しました。', 'nodes' => [['ref' => 'n1', 'reason' => '始まり'], ['ref' => 'n99', 'reason' => '年表にない']]],
        ]);

        // 物語は graph.json を使わない。
        config(['services.knowledge_graph.json' => '/nonexistent/graph.json']);

        $chat = Livewire::test('knowledge.chat')
            ->assertSee('value="story"', false)
            ->set('graphScope', KnowledgeChat::SCOPE_STORY)
            ->set('question', '知識グラフの表示はどういう経緯で今の形になりましたか')
            ->call('askGraph')
            ->assertHasNoErrors()
            ->assertSee('グラフから回答（物語）')
            ->assertSee('10月4日に関係が多すぎる問題が起き')
            ->assertSee('2026-10-04 [問題] 関係が多すぎて読めない')
            ->assertDontSee('年表にない');

        GraphAssistant::assertPrompted(fn (AgentPrompt $prompt) => str_contains($instructions = (string) $prompt->agent->instructions(), '経緯')
            && str_contains($instructions, '2026-10-04 [問題] 関係が多すぎて読めない')
            && str_contains($instructions, '2026-10-22 [結果] 経緯を追えるようになった'));

        $answer = ConversationMessage::where('agent', GraphAssistant::class)->where('role', 'assistant')->latest('id')->first();
        $this->assertSame(KnowledgeChat::SCOPE_STORY, $answer->meta[KnowledgeChat::GRAPH_META_KEY]['scope']);
        $this->assertSame(4, $answer->meta[KnowledgeChat::GRAPH_META_KEY]['nodes']);

        // 出来事が見つからなければ AI に聞かない。
        $chat->set('question', 'こんにちは')->call('askGraph')->assertHasErrors('question')->assertSee('質問に関わる出来事が見つかりませんでした');
        $this->assertNotNull($concept);
    }

    public function test_an_applied_code_change_becomes_a_candidate_change_event(): void
    {
        $shared = KnowledgeCodeLink::factory()->create(['path' => 'app/Services/Runway/InputImageChecker.php', 'status' => KnowledgeNode::STATUS_CONFIRMED]);
        $personal = KnowledgeCodeLink::factory()->create([
            'path' => 'app/Services/Runway/InputImageChecker.php',
            'knowledge_node_id' => KnowledgeNode::factory()->implementation()->create(['owner_id' => $this->user->id]),
        ]);
        KnowledgeCodeLink::factory()->create(['path' => 'app/Other.php']);

        $this->travelTo(Carbon::parse('2026-12-03 10:15:42'));
        $change = CodeChange::create([
            'path' => 'app/Services/Runway/InputImageChecker.php',
            'language' => 'php',
            'status' => CodeChange::STATUS_APPLIED,
            'reason' => '縦長の画像を拒否する',
            'diff' => '...',
            'symbols_added' => ['InputImageChecker::rejectPortrait'],
        ]);

        $event = KnowledgeNode::withoutGlobalScopes()->where('code_change_id', $change->id)->sole();
        $this->assertSame(KnowledgeNode::TYPE_EVENT, $event->node_type);
        $this->assertSame(KnowledgeNode::EVENT_CHANGE, $event->event_kind);
        $this->assertSame(KnowledgeNode::STATUS_CANDIDATE, $event->status);
        $this->assertSame(KnowledgeNode::PROPOSED_BY_SYSTEM, $event->proposed_by);
        $this->assertSame('2026-12-03 10:15', $event->occurredLabel());
        $this->assertSame('InputImageChecker.php を変更：縦長の画像を拒否する', $event->title);
        $this->assertStringContainsString('増えたもの：InputImageChecker::rejectPortrait', $event->description);
        $this->assertNull($event->owner_id);

        // 同じファイルにつながる共有の実装へ「関わる」の候補。個人の実装にはつながない。
        $edges = KnowledgeEdge::withoutGlobalScopes()->where('source_node_id', $event->id)->get();
        $this->assertSame([$shared->knowledge_node_id], $edges->pluck('target_node_id')->all());
        $this->assertSame(KnowledgeNode::STATUS_CANDIDATE, $edges->first()->status);
        $this->assertNotSame($personal->knowledge_node_id, $edges->first()->target_node_id);

        // 適用していない変更からは作らない。何度実行しても二つ作らない。
        CodeChange::create(['path' => 'app/Other.php', 'language' => 'php', 'status' => CodeChange::STATUS_REJECTED, 'reason' => '構文エラー', 'diff' => '...']);
        $this->artisan('knowledge:events-from-code-changes')->expectsOutputToContain('0 件')->assertSuccessful();
        $this->assertSame(1, KnowledgeNode::withoutGlobalScopes()->where('node_type', KnowledgeNode::TYPE_EVENT)->count());

        // 以前の変更（出来事のないもの）は、コマンドで作る。
        $old = CodeChange::withoutEvents(fn () => CodeChange::create(['path' => 'app/Other.php', 'language' => 'php', 'status' => CodeChange::STATUS_APPLIED, 'reason' => '以前の変更', 'diff' => '...']));
        $this->artisan('knowledge:events-from-code-changes')->expectsOutputToContain('1 件')->assertSuccessful();
        $this->assertTrue(KnowledgeNode::withoutGlobalScopes()->where('code_change_id', $old->id)->exists());
    }

    public function test_events_told_in_an_analysis_become_candidates_with_their_source(): void
    {
        $video = Video::factory()->create(['owner_id' => null]);
        $analysis = VideoAnalysis::factory()->create(['video_id' => $video->id]);
        $result = new AnalysisResult(
            summary: '要約',
            topics: [],
            keyPoints: [['start_seconds' => 30, 'end_seconds' => 50, 'point' => 'v2 が出た']],
            concepts: [['title' => 'コンテキストグラフ', 'description' => '出来事の文脈', 'confidence' => 0.9, 'key_point' => 0]],
            model: 'test',
            events: [
                ['title' => 'v2 のリリース', 'description' => '出来事を扱えるようになった。', 'kind' => KnowledgeNode::EVENT_MILESTONE, 'occurred_at' => '2026-09-01', 'precision' => KnowledgeNode::PRECISION_MONTH, 'key_point' => 0, 'concepts' => ['コンテキストグラフ']],
                ['title' => '日付の分からない発表', 'description' => '', 'kind' => KnowledgeNode::EVENT_MILESTONE, 'occurred_at' => null, 'precision' => null, 'key_point' => null, 'concepts' => []],
            ],
        );

        app(KnowledgeCandidateWriter::class)->writeAnalysis($analysis, $result);

        $event = KnowledgeNode::where('title', 'v2 のリリース')->sole();
        $this->assertSame(KnowledgeNode::STATUS_CANDIDATE, $event->status);
        $this->assertSame(KnowledgeNode::PROPOSED_BY_AI, $event->proposed_by);
        $this->assertSame('2026-09', $event->occurredLabel());

        $recorded = KnowledgeEdge::where('source_node_id', $event->id)->whereRelation('relationType', 'key', KnowledgeRelationType::KEY_RECORDED_IN)->sole();
        $this->assertSame($analysis->id, $recorded->targetNode->video_analysis_id);
        $this->assertSame(30, $recorded->sources()->sole()->start_seconds);
        $this->assertTrue(KnowledgeEdge::where('source_node_id', $event->id)->whereRelation('relationType', 'key', KnowledgeRelationType::KEY_INVOLVES)->whereRelation('targetNode', 'title', 'コンテキストグラフ')->exists());

        // 分析をやり直しても、同じ名称・同じ日付の出来事は再利用する。
        $second = VideoAnalysis::factory()->create(['video_id' => $video->id, 'version' => 2]);
        app(KnowledgeCandidateWriter::class)->writeAnalysis($second, $result);
        $this->assertSame(1, KnowledgeNode::where('title', 'v2 のリリース')->count());
        $this->assertSame(2, KnowledgeEdge::where('source_node_id', $event->id)->whereRelation('relationType', 'key', KnowledgeRelationType::KEY_RECORDED_IN)->count());

        // 日付のない出来事は、日付を入れるまで採用できない。
        $undated = KnowledgeNode::where('title', '日付の分からない発表')->sole();
        $this->expectException(KnowledgeRuleViolation::class);
        $this->curator->confirmNode($undated, $this->user);
    }

    public function test_the_video_analysis_returns_dated_events(): void
    {
        $video = Video::factory()->create(['youtube_id' => 'JleF4ZdNujo', 'duration_seconds' => 115, 'published_at' => '2026-09-01 18:21:35']);

        VideoAnalyst::fake([[
            'summary' => '要約',
            'topics' => [],
            'key_points' => [['start_seconds' => 30, 'end_seconds' => 50, 'point' => '障害が起きた']],
            'concepts' => [['title' => 'コンテキストグラフ', 'description' => '説明', 'confidence' => 0.9, 'key_point' => 0]],
            'events' => [
                ['title' => '障害', 'description' => 'コードを直した。', 'kind' => 'incident', 'date' => '2026-08', 'key_point' => 0, 'concepts' => ['コンテキストグラフ', 'ない概念']],
                ['title' => '日付の形が違う', 'description' => '', 'kind' => 'unknown', 'date' => '昨年', 'key_point' => 9, 'concepts' => []],
                ['title' => 'ありえない日付', 'description' => '', 'kind' => 'outcome', 'date' => '2026-02-30', 'key_point' => -1, 'concepts' => []],
                ['title' => '年だけ', 'description' => '', 'kind' => 'milestone', 'date' => '2025', 'key_point' => -1, 'concepts' => []],
            ],
        ]]);

        $result = app(GeminiVideoAnalyzer::class)->analyze($video, fn () => null);

        VideoAnalyst::assertPrompted(fn (AgentPrompt $prompt) => $prompt->contains('公開日：2026-09-01'));

        $this->assertSame(['2026-08-01', KnowledgeNode::PRECISION_MONTH, ['コンテキストグラフ'], 0], [$result->events[0]['occurred_at'], $result->events[0]['precision'], $result->events[0]['concepts'], $result->events[0]['key_point']]);
        $this->assertSame([null, null, KnowledgeNode::EVENT_MILESTONE, null], [$result->events[1]['occurred_at'], $result->events[1]['precision'], $result->events[1]['kind'], $result->events[1]['key_point']]);
        $this->assertNull($result->events[2]['occurred_at']);
        $this->assertSame(['2025-01-01', KnowledgeNode::PRECISION_YEAR], [$result->events[3]['occurred_at'], $result->events[3]['precision']]);
    }

    public function test_event_nodes_get_their_own_color_in_the_graph(): void
    {
        $nodes = [
            ['id' => 'http_localhost_knowledge_1', 'label' => '[出来事] 2026-10-04 障害', 'color' => ['background' => '#4E79A7'], 'size' => 10],
            ['id' => 'http_localhost_knowledge_2', 'label' => '[概念] 知識グラフ', 'color' => ['background' => '#4E79A7'], 'size' => 10],
        ];
        $path = tempnam(sys_get_temp_dir(), 'graph').'.html';
        file_put_contents($path, implode("\n", [
            '<html><body><div id="stats">2 nodes</div><script>',
            'const RAW_NODES = '.json_encode($nodes, JSON_UNESCAPED_UNICODE).';',
            'const RAW_EDGES = [{"from": "http_localhost_knowledge_1", "to": "http_localhost_knowledge_2", "label": "knowledge_involves"}];',
            '</script>',
            '</body></html>',
        ]));
        config(['services.knowledge_graph.html' => $path]);

        $this->artisan('knowledge:graph-colors')->assertSuccessful();
        $html = (string) file_get_contents($path);

        $this->assertStringContainsString('"background":"'.KnowledgeGraphView::EVENT_COLOR.'"', $html);
        $this->assertSame(1, substr_count($html, KnowledgeGraphView::EVENT_COLOR.'"'));
        $this->assertStringContainsString('"size":'.KnowledgeGraphView::EVENT_SIZE, $html);

        // 2 回かけても同じ。
        $this->artisan('knowledge:graph-colors')->assertSuccessful();
        $this->assertSame($html, (string) file_get_contents($path));
    }

    /**
     * 概念「知識グラフ」← 関わる ← [問題] 10-04 —きっかけ→ [検討] 10-05 —きっかけ→ 設計判断（日付なし）—結果→ [結果] 10-22
     *
     * @return array{0: KnowledgeNode, 1: KnowledgeNode, 2: KnowledgeNode, 3: KnowledgeNode, 4: KnowledgeNode}
     */
    private function story(): array
    {
        $concept = KnowledgeNode::factory()->confirmed()->create(['title' => '知識グラフ']);
        $incident = KnowledgeNode::factory()->confirmed()->event('2026-10-04')->create(['title' => '関係が多すぎて読めない']);
        $deliberation = KnowledgeNode::factory()->confirmed()->event('2026-10-05', KnowledgeNode::EVENT_DELIBERATION)->create(['title' => '絞り方を比べた']);
        $decision = KnowledgeNode::factory()->confirmed()->decision()->create(['title' => '2 段までに絞る']);
        $outcome = KnowledgeNode::factory()->confirmed()->event('2026-10-22', KnowledgeNode::EVENT_OUTCOME)->create(['title' => '経緯を追えるようになった']);

        $this->relate($incident, KnowledgeRelationType::KEY_INVOLVES, $concept);
        $this->relate($incident, KnowledgeRelationType::KEY_CAUSED, $deliberation);
        $this->relate($deliberation, KnowledgeRelationType::KEY_CAUSED, $decision);
        $this->relate($decision, KnowledgeRelationType::KEY_RESULTED_IN, $outcome);

        return [$concept, $incident, $deliberation, $decision, $outcome];
    }

    private function relate(KnowledgeNode $source, string $key, KnowledgeNode $target): KnowledgeEdge
    {
        return KnowledgeEdge::factory()->create([
            'source_node_id' => $source->id,
            'target_node_id' => $target->id,
            'relation_type_id' => KnowledgeRelationType::where('key', $key)->sole()->id,
            'status' => KnowledgeNode::STATUS_CONFIRMED,
        ]);
    }
}
