<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * YouTube の動画から取り出した音声（WAV）。yt-dlp で音声だけを取得し、ffmpeg で WAV にして保存する
 * （public_docs/video_audio.md）。取り出し直すと上書きし、履歴は残さない。
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('videos', function (Blueprint $table) {
            $table->string('audio_status', 16)->nullable()->after('cover_created_at')->comment('音声の取り出しの状態（queued / running / completed / failed）。空なら未実行');
            $table->string('audio_path')->nullable()->after('audio_status')->comment('音声（WAV）の保存先（local ディスクの中のパス）');
            $table->text('audio_error')->nullable()->after('audio_path')->comment('取り出しに失敗したときの理由');
            $table->timestamp('audio_extracted_at')->nullable()->after('audio_error')->comment('音声を取り出した日時');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('videos', function (Blueprint $table) {
            $table->dropColumn(['audio_status', 'audio_path', 'audio_error', 'audio_extracted_at']);
        });
    }
};
