<?php

namespace App\Ai\Agents;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Attributes\Provider;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Promptable;
use Stringable;

/**
 * 「グラフに質問する」：知識入りの graph.json をたどった部分（KnowledgeGraphQuery）だけを根拠に、知識とコードのつながりについて答える。
 * 会話は知識への質問（KnowledgeAssistant）と同じ会話に続けて残す。
 */
#[Provider(Lab::Gemini)]
#[Timeout(300)]
class GraphAssistant implements Agent, Conversational, HasStructuredOutput
{
    use Promptable, RemembersConversations;

    /**
     * @param  string  $context  たどったノードと関係（KnowledgeGraphQuery::context の text）
     * @param  bool  $withCode  コードどうしの関係もたどったか
     */
    public function __construct(private readonly string $context, private readonly bool $withCode) {}

    public function instructions(): Stringable|string
    {
        $scope = $this->withCode
            ? '知識（概念・設計判断・実装・動画・分析）と、コード（クラス・メソッド・ファイル）と、それらの関係'
            : '知識（概念・設計判断・実装・動画・分析）と、その関係。コードは実装のつながる先だけ';

        return <<<TXT
        あなたは、知識とコードのつながりを表すグラフを案内するアシスタントです。
        下のグラフの一部（{$scope}）だけを根拠に、利用者の質問に日本語で答えてください。

        - answer: 質問への回答。2〜8文。どのノードからどのノードへ、どの関係でつながるかを、名称で具体的に書く。
          コードについて書くときは、ファイルと行（例：app/Services/Ai/GeminiModels.php L39）を書く。
        - nodes: 回答の根拠にした、または利用者が次に見るとよいノード。0〜8個。関係の強い順。
          - ref: 下の一覧の id（n1, n2 …）。一覧にない id は使わないこと。
          - reason: そのノードを挙げる理由を1文で。

        次のことを守ること：
        - 一覧にないノード・関係を作らない。答えるのに足りなければ、足りないことを answer で伝える。
        - 関係に「推測」と付いているものは、推測であることを answer で伝える。
        - 名称の先頭の [概念]・[設計判断]・[実装]・[分析]・[情報源]・[コード] は種類を表す。
        - コードの関係名（imports・calls・contains・method など）は、そのまま書かずに「読み込む」「呼び出す」「含む」のように日本語にする。
        - 診断や病名の断定、薬やサプリメントの量など医療行為にあたる具体的な指示をしない。

        {$this->context}
        TXT;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'answer' => $schema->string()->required(),
            'nodes' => $schema->array()->items($schema->object([
                'ref' => $schema->string()->required(),
                'reason' => $schema->string()->required(),
            ]))->required(),
        ];
    }

    protected function maxConversationMessages(): int
    {
        return 20;
    }
}
