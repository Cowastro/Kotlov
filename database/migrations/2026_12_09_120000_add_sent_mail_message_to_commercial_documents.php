<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commercial_documents', function (Blueprint $table) {
            $table->foreignId('sent_mail_message_id')->nullable()->constrained('crm_mail_messages')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('commercial_documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sent_mail_message_id');
        });
    }
};
