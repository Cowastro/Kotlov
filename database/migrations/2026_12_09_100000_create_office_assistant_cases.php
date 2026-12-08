<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t): void {
            $t->string('service_key', 64)->nullable()->unique();
        });
        Schema::create('office_assistant_controls', function (Blueprint $t): void {
            $t->id();
            $t->boolean('paused')->default(true);
        });
        DB::table('office_assistant_controls')->insert(['id' => 1, 'paused' => true]);
        Schema::create('office_assistant_cases', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('mail_thread_id')->unique()->constrained('crm_mail_threads')->cascadeOnDelete();
            $t->foreignId('assistant_id')->constrained('users');
            $t->foreignId('previous_owner_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('state', 40)->default('new')->index();
            $t->unsignedInteger('version')->default(1);
            $t->unsignedInteger('attempts')->default(0);
            $t->unsignedBigInteger('processed_message_id')->nullable();
            $t->char('input_hash', 64)->nullable();
            $t->longText('payload')->nullable();
            $t->string('last_error', 120)->nullable();
            $t->timestamp('claimed_at');
            $t->timestamp('next_control_at')->nullable();
            $t->timestamp('telegram_attempted_at')->nullable();
            $t->timestamp('telegram_sent_at')->nullable();
            $t->string('telegram_result', 40)->nullable();
            $t->timestamps();
        });
        Schema::create('office_assistant_drafts', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('case_id')->constrained('office_assistant_cases')->cascadeOnDelete();
            $t->string('key', 100);
            $t->string('kind', 32);
            $t->unsignedInteger('version');
            $t->string('state', 32)->default('review');
            $t->longText('payload');
            $t->foreignId('mail_thread_id')->nullable()->constrained('crm_mail_threads')->nullOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->timestamps();
            $t->unique(['case_id', 'version', 'key'], 'office_assistant_draft_version_unique');
            $t->unique('mail_thread_id');
        });
        Schema::create('office_assistant_events', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('case_id')->constrained('office_assistant_cases')->cascadeOnDelete();
            $t->string('event_key', 120)->unique();
            $t->string('type', 48);
            $t->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $t->json('evidence')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('office_assistant_events');
        Schema::dropIfExists('office_assistant_drafts');
        Schema::dropIfExists('office_assistant_cases');
        Schema::dropIfExists('office_assistant_controls');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('service_key'));
    }
};
