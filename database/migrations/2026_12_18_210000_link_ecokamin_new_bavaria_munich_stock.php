<?php

use App\Models\Product;
use App\Services\EcokaminWarehouseStockImporter;
use App\Support\Suppliers\EcokaminChannel;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stock of 18.12.2026 for three ЭкоКамин stoves that had no card, by the manager's decision:
 *  - PK007N «Бавария с плитой NEW» and PK145N «Бавария угловая 145 NEW» go to the cards of their predecessors
 *    PK007 and PK145;
 *  - PK177 «Мюнхен угловой графит» has its own card, archived for want of a supplier: it comes back with its price.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('product_warehouse_stocks') || ! EcokaminChannel::supplierId()
            || ! DB::table('brands')->where('slug', 'ecokamin')->exists()) {
            return;
        }

        DB::transaction(fn () => $this->applyLinks());
    }

    private function applyLinks(): void
    {
        $importer = app(EcokaminWarehouseStockImporter::class);
        $card = fn (string $slug) => Product::query()->where('slug', $slug)->whereNull('merged_into_product_id')->first();

        if ($plate = $card('pech-kamin-ecokamin-bavariya-s-plitoy')) {
            $importer->link('PK007N', $plate, 'Печь-камин БАВАРИЯ с плитой NEW');
        }
        if ($corner = $card('pech-kamin-ecokamin-bavariya-uglovaya')) {
            $importer->link('PK145N', $corner, 'Печь-камин БАВАРИЯ УГЛОВАЯ 145 NEW');
        }
        if ($munich = $card('kamin-ecokamin-myunhen-uglovoy-grafit-bez-peremyichki')) {
            $munich->forceFill(['is_archived' => false, 'is_active' => true])->save();
            $importer->link('PK177', $munich, 'Камин МЮНХЕН УГЛОВОЙ графит');
        }

        $path = database_path('data/ecokamin_moscow_stock_2026-12-18.json');
        if (is_file($path)) {
            // The previous migration already imported the warehouse. Never replay it over newer stock.
            $payload = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            $latest = DB::table('product_warehouse_stocks')->where('supplier_id', EcokaminChannel::supplierId())
                ->where('warehouse_code', $payload['warehouse_code'])->max('as_of_date');
            if ($latest && substr($latest, 0, 10) > $payload['as_of_date']) {
                return;
            }

            $payload['available_only'] = true;
            $payload['items'] = array_values(array_filter($payload['items'], fn ($row) =>
                in_array($row['article'], ['PK007', 'PK007N', 'PK145', 'PK145N', 'PK177'], true)));
            $importer->importPayload($payload, partial: true);
        }
    }

    public function down(): void
    {
        // Operational stock and catalogue data: not rolled back.
    }
};
