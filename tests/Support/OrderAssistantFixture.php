<?php

namespace Tests\Support;

use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\SupplierSync;
use App\Models\SupplierSyncRun;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;

final class OrderAssistantFixture
{
    /** No production data. Twelve artificial articles plus the two stated exception articles. */
    public static function create(): array
    {
        Artisan::call('crm:assistant-install');
        $actor = User::factory()->create(['email' => 'order-review@fixture.test', 'password' => 'Local-Order-312!', 'role' => 'manager', 'is_active' => true]);
        $supplier = Supplier::updateOrCreate(['code' => 'chisty_bereg'], ['name' => 'Чистый Берег — synthetic', 'is_active' => true]);
        $category = Category::create(['name' => 'Synthetic', 'slug' => 'order-assistant-fixture']);
        $order = new Order(['number' => 'SYNTHETIC-312', 'intake_channel' => 'web_checkout', 'status' => 'new',
            'customer_phone' => '+375290000000', 'customer_name' => 'Synthetic', 'customer_email' => 'client@fixture.test', 'delivery_type' => 'pickup',
            'payment_type' => 'cash', 'payment_status' => 'pending', 'subtotal' => 100, 'total' => 100]);
        $order->forceFill(['id' => 312])->saveQuietly();
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle('Список');
        $sheet->fromArray([['Код', 'Номенклатура', 'Единица измерения', 'Свободно', 'Резерв']]);
        $definitions = [];
        for ($i = 1; $i <= 12; $i++) {
            $definitions[] = ['BEREG-SYNTH-'.$i, '9000'.str_pad((string) $i, 4, '0', STR_PAD_LEFT), 2, 10];
        }
        $definitions[] = ['BEREG-00139335', '00139335', 9, null];
        $definitions[] = ['BEREG-00146401', '00146401', 2, 1];
        $definitions[] = ['TDK-SYNTH', 'TDK', 1, null];
        $definitions[] = ['PRESTIZH-SYNTH', 'PRESTIZH', 24, null];
        $definitions[] = ['ATMOS-SYNTH', 'ATMOS', 4, null];
        $r = 2;
        foreach ($definitions as $n => [$sku,$article,$quantity,$free]) {
            $product = Product::create(['sku' => $sku, 'name' => 'Synthetic '.$sku, 'slug' => 'synthetic-'.$n, 'category_id' => $category->id, 'price' => 100, 'unit' => 'шт.', 'is_active' => true]);
            $rowSupplier = $n < 14 ? $supplier : Supplier::create(['name' => $article.' — synthetic', 'code' => 'synthetic-'.strtolower($article), 'is_active' => true]);
            $offer = SupplierProduct::create(['supplier_id' => $rowSupplier->id, 'product_id' => $product->id, 'product_sku' => $sku, 'supplier_article' => $article,
                'match_status' => 'matched', 'match_confidence' => 'manual_admin', 'price' => 30, 'price_byn' => 30, 'currency' => 'BYN', 'stock_quantity' => $article === '00139335' ? 39 : 10, 'in_stock' => true,
                'raw' => ['unit' => 'шт.'], 'last_stock_synced_at' => now()->subDays(2)]);
            OrderItem::create(['order_id' => $order->id, 'product_id' => $product->id, 'product_name' => $product->name, 'product_sku' => $sku,
                'supplier_product_id' => $offer->id, 'quantity' => $quantity, 'price' => 100, 'total' => $quantity * 100]);
            if ($free !== null) {
                $sheet->setCellValueExplicit('A'.$r, $article, DataType::TYPE_STRING);
                $sheet->setCellValue('B'.$r, 'Synthetic '.$sku);
                $sheet->setCellValue('C'.$r, 'шт.');
                $sheet->setCellValue('D'.$r, $free);
                $sheet->setCellValue('E'.$r, 3);
                $r++;
            }
        }
        $name = 'Остатки '.now('Europe/Minsk')->format('dmY').'.xls';
        $disk = Storage::disk('local');
        $path = 'supplier-sync-sources/synthetic/order312.xls';
        $disk->makeDirectory('supplier-sync-sources/synthetic');
        (new Xls($book))->save($disk->path($path));
        $book->disconnectWorksheets();
        $run = SupplierSyncRun::create(['command' => 'supplier:sync-chisty-bereg', 'status' => 'success', 'started_at' => now()->subMinutes(2),
            'finished_at' => now()->subMinute(), 'source_file_name' => $name, 'source_file_path' => $path,
            'source_file_sha256' => hash_file('sha256', $disk->path($path))]);
        SupplierSync::updateOrCreate(['key' => 'chisty_bereg_price'], ['supplier_id' => $supplier->id, 'command' => 'supplier:sync-chisty-bereg', 'name' => 'Fixture import', 'code' => 'synthetic-bereg-import', 'title' => 'Fixture import', 'last_status' => 'updated', 'last_exit_code' => 0, 'last_run_at' => now()->subSeconds(90)]);

        return compact('actor', 'supplier', 'order', 'run', 'path');
    }
}
