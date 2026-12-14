<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dot_review_connections', function (Blueprint $t): void {
            $t->id();
            $t->boolean('enabled')->default(false);
            $t->json('mailbox_ids');
            $t->json('event_types');
            $t->string('telegram_chat_id')->nullable();
            $t->string('telegram_bot_id')->nullable();
            $t->string('telegram_username')->nullable();
            $t->string('telegram_chat_title')->nullable();
            $t->timestamp('verified_at')->nullable();
            $t->timestamp('enabled_at')->nullable();
            $t->unsignedBigInteger('after_message_id')->default(0);
            $t->unsignedBigInteger('scanned_message_id')->default(0);
            $t->timestamp('last_signal_at')->nullable();
            $t->timestamp('last_opened_at')->nullable();
            $t->timestamp('last_result_at')->nullable();
            $t->string('last_error')->nullable();
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('dot_review_tasks', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('message_id')->unique()->constrained('crm_mail_messages')->cascadeOnDelete();
            $t->foreignId('thread_id')->constrained('crm_mail_threads')->cascadeOnDelete();
            $t->foreignId('source_thread_id')->constrained('crm_mail_threads')->cascadeOnDelete();
            $t->string('event_type', 32);
            $t->string('link_state', 24)->default('explicit');
            $t->string('link_note')->nullable();
            $t->string('state', 24)->default('waiting');
            $t->string('signal_state', 24)->default('pending');
            $t->unsignedInteger('signal_attempts')->default(0);
            $t->timestamp('signal_attempted_at')->nullable();
            $t->timestamp('signal_sent_at')->nullable();
            $t->string('telegram_message_id')->nullable();
            $t->string('signal_error')->nullable();
            $t->timestamp('opened_at')->nullable();
            $t->foreignId('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $t->longText('result')->nullable();
            $t->string('result_context_hash', 64)->nullable();
            $t->timestamp('ready_at')->nullable();
            $t->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['thread_id', 'message_id']);
            $t->index(['signal_state', 'signal_attempted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dot_review_tasks');
        Schema::dropIfExists('dot_review_connections');
    }
};
