# Livewire 4 
## page resources\views\pages
## make livewire:   --sfc --mfc --class

① ボタンからメソッドまで
wire:click="analyze" は、Livewire の決まった書き方で「押したら、このコンポーネントの analyze() メソッドを呼ぶ」という意味です。

押すと、ブラウザの Livewire（JavaScript）が、Livewire 専用の経路 POST /livewire-47d02966/update に送ります。
この経路は Livewire のパッケージが自分で登録します（php artisan route:list --path=livewire で見えます）。
送るものは「どの画面か（今の状態のスナップショット）」と「呼ぶメソッド名 analyze」です。
サーバーの Livewire が、画面のコンポーネント（videos/⚡show.blade.php）を元の状態に戻します。$video は DB から読み直します。そのうえで analyze() を実行します。
実行が終わると、画面の HTML を作り直して返します。ブラウザは変わった部分だけを差し替えます。
routes/web.php にあるのは、画面を最初に開く経路 Route::livewire('videos/{video}', 'pages::videos.show') だけです。ボタンの操作はすべて、/livewire-…/update の 1 つの経路を通ります。

② analyze() からあと

analyze()                                   画面のコンポーネント（131 行目）
 └ RequestVideoAnalysis::handle()           app/Actions/Videos/RequestVideoAnalysis.php
    ├ 動画の行をロックし、分析中（queued / running）なら断る
    │   → AnalysisAlreadyRunningException →「この動画は分析中です…」を画面に出す
    ├ video_analyses に新しい版を作る（status = queued、version = 最大＋1）
    └ AnalyzeVideo::dispatch()->afterCommit()  確定してからキュー（jobs テーブル）に入れる
       ↓（ここで画面にはすぐ返る。分析は待たない）
キューのワーカー（sail artisan queue:listen）
 └ AnalyzeVideo::handle()                   app/Jobs/AnalyzeVideo.php
    ├ status = running、progress = 5
    ├ VideoAnalyzer::analyze()              .env の VIDEO_ANALYZER=gemini なので GeminiVideoAnalyzer
    │   （YouTube は Gemini が URL のまま見る。進み具合を progress に書く。AI 使用量も記録）
    └ 1 つのトランザクションで
       ├ status = completed、要約・内容・使ったモデル・本文などを保存
       ├ videos.summary を更新
       └ KnowledgeCandidateWriter::writeAnalysis()  動画・分析ノードと、概念の候補（extracted_from）＋出典を作る
   失敗したら failed() → status = failed、エラーの文を保存（自動ではやり直さない。$tries = 1）
③ 画面の進み具合
分析中（queued / running の版がある）あいだは、画面のいちばん外の <div> に wire:poll.2s が付きます（238 行目）。

進み具合の表示：2 秒ごとに同じ /livewire-…/update へ送って画面を作り直し、分析の状態と進み具合（progress）を表示し直します。
終わったあと：完了・失敗すると isAnalyzing が false になり、wire:poll が外れます。そこで更新が止まります。
注意
キューのワーカーが動いていないと、分析は queued のまま始まりません。ワーカーは ./vendor/bin/sail artisan queue:listen、または sail artisan dev で起動します。