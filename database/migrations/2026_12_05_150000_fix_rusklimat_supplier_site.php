<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Русклимат is ООО «Русклимат-М» (УНП 193253672): its dealer portal is b2b.rusklimat.com. rusklimat.by, written
 * as the supplier site in June, is a retail shop of another company. The price sheet stays as it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('suppliers')) {
            return;
        }
        DB::table('suppliers')->where('code', 'rusklimat')->where('contact', 'https://rusklimat.by/')
            ->update(['contact' => 'https://b2b.rusklimat.com/', 'updated_at' => now()]);
        DB::table('suppliers')->where('code', 'rusklimat')->where('name', 'Русклимат')
            ->update(['name' => 'ООО «Русклимат-М»', 'updated_at' => now()]);
        if (Schema::hasTable('supplier_syncs')) {
            DB::table('supplier_syncs')->where('code', 'rusklimat')->where('source_url', 'https://rusklimat.by/')
                ->update(['source_url' => 'https://b2b.rusklimat.com/', 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // The wrong site is not restored.
    }
};
