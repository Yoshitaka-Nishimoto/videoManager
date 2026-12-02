<?php

namespace Tests\Feature;

use App\Ai\Agents\GraphAssistant;
use App\Ai\Agents\KnowledgeAssistant;
use App\Models\AiUsageLog;
use App\Models\KnowledgeEdge;
use App\Models\KnowledgeNode;
use App\Models\KnowledgeRelationType;
use App\Models\User;
use App\Models\Video;
use App\Models\VideoAnalysis;
use App\Models\VideoProduction;
use App\Services\Knowledge\KnowledgeChat;
use App\Services\Knowledge\KnowledgeChatContext;
use App\Services\Knowledge\KnowledgeEmbedder;
use App\Services\Knowledge\KnowledgeNeighborhood;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Models\ConversationMessage;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Prompts\EmbeddingsPrompt;
use Livewire\Livewire;
use Tests\TestCase;

class KnowledgeChatTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        config(['ai.conversations.generate_title' => false]);
        $this->owner = User::factory()->create();
        $this->other = User::factory()->create();
    }

    public function test_the_question_box_is_shown_only_on_the_confirmed_tab(): void
    {
        $this->actingAs($this->owner);

        $this->get(route('knowledge.index', ['status' => KnowledgeNode::STATUS_CONFIRMED]))
            ->assertSee('知識に質問する')
            // 考え中の表示は、質問を送っている間だけ Livewire が表示する（wire:loading）。
            ->assertSee('wire:loading.inline-flex', false)
            ->assertSee('wire:target="ask, askGraph"', false)
            ->assertSee('グラフに質問する')
            ->assertSee('wire:model="graphScope"', false)
            ->assertSee('AI が回答を考えています…');
        $this->get(route('knowledge.index'))->assertDontSee('知識に質問する');
    }

    public function test_the_answer_recommends_only_confirmed_concepts_the_user_can_see(): void
    {
        $shared = KnowledgeNode::factory()->confirmed()->create(['node_type' => KnowledgeNode::TYPE_CONCEPT, 'title' => 'アルブミン値と栄養状態', 'description' => '栄養状態の目安。']);
        $mine = KnowledgeNode::factory()->confirmed()->create(['node_type' => KnowledgeNode::TYPE_CONCEPT, 'title' => 'ALP高値の確認', 'owner_id' => $this->owner->id]);
        $others = KnowledgeNode::factory()->confirmed()->create(['node_type' => KnowledgeNode::TYPE_CONCEPT, 'title' => '他人の個人の概念', 'owner_id' => $this->other->id]);
        $candidate = KnowledgeNode::factory()->create(['node_type' => KnowledgeNode::TYPE_CONCEPT, 'title' => 'まだ候補の概念']);

        $file = Video::factory()->personalFile($this->owner)->create(['title' => 'resultBlood4.csv']);
        VideoAnalysis::factory()->completed()->for($file)->create([
            'summary' => 'アルブミンが下限を下回っている。',
            'content' => ['key_points' => [['point' => 'アルブミンが低い', 'quote' => 'ALB(アルブミン) | 3.9 L | 5.1 | 4.1']]],
            'source_text' => "検査項目 | 結果\nALB(アルブミン) | 3.9 L | 5.1 | 4.1",
        ]);
        $othersFile = Video::factory()->personalFile($this->other, 'resources/other/blood.csv')->create(['title' => 'other.csv']);
        VideoAnalysis::factory()->completed()->for($othersFile)->create(['summary' => '他人の検査結果の要約。']);

        KnowledgeAssistant::fake([[
            'answer' => 'アルブミンが下限値を下回っているので、栄養状態の概念が参考になります。',
            'concepts' => [
                ['id' => $shared->id, 'reason' => 'アルブミン 3.9 と関係する'],
                ['id' => $mine->id, 'reason' => 'ALP の確認'],
                ['id' => $others->id, 'reason' => '見えてはいけない'],
                ['id' => $candidate->id, 'reason' => '候補は出さない'],
                ['id' => 999999, 'reason' => '存在しない'],
            ],
        ]]);

        $this->actingAs($this->owner);
        Livewire::test('knowledge.chat')
            ->set('question', '血液検査の内容から、おすすめの概念を教えてください')
            ->call('ask')
            ->assertHasNoErrors()
            ->assertSee('血液検査の内容から、おすすめの概念を教えてください')
            ->assertSee('栄養状態の概念が参考になります。')
            ->assertSee('アルブミン値と栄養状態')
            ->assertSee('アルブミン 3.9 と関係する')
            ->assertSee('ALP高値の確認')
            ->assertDontSee('他人の個人の概念')
            ->assertDontSee('まだ候補の概念')
            ->assertDontSee('存在しない')
            // 共有の概念には関係のグラフへのリンクを出す。graph.html にない個人の概念には出さない。
            ->assertSee(route('knowledge.graph', ['node' => $shared->id, 'depth' => KnowledgeNeighborhood::DEPTH]))
            ->assertSee(route('knowledge.graph', ['node' => $shared->id, 'mode' => 'ai', 'status' => KnowledgeNode::STATUS_CONFIRMED]))
            ->assertDontSee(route('knowledge.graph', ['node' => $mine->id, 'depth' => KnowledgeNeighborhood::DEPTH]));

        KnowledgeAssistant::assertPrompted(function (AgentPrompt $prompt) {
            $instructions = (string) $prompt->agent->instructions();

            return str_contains($instructions, 'アルブミン値と栄養状態')
                && str_contains($instructions, 'ALB(アルブミン) | 3.9 L | 5.1 | 4.1')
                && ! str_contains($instructions, '他人の個人の概念')
                && ! str_contains($instructions, '他人の検査結果の要約。')
                && ! str_contains($instructions, 'まだ候補の概念')
                && ! str_contains($instructions, $this->owner->name);
        });

        // 会話は本人のものとして残り、開き直すと続きから表示される。
        $this->assertSame(2, ConversationMessage::where('participant_id', $this->owner->id)->count());
        $this->assertSame(AiUsageLog::FEATURE_CHAT, AiUsageLog::sole()->feature);
        Livewire::test('knowledge.chat')->assertSee('栄養状態の概念が参考になります。');

        // 他の利用者には、本人の会話は出ない。
        $this->actingAs($this->other);
        Livewire::test('knowledge.chat')
            ->assertSet('conversationId', null)
            ->assertDontSee('栄養状態の概念が参考になります。');
    }

    public function test_concepts_close_to_the_question_and_the_personal_data_are_chosen_with_pgvector(): void
    {
        config(['services.knowledge_embeddings.enabled' => true]);
        Queue::fake();
        // 「鼻」を含む文は軸 0、「アルブミン」を含む文は軸 1、それ以外は軸 2 を向く偽の埋め込み。
        Embeddings::fake(fn (EmbeddingsPrompt $prompt) => array_map(fn (string $text) => $this->vector(match (true) {
            str_contains($text, '鼻') => 0,
            str_contains($text, 'アルブミン') => 1,
            default => 2,
        }), $prompt->inputs));

        $nose = KnowledgeNode::factory()->confirmed()->create(['node_type' => KnowledgeNode::TYPE_CONCEPT, 'title' => '鼻呼吸の習慣']);
        $albumin = KnowledgeNode::factory()->confirmed()->create(['node_type' => KnowledgeNode::TYPE_CONCEPT, 'title' => 'アルブミン値と栄養状態']);
        $unrelated = KnowledgeNode::factory()->confirmed()->create(['node_type' => KnowledgeNode::TYPE_CONCEPT, 'title' => 'NISAを活用した負担回避策']);
        app(KnowledgeEmbedder::class)->embed(KnowledgeNode::all());
        $fresh = KnowledgeNode::factory()->confirmed()->create(['node_type' => KnowledgeNode::TYPE_CONCEPT, 'title' => '埋め込みのまだない概念']);

        $file = Video::factory()->personalFile($this->owner)->create(['title' => 'resultBlood4.csv']);
        VideoAnalysis::factory()->completed()->for($file)->create(['summary' => 'アルブミンが下限を下回っている。']);

        $titles = app(KnowledgeChatContext::class)->concepts($this->owner, null, ['鼻詰まりに効くこと', 'アルブミンが下限を下回っている。'])->pluck('title')->all();

        $this->assertContains($nose->title, $titles);
        $this->assertContains($albumin->title, $titles);
        $this->assertContains($fresh->title, $titles);
        $this->assertNotContains($unrelated->title, $titles);

        // 質問すると、質問文と個人のデータの両方から選ばれる。
        KnowledgeAssistant::fake([['answer' => '回答。', 'concepts' => []]]);
        $this->actingAs($this->owner);
        Livewire::test('knowledge.chat')->set('question', '鼻詰まりに効くことは？')->call('ask')->assertHasNoErrors();

        KnowledgeAssistant::assertPrompted(fn (AgentPrompt $prompt) => str_contains((string) $prompt->agent->instructions(), '鼻呼吸の習慣')
            && str_contains((string) $prompt->agent->instructions(), 'アルブミン値と栄養状態')
            && ! str_contains((string) $prompt->agent->instructions(), 'NISAを活用した負担回避策'));
    }

    public function test_the_minimum_similarity_can_be_set_from_the_question_box(): void
    {
        config(['services.knowledge_embeddings.enabled' => true]);
        Queue::fake();
        // 「鼻」を含む文は軸 0、「睡眠」を含む文は軸 0 と類似度 0.65 の向き、それ以外は軸 2 を向く偽の埋め込み。
        Embeddings::fake(fn (EmbeddingsPrompt $prompt) => array_map(fn (string $text) => match (true) {
            str_contains($text, '鼻') => $this->vector(0),
            str_contains($text, '睡眠') => $this->mixed(0.65),
            default => $this->vector(2),
        }, $prompt->inputs));

        $sleep = KnowledgeNode::factory()->confirmed()->create(['node_type' => KnowledgeNode::TYPE_CONCEPT, 'title' => '睡眠の質の改善']);
        $nose = KnowledgeNode::factory()->confirmed()->create(['node_type' => KnowledgeNode::TYPE_CONCEPT, 'title' => '鼻呼吸の習慣']);
        app(KnowledgeEmbedder::class)->embed(KnowledgeNode::all());

        KnowledgeAssistant::fake([
            ['answer' => '回答 1。', 'concepts' => []],
            // AI は類似度の低い順に返すが、画面では高い順に並べる。
            ['answer' => '回答 2。', 'concepts' => [['id' => $sleep->id, 'reason' => '睡眠の理由'], ['id' => $nose->id, 'reason' => '鼻の理由']]],
        ]);
        $this->actingAs($this->owner);

        // 既定（0.7）では、類似度 0.65 の概念は渡さない。
        Livewire::test('knowledge.chat')
            ->assertSet('minSimilarity', 0.7)
            ->assertSee('類似度')
            ->set('question', '鼻詰まりで目が覚めます')
            ->call('ask')
            ->assertHasNoErrors();
        KnowledgeAssistant::assertPrompted(fn (AgentPrompt $prompt) => ! str_contains((string) $prompt->agent->instructions(), '睡眠の質の改善'));

        // 0.6 にすると渡す。おすすめの概念の横に、根拠に選んだときの類似度を高い順に出す。
        $html = Livewire::test('knowledge.chat')
            ->call('newConversation')
            ->set('minSimilarity', 0.6)
            ->set('question', '鼻詰まりで目が覚めます')
            ->call('ask')
            ->assertHasNoErrors()
            ->html();
        $this->assertMatchesRegularExpression('/鼻呼吸の習慣.*:1\.00.*鼻の理由.*睡眠の質の改善.*:0\.65.*睡眠の理由/su', $html);
        KnowledgeAssistant::assertPrompted(fn (AgentPrompt $prompt) => str_contains((string) $prompt->agent->instructions(), '睡眠の質の改善'));

        // 0.6 未満・1 超は受け付けない（入力欄を空にしたときは、既定の 0.7 のまま）。
        foreach ([0.5, 1.1] as $value) {
            Livewire::test('knowledge.chat')
                ->set('minSimilarity', $value)
                ->set('question', '質問')
                ->call('ask')
                ->assertHasErrors('minSimilarity');
        }
    }

    public function test_the_concept_status_can_be_chosen_only_for_all_genres(): void
    {
        $confirmed = KnowledgeNode::factory()->confirmed()->create(['node_type' => KnowledgeNode::TYPE_CONCEPT, 'title' => '確認済みの概念A']);
        $candidate = KnowledgeNode::factory()->create(['node_type' => KnowledgeNode::TYPE_CONCEPT, 'title' => '候補の概念B']);

        KnowledgeAssistant::fake([
            ['answer' => '候補からの回答。', 'concepts' => [['id' => $candidate->id, 'reason' => '候補の理由'], ['id' => $confirmed->id, 'reason' => '確認済みの理由']]],
            ['answer' => 'ジャンルを選んだときの回答。', 'concepts' => []],
        ]);
        $this->actingAs($this->owner);

        // すべてのジャンル：状態を選べ、候補の概念だけが根拠とおすすめになる。
        $chat = Livewire::test('knowledge.chat')
            ->assertSee('概念の状態')
            ->set('status', KnowledgeNode::STATUS_CANDIDATE)
            ->assertSee('候補の概念と、あなたの個人のデータから答えます')
            ->set('question', '質問')
            ->call('ask')
            ->assertHasNoErrors()
            ->assertSee('候補の概念B')
            ->assertDontSee('確認済みの概念A');

        KnowledgeAssistant::assertPrompted(fn (AgentPrompt $prompt) => str_contains((string) $prompt->agent->instructions(), '候補の概念B')
            && ! str_contains((string) $prompt->agent->instructions(), '確認済みの概念A'));
        $this->assertSame(KnowledgeNode::STATUS_CANDIDATE, ConversationMessage::where('role', 'assistant')->sole()->meta[KnowledgeChat::STATUS_META_KEY]);

        // ジャンルを選んでいるときは、状態を選べず、確認済みだけを根拠にする。
        Livewire::test('knowledge.chat', ['genre' => array_key_first(VideoProduction::GENRES)])
            ->set('status', KnowledgeNode::STATUS_CANDIDATE)
            ->assertDontSee('概念の状態')
            ->assertSee('確認済みの概念（')
            ->set('question', '質問')
            ->call('ask')
            ->assertHasNoErrors();
        $this->assertSame(KnowledgeNode::STATUS_CONFIRMED, ConversationMessage::where('role', 'assistant')->latest('created_at')->latest('id')->first()->meta[KnowledgeChat::STATUS_META_KEY]);

        // 知らない状態は受け付けない。
        $chat->set('status', 'unknown')->set('question', '質問')->call('ask')->assertHasErrors('status');
    }

    public function test_no_status_uses_concepts_of_every_status(): void
    {
        $confirmed = KnowledgeNode::factory()->confirmed()->create(['node_type' => KnowledgeNode::TYPE_CONCEPT, 'title' => '確認済みの概念A']);
        $candidate = KnowledgeNode::factory()->create(['node_type' => KnowledgeNode::TYPE_CONCEPT, 'title' => '候補の概念B']);

        KnowledgeAssistant::fake([
            ['answer' => 'すべての状態からの回答。', 'concepts' => [['id' => $candidate->id, 'reason' => '候補の理由'], ['id' => $confirmed->id, 'reason' => '確認済みの理由']]],
        ]);
        $this->actingAs($this->owner);

        $html = Livewire::test('knowledge.chat')->html();
        // 「状態なし」が選択肢の 1 番目。
        $this->assertLessThan(strpos($html, '>確認済み</option>'), strpos($html, '>状態なし</option>'));

        Livewire::test('knowledge.chat')
            ->set('status', KnowledgeChat::STATUS_ANY)
            ->assertSee('すべての状態の概念と、あなたの個人のデータから答えます')
            ->set('question', '質問')
            ->call('ask')
            ->assertHasNoErrors()
            ->assertSee('候補の概念B')
            ->assertSee('確認済みの概念A');

        KnowledgeAssistant::assertPrompted(fn (AgentPrompt $prompt) => str_contains((string) $prompt->agent->instructions(), '候補の概念B')
            && str_contains((string) $prompt->agent->instructions(), '確認済みの概念A'));
    }

    public function test_knowledge_connected_by_confirmed_relations_is_passed_with_the_relations(): void
    {
        config(['services.knowledge_embeddings.enabled' => true]);
        Queue::fake();
        // 「入力画像」を含む文は軸 0、それ以外は軸 2 を向く偽の埋め込み。入口になるのは「入力画像の品質確認」だけ。
        Embeddings::fake(fn (EmbeddingsPrompt $prompt) => array_map(fn (string $text) => $this->vector(str_contains($text, '入力画像') ? 0 : 2), $prompt->inputs));

        $inspiredBy = KnowledgeRelationType::factory()->create(['key' => 'inspired_by', 'label' => '着想元とする']);
        $implements = KnowledgeRelationType::factory()->create(['key' => 'implements', 'label' => '実装する']);
        $related = KnowledgeRelationType::factory()->create(['key' => 'related_to', 'label' => '関連する']);

        $entry = KnowledgeNode::factory()->confirmed()->create(['node_type' => KnowledgeNode::TYPE_CONCEPT, 'title' => '入力画像の品質確認']);
        // 1 段目：設計判断 —着想元とする→ 入口の概念
        $decision = KnowledgeNode::factory()->confirmed()->create(['node_type' => KnowledgeNode::TYPE_DECISION, 'title' => '生成の前に入力画像を確認する', 'description' => 'Runway の失敗を減らす。']);
        $this->edge($decision, $inspiredBy, $entry);
        // 2 段目：実装 —実装する→ 設計判断
        $implementation = KnowledgeNode::factory()->confirmed()->create(['node_type' => KnowledgeNode::TYPE_IMPLEMENTATION, 'title' => '入力画像の検査']);
        $this->edge($implementation, $implements, $decision);
        // 2 段目：入口の概念から関係でたどった概念（おすすめにできる）
        $neighbor = KnowledgeNode::factory()->confirmed()->create(['node_type' => KnowledgeNode::TYPE_CONCEPT, 'title' => '解像度の下限']);
        $this->edge($decision, $related, $neighbor);
        // 3 段目は渡さない。
        $tooFar = KnowledgeNode::factory()->confirmed()->create(['node_type' => KnowledgeNode::TYPE_CONCEPT, 'title' => '3段先の概念']);
        $this->edge($implementation, $related, $tooFar);
        // 候補の関係、廃止のノード、他の利用者の個人のノードは渡さない。
        $this->edge($entry, $related, KnowledgeNode::factory()->confirmed()->create(['node_type' => KnowledgeNode::TYPE_CONCEPT, 'title' => '候補の関係の先']), KnowledgeNode::STATUS_CANDIDATE);
        $this->edge($entry, $related, KnowledgeNode::factory()->create(['node_type' => KnowledgeNode::TYPE_CONCEPT, 'title' => '廃止したノード', 'status' => KnowledgeNode::STATUS_DEPRECATED]));
        $this->edge($entry, $related, KnowledgeNode::factory()->confirmed()->create(['node_type' => KnowledgeNode::TYPE_CONCEPT, 'title' => '他人の個人の概念', 'owner_id' => $this->other->id]));
        app(KnowledgeEmbedder::class)->embed(KnowledgeNode::withoutGlobalScopes()->get());

        // 関係でたどった概念は、根拠の概念（意味の近さで選ぶ入口）には入っていない。
        $entries = app(KnowledgeChatContext::class)->concepts($this->owner, null, ['入力画像の品質確認はどこで使われていますか'])->pluck('title')->all();
        $this->assertSame(['入力画像の品質確認'], $entries);

        KnowledgeAssistant::fake([[
            'answer' => '入力画像の品質確認は、設計判断を通じて実装されています。',
            'concepts' => [['id' => $neighbor->id, 'reason' => '関係でたどった概念']],
        ]]);
        $this->actingAs($this->owner);
        Livewire::test('knowledge.chat')
            ->set('question', '入力画像の品質確認はどこで使われていますか')
            ->call('ask')
            ->assertHasNoErrors()
            ->assertSee('解像度の下限')
            ->assertSee('関係でたどった概念');

        KnowledgeAssistant::assertPrompted(function (AgentPrompt $prompt) use ($entry, $decision, $implementation, $neighbor) {
            $instructions = (string) $prompt->agent->instructions();

            return str_contains($instructions, "{$decision->id}：[設計判断] 生成の前に入力画像を確認する — Runway の失敗を減らす。")
                && str_contains($instructions, "- 生成の前に入力画像を確認する（設計判断、id {$decision->id}） —着想元とする→ 入力画像の品質確認（概念、id {$entry->id}）")
                && str_contains($instructions, "- 入力画像の検査（実装、id {$implementation->id}） —実装する→ 生成の前に入力画像を確認する（設計判断、id {$decision->id}）")
                && str_contains($instructions, "—関連する→ 解像度の下限（概念、id {$neighbor->id}）")
                && ! str_contains($instructions, '3段先の概念')
                && ! str_contains($instructions, '候補の関係の先')
                && ! str_contains($instructions, '廃止したノード')
                && ! str_contains($instructions, '他人の個人の概念');
        });
    }

    public function test_a_conversation_of_another_user_is_not_continued(): void
    {
        KnowledgeAssistant::fake([
            ['answer' => '本人への回答。', 'concepts' => []],
            ['answer' => '他の利用者への回答。', 'concepts' => []],
        ]);

        $this->actingAs($this->owner);
        $conversationId = Livewire::test('knowledge.chat')->set('question', '質問')->call('ask')->get('conversationId');

        $this->actingAs($this->other);
        $chat = app(KnowledgeChat::class);
        $this->assertSame([], $chat->messages($this->other, $conversationId));

        $newId = $chat->ask($this->other, $conversationId, '別の質問');
        $this->assertNotSame($conversationId, $newId);
        $this->assertSame(2, ConversationMessage::where('conversation_id', $conversationId)->count());
    }

    public function test_the_question_history_lists_own_questions_newest_first_and_fills_the_question_box(): void
    {
        KnowledgeAssistant::fake([
            ['answer' => '一つ目の回答。', 'concepts' => []],
            ['answer' => '二つ目の回答。', 'concepts' => []],
            ['answer' => '他の利用者への回答。', 'concepts' => []],
        ]);
        $chat = app(KnowledgeChat::class);

        $this->travelTo(now()->subDay());
        $oldConversationId = $chat->ask($this->owner, null, '古い質問');
        $this->travelBack();
        // 別の会話の質問も、履歴に出す。
        $newConversationId = $chat->ask($this->owner, null, '新しい質問');
        $chat->ask($this->other, null, '他の利用者の質問');

        $history = $chat->questionHistory($this->owner);
        $this->assertSame(['新しい質問', '古い質問'], array_column($history, 'text'));

        $this->actingAs($this->owner);
        $component = Livewire::test('knowledge.chat')
            ->assertSee('質問履歴')
            ->assertSet('conversationId', $newConversationId)
            ->assertDontSee('古い質問')
            ->call('toggleHistory')
            ->assertSeeHtmlInOrder(["useHistory('{$history[0]['id']}')", "useHistory('{$history[1]['id']}')"])
            ->assertSee('古い質問')
            ->assertDontSee('他の利用者の質問')
            // クリックすると、質問欄に入り、その質問の会話に切り替わって前回の回答が出る。
            ->call('useHistory', $history[1]['id'])
            ->assertSet('question', '古い質問')
            ->assertSet('showHistory', false)
            ->assertSet('conversationId', $oldConversationId)
            ->assertSee('一つ目の回答。')
            ->assertDontSee('二つ目の回答。');

        // 他の利用者の質問は、質問欄に入らず、会話も切り替わらない。
        $othersId = ConversationMessage::where('participant_id', $this->other->id)->where('role', 'user')->value('id');
        $component->set('question', '')->call('useHistory', $othersId)
            ->assertSet('question', '')
            ->assertSet('conversationId', $oldConversationId)
            ->assertDontSee('他の利用者への回答。');
    }

    public function test_the_graph_can_be_asked_with_or_without_code(): void
    {
        $concept = KnowledgeNode::factory()->confirmed()->create(['node_type' => KnowledgeNode::TYPE_CONCEPT, 'title' => '入力画像の品質確認', 'description' => '生成の前に入力画像を確かめる。']);
        $implementation = KnowledgeNode::factory()->confirmed()->create(['node_type' => KnowledgeNode::TYPE_IMPLEMENTATION, 'title' => '入力画像の検査']);
        $k = fn (KnowledgeNode $node) => 'http_localhost_knowledge_'.$node->id;

        // 実装 —実装する→ 概念、実装 → コード（InputImageChecker）、コード —calls→ Http（コードどうし）。
        $path = tempnam(sys_get_temp_dir(), 'graph').'.json';
        file_put_contents($path, json_encode([
            'nodes' => [
                ['id' => $k($concept), 'label' => '[概念] 入力画像の品質確認', 'file_type' => 'concept'],
                ['id' => $k($implementation), 'label' => '[実装] 入力画像の検査', 'file_type' => 'concept'],
                ['id' => 'app_checker', 'label' => 'InputImageChecker', 'file_type' => 'code', 'source_file' => 'app/Services/Runway/InputImageChecker.php', 'source_location' => 'L12'],
                ['id' => 'app_http', 'label' => 'HttpClientForRunway', 'file_type' => 'code', 'source_file' => 'app/Services/Runway/HttpClientForRunway.php', 'source_location' => 'L8'],
            ],
            'links' => [
                ['source' => $k($implementation), 'target' => $k($concept), 'relation' => 'knowledge_implements', 'confidence' => 'EXTRACTED'],
                ['source' => $k($implementation), 'target' => 'app_checker', 'relation' => 'knowledge_implemented_in', 'confidence' => 'EXTRACTED'],
                ['source' => 'app_checker', 'target' => 'app_http', 'relation' => 'calls', 'confidence' => 'INFERRED'],
            ],
        ]));
        config(['services.knowledge_graph.json' => $path]);

        GraphAssistant::fake([
            ['answer' => '入力画像の品質確認は InputImageChecker で実装されています。', 'nodes' => [['ref' => 'n1', 'reason' => '入口'], ['ref' => 'n2', 'reason' => '次に見る'], ['ref' => 'n99', 'reason' => '一覧にない']]],
            ['answer' => '知識だけの回答です。', 'nodes' => []],
        ]);
        $this->actingAs($this->owner);

        // コード：概念の名称と、質問の英字の名前（InputImageChecker）が入口。コードどうしの関係もたどる。
        $chat = Livewire::test('knowledge.chat')
            ->set('question', '入力画像の品質確認は InputImageChecker からどこを呼んでいますか')
            ->call('askGraph')
            ->assertHasNoErrors()
            ->assertSee('グラフから回答（コード）')
            ->assertSee('入力画像の品質確認は InputImageChecker で実装されています。')
            ->assertDontSee('一覧にない');

        GraphAssistant::assertPrompted(fn (AgentPrompt $prompt) => str_contains($instructions = (string) $prompt->agent->instructions(), 'HttpClientForRunway')
            && str_contains($instructions, 'app/Services/Runway/InputImageChecker.php L12')
            && str_contains($instructions, '生成の前に入力画像を確かめる。')
            && str_contains($instructions, '（INFERRED：推測）'));

        $answer = ConversationMessage::where('agent', GraphAssistant::class)->where('role', 'assistant')->latest('id')->first();
        $this->assertTrue($answer->meta[KnowledgeChat::GRAPH_META_KEY]['with_code']);
        $this->assertCount(2, $answer->meta[KnowledgeChat::GRAPH_META_KEY]['refs']);

        // 同じ会話に続き、質問の履歴にも出る。
        $this->assertSame($chat->get('conversationId'), app(KnowledgeChat::class)->latestConversationId($this->owner));
        $this->assertSame('入力画像の品質確認は InputImageChecker からどこを呼んでいますか', app(KnowledgeChat::class)->questionHistory($this->owner)[0]['text']);

        // 知識：知識の関係だけをたどるので、コードどうしの先（HttpClientForRunway）は渡さない。
        $chat->set('graphScope', 'knowledge')
            ->set('question', '入力画像の品質確認は InputImageChecker からどこを呼んでいますか')
            ->call('askGraph')
            ->assertHasNoErrors()
            ->assertSee('グラフから回答（知識）');

        GraphAssistant::assertPrompted(fn (AgentPrompt $prompt) => str_contains($instructions = (string) $prompt->agent->instructions(), 'InputImageChecker')
            && ! str_contains($instructions, 'HttpClientForRunway'));

        // 合うノードがなければ AI に聞かない。
        $chat->set('question', 'こんにちは')->call('askGraph')->assertHasErrors('question')->assertSee('質問に合うノードがグラフに見つかりませんでした');
    }

    private function edge(KnowledgeNode $source, KnowledgeRelationType $type, KnowledgeNode $target, string $status = KnowledgeNode::STATUS_CONFIRMED): KnowledgeEdge
    {
        return KnowledgeEdge::factory()->create([
            'source_node_id' => $source->id,
            'target_node_id' => $target->id,
            'relation_type_id' => $type->id,
            'status' => $status,
        ]);
    }

    /**
     * 軸 $axis の方向を向いた 1536 次元のベクトル。
     *
     * @return list<float>
     */
    private function vector(int $axis): array
    {
        $vector = array_fill(0, 1536, 0.0);
        $vector[$axis] = 1.0;

        return $vector;
    }

    /**
     * 軸 0 の方向との類似度（コサイン）が $similarity になる 1536 次元の単位ベクトル。
     *
     * @return list<float>
     */
    private function mixed(float $similarity): array
    {
        $vector = array_fill(0, 1536, 0.0);
        $vector[0] = $similarity;
        $vector[1] = sqrt(1 - $similarity ** 2);

        return $vector;
    }
}
