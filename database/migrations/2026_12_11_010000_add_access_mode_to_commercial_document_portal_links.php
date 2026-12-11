<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commercial_document_portal_links', fn (Blueprint $table) => $table->string('access_mode', 16)->default('device'));
    }

    public function down(): void
    {
        Schema::table('commercial_document_portal_links', fn (Blueprint $table) => $table->dropColumn('access_mode'));
    }
};
