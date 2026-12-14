<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_document_account_saves', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('commercial_document_id')->constrained()->cascadeOnDelete();
            $table->foreignId('portal_link_id')->constrained('commercial_document_portal_links')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'commercial_document_id'], 'commercial_account_user_document_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_document_account_saves');
    }
};
