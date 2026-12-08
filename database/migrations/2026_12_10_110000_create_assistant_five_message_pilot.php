<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('office_assistant_pilots', function (Blueprint $t): void {
            $t->id();
            $t->string('state')->default('disabled');
            $t->unsignedBigInteger('after_message_id')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->json('mailbox_ids')->nullable();
            $t->foreignId('actor_id')->nullable()->constrained('users');
            $t->unsignedTinyInteger('used_count')->default(0);
            $t->timestamps();
        });
        DB::table('office_assistant_pilots')->insert(['id' => 1, 'state' => 'disabled', 'used_count' => 0, 'created_at' => now(), 'updated_at' => now()]);
        Schema::create('office_assistant_pilot_entries', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('pilot_id')->constrained('office_assistant_pilots');
            $t->foreignId('message_id')->unique()->constrained('crm_mail_messages');
            $t->foreignId('thread_id')->constrained('crm_mail_threads');
            $t->unsignedTinyInteger('slot');
            $t->string('state');
            $t->string('reason')->nullable();
            $t->timestamps();
            $t->unique(['pilot_id', 'slot']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('office_assistant_pilot_entries');
        Schema::dropIfExists('office_assistant_pilots');
    }
};
