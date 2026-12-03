<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 出来事（コンテキストグラフ）の日付（public_docs/context_tables.md）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('knowledge_nodes', function (Blueprint $table) {
            $table->timestamp('occurred_at')->nullable()->index()->after('description')->comment('出来事が起きた日時（期間なら始まり）。精度に合わせて切り下げる');
            $table->timestamp('occurred_until')->nullable()->after('occurred_at')->comment('期間のある出来事の終わり');
            $table->string('occurred_precision', 8)->nullable()->after('occurred_until')->comment('日付の精度（datetime / day / month / year）');
            $table->string('event_kind', 16)->nullable()->after('occurred_precision')->comment('出来事の種類（incident / discovery / deliberation / change / outcome / milestone）');
        });
    }

    public function down(): void
    {
        Schema::table('knowledge_nodes', function (Blueprint $table) {
            $table->dropColumn(['occurred_at', 'occurred_until', 'occurred_precision', 'event_kind']);
        });
    }
};
