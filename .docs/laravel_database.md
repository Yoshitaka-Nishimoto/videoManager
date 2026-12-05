# 私は欲張りで ビデオマネージャーの中に 複数のものを入れすぎた 
## 1.ララベル13 ライブワイヤー  のシステムに  グラフィティ  によるソースコード解析 
## 2.アプリケーション 用には ポストグレスを中心に knowledge_nodes tableに エンベディング 項目に ベクトルデータを入れ 知識検索 ができるようにした。

### 私は システム全体を把握できずにいる 私は 理解したい 現状の 仕組みを 。
 私はこのシステムから  これからのシステムの方向性 aiの方向性 うまくやる 行動方針などを 知識を得たいと考えている .
## データベース　laravel
### テーブル名のアルファベット順に、テーブル名、テーブル用途説明を表にしてください。

a: AI関連

c: cache関連

j: job関連

k: knowlede関連

m:  mechanism関連

pa: パス　認証関連

pr : production関連

r : runway関連

u: user関連

p : production関連

v : video 関連

a: AI関連

c: cache関連

j: job関連

k: knowlede関連

m:  mechanism関連

pa: パス　認証関連

pr : production関連

r : runway関連

u: user関連

p : production関連

v : video 関連

| **テーブル名**                       | **用途**                                                       |
| ------------------------------- | ------------------------------------------------------------ |
| [agent_conversation_messages](tables/agent_conversation_messages.md) | AI 会話のメッセージ（知識への質問などの、1 回ごとのやりとり）                            |
| [agent_conversations](tables/agent_conversations.md) | AI 会話（会話 1 件ごと。Laravel AI SDK）                               |
| [ai_usage_logs](tables/ai_usage_logs.md)   | AI 使用量（モデル別・機能別のトークン、推定費用、成否）                                |
| [cache](tables/cache.md)                       | ※ Laravel のキャッシュ（CACHE_STORE=database）                       |
| cache_locks                     | ※ キャッシュのロック                                                  |
| [code_changes](tables/code_changes.md)                | ※ 開発エージェントのコード変更案（対象のファイル・言語・状態・理由・差分・AST の検査結果・追加/削除したシンボル） |
| failed_jobs                     | ※ 失敗したキューのジョブ                                                |
| job_batches                     | ※ キューのジョブのまとまり（バッチ）                                          |
| jobs                            | ※ 待っているキューのジョブ（分析・埋め込み・音声の取り出しなど）                            |
| [[knowledge_code_links]]        | 実装とコードの対応（パス・シンボル・行・graphify のノード ID）                        |
| [[knowledge_edges](tables/knowledge_edges.md)]             | 知識エッジ（ノードどうしの関係）                                             |
| [[knowledge_nodes](tables/knowledge_nodes.md)]             | 知識ノード（動画・分析・概念・設計判断・実装）                                      |
| [[knowledge_relation_types](tables/knowledge_relation_types.md)]    | 関係の種類（分析から抽出した・実装する・前提となる など）                                |
| [[knowledge_revisions](tables/knowledge_revisions.md)]         | 知識の変更履歴                                                      |
| [[knowledge_sources ]]          | 知識の出典（動画・分析・時刻・抜き書き）                                         |
| [[mechanism_findings]]         | 仕組みの前提条件・不足情報・判断点                                            |
| [[mechanism_rounds]]            | 仕組みのループの周                                                    |
| [[mechanism_sources]]           | 仕組みに使った根拠（知識・Web）                                            |
| [[mechanisms]]                  | 仕組み（目標から設計する仕組み）                                             |
| migrations                      | ※ 実行済みのマイグレーションの記録                                           |
| passkeys                        | ※ パスキー（WebAuthn）でのログイン（Fortify）                              |
| password_reset_tokens           | ※ パスワード再設定用のトークン                                             |
| [[production_assets]]           | 制作の素材（人が用意したもの）                                              |
| [[production_plans]]            | 制作案                                                          |
| [[production_renders]]          | Remotion の書き出し                                               |
| [[production_scenes]]           | 制作案の場面                                                       |
| [[runway_task_inputs]]          | Runway に渡した素材                                                |
| [[runway_task_outputs]]         | Runway の生成物                                                  |
| [[runway_tasks]]                | Runway の生成依頼                                                 |
| [sessions](tables/sessions.md)  | ※ ログインのセッション（SESSION_DRIVER=database）                        |
| users                           | ※ 利用者                                                        |
| [[video_analyses]]              | 動画分析（分析の版 1 つごと）                                             |
| [[video_productions]]           | 動画制作                                                         |

## 今の DB の構造を直接読み取る（psql）

Sail の PostgreSQL コンテナ（`pgsql`）で psql を動かすと、今の DB のスキーマを読み取れる。Claude にも「psql で今の DB を見て」と頼めば、読み取りだけで調べられる。

`graphify-out/postgres/graph.json` は作った時点のスキーマで、テーブルどうしの外部キーのつながりしか入らない。列・型・索引・`ON DELETE` の動作・今の状態は、psql で DB に直接聞く。

WSL のプロジェクトのルート（`~/video_manager`）で、Sail を起動した状態で実行する。

```bash
vendor/bin/sail psql                                # 対話で入る（DB は laravel）
docker compose exec -T pgsql psql -U sail -d laravel -c '\dt'   # コマンドを 1 つだけ実行する
```

| 知りたいこと | psql のコマンド |
| --- | --- |
| テーブルの一覧 | `\dt` |
| テーブルの列・型・索引・外部キー | `\d テーブル名`（例：`\d knowledge_nodes`） |
| 関数の一覧（pgvector の関数を含む） | `\df` |
| 入っている拡張（pgvector など） | `\dx` |
| 外部キーの一覧 | `information_schema.table_constraints` で `constraint_type = 'FOREIGN KEY'` を引く |

Laravel から見るなら `vendor/bin/sail artisan db:show`、`vendor/bin/sail artisan db:table テーブル名` も使える。

- 読み取りだけにする。データやスキーマを変えるのはマイグレーションで行う（正本はマイグレーション）。
- マイグレーションを実行した後は、DB スキーマのグラフも作り直す（`public_docs/design.md` の「DB スキーマのグラフ」）。



