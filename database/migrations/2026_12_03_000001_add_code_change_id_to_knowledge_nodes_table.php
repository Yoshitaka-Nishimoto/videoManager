<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 適用したコードの変更から作った出来事の候補（public_docs/context_tables.md）。同じ変更から出来事を二つ作らない。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('knowledge_nodes', function (Blueprint $table) {
            $table->foreignId('code_change_id')->nullable()->unique()->after('video_analysis_id')->comment('元のコードの変更（出来事の候補）')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('knowledge_nodes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('code_change_id');
        });
    }
};
