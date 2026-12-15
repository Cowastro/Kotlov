<?php

namespace Tests\Feature;

use App\Models\{Brand,Category,Product,Supplier,SupplierProduct};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Http};
use Tests\TestCase;

class RnProfiStaleStockTest extends TestCase
{
    use RefreshDatabase;

    private function offer(string $article, string $sheet, string $brand = 'Thermex', string $status = 'in_stock'): SupplierProduct
    {
        $supplier = Supplier::firstOrCreate(['code'=>'rn-profi'], ['name'=>'RN-Profi','is_active'=>true]);
        $b = Brand::firstOrCreate(['name'=>$brand], ['slug'=>strtolower(str_replace(' ','-',$brand))]);
        $category = Category::firstOrCreate(['slug'=>'rn-stale'], ['name'=>'Test','parent_id'=>0,'is_active'=>true]);
        $p = Product::create(['name'=>$brand.' '.$article,'slug'=>'rn-'.strtolower($article),'sku'=>'RN-'.$article,'brand_id'=>$b->id,'category_id'=>$category->id,'price'=>999,'is_active'=>true,'is_archived'=>false]);
        return SupplierProduct::create(['supplier_id'=>$supplier->id,'product_id'=>$p->id,'supplier_article'=>$article,'supplier_article_normalized'=>$article,'product_sku'=>$p->sku,'price_byn'=>500,'currency'=>'BYN','in_stock'=>$status==='in_stock','stock_status'=>$status,'stock_quantity'=>$status==='in_stock'?7:null,'delivery_days'=>$status==='expected'?3:null,'match_status'=>'matched','last_synced_at'=>now()->subDays(90),'last_stock_synced_at'=>now()->subDays(90),'raw'=>['sheet'=>$sheet]]);
    }

    private function runCsv(string $sheet, string $csv, array $extra = []): void
    {
        $path = storage_path('app/rn-stale-'.bin2hex(random_bytes(5)).'.csv');
        file_put_contents($path,$csv);
        try {
            $this->artisan('supplier:sync-rn-profi', $extra + ['--price-file'=>$path,'--google-csv-sheet'=>$sheet,'--apply'=>true,'--only-linked'=>true,'--reconcile-stale-stock'=>true])->assertSuccessful();
        } finally { unlink($path); }
    }

    public function test_real_thermex_format_prefers_tab_brand_over_euroelite_and_restores_exact_legacy_fh32(): void
    {
        Http::preventStrayRequests();
        Brand::firstOrCreate(['name'=>'EuroElite'], ['slug'=>'euroelite']);
        $e = $this->offer('THERMEXEUROELITEF10','12. Котлы THERMEX');
        $fh = $this->offer('THERMEXМОДЕЛЬEUROELITEFH32','12. Котлы THERMEX');
        $fh->update(['source_url'=>'https://example.test/thermex-fh32']);
        $this->runCsv('12. Котлы THERMEX', "Модель,Описание,ОПТ,РРЦ,Наличие\nEuroElite F10,2-контурный,1520,1890,Нет в наличии\nМодель EuroElite FН32,2-контурный,2200,2560,В наличии\n");
        $this->assertSame('out_of_stock',$e->fresh()->stock_status);
        $this->assertFalse($e->fresh()->in_stock);
        $this->assertTrue($fh->fresh()->in_stock);
        $this->assertSame('THERMEXEUROELITEFH32',$fh->fresh()->supplier_article);
        $this->assertSame($fh->product_id,$fh->fresh()->product_id);
        $this->assertSame('https://example.test/thermex-fh32',$fh->fresh()->source_url);
        $this->assertSame('999.00',$e->product->fresh()->price);
        Http::assertNothingSent();
    }

    public function test_real_nova_florida_header_and_excel_alias_do_not_match_short_nova_brand(): void
    {
        Brand::firstOrCreate(['name'=>'Nova'], ['slug'=>'nova']);
        $offer=$this->offer('NOVAFLORIDAALETERNUMB4350100','15. Радиаторы ИТАЛИЯ NOVA FLORI','Nova Florida');
        $this->runCsv('15. Радиаторы ИТАЛИЯ NOVA FLORIDA', ",Секционные радиаторы NOVA FLORIDA,Теплоотдача,Масса,Размеры,,,ОПТ,РРЦ,Наличие\n,,,,Высота,Ширина,Глубина,,,\n,ALETERNUM B4 350/100,137.3,,407,80,97,46.50,56.00,В наличии\n");
        $this->assertTrue($offer->fresh()->in_stock);
        $this->assertSame('46.50',$offer->fresh()->price_byn);
        $this->assertTrue($offer->fresh()->last_stock_synced_at->isToday());
    }

    public function test_canonical_hydra_link_wins_and_old_duplicate_becomes_unknown_without_price_or_freshness_changes(): void
    {
        $old=$this->offer('THERMEXМОДЕЛЬHYDRAHM24','12. Котлы THERMEX');
        $canonical=$this->offer('THERMEXHYDRAHM24','12. Котлы THERMEX');
        $old->product->update(['in_stock'=>true,'stock_qty'=>7,'availability_status'=>Product::AVAILABILITY_IN_STOCK]);
        $oldDate=$old->last_stock_synced_at->toDateTimeString();
        $tables=[];
        DB::listen(function($q)use(&$tables){if(preg_match('/^(update|insert|delete)/i',$q->sql))$tables[]=$q->sql;});
        $csv="Модель,ОПТ,РРЦ,Наличие\nThermex Hydra HM24,2856,3258,В наличии\n";
        $this->runCsv('12. Котлы THERMEX',$csv);
        $old->refresh();
        $this->assertSame('unknown',$old->stock_status);
        $this->assertFalse($old->in_stock);
        $this->assertNull($old->stock_quantity);
        $this->assertNull($old->delivery_days);
        $this->assertSame($oldDate,$old->last_stock_synced_at->toDateTimeString());
        $this->assertSame('500.00',$old->price_byn);
        $this->assertFalse($old->product->fresh()->in_stock);
        $this->assertNull($old->product->fresh()->stock_qty);
        $this->assertSame(Product::AVAILABILITY_CHECK,$old->product->fresh()->availability_status);
        $this->assertSame('999.00',$old->product->fresh()->price);
        $this->assertSame('not_reconfirmed_in_complete_tab',$old->raw['stock_reconciliation']['reason']);
        $this->assertTrue($canonical->fresh()->in_stock);
        $this->assertSame($canonical->product_id,$canonical->fresh()->product_id);
        $raw=$old->raw;
        $this->runCsv('12. Котлы THERMEX',$csv);
        $this->assertSame($raw,$old->fresh()->raw);
        foreach($tables as $sql)$this->assertDoesNotMatchRegularExpression('/\b(orders|order_items|stock_reservations|reservations)\b/i',$sql);
    }

    public function test_missing_row_is_unknown_not_zero_and_other_tabs_suppliers_and_recent_confirmations_are_preserved(): void
    {
        $missing=$this->offer('VMOLD','9. VARMEGA Радиаторная арматура','Varmega');
        $present=$this->offer('VMNEW','9. VARMEGA Радиаторная арматура','Varmega');
        $other=$this->offer('VMOTHER','10. VARMEGA Арматура','Varmega');
        $recent=$this->offer('VMRECENT','9. VARMEGA Радиаторная арматура','Varmega');
        $recent->update(['last_stock_synced_at'=>now()]);
        $foreign=$this->offer('VMFOREIGN','9. VARMEGA Радиаторная арматура','Varmega');
        $foreign->update(['supplier_id'=>Supplier::create(['code'=>'rn-other','name'=>'Other','is_active'=>true])->id]);
        $this->runCsv('9. VARMEGA Радиаторная арматура', "Артикул,Наименование,Количество в упаковке,ОПТ,РРЦ\nVMNEW,Клапан,100,10,20\n");
        $this->assertSame('unknown',$missing->fresh()->stock_status);
        $this->assertNull($missing->fresh()->stock_quantity);
        $this->assertTrue($other->fresh()->in_stock);
        $this->assertTrue($foreign->fresh()->in_stock);
        $this->assertTrue($recent->fresh()->in_stock);
        $this->assertSame('unknown',$present->fresh()->stock_status);
        $this->assertNull($present->fresh()->stock_quantity);
    }

    public function test_failed_or_filtered_or_dry_run_never_reconciles_old_stock(): void
    {
        $old=$this->offer('THERMEXOLD','12. Котлы THERMEX');
        $before=$old->fresh()->getAttributes();
        $path=storage_path('app/rn-invalid-'.bin2hex(random_bytes(5)).'.csv');
        try{
            file_put_contents($path,"Модель,ОПТ,РРЦ,Наличие\nThermex Broken,Ошибка,Ошибка,\n");
            $args=['--price-file'=>$path,'--google-csv-sheet'=>'12. Котлы THERMEX','--reconcile-stale-stock'=>true];
            $this->artisan('supplier:sync-rn-profi',$args+['--apply'=>true])->assertFailed();
            file_put_contents($path,"Модель,ОПТ,РРЦ,Наличие\nThermex New,10,20,В наличии\n");
            $this->artisan('supplier:sync-rn-profi',$args+['--apply'=>true,'--limit'=>1])->assertFailed();
            $this->artisan('supplier:sync-rn-profi',$args+['--dry-run'=>true])->assertSuccessful();
            $this->assertSame($before,$old->fresh()->getAttributes());
        }finally{unlink($path);}
    }
}
