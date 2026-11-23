`code_changes`（開発エージェントのコード変更の記録）の項目です。このテーブルには、テーブルにも列にもコメントがありません。そのため用途は、[CodeChangeApplier.php](vscode-webview://1hl8o19mkknaidqukta1uquvff2c8nh5902j84q4scls9q8q6vrf/app/Services/CodeAgent/CodeChangeApplier.php) と [CodeChange.php](vscode-webview://1hl8o19mkknaidqukta1uquvff2c8nh5902j84q4scls9q8q6vrf/app/Models/CodeChange.php) での使われ方から書きました。型と空の可否は開発用 DB の列定義です。

AI のエージェント（`CodeFixer`）がコードを書き換えようとするたびに、1 回ずつ 1 行残します。書き換えは tree-sitter で構文を確かめてから行い、構文が壊れる変更は書き込まずに「却下」として残します。

|項目名|型|空|用途|
|---|---|---|---|
|id|bigint|不可|変更の ID|
|path|varchar(255)|不可|書き換えたファイルの、プロジェクトのルートからの相対パス。`.php`・`.blade.php` で、`config('code_agent.allowed_paths')` の中のものだけ（絶対パス・`..` は断る）|
|language|varchar(16)|不可|構文を確かめた言語（`AstValidator::languageFor` がパスから決める）|
|status|varchar(16)|不可|結果。applied（書き込んだ）／rejected（構文のエラーで書き込まなかった）。索引あり|
|reason|text|不可|変更の理由（エージェントの説明）|
|diff|text|不可|変更前と変更後の差分（unified diff の形）|
|ast_errors|json|可|変更後のコードの構文のエラー。rejected の理由になる|
|symbols_added|json|可|変更で増えたシンボル（クラス・メソッドなど）|
|symbols_removed|json|可|変更で消えたシンボル|
|tool_call_id|varchar(255)|可|エージェントのツール呼び出しの ID（どの呼び出しによる変更か）|
|created_at|timestamp|可|作成日時|
|updated_at|timestamp|可|更新日時|

**使われているところ**

- **作る**：`php artisan code-agent:run "指示"`（[RunCodeAgent.php](vscode-webview://1hl8o19mkknaidqukta1uquvff2c8nh5902j84q4scls9q8q6vrf/app/Console/Commands/RunCodeAgent.php)）。CodeFixer のエージェントに変更を頼み、終わったら、その間にできた変更を表で出す。
- **見る**：管理画面の `/admin/code-changes`（一覧と詳細。[CodeChangeController.php](vscode-webview://1hl8o19mkknaidqukta1uquvff2c8nh5902j84q4scls9q8q6vrf/app/Http/Controllers/Admin/CodeChangeController.php)）。

開発用 DB には、まだ 1 行もありません（このコマンドはまだ使われていません）。

ほかのテーブルにそろえて、このテーブルにもコメントを付けたい場合は、コメントだけのマイグレーションを作ります。