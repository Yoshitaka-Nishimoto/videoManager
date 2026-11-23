`knowledge_sources`（知識の出典）の項目です。型・空の可否・用途は開発用 DB の列定義とコメントから取り、[KnowledgeCandidateWriter.php](vscode-webview://1hl8o19mkknaidqukta1uquvff2c8nh5902j84q4scls9q8q6vrf/app/Services/Knowledge/KnowledgeCandidateWriter.php) と [KnowledgeSource.php](vscode-webview://1hl8o19mkknaidqukta1uquvff2c8nh5902j84q4scls9q8q6vrf/app/Models/KnowledgeSource.php) での使われ方を補いました。

ノードやエッジ（関係）が「どの動画・分析・会話のどこにもとづくか」を残すテーブルです。知識の画面の左側（根拠）に表示されます。

|項目名|型|空|用途|
|---|---|---|---|
|id|bigint|不可|出典の ID|
|sourceable_type|varchar(255)|不可|出典を持つものの種類。`App\Models\KnowledgeNode`（ノード）か `App\Models\KnowledgeEdge`（エッジ）。外部キーではない|
|sourceable_id|bigint|不可|出典を持つノード・エッジの ID。sourceable_type と組で索引あり|
|video_id|bigint（videos を参照）|可|元の情報源（動画・Web ページ・ファイル）。情報源の削除を止める（restrict）。索引あり|
|video_analysis_id|bigint（video_analyses を参照）|可|どの分析の版から出たか。分析の削除を止める（restrict）。索引あり|
|agent_conversation_message_id|varchar(36)（agent_conversation_messages を参照）|可|根拠にした AI 会話のメッセージ。メッセージを消すと空になる。索引あり|
|start_seconds|integer|可|動画の該当時刻（開始、秒）。知識の画面から、YouTube のその時刻へ飛べる|
|end_seconds|integer|可|動画の該当時刻（終了、秒）|
|excerpt|text|可|引用・抜き書き。分析の注目する項目と、Web ページ・ファイルでは本文からの引用（時刻の代わり）|
|created_by|bigint（users を参照）|可|登録した人。AI の分析が作った出典は空。利用者を消すと空になる|
|created_at|timestamp|可|作成日時|
|updated_at|timestamp|可|更新日時|
|owner_id|bigint（users を参照）|可|持ち主。登録時に自動で決まる（個人の情報源の出典、または個人のノード・エッジの出典なら、その持ち主）。空なら共有。利用者の削除を止める（restrict）|

**今のデータの使われ方**

開発用 DB の 840 行は、すべて**エッジの出典**です。分析のときに AI が作った、概念 —分析から抽出した→ 分析 の関係（`extracted_from`）についたものです。

|項目|値の入っている行|
|---|---|
|video_id・video_analysis_id|840 / 840|
|excerpt|835 / 840|
|start_seconds|814 / 840（YouTube の動画。Web ページなどは時刻がない）|
|agent_conversation_message_id|0 / 840（会話を出典にする機能はまだない）|

ノードを直接指す出典は 0 行です。そのため「概念の出典」とは、実際には概念から出る関係（`extracted_from`）についた出典のことです。概念の埋め込みの元にする出典の動画のタイトルも、完全な破棄で「ほかに出典があるか」を確かめるときも、この関係の出典を見ています。

**出典が変わったとき**

出典を作る・消すと、関係する概念の埋め込みを作り直すジョブを入れます（`EmbedKnowledgeNodes`）。出典の動画のタイトルが、概念の埋め込みの元の文に入っているためです。