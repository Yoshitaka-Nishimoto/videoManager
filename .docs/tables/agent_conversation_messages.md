`agent_conversation_messages`（AI 会話のメッセージ）の項目です。テーブル名は `agent_conversation_messages`（末尾に s が付きます）です。型・空の可否・用途は開発用 DB の列定義とコメントから取り、実際のデータと知識への質問での使われ方を補いました。

Laravel AI SDK（`laravel/ai`）が作るテーブルで、会話の 1 回ごとのやりとり（質問と回答）を 1 行ずつ残します。会話そのものは `agent_conversations` にあります。

|項目名|型|空|用途|
|---|---|---|---|
|id|varchar(36)|不可|メッセージの ID（UUID）|
|conversation_id|varchar(36)|不可|どの会話か（`agent_conversations.id`）。索引あり|
|participant_type|varchar(255)|可|会話している相手の種類。今は `App\Models\User`|
|participant_id|bigint|可|会話している利用者の ID。本人の会話だけを続ける・表示するのに使う|
|agent|varchar(255)|不可|エージェントのクラス。今は `App\Ai\Agents\KnowledgeAssistant`（知識への質問）だけ|
|role|varchar(25)|不可|発言者。user（利用者の質問）／assistant（AI の回答）／tool（ツールの結果）|
|content|text|不可|本文。質問の文、または回答（知識への質問では JSON。`answer` と、おすすめの概念の `concepts`）|
|attachments|text|不可|添付ファイル（JSON）。今はすべて空（`[]`）|
|steps|text|不可|AI の処理の段階（JSON）。回答に至るまでの出力・ツールの呼び出し|
|usage|text|不可|トークンの使用量（JSON。`input_tokens`・`output_tokens`・キャッシュなど）|
|meta|text|不可|付加情報（JSON）。下の表|
|status|varchar(25)|不可|状態。今はすべて completed|
|created_at|timestamp|可|作成日時。会話の表示の順に使う|
|updated_at|timestamp|可|更新日時|

**meta に入るもの（AI の回答の行）**

|キー|入れるところ|内容|
|---|---|---|
|provider・model|SDK|回答した AI とモデル（例 gemini・gemini-3.5-flash-lite）|
|citations|SDK|引用元（今は空）|
|concept_similarities|`KnowledgeChat`|根拠に選んだ概念の類似度（概念の id → 0〜1）。おすすめの概念の横の `:0.75` に使う|
|concept_status|`KnowledgeChat`|根拠にした概念の状態。おすすめの概念をその状態のものに絞る|

**索引と外部キー**

- 索引：`conversation_id`、`(conversation_id, participant_type, participant_id, updated_at)`、`(participant_type, participant_id, agent)`。
- 外部キー：このテーブルから出るものはありません（SDK のテーブルのため）。
- このテーブルを指すもの：`knowledge_sources.agent_conversation_message_id`（メッセージを消すと空になる）。会話を出典にする機能はまだないので、今は使われていません。

**今のデータ**

開発用 DB には 40 行あり、すべて知識への質問のものです（質問 20 件・回答 20 件）。