<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_mail_assessments', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('message_id')->unique()->constrained('crm_mail_messages')->cascadeOnDelete();
            $t->foreignId('thread_id')->constrained('crm_mail_threads')->cascadeOnDelete();
            $t->string('input_hash', 64);
            $t->string('category', 40)->index();
            $t->string('workstream', 40)->index();
            $t->boolean('action_required');
            $t->boolean('reply_required');
            $t->longText('payload');
            $t->string('prepared_by')->default('ai_order_manager');
            $t->foreignId('approved_by')->nullable()->constrained('users');
            $t->timestamp('approved_at')->nullable();
            $t->timestamps();
        });
        Schema::create('supplier_mail_profiles', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('supplier_id')->unique()->constrained('suppliers');
            $t->json('settings');
            $t->foreignId('approved_by')->nullable()->constrained('users');
            $t->timestamp('approved_at')->nullable();
            $t->boolean('automatic_updates')->default(false);
            $t->date('watermark_date')->nullable();
            $t->timestamps();
        });
        Schema::create('supplier_mail_batches', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('profile_id')->constrained('supplier_mail_profiles');
            $t->foreignId('message_id')->nullable()->constrained('crm_mail_messages');
            $t->string('source_hash', 64);
            $t->date('source_date');
            $t->string('state', 32)->default('preview');
            $t->longText('payload');
            $t->foreignId('approved_by')->nullable()->constrained('users');
            $t->timestamp('applied_at')->nullable();
            $t->foreignId('reverted_by')->nullable()->constrained('users');
            $t->timestamp('reverted_at')->nullable();
            $t->timestamps();
            $t->unique(['profile_id', 'source_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_mail_batches');
        Schema::dropIfExists('supplier_mail_profiles');
        Schema::dropIfExists('crm_mail_assessments');
    }
};
