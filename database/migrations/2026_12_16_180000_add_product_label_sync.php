<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_label_documents', function (Blueprint $t) {
            $t->unsignedBigInteger('source_task_id')->nullable();
        });
        Schema::table('product_label_batches', function (Blueprint $t) {
            $t->json('expected_facts')->nullable();
            $t->string('verified_fingerprint', 64)->nullable();
            $t->string('verification_status')->default('required');
            $t->unsignedBigInteger('verification_task_id')->nullable();
            $t->timestamp('verified_at')->nullable();
            $t->json('verification_diff')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('product_label_batches', fn (Blueprint $t) => $t->dropColumn(['expected_facts', 'verified_fingerprint', 'verification_status', 'verification_task_id', 'verified_at', 'verification_diff']));
        Schema::table('product_label_documents', fn (Blueprint $t) => $t->dropColumn('source_task_id'));
    }
};
