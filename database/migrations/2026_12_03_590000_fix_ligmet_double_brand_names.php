<?php

use App\Console\Commands\SyncLigmetCommand;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Cards the Лигмет price sync created on 30.11.2026 got the brand twice («Stoker Stoker 150-G»,
 * «ComfortProm Отопительная печь ComfortProm Baron…»): drop the prepended brand.
 */
return new class extends Migration
{
    public function up(): void
    {
        $supplierId = DB::table('suppliers')->where('code', 'ligmet')->value('id');
        if (! $supplierId) {
            return;
        }
        DB::table('products as p')
            ->join('supplier_products as sp', 'sp.product_id', '=', 'p.id')
            ->join('brands as b', 'b.id', '=', 'p.brand_id')
            ->where('sp.supplier_id', $supplierId)
            ->where('p.created_at', '>=', '2026-11-30 00:00:00')
            ->get(['p.id', 'p.name', 'b.name as brand'])
            ->each(function ($row) {
                $prefix = $row->brand.' ';
                if (! str_starts_with($row->name, $prefix)) {
                    return;
                }
                $name = SyncLigmetCommand::cardName($row->brand, mb_substr($row->name, mb_strlen($prefix)));
                if ($name === $row->name) {
                    return;
                }
                DB::table('products')->where('id', $row->id)->update([
                    'name' => $name,
                    'h1' => $name,
                    'meta_title' => $name.' купить в %city%',
                    'meta_description' => $name.' — купить по выгодной цене в Беларуси.',
                    'updated_at' => now(),
                ]);
            });
    }

    public function down(): void {}
};
