<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('telegram_private_chat_id', 24)->nullable()->unique();
            $table->string('telegram_private_username', 64)->nullable();
            $table->timestamp('telegram_private_linked_at')->nullable();
        });
        Schema::create('manager_telegram_links', function (Blueprint $table): void {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->string('candidate_chat_id', 24)->nullable();
            $table->string('candidate_username', 64)->nullable();
            $table->timestamps();
        });
        Schema::table('onec_ready_telegram_deliveries', function (Blueprint $table): void {
            $table->string('channel', 16)->default('group');
            $table->string('chat_id', 24)->nullable();
            $table->uuid('notification_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('onec_ready_telegram_deliveries', fn (Blueprint $table) => $table->dropColumn(['channel', 'chat_id', 'notification_id']));
        Schema::dropIfExists('manager_telegram_links');
        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique(['telegram_private_chat_id']);
            $table->dropColumn(['telegram_private_chat_id', 'telegram_private_username', 'telegram_private_linked_at']);
        });
    }
};
