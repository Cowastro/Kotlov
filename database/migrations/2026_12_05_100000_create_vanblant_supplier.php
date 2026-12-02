<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «Ванблант»: the main supplier of Plamen. Stock from the brand tab of their Google Sheet, retail from the shop
 * pechibani.by, purchase = retail − 20 %. Contacts are entered in the admin.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('suppliers') || DB::table('suppliers')->where('code', 'vanblant')->exists()) {
            return;
        }
        DB::table('suppliers')->insert([
            'code' => 'vanblant',
            'name' => 'Ванблант (Plamen)',
            'currency' => 'BYN',
            'currency_rate' => 1,
            'is_active' => true,
            'notes' => 'Поставщик Plamen: остатки — Google-таблица склада Ванблант, розница — сайт pechibani.by, закупка = розница −20 %.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // The supplier keeps its offers and history.
    }
};
