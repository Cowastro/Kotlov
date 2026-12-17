<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('support_chat_settings', 'night_ai_enabled')) {
            return;
        }
        // On by default: after working hours there is nobody else to answer the chat.
        Schema::table('support_chat_settings', function (Blueprint $table): void {
            $table->boolean('night_ai_enabled')->default(true)->after('ai_enabled');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('support_chat_settings', 'night_ai_enabled')) {
            Schema::table('support_chat_settings', fn (Blueprint $table) => $table->dropColumn('night_ai_enabled'));
        }
    }
};
