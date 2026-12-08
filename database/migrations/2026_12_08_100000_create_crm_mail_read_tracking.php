<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_mail_message_reads', function (Blueprint $table): void {
            $table->foreignId('message_id')->constrained('crm_mail_messages')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('opened_at');
            $table->primary(['message_id', 'user_id']);
        });

        Schema::create('crm_mail_thread_claims', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('thread_id')->constrained('crm_mail_threads')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('claimed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_mail_thread_claims');
        Schema::dropIfExists('crm_mail_message_reads');
    }
};
