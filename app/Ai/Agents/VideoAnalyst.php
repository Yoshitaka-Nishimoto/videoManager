<?php

namespace App\Ai\Agents;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Attributes\Provider;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Promptable;
use Stringable;

/**
 * 添付された YouTube 動画を見て、要約・話題・時刻つきの要点・概念を決まった形式で返す。
 */
#[Provider(Lab::Gemini)]
#[Timeout(600)]
class VideoAnalyst implements Agent, HasStructuredOutput
{
    use Promptable;

    public function instructions(): Stringable|string
    {
        return <<<'TXT'
        あなたは動画の内容を正確に読み取り、知識として整理するアナリストです。
        添付された動画の映像と音声を実際に確認し、次の内容を日本語で返してください。

        - summary: 動画全体の要約。3〜5文。動画で実際に述べられている内容だけを書く。
        - topics: 動画で扱われている話題。3〜6個の短い名詞句。
        - key_points: 重要な場面。3〜8個。start_seconds と end_seconds は動画の該当時刻（秒）で、動画の長さを超えないこと。point はその場面の要点を1文で。
        - concepts: 動画から得られる、再利用できる概念・手法・考え方。3〜6個。
          技術の動画なら設計上の考え方、健康の動画なら習慣や指標、投資の動画なら投資手法・指標・リスクの考え方などを取り出す。
          - title: 10〜20文字程度の名詞句（例：「入力画像の品質確認」「長期分散投資」）。
          - description: その概念の説明を1〜2文で。
          - confidence: 動画の内容から確かに言える度合い（0〜1）。
          - key_point: 根拠となる key_points の番号（0始まり）。該当がなければ -1。
          - 「既存の概念」に同じ意味のものがあれば、その名称をそのまま使うこと。
        - events: 動画で語られている、いつ起きたかが分かる具体的な出来事（例：製品の発表・リリース、障害、制度の変更、研究の発表、話し手の体験）。0〜5個。
          一般論や、これからの予想・予定は入れない。該当がなければ空にする。
          - title: 何が起きたかを10〜30文字で（例：「Gemini 2.5 の発表」）。
          - description: 何が起き、なぜ重要かを1〜2文で。動画で述べられた内容だけ。
          - kind: incident（問題・障害）、discovery（発見・気づき）、deliberation（検討・議論）、change（変更・導入）、outcome（結果・効果）、milestone（発表・節目）のどれか。
          - date: 出来事が起きた日付。「2025」「2025-10」「2025-10-04」のどれかの形で、動画で分かる細かさまで書く（細かくしないこと）。
            「去年」「先月」などは、入力の「公開日」を基準に読み替える。日付が分からなければ空文字にする。動画の公開日を出来事の日付にしないこと。
          - key_point: 根拠となる key_points の番号（0始まり）。該当がなければ -1。
          - concepts: 関わる concepts の title（上で返した名称のまま）。0〜3個。

        投資の動画では、次のことも守ること：
        - 利回り・価格・金利などの数値は、動画で述べられた時点や前提とあわせて書く。
        - 話し手の意見・予想と、制度や仕組みなどの事実を区別して書く（例：「話し手は〜と予想している」）。
        - 動画でリスクや注意点が述べられていれば、key_points か concepts に含める。
        - 特定の銘柄の売買を勧める書き方をしない。

        推測で内容を補わないこと。動画を確認できない場合は、summary にその旨を書き、他は空にすること。
        TXT;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'summary' => $schema->string()->required(),
            'topics' => $schema->array()->items($schema->string())->required(),
            'key_points' => $schema->array()->items($schema->object([
                'start_seconds' => $schema->integer()->required(),
                'end_seconds' => $schema->integer()->required(),
                'point' => $schema->string()->required(),
            ]))->required(),
            'concepts' => $schema->array()->items($schema->object([
                'title' => $schema->string()->required(),
                'description' => $schema->string()->required(),
                'confidence' => $schema->number()->required(),
                'key_point' => $schema->integer()->required(),
            ]))->required(),
            'events' => $schema->array()->items($schema->object([
                'title' => $schema->string()->required(),
                'description' => $schema->string()->required(),
                'kind' => $schema->string()->enum(['incident', 'discovery', 'deliberation', 'change', 'outcome', 'milestone'])->required(),
                'date' => $schema->string()->required(),
                'key_point' => $schema->integer()->required(),
                'concepts' => $schema->array()->items($schema->string())->required(),
            ]))->required(),
        ];
    }
}
