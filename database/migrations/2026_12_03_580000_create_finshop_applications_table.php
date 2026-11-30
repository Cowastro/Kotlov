<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finshop_applications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('number', 40)->unique();
            $table->string('status', 120);
            $table->decimal('amount', 12, 2);
            $table->timestamp('checked_at');
            $table->timestamp('attempted_at')->index();
            $table->string('sync_error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('finshop_applications');
    }
};
