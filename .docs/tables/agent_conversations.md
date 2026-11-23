`agent_conversations`（AI 会話）の項目です。型・空の可否・用途は開発用 DB の列定義とコメントから取り、知識への質問（[KnowledgeChat.php](vscode-webview://1hl8o19mkknaidqukta1uquvff2c8nh5902j84q4scls9q8q6vrf/app/Services/Knowledge/KnowledgeChat.php)）での使われ方を補いました。

Laravel AI SDK（`laravel/ai`）が作るテーブルで、会話 1 件ごとに 1 行あります。1 回ごとのやりとり（質問と回答）は `agent_conversation_messages` に入ります。

|項目名|型|空|用途|
|---|---|---|---|
|id|varchar(36)|不可|会話の ID（UUID）。`agent_conversation_messages.conversation_id` がこれを指す|
|participant_type|varchar(255)|可|会話している相手の種類。今は `App\Models\User`|
|participant_id|bigint|可|会話している利用者の ID。本人の会話だけを続ける・開けるようにするのに使う（`KnowledgeChat::belongsTo`）。他の利用者の会話 ID を渡されたら、新しい会話にする|
|title|varchar(255)|不可|会話の題名。SDK が最初の質問から AI で作る（`config('ai.conversations.generate_title')`。テストでは止めている）。例「ソロプレーナーの仕組み化概念」|
|created_at|timestamp|可|作成日時（最初の質問の日時）|
|updated_at|timestamp|可|更新日時（最後にやりとりした日時）。質問欄を開いたときに、本人の最新の会話の続きを出すのに使う（`latestConversationId`）|

**索引と外部キー**

- 索引：`(participant_type, participant_id, updated_at)`。本人の最新の会話を探すのに使う。
- 外部キー：ありません（SDK のテーブルのため）。
    - 利用者を消しても、会話は自動では消えません。
    - 会話を消しても、メッセージは自動では消えません。

**会話の画面にかかわる決まり**

- **どの会話か**：エージェントのクラス（`KnowledgeAssistant`）は、このテーブルではなくメッセージの `agent` にあります。そのため、どのエージェントとの会話かは、メッセージから決まります。
- **AI に渡す履歴**：直近の 20 件だけです（`KnowledgeAssistant::maxConversationMessages`）。

**今のデータ**

開発用 DB には 8 件あり、利用者 3 人の会話です。どれも知識への質問の会話です。