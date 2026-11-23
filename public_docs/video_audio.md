# 情報源の音声（WAV）

情報源の詳細（`/videos/{id}`）の「音声（WAV）」の欄から、YouTube の動画の音声だけを取り出して保存する。
Web ページ・個人のファイルには出さない（`Video::canExtractAudio()`：`youtube_id` があるものだけ）。

## 流れ

1. 「音声を取り出す（WAV）」を押すと、`RequestAudioExtraction` が `videos.audio_status` を `queued` にし、ジョブ `ExtractVideoAudio` をキュー（通常の接続）に入れる。取り出し中は重ねて入れない。
2. ジョブが `YouTubeAudioExtractor` を呼ぶ。
   - **yt-dlp** で音声だけを取得する（`--format bestaudio/best --no-playlist`。映像は取得しない）。作業用のフォルダ（local ディスクの `tmp/audio/…`）に置く。
   - **ffmpeg** で WAV（16 ビット PCM、既定 44,100 Hz・モノラル）にする。
   - local ディスク（`storage/app/private`）の `videos/audio/voiceid_{id}.wav` に置き換え、作業用のフォルダを消す。`{id}` は `videos.id`（画面の URL の `/videos/{id}` と同じ）。
3. 画面は取り出し中、2 秒ごとに更新する。終わると再生欄とダウンロードのリンクが出る。失敗したときは理由（yt-dlp・ffmpeg のエラーの最後の数行）を出す。
4. 音声は `GET /videos/{id}/audio`（`VideoAudioController`、ログインが必要）で返す。`?download=1` で保存用（ファイル名 `voiceid_{id}.wav`）。本人だけの情報源は、他の人には 404。

取り出し直すと上書きする（履歴は残さない）。変換の途中で失敗しても、前の音声は残る。
自動ではやり直さない（`$tries = 1`。失敗の多くは非公開・地域制限など動画側の理由のため）。

WAV は大きい（44,100 Hz・モノラルで 1 時間あたり約 300 MB）。

## 列（videos）

| 列 | 型 | 内容 |
|---|---|---|
| audio_status | string(16), null | `queued` / `running` / `completed` / `failed`。空なら未実行 |
| audio_path | string, null | 音声の保存先（local ディスクの中のパス） |
| audio_error | text, null | 失敗したときの理由 |
| audio_extracted_at | timestamp, null | 取り出した日時（URL の `?v=` にも使う） |

## 設定（`config/services.php` の `video_audio`、`.env`）

| .env | 既定 | 内容 |
|---|---|---|
| `YT_DLP_BINARY` | `storage/app/tools/yt-dlp` | yt-dlp の場所。名前だけ（`yt-dlp`）なら PATH から探す |
| `YT_DLP_JS_RUNTIMES` | `node` | yt-dlp が YouTube の取得に使う JavaScript の実行環境（コンテナには Node.js がある） |
| `FFMPEG_BINARY` | `ffmpeg` | ffmpeg（コンテナに入っている） |
| `VIDEO_AUDIO_SAMPLE_RATE` | `44100` | WAV のサンプリング周波数 |
| `VIDEO_AUDIO_CHANNELS` | `1` | 1 ならモノラル、2 ならステレオ |
| `VIDEO_AUDIO_TIMEOUT` | `1200` | 取得と変換のそれぞれの打ち切り（秒）。ジョブの打ち切りは「×2＋60 秒」 |

## yt-dlp の導入

Sail のコンテナには ffmpeg はあるが yt-dlp はない。コンテナを作り直しても消えないよう、プロジェクトの `storage/app/tools/` に 1 ファイルで置く（`storage/` は Git に入れない）。WSL のプロジェクトのルートで実行する。

```bash
./vendor/bin/sail exec -u sail laravel.test bash -c 'mkdir -p storage/app/tools \
  && curl -fsSL https://github.com/yt-dlp/yt-dlp/releases/latest/download/yt-dlp -o storage/app/tools/yt-dlp \
  && chmod +x storage/app/tools/yt-dlp && storage/app/tools/yt-dlp --version'
```

- YouTube の仕様が変わると取得できなくなることがある。そのときは `storage/app/tools/yt-dlp -U` で更新する。
- 動かすのはキューのワーカー（`./vendor/bin/sail artisan queue:listen`、または `sail artisan dev`）。ワーカーが動いていないと「順番を待っています」のまま始まらない。

## 注意

YouTube の利用規約は、YouTube が許可した方法以外でのダウンロードを認めていない。取り出した音声は、自分で権利を持つ動画、または許諾を得た動画に使う。
