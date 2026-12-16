<?php

namespace Tests\Feature;

use App\Filament\Actions\TdKomplektSourceData;
use App\Filament\Resources\Suppliers\Pages\ViewSupplier;
use App\Filament\Resources\Suppliers\RelationManagers\SupplierProductsRelationManager;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Services\ManagerStorefrontProductContext;
use App\Services\Suppliers\TdKomplektFeed;
use App\Services\Suppliers\TdKomplektMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class TdKomplektSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_external_cards_receive_only_missing_explicit_specs_with_backups_and_review(): void
    {
        Storage::fake('local');
        $row = $this->row(['description' => "Материал: латунь\nВнутренняя трубка: EPDM-резина\nДавление: 10 бар\nМощность: 12"]);
        $file = $this->csv([$row]);
        $this->artisan('supplier:sync-td-komplekt', ['--file'=>$file, '--apply'=>true, '--create-new'=>true])->assertSuccessful();
        $p = Product::where('sku', 'TDK-12345')->firstOrFail();
        $specs = [['key'=>'Код производителя','value'=>'AV-12345'], ['key'=>'Материал корпуса','value'=>'сталь'], ['key'=>'Мощность','value'=>'0']];
        $p->update(['supplier_id'=>null, 'specs'=>$specs, 'content'=>'Описание редактора', 'price'=>99]);
        $p->allAttributeValues()->delete();
        $attribute = \App\Models\Attribute::create(['category_id'=>$p->category_id,'name'=>'Давление','type'=>'value','suffix'=>'бар','in_product'=>true]);
        $value = \App\Models\ProductAttributeValue::create(['product_id'=>$p->id,'attribute_id'=>$attribute->id,'value'=>'20']);
        $this->artisan('supplier:complete-td-specs')->assertSuccessful();
        $this->assertSame($specs, $p->fresh()->specs);
        $this->assertCount(0, Storage::disk('local')->files(TdKomplektFeed::DIRECTORY.'/spec-backups'));
        $this->artisan('supplier:complete-td-specs', ['--apply'=>true])->assertSuccessful();
        $after = $p->fresh()->specs;
        $this->assertCount(4, $after);
        $this->assertSame(['key'=>'Внутренняя трубка','value'=>'EPDM-резина'], $after[3]);
        $this->assertSame($specs, array_slice($after,0,3));
        $this->assertSame('20', $value->fresh()->value);
        $this->assertSame('Описание редактора', $p->fresh()->content);
        $this->assertEquals(99, $p->fresh()->price);
        $this->assertCount(1, Storage::disk('local')->files(TdKomplektFeed::DIRECTORY.'/spec-backups'));
        $this->assertDatabaseHas('product_attribute_values',['product_id'=>$p->id,'value'=>'EPDM-резина']);
        $this->artisan('supplier:complete-td-specs', ['--apply'=>true])->assertSuccessful();
        $this->assertSame($after, $p->fresh()->specs);
        $this->assertCount(1, Storage::disk('local')->files(TdKomplektFeed::DIRECTORY.'/spec-backups'));
        $reports = Storage::disk('local')->files(TdKomplektFeed::DIRECTORY.'/spec-reports');
        $report = json_decode(Storage::disk('local')->get(end($reports)), true);
        $this->assertCount(3, $report['items'][0]['conflicts']);
        $this->assertSame([], $report['items'][0]['added']);
    }

    public function test_recurring_sync_completes_external_cards_but_quarantines_changed_identity(): void
    {
        Storage::fake('local');
        $row = $this->row(['description'=>'Внутренняя трубка: EPDM-резина']);
        $file = $this->csv([$row]);
        $this->artisan('supplier:sync-td-komplekt', ['--file'=>$file, '--apply'=>true, '--create-new'=>true])->assertSuccessful();
        $p = Product::where('sku','TDK-12345')->firstOrFail();
        $p->update(['supplier_id'=>null,'specs'=>[]]);
        $p->allAttributeValues()->delete();
        $this->artisan('supplier:sync-td-komplekt', ['--file'=>$file, '--apply'=>true])->assertSuccessful();
        $this->assertSame([['key'=>'Внутренняя трубка','value'=>'EPDM-резина']], $p->fresh()->specs);
        $changed = $this->csv([$this->row(['vendor_code'=>'CHANGED','description'=>'Новое поле: нельзя переносить'])]);
        $this->artisan('supplier:sync-td-komplekt', ['--file'=>$changed, '--apply'=>true])->assertSuccessful();
        $this->assertCount(1, $p->fresh()->specs);
    }

    public function test_completion_uses_explicit_units_and_excludes_other_model_tables(): void
    {
        Storage::fake('local');
        $row = $this->row(['description'=>"Внутренний диаметр: 8,2 мм\nWRV 100: 100 л\nПример: ничего не переносить\nДиаметр резьбы: 34\nНоминальная температура срабатывания: : (9010) С\nЯркий дизайн: удобно\nДиаметр бака: 12"]);
        $this->artisan('supplier:sync-td-komplekt', ['--file'=>$this->csv([$row]), '--apply'=>true, '--create-new'=>true])->assertSuccessful();
        $p = Product::where('sku','TDK-12345')->firstOrFail();
        $p->update(['supplier_id'=>null,'specs'=>[]]);
        $p->allAttributeValues()->delete();
        foreach (['Внутренний диаметр','Диаметр бака'] as $name) {
            \App\Models\Attribute::where('category_id',$p->category_id)->where('name',$name)->update(['suffix'=>'мм']);
        }
        $this->artisan('supplier:complete-td-specs', ['--apply'=>true])->assertSuccessful();
        $this->assertSame([['key'=>'Внутренний диаметр','value'=>'8,2 мм']],$p->fresh()->specs);
        $this->assertDatabaseHas('product_attribute_values',['product_id'=>$p->id,'value'=>'8.2']);
    }

    public function test_supplier_article_reuses_offer_when_feed_id_changes_without_creating_products(): void
    {
        $initialProducts=Product::count();
        $initialOffers=SupplierProduct::count();
        $row = $this->row();
        $this->artisan('supplier:sync-td-komplekt', ['--file'=>$this->csv([$row]),'--apply'=>true,'--create-new'=>true])->assertSuccessful();
        $offer = SupplierProduct::where('supplier_article','AV-12345')->firstOrFail();
        $productId = $offer->product_id;
        $row['id'] = '77777';
        $this->artisan('supplier:sync-td-komplekt', ['--file'=>$this->csv([$row]),'--apply'=>true,'--create-new'=>true])->assertSuccessful();
        $this->assertDatabaseCount('products',$initialProducts+1);
        $this->assertDatabaseCount('supplier_products',$initialOffers+1);
        $this->assertEquals(77777,$offer->fresh()->source_wp_id);
        $this->assertEquals($productId,$offer->fresh()->product_id);
        $this->artisan('supplier:sync-td-komplekt', ['--file'=>$this->csv([$row]),'--apply'=>true,'--create-new'=>true])->assertSuccessful();
        $this->assertDatabaseCount('supplier_products',$initialOffers+1);
        $duplicate = array_replace($row,['id'=>'88888']);
        $this->artisan('supplier:sync-td-komplekt', ['--file'=>$this->csv([$row,$duplicate]),'--apply'=>true,'--create-new'=>true])->assertSuccessful();
        $this->assertDatabaseCount('products',$initialProducts+1);
        $this->assertDatabaseCount('supplier_products',$initialOffers+1);
        $this->assertSame('review',$offer->fresh()->match_status);
    }

    public function test_aliases_block_duplicate_facts_and_ambiguous_material_definitions_use_one_field(): void
    {
        Storage::fake('local');
        $row=$this->row(['description'=>"Макс. рабочая температура: 90 C\nДлина: 2 метра\n- Материал: Полипропилен"]);
        $this->artisan('supplier:sync-td-komplekt', ['--file'=>$this->csv([$row]),'--apply'=>true,'--create-new'=>true])->assertSuccessful();
        $p=Product::where('sku','TDK-12345')->firstOrFail();
        $p->update(['supplier_id'=>null,'specs'=>[['key'=>'Максимальная температура рабочей среды, °С','value'=>'95'],['key'=>'Длина трубки, м','value'=>'2']]]);
        $p->allAttributeValues()->delete();
        \App\Models\Attribute::firstOrCreate(['category_id'=>$p->category_id,'name'=>'Материал корпуса'],['type'=>'value','in_product'=>true]);
        $this->artisan('supplier:complete-td-specs',['--apply'=>true])->assertSuccessful();
        $this->assertCount(3,$p->fresh()->specs);
        $this->assertSame('Полипропилен',$p->fresh()->specs[2]['value']);
        $this->assertDatabaseHas('product_attribute_values',['product_id'=>$p->id,'attribute_id'=>\App\Models\Attribute::where('category_id',$p->category_id)->where('name','Материал корпуса')->value('id'),'value'=>'Полипропилен']);
    }

    public function test_review_repairs_only_backed_up_unchanged_additions_and_saves_verified_wilo_select(): void
    {
        Storage::fake('local');
        $row=$this->row(['vendor_code'=>'4232694','brand'=>'WILO','name'=>'WILO Atmos PICO 25/1-6','description'=>'Монтажная длина: 180 мм']);
        $this->artisan('supplier:sync-td-komplekt',['--file'=>$this->csv([$this->row()]),'--apply'=>true,'--create-new'=>true])->assertSuccessful();
        $offer=SupplierProduct::where('supplier_article','AV-12345')->firstOrFail();
        $offer->update(['supplier_article'=>'4232694','raw'=>$row+['identity_vendor_code'=>'4232694','identity_brand'=>'WILO']]);
        $p=$offer->product;
        $p->update(['supplier_id'=>null,'specs'=>[]]);$p->allAttributeValues()->delete();
        $a=\App\Models\Attribute::firstOrCreate(['category_id'=>$p->category_id,'name'=>'Монтажная длина'],['type'=>'value','in_product'=>true]);
        $a->update(['type'=>'select','suffix'=>'мм']);
        $option=\App\Models\AttributeOption::create(['attribute_id'=>$a->id,'name'=>'180','sort_order'=>0]);
        $this->artisan('supplier:review-td-specs')->assertSuccessful();
        $this->assertSame([],$p->fresh()->specs);
        $this->artisan('supplier:review-td-specs',['--apply'=>true])->assertSuccessful();
        $this->assertDatabaseHas('product_attribute_values',['product_id'=>$p->id,'attribute_id'=>$a->id,'option_id'=>$option->id]);
        $this->assertTrue(collect($p->fresh()->specs)->contains(fn($s)=>$s['key']==='Макс. напор' && $s['value']==='6,1 м'));
        $before=$p->fresh()->specs;
        $this->artisan('supplier:review-td-specs',['--apply'=>true])->assertSuccessful();
        $this->assertSame($before,$p->fresh()->specs);
    }

    public function test_review_removes_only_import_additions_proven_by_backup_in_specs_and_attributes(): void
    {
        Storage::fake('local');
        $this->artisan('supplier:sync-td-komplekt',['--file'=>$this->csv([$this->row()]),'--apply'=>true,'--create-new'=>true])->assertSuccessful();
        $offer=SupplierProduct::where('supplier_article','AV-12345')->firstOrFail();
        $row=$this->row(['vendor_code'=>'121884','brand'=>'VIEGA','barcode'=>'4015211121884','description'=>'Макс. рабочая температура: 90 C']);
        $offer->update(['supplier_article'=>'121884','raw'=>$row+['identity_vendor_code'=>'121884','identity_brand'=>'VIEGA']]);
        $p=$offer->product;$p->allAttributeValues()->delete();
        $before=[['key'=>'Максимальная температура рабочей среды, °С','value'=>'95']];
        $added=['key'=>'Макс. рабочая температура','value'=>'90 C'];
        $p->update(['supplier_id'=>null,'specs'=>array_merge($before,[$added])]);
        $a=\App\Models\Attribute::firstOrCreate(['category_id'=>$p->category_id,'name'=>$added['key']],['type'=>'value','in_product'=>true]);
        $v=\App\Models\ProductAttributeValue::create(['product_id'=>$p->id,'attribute_id'=>$a->id,'value'=>'90 C']);
        Storage::disk('local')->put(TdKomplektFeed::DIRECTORY.'/spec-backups/test.json',json_encode(['product_id'=>$p->id,'before_specs'=>$before,'before_attributes'=>[],'added'=>[$added]]));
        $this->artisan('supplier:review-td-specs')->assertSuccessful();
        $this->assertCount(2,$p->fresh()->specs);
        $this->artisan('supplier:review-td-specs',['--apply'=>true])->assertSuccessful();
        $this->assertSame([['key'=>'Максимальная температура рабочей среды, °С','value'=>'105 (только водяное отопление)']],$p->fresh()->specs);
        $this->assertDatabaseMissing('product_attribute_values',['id'=>$v->id]);
        $this->assertCount(2,Storage::disk('local')->files(TdKomplektFeed::DIRECTORY.'/spec-repair-backups'));
        $this->artisan('supplier:review-td-specs',['--apply'=>true])->assertSuccessful();
        $this->assertSame([['key'=>'Максимальная температура рабочей среды, °С','value'=>'105 (только водяное отопление)']],$p->fresh()->specs);
    }

    public function test_review_corrects_exact_verified_energoflex_thickness_and_removes_backed_up_duplicate(): void
    {
        Storage::fake('local');
        $this->artisan('supplier:sync-td-komplekt',['--file'=>$this->csv([$this->row()]),'--apply'=>true,'--create-new'=>true])->assertSuccessful();
        $offer=SupplierProduct::where('supplier_article','AV-12345')->firstOrFail();
        $row=$this->row(['vendor_code'=>'EFXT016062SUPRBK-400','brand'=>'ENERGOFLEX','description'=>'Толщина изоляции: 6 мм']);
        $offer->update(['supplier_article'=>'EFXT016062SUPRBK-400','raw'=>$row+['identity_vendor_code'=>'EFXT016062SUPRBK-400','identity_brand'=>'ENERGOFLEX']]);
        $p=$offer->product;$p->allAttributeValues()->delete();
        $before=[['key'=>'Толщина стенки, мм','value'=>'2']];$added=['key'=>'Толщина изоляции','value'=>'6 мм'];
        $p->update(['supplier_id'=>null,'specs'=>array_merge($before,[$added])]);
        $oldAttr=\App\Models\Attribute::firstOrCreate(['category_id'=>$p->category_id,'name'=>'Толщина стенки, мм'],['type'=>'value','in_product'=>true]);
        $oldValue=\App\Models\ProductAttributeValue::create(['product_id'=>$p->id,'attribute_id'=>$oldAttr->id,'value'=>'2']);
        $dupAttr=\App\Models\Attribute::firstOrCreate(['category_id'=>$p->category_id,'name'=>'Толщина изоляции'],['type'=>'value','in_product'=>true,'suffix'=>'мм']);
        $dupValue=\App\Models\ProductAttributeValue::create(['product_id'=>$p->id,'attribute_id'=>$dupAttr->id,'value'=>'6']);
        Storage::disk('local')->put(TdKomplektFeed::DIRECTORY.'/spec-backups/black.json',json_encode(['product_id'=>$p->id,'before_specs'=>$before,'before_attributes'=>[$oldValue->toArray()],'added'=>[$added]]));
        $this->artisan('supplier:review-td-specs')->assertSuccessful();
        $this->assertSame('2',$oldValue->fresh()->value);
        $this->artisan('supplier:review-td-specs',['--apply'=>true])->assertSuccessful();
        $this->assertSame([['key'=>'Толщина стенки, мм','value'=>'6']],$p->fresh()->specs);
        $this->assertSame('6',$oldValue->fresh()->value);
        $this->assertDatabaseMissing('product_attribute_values',['id'=>$dupValue->id]);
        $this->artisan('supplier:review-td-specs',['--apply'=>true])->assertSuccessful();
        $this->assertCount(1,$p->fresh()->specs);
    }

    public function test_exact_viega_evidence_requires_matching_barcode_and_never_replaces_manual_temperature(): void
    {
        $review = app(\App\Services\Suppliers\TdKomplektReviewedSpecs::class);
        $this->assertSame([], $review->forRow($this->row(['vendor_code'=>'121884','brand'=>'VIEGA'])));
        $row=$this->row(['vendor_code'=>'121884','brand'=>'VIEGA','barcode'=>'4015211121884']);
        $this->assertNotEmpty($review->forRow($row));
        Storage::fake('local');
        $this->artisan('supplier:sync-td-komplekt',['--file'=>$this->csv([$this->row()]),'--apply'=>true,'--create-new'=>true])->assertSuccessful();
        $offer=SupplierProduct::where('supplier_article','AV-12345')->firstOrFail();
        $offer->update(['supplier_article'=>'121884','raw'=>$row+['identity_vendor_code'=>'121884','identity_brand'=>'VIEGA']]);
        $p=$offer->product;
        $before=[['key'=>'Максимальная температура рабочей среды, °С','value'=>'99 (проверено редактором)']];
        $p->update(['supplier_id'=>null,'specs'=>$before]);
        $this->artisan('supplier:review-td-specs',['--apply'=>true])->assertSuccessful();
        $this->assertSame('99 (проверено редактором)', $p->fresh()->specs[0]['value']);
    }

    public function test_unconfirmed_legacy_alca_flow_and_height_are_not_filled_from_similar_models(): void
    {
        Storage::fake('local');
        $this->artisan('supplier:sync-td-komplekt',['--file'=>$this->csv([$this->row()]),'--apply'=>true,'--create-new'=>true])->assertSuccessful();
        $p=SupplierProduct::where('supplier_article','AV-12345')->firstOrFail()->product;
        $p->update(['supplier_id'=>null,'specs'=>[]]);
        $p->allAttributeValues()->delete();
        foreach (['APZ1S-950'=>'8595580537937','APZ1S-1050'=>'8595580537869'] as $article=>$ean) {
            $result=app(\App\Services\Suppliers\TdKomplektSpecCompletion::class)->complete($p->fresh(),$this->row(['vendor_code'=>$article,'brand'=>'ALCA','barcode'=>$ean,'description'=>"Сток воды: 60 л/мин\nОбщая высота монтажа: 100–158 мм"]),true);
            $this->assertSame([], $result['added']);
            $this->assertSame([], $p->fresh()->specs);
            $this->assertSame(0, $p->allAttributeValues()->count());
        }
    }

    private function row(array $changes = []): array
    {
        return array_replace(['id' => '12345', 'okdp' => 'ЦБ-12345', 'name' => 'Тройник латунный AV Engineering 1/2', 'vendor_code' => 'AV-12345', 'brand' => 'AV Engineering', 'price' => '12,50', 'price_wholesale' => '8,10', 'warehouse_all' => '10 дней', 'warehouse_main' => '0', 'warehouse_add' => '10 дней', 'warehouse_rb' => '0', 'parentid_name3' => 'Резьбовые латунные фитинги и краны. AV Engineering', 'parentid_name4' => '', 'barcode' => '1234567890123', 'country' => 'Китай', 'description_short' => 'Латунный тройник', 'description' => "Размер: 1/2\nТест: <script>alert(1)</script>", 'media_img' => 'https://content.tools.by/images/products/test/photo.jpg', 'prop_unit' => 'шт.', 'prop_quantity_min' => '3', 'prop_multiplicity' => '1', 'prop_multiplicity_box' => '100', 'prop_manufacturer' => 'Завод', 'prop_importer' => 'ТД Комплект', 'vat' => '20'], $changes);
    }

    public function test_source_description_appendix_is_removed_without_overwriting_editorial_content(): void
    {
        $feed = new TdKomplektFeed;
        $row = $this->row(['name'=>'Контргайка 3/4" чугун оцинк. AV Engineering', 'description'=>"Материал изготовления: ковкий чугун,\nПрисоединительные размеры: 34,\nAVE-L-0050 Лен сантехнический 50гр, AV Engineering,\nAVE-FC-0160 Нить сантехническая 160 м, Fantastic Cord, AV Engineering,"]);
        $file=$this->csv([$row]);
        $this->artisan('supplier:sync-td-komplekt',['--file'=>$file,'--apply'=>true,'--create-new'=>true])->assertSuccessful();
        $offer=SupplierProduct::whereHas('supplier',fn($q)=>$q->where('code','td_komplekt'))->firstOrFail();
        $product=$offer->product;
        $product->update(['content'=>$feed->catalogFields($row,3)['content'],'specs'=>$feed->catalogFields($row,3)['specs']]);
        $offer->update(['raw'=>$row+['catalog_version'=>3]]);
        $this->artisan('supplier:sync-td-komplekt',['--file'=>$file,'--apply'=>true])->assertSuccessful();
        $this->assertStringNotContainsString('AVE-L-0050',$product->fresh()->content);
        $this->assertStringContainsString('3/4″',$product->fresh()->content);
        $this->assertStringContainsString('ковкий чугун',$product->fresh()->content);
        $this->assertStringContainsString('AVE-L-0050',$offer->fresh()->raw['description']);
        $product->update(['content'=>'Редакторское описание контргайки']);
        $this->artisan('supplier:sync-td-komplekt',['--file'=>$file,'--apply'=>true])->assertSuccessful();
        $this->assertSame('Редакторское описание контргайки',$product->fresh()->content);
        $single=$this->row(['description'=>'AVE-L-0050 Лен сантехнический 50гр, AV Engineering,']);
        $this->assertSame($feed->catalogFields($single,3)['content'],$feed->catalogFields($single)['content']);
    }

    public function test_description_repair_is_previewable_backed_up_and_idempotent(): void
    {
        $row=$this->row(['description'=>"Материал: латунь\nAVE-L-0050 Лен сантехнический 50гр, AV Engineering,\nAVE-FC-0160 Нить сантехническая 160 м, AV Engineering,"]);
        $this->artisan('supplier:sync-td-komplekt',['--file'=>$this->csv([$row]),'--apply'=>true,'--create-new'=>true])->assertSuccessful();
        $p=Product::where('sku','TDK-12345')->firstOrFail();
        $old=(new TdKomplektFeed)->catalogFields($row,3)['content'];
        $p->update(['content'=>$old]);
        Storage::fake('local');
        $this->artisan('supplier:repair-td-descriptions')->assertSuccessful();
        $this->assertSame($old,$p->fresh()->content);
        $this->artisan('supplier:repair-td-descriptions',['--apply'=>true])->assertSuccessful();
        $this->assertStringNotContainsString('AVE-L-0050',$p->fresh()->content);
        $this->assertCount(1,Storage::disk('local')->allFiles(TdKomplektFeed::DIRECTORY.'/description-backups'));
        $this->artisan('supplier:repair-td-descriptions',['--apply'=>true])->assertSuccessful();
        $this->assertCount(1,Storage::disk('local')->allFiles(TdKomplektFeed::DIRECTORY.'/description-backups'));
        $p->update(['content'=>'Описание редактора']);
        $this->artisan('supplier:repair-td-descriptions',['--apply'=>true])->assertSuccessful();
        $this->assertSame('Описание редактора',$p->fresh()->content);
    }

    private function csv(array $rows): string
    {
        $file = Storage::disk('local')->path('td-test.csv');
        $h = fopen($file, 'wb');
        fwrite($h, "\xEF\xBB\xBF");
        fputcsv($h, array_keys($rows[0]), ';', '"', '');
        foreach ($rows as $row) {
            fputcsv($h, array_values($row), ';', '"', '');
        } fclose($h);

        return $file;
    }

    public function test_warehouses_dates_and_all_source_fields_are_preserved_without_double_counting(): void
    {
        $row = $this->row(['warehouse_all' => '7', 'warehouse_main' => '2', 'warehouse_rb' => '5',
            'warehouse_add' => '10 дней', 'delivery' => '2027-02-05', 'prop_tnved' => '12345678',
            'prop_weight_gross' => '12,34', 'prop_warranty' => '12', 'barcode_old' => '9876543210123']);
        $file = $this->csv([$row]);
        $args = ['--file' => $file, '--apply' => true, '--create-new' => true];
        $this->artisan('supplier:sync-td-komplekt', $args)->assertSuccessful();
        $offer = SupplierProduct::whereHas('supplier', fn ($q) => $q->where('code', 'td_komplekt'))->firstOrFail();
        $this->assertSame(7, $offer->stock_quantity);
        $this->assertSame(7, $offer->product->stock_qty);
        $this->assertSame([2, null, 5], array_column($offer->fulfillment_details['warehouses'], 'quantity'));
        $this->assertSame('2027-02-05', $offer->fulfillment_details['delivery_date']);
        $this->assertFalse($offer->fulfillment_details['quantity_conflict']);
        foreach ($row as $field => $value) {
            $this->assertSame($value, $offer->raw[$field]);
        }
        $this->artisan('supplier:sync-td-komplekt', $args)->assertSuccessful();
        $this->assertSame($offer->fulfillment_details, $offer->fresh()->fulfillment_details);
        $manager = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $product = Product::withSupplierChannels()->findOrFail($offer->product_id);
        $context = app(ManagerStorefrontProductContext::class)->offers($product, $manager)->first();
        $this->assertSame('7 шт.', $context['stock']);
        $this->assertContains('Основной склад: 2 шт.', $context['warehouse_breakdown']);
        $this->assertContains('Дополнительный склад: 10 дней', $context['warehouse_breakdown']);
        $this->assertSame('ЦБ-12345', $context['catalog_code']);
        $this->assertCount(count($row), TdKomplektSourceData::fields($offer->raw));
        $this->actingAs($manager)->view('partials.manager-product-context', ['product' => $product])
            ->assertSee('Основной склад: 2 шт.')->assertSee('05.02.2027');
        auth()->logout();
        $this->view('partials.manager-product-context', ['product' => $product])->assertDontSee('Основной склад');
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $component = Livewire::actingAs($admin)->test(SupplierProductsRelationManager::class, [
            'ownerRecord' => $offer->supplier,
            'pageClass' => ViewSupplier::class,
        ]);
        $component->call('mountAction', 'tdKomplektSourceData', [], ['table' => true, 'recordKey' => (string) $offer->id])
            ->assertSet('mountedActions.0.name', 'tdKomplektSourceData');
        $content = $component->instance()->getMountedAction()->getModalContent()->render();
        $this->assertStringContainsString('Код ТН ВЭД', $content);
        $this->assertStringContainsString('12345678', $content);
    }

    public function test_catalog_upgrade_adds_video_and_service_facts_but_preserves_manual_fields(): void
    {
        $row = $this->row(['media_video' => 'https://www.youtube.com/embed/hXsyODluA-g', 'prop_purpose' => 'Для дома',
            'prop_shelf_life' => 'Не ограничен', 'prop_warranty' => '12']);
        $file = $this->csv([$row]);
        $args = ['--file' => $file, '--apply' => true, '--create-new' => true];
        $this->artisan('supplier:sync-td-komplekt', $args)->assertSuccessful();
        $offer = SupplierProduct::whereHas('supplier', fn ($q) => $q->where('code', 'td_komplekt'))->firstOrFail();
        $feed = new TdKomplektFeed;
        $offer->product->update($feed->catalogFields($row, 2) + ['video_url' => null]);
        $offer->update(['raw' => $row + ['catalog_version' => 2]]);
        $this->artisan('supplier:sync-td-komplekt', $args)->assertSuccessful();
        $p = $offer->product->fresh();
        $this->assertSame($row['media_video'], $p->video_url);
        $service = collect($p->service_info)->pluck('value', 'key');
        $this->assertSame('Для дома', $service['Назначение']);
        $this->assertArrayNotHasKey('Гарантия', $service->all());
        $p->update(['video_url' => 'https://youtu.be/manual-video', 'service_info' => [['key' => 'Примечание', 'value' => 'Ручное']]]);
        $this->artisan('supplier:sync-td-komplekt', $args)->assertSuccessful();
        $this->assertSame('https://youtu.be/manual-video', $p->fresh()->video_url);
        $this->assertSame('Ручное', $p->fresh()->service_info[0]['value']);
        $this->assertNull(TdKomplektFeed::video('https://evil.example/embed/hXsyODluA-g'));
        $this->assertNull($feed->fulfillmentDetails(['delivery' => '2026-02-30'])['delivery_date']);
        $this->assertTrue($feed->fulfillmentDetails(['warehouse_all' => '3', 'warehouse_main' => '5'])['quantity_conflict']);
        $fields = TdKomplektSourceData::fields(['name' => '<script>secret()</script>', 'prop_713' => '0']);
        $this->view('filament.td-komplekt-source-data', ['record' => $offer, 'fields' => $fields])
            ->assertDontSee('<script>secret()</script>', false)->assertSee('&lt;script&gt;secret()&lt;/script&gt;', false)->assertSee('Признак 713');
    }

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Category::firstOrCreate(['slug' => 'rezbovye-fitingi'], ['name' => 'Резьбовые фитинги', 'parent_id' => 0, 'is_active' => true]);
    }

    public function test_rebranded_alca_articles_match_but_model_suffixes_remain_separate(): void
    {
        $brand = Brand::create(['name' => 'ALCA', 'slug' => 'alca-test']);
        $category = Category::where('slug', 'rezbovye-fitingi')->firstOrFail();
        $canonical = Product::create(['brand_id' => $brand->id, 'category_id' => $category->id, 'name' => 'Водослив A391 ALCA',
            'sku' => 'A391', 'slug' => 'alca-a391-test', 'price' => 100, 'is_active' => true]);
        $variant = Product::create(['brand_id' => $brand->id, 'category_id' => $category->id, 'name' => 'Трап APV1-BL-01 ALCA',
            'sku' => 'APV1', 'slug' => 'alca-apv1-test', 'price' => 100, 'is_active' => true]);
        $matcher = new TdKomplektMatcher;
        $this->assertSame($canonical->id, $matcher->match($this->row(['brand' => 'Alcaplast', 'vendor_code' => 'A391']))['product_id']);
        $result = $matcher->match($this->row(['brand' => 'Alcaplast', 'vendor_code' => 'APV1']));
        $this->assertNull($result['product_id']);
        $this->assertSame('variant_unconfirmed', $result['reason']);
        $this->assertFalse($variant->fresh()->is_archived);
    }

    public function test_distinct_brand_articles_create_independent_cards_and_missing_photos_can_be_kept_hidden(): void
    {
        $brand = Brand::create(['name' => 'UNIPUMP', 'slug' => 'unipump-collision-test']);
        $category = Category::firstOrCreate(['slug' => 'pump-collision'], ['name' => 'Насосы', 'parent_id' => 0]);
        $foreign = Product::create(['brand_id' => $brand->id, 'category_id' => $category->id, 'name' => 'Насос UNIPUMP',
            'sku' => 'AV-12345', 'slug' => 'foreign-pump-collision', 'price' => 700, 'is_active' => true]);
        $this->artisan('supplier:sync-td-komplekt', ['--file' => $this->csv([$this->row()]), '--apply' => true, '--create-new' => true])->assertSuccessful();
        $offer = SupplierProduct::whereHas('supplier', fn ($q) => $q->where('code', 'td_komplekt'))->firstOrFail();
        $this->assertNotSame($foreign->id, $offer->product_id);
        $this->assertSame('AV Engineering', $offer->product->brand->name);
        $this->assertEquals(700, $foreign->fresh()->price);
        $row = $this->row(['vendor_code' => '', 'media_img' => '', 'id' => '54321', 'okdp' => 'ЦБ-54321', 'barcode' => '4620755641356', 'name' => 'Тройник AV Engineering без фото']);
        // Keep a full source snapshot so old stock cannot be withdrawn by a partial test file.
        $file = $this->csv([$this->row(), $row]);
        $args = ['--file' => $file, '--apply' => true, '--create-new' => true, '--create-drafts' => true];
        $this->artisan('supplier:sync-td-komplekt', $args)->assertSuccessful();
        $draft = SupplierProduct::where('supplier_id', $offer->supplier_id)->where('source_wp_id', 54321)->firstOrFail()->product;
        $this->assertFalse($draft->is_active);
        $this->assertSame(Product::CREATED_VIA_AWAITING_PHOTOS, $draft->created_via);
        $this->assertNotContains('Артикул производителя', array_column($draft->specs, 'key'));
        $this->artisan('supplier:sync-td-komplekt', $args)->assertSuccessful();
        $this->assertSame($draft->id, SupplierProduct::where('supplier_id', $offer->supplier_id)->where('source_wp_id', 54321)->value('product_id'));
        $this->assertFalse($draft->fresh()->is_active);
    }

    public function test_parser_preserves_multiline_csv_and_never_turns_days_into_stock(): void
    {
        $parser = new TdKomplektFeed;
        $rows = $parser->parse($this->csv([$this->row()]));
        $this->assertSame(12.5, $rows[12345]['_data']['retail']);
        $this->assertSame(8.1, $rows[12345]['_data']['wholesale']);
        $this->assertSame(10, $rows[12345]['_data']['delivery_days']);
        $this->assertNull($rows[12345]['_data']['quantity']);
        $this->assertFalse($rows[12345]['_data']['in_stock']);
        $this->assertSame('preorder', $rows[12345]['_data']['stock_status']);
        $this->assertSame(15, $parser->stock('15')['quantity']);
        $this->assertSame('unknown', $parser->stock('уточнить')['stock_status']);
        $this->assertSame('out_of_stock', $parser->stock('0')['stock_status']);
        $this->assertNull(TdKomplektFeed::image('https://evil.example/photo.jpg'));
        $this->assertSame('rezbovye-fitingi', $parser->category($this->row()));
        $this->assertSame('sharovye-krany', $parser->category($this->row(['name' => 'Кран шаровой 1/2'])));
        $this->assertNull($parser->category($this->row(['name' => 'Кран водоразборный SUS304'])));
        $steel = collect($parser->specs($this->row(['description' => 'Материал: нержавеющая сталь'])))->pluck('value', 'key');
        $this->assertSame('нержавеющая сталь', $steel['Материал']);
    }

    public function test_create_is_idempotent_stores_wholesale_and_retail_separately_and_handles_missing_stock(): void
    {
        $file = $this->csv([$this->row(['warehouse_all' => '7'])]);
        $this->artisan('supplier:sync-td-komplekt', ['--file' => $file, '--dry-run' => true, '--create-new' => true])->assertSuccessful();
        $this->assertDatabaseMissing('suppliers', ['code' => 'td_komplekt']);
        $this->artisan('supplier:sync-td-komplekt', ['--file' => $file, '--apply' => true, '--create-new' => true])->assertSuccessful();
        $offer = SupplierProduct::whereHas('supplier', fn ($q) => $q->where('code', 'td_komplekt'))->where('source_wp_id', 12345)->firstOrFail();
        $id = $offer->product_id;
        $this->assertEquals(8.1, $offer->price_byn);
        $this->assertSame(TdKomplektFeed::key($this->row()['okdp']), $offer->supplier_catalog_code);
        $this->assertEquals(12.5, $offer->product->price);
        $this->assertSame(7, $offer->stock_quantity);
        $this->assertTrue($offer->product->in_stock);
        $this->assertSame('3', $offer->raw['prop_quantity_min']);
        $this->assertStringNotContainsString('<script>', $offer->product->content);
        $this->assertNotEmpty($offer->product->specs);
        $this->assertGreaterThan(0, $offer->product->allAttributeValues()->count());
        $file = $this->csv([$this->row(['price' => '13,00', 'warehouse_all' => '10 дней'])]);
        $this->artisan('supplier:sync-td-komplekt', ['--file' => $file, '--apply' => true, '--create-new' => true])->assertSuccessful();
        $this->assertSame(1, SupplierProduct::whereHas('supplier', fn ($q) => $q->where('code', 'td_komplekt'))->count());
        $offer->refresh();
        $this->assertSame($id, $offer->product_id);
        $this->assertEquals(13, $offer->product->price);
        $this->assertFalse($offer->in_stock);
        $this->assertNull($offer->stock_quantity);
    }

    public function test_exact_match_does_not_overwrite_other_suppliers_retail_and_brand_collision_is_not_linked(): void
    {
        $brand = Brand::create(['name' => 'AV Engineering', 'slug' => 'av-test']);
        $p = Product::create(['name' => 'Другой заголовок', 'sku' => 'AV-12345', 'slug' => 'exact-av', 'brand_id' => $brand->id, 'category_id' => Category::where('slug', 'rezbovye-fitingi')->value('id'), 'price' => 30, 'is_active' => true, 'is_archived' => false]);
        $this->artisan('supplier:sync-td-komplekt', ['--file' => $this->csv([$this->row()]), '--apply' => true, '--create-new' => true])->assertSuccessful();
        $this->assertSame($p->id, SupplierProduct::whereHas('supplier', fn ($q) => $q->where('code', 'td_komplekt'))->first()->product_id);
        $this->assertEquals(30, $p->fresh()->price);
        $this->assertNull((new TdKomplektMatcher)->match($this->row(['brand' => 'OTHER']))['product_id']);
        $this->assertSame('brand_unconfirmed', (new TdKomplektMatcher)->match($this->row(['brand' => 'OTHER']))['reason']);
    }

    public function test_ambiguous_articles_and_duplicate_feed_barcodes_do_not_create_or_link_cards(): void
    {
        $b = Brand::create(['name' => 'AV Engineering', 'slug' => 'av-test']);
        foreach (['a', 'b'] as $slug) {
            Product::create(['name' => $slug, 'sku' => 'SKU-'.$slug, 'specs' => [['key' => 'Артикул производителя', 'value' => 'AV-12345']], 'slug' => $slug, 'brand_id' => $b->id, 'category_id' => Category::where('slug', 'rezbovye-fitingi')->value('id'), 'price' => 20, 'is_active' => true, 'is_archived' => false]);
        }
        $before = Product::count();
        $this->artisan('supplier:sync-td-komplekt', ['--file' => $this->csv([$this->row(), $this->row(['id' => '67890', 'vendor_code' => 'OTHER-456'])]), '--apply' => true, '--create-new' => true])->assertSuccessful();
        $this->assertSame($before, Product::count());
        $this->assertSame(0, SupplierProduct::whereHas('supplier', fn ($q) => $q->where('code', 'td_komplekt'))->whereNotNull('product_id')->count());
    }

    public function test_identifier_change_stays_in_review_and_large_price_change_is_not_silently_published(): void
    {
        $this->artisan('supplier:sync-td-komplekt', ['--file' => $this->csv([$this->row()]), '--apply' => true, '--create-new' => true])->assertSuccessful();
        $id = SupplierProduct::whereHas('supplier', fn ($q) => $q->where('code', 'td_komplekt'))->first()->product_id;
        $this->artisan('supplier:sync-td-komplekt', ['--file' => $this->csv([$this->row(['price' => '1000'])]), '--apply' => true])->assertSuccessful();
        $this->assertEquals(12.5, Product::find($id)->price);
        for ($i = 0; $i < 2; $i++) {
            $this->artisan('supplier:sync-td-komplekt', ['--file' => $this->csv([$this->row(['vendor_code' => 'CHANGED', 'warehouse_all' => '99'])]), '--apply' => true, '--create-new' => true])->assertSuccessful();
        }
        $offer = SupplierProduct::whereHas('supplier', fn ($q) => $q->where('code', 'td_komplekt'))->first();
        $this->assertSame($id, $offer->product_id);
        $this->assertFalse($offer->in_stock);
        $this->assertSame('review', $offer->match_status);
        $this->assertNull($offer->fulfillment_details);
    }

    public function test_remote_fetch_is_cached_and_errors_do_not_expose_the_access_url(): void
    {
        $url = 'https://tools.by/api/eshop-export/AAAAAAAAAAAAAAAAAAAAAAAAAA?format=csv';
        Storage::disk('local')->put(TdKomplektFeed::DIRECTORY.'/config.json', json_encode(['url' => $url]));
        $rows = [];
        for ($i = 1; $i <= 100; $i++) {
            $rows[] = $this->row(['id' => (string) $i, 'okdp' => 'OK-'.$i]);
        }
        Http::fake([$url => Http::response(file_get_contents($this->csv($rows)), 200)]);
        $feed = new TdKomplektFeed;
        $this->assertCount(100, $feed->load());
        $this->assertCount(100, $feed->load());
        Http::assertSentCount(1);
        Storage::disk('local')->delete(TdKomplektFeed::DIRECTORY.'/latest.csv');
        try {
            $feed->load();
            $this->fail('Request spacing must be enforced');
        } catch (\RuntimeException $e) {
            $this->assertStringNotContainsString('AAAAAAAA', $e->getMessage());
        }
        Http::assertSentCount(1);
    }

    public function test_dash_separated_source_facts_upgrade_old_cards_without_duplicates_or_loss_of_manual_edits(): void
    {
        $row = $this->row(['description' => "Тип фитинга - Колено\nДиаметр — 25 мм<br>Цвет: Синий\nТемпература: от -190 до +370"]);
        $file = $this->csv([$row]);
        $feed = new TdKomplektFeed;
        $this->artisan('supplier:sync-td-komplekt', ['--file' => $file, '--apply' => true, '--create-new' => true])->assertSuccessful();
        $offer = SupplierProduct::whereHas('supplier', fn ($q) => $q->where('code', 'td_komplekt'))->firstOrFail();
        $p = $offer->product;
        $p->update(['specs' => $feed->specs($row, 1)]);
        $offer->update(['raw' => $row + ['catalog_version' => 1]]);
        $this->artisan('supplier:sync-td-komplekt', ['--file' => $file, '--apply' => true, '--create-new' => true])->assertSuccessful();
        $facts = collect($p->fresh()->specs)->pluck('value', 'key');
        $this->assertSame('Колено', $facts['Тип фитинга']);
        $this->assertSame('25 мм', $facts['Диаметр']);
        $this->assertSame('Синий', $facts['Цвет']);
        $this->assertSame('от -190 до +370', $facts['Температура']);
        $this->assertSame(1, Product::where('supplier_id', $offer->supplier_id)->count());
        $this->assertDatabaseHas('product_attribute_values', ['product_id' => $p->id, 'value' => 'Колено']);
        $manual = [...$p->fresh()->specs, ['key' => 'Примечание', 'value' => 'Ручная правка']];
        $p->update(['specs' => $manual]);
        $this->artisan('supplier:sync-td-komplekt', ['--file' => $file, '--apply' => true])->assertSuccessful();
        $this->assertSame($manual, $p->fresh()->specs);
    }

    public function test_product_service_tab_shows_supplier_rows_and_legacy_maps_with_escaped_values(): void
    {
        $this->artisan('supplier:sync-td-komplekt', ['--file' => $this->csv([$this->row(['description' => 'Номинальный диаметр: 25x1"'])]), '--apply' => true, '--create-new' => true])->assertSuccessful();
        $p = Product::where('sku', 'TDK-12345')->firstOrFail();
        DB::table('attributes')->where('category_id', $p->category_id)->where('name', 'Номинальный диаметр')->update(['suffix' => 'мм']);
        $url = '/rezbovye-fitingi/'.$p->slug;
        $response = $this->get($url)->assertOk()->assertSeeText('Минимальный заказ')->assertSeeText('Кратность заказа')->assertSeeText('Импортёр')->assertSee('25x1&quot;', false);
        $this->assertDoesNotMatchRegularExpression('/25x1&quot;\s+мм/u', $response->getContent());
        $p->update(['service_info' => ['Гарантийное обслуживание' => 'По документам поставщика', 'Безопасный вывод' => '<script>supplier</script>']]);
        $this->get($url)->assertOk()->assertSeeText('Гарантийное обслуживание')->assertSeeText('По документам поставщика')->assertSee('&lt;script&gt;supplier&lt;/script&gt;', false)->assertDontSee('<script>supplier</script>', false);
    }

    public function test_new_pump_export_creates_tanks_and_spares_in_separate_existing_categories_without_duplicates(): void
    {
        foreach (['membrannye-baki' => 'Мембранные баки', 'komplektuyushchie-dlya-nasosov' => 'Комплектующие для насосов'] as $slug => $name) {
            Category::firstOrCreate(['slug' => $slug], ['name' => $name, 'parent_id' => 0, 'is_active' => true]);
        }
        $rows = [];
        foreach ([['810001', 'TEST-WRV8', 'Бак мембранный тестовый Wester', 'membrannye-baki'], ['810002', 'TEST-MEM24', 'Мембрана тестовая для бака Wester', 'komplektuyushchie-dlya-nasosov']] as [$id,$article,$name,$category]) {
            $rows[] = $this->row(['id' => $id, 'okdp' => 'TEST-'.$id, 'vendor_code' => $article, 'name' => $name, 'brand' => 'Wester', 'barcode' => '1234567'.$id, 'parentid_name1' => 'Насосы и насосное оборудование', 'parentid_name2' => 'Баки мембранные', 'parentid_name3' => '', 'description' => 'Объем бака: 8 л']);
        }
        $file = $this->csv($rows);
        $this->artisan('supplier:sync-td-komplekt', ['--file' => $file, '--apply' => true, '--create-new' => true])->assertSuccessful();
        $this->assertSame('membrannye-baki', Product::where('sku', 'TDK-810001')->firstOrFail()->category->slug);
        $this->assertSame('komplektuyushchie-dlya-nasosov', Product::where('sku', 'TDK-810002')->firstOrFail()->category->slug);
        $this->artisan('supplier:sync-td-komplekt', ['--file' => $file, '--apply' => true, '--create-new' => true])->assertSuccessful();
        $this->assertSame(2, Product::whereIn('sku', ['TDK-810001', 'TDK-810002'])->count());
    }

    public function test_exact_wester_model_finds_existing_tank_but_duplicate_models_require_review(): void
    {
        $brand = Brand::firstOrCreate(['slug' => 'wester-model-test'], ['name' => 'Wester']);
        $category = Category::firstOrCreate(['slug' => 'membrannye-baki'], ['name' => 'Мембранные баки', 'parent_id' => 0, 'is_active' => true]);
        $unique = Product::create(['brand_id' => $brand->id, 'category_id' => $category->id, 'sku' => 'OLD-WRV-777', 'slug' => 'old-wrv-777', 'name' => 'Мембранный бак Wester WRV 777', 'price' => 100, 'is_active' => true, 'is_archived' => false]);
        foreach (['a', 'b'] as $suffix) {
            Product::create(['brand_id' => $brand->id, 'category_id' => $category->id, 'sku' => 'OLD-WRV-888-'.$suffix, 'slug' => 'old-wrv-888-'.$suffix, 'name' => 'Бак мембранный WRV 888 Wester', 'price' => 100, 'is_active' => true, 'is_archived' => false]);
        }
        $matcher = new TdKomplektMatcher;
        $row = $this->row(['parentid_name1' => 'Насосы и насосное оборудование', 'parentid_name2' => 'Баки мембранные', 'parentid_name3' => '', 'brand' => 'Wester', 'name' => 'Бак мембранный для отопления Wester WRV777', 'vendor_code' => 'WRV777']);
        $this->assertSame($unique->id, $matcher->match($row)['product_id']);
        $this->assertSame('exact_manufacturer_model', $matcher->match($row)['reason']);
        $row['name'] = 'Бак мембранный для отопления Wester WRV888';
        $row['vendor_code'] = 'WRV888';
        $this->assertNull($matcher->match($row)['product_id']);
        $this->assertSame('ambiguous', $matcher->match($row)['reason']);
        $row['name'] = 'Бак мембранный Wester WRV8880';
        $row['vendor_code'] = 'WRV8880';
        $this->assertNull($matcher->match($row)['product_id']);
        $this->assertSame('unmatched', $matcher->match($row)['reason']);
    }
    public function test_reviewed_model_is_created_once_and_its_repeated_source_row_stays_unlinked(): void
    {
        $records = json_decode(file_get_contents(resource_path('data/td-komplekt-review-2026-12-16.json')), true);
        $ids = ['1585041', '1772225']; // Same M70, packaged and bulk source rows.
        $rows = [];
        foreach ($ids as $id) {
            $rows[] = $this->row(['id' => $id] + $records[$id]['identity']);
        }
        Category::firstOrCreate(['slug' => 'installyatsii-i-armatura-bachkov'], ['name' => 'Инсталляции', 'parent_id' => 0]);
        $file = $this->csv($rows);
        $this->artisan('supplier:sync-td-komplekt', ['--file' => $file, '--apply' => true, '--create-new' => true])->assertSuccessful();
        $product = Product::where('sku', 'TDK-1585041')->firstOrFail();
        $this->assertNull(SupplierProduct::where('source_wp_id', 1772225)->value('product_id'));
        $ignored = SupplierProduct::where('source_wp_id', 1772225)->firstOrFail();
        $this->assertSame('ignored', $ignored->match_status);
        $cards = app(\App\Services\Suppliers\SupplierOfferCards::class);
        $this->assertArrayNotHasKey($ignored->id, $cards->search('Кнопка'));
        try {
            $cards->create($ignored->id);
            $this->fail('A reviewed duplicate must not become another card');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Новая карточка не требуется', $e->getMessage());
        }
        $this->artisan('supplier:sync-td-komplekt', ['--file' => $file, '--apply' => true, '--create-new' => true])->assertSuccessful();
        $this->assertSame(1, Product::whereIn('sku', ['TDK-1585041', 'TDK-1772225'])->count());
        $this->assertSame($product->id, SupplierProduct::where('source_wp_id', 1585041)->value('product_id'));
    }

    public function test_reviewed_incomplete_card_stays_hidden_and_keeps_receiving_stock(): void
    {
        $records = json_decode(file_get_contents(resource_path('data/td-komplekt-review-2026-12-16.json')), true);
        $row = $this->row(['id' => '1769539', 'warehouse_all' => '5'] + $records['1769539']['identity']);
        Category::firstOrCreate(['slug' => 'vnutrennyaya-kanalizatsiya'], ['name' => 'Канализация', 'parent_id' => 0]);
        $this->artisan('supplier:sync-td-komplekt', ['--file' => $this->csv([$row]), '--apply' => true, '--create-new' => true])->assertSuccessful();
        $p = Product::where('sku', 'TDK-1769539')->firstOrFail();
        $this->assertFalse($p->is_active);
        $row['warehouse_all'] = '8';
        $this->artisan('supplier:sync-td-komplekt', ['--file' => $this->csv([$row]), '--apply' => true, '--create-new' => true])->assertSuccessful();
        $this->assertSame(8, SupplierProduct::where('product_id', $p->id)->value('stock_quantity'));
        $this->assertFalse($p->fresh()->is_active);
    }

    public function test_review_is_invalidated_by_a_changed_article_and_guarded_against_target_changes(): void
    {
        $review = new \App\Services\Suppliers\TdKomplektReviewedRows([
            '12345' => ['identity' => ['vendor_code' => 'AV-12345'], 'action' => 'draft'],
        ]);
        $this->assertNotNull($review->decision($this->row()));
        $this->assertNull($review->decision($this->row(['vendor_code' => 'OTHER'])));
        $this->assertNull((new \App\Services\Suppliers\TdKomplektReviewedRows([
            '12345' => ['identity' => [], 'action' => 'link', 'product_id' => 999999, 'product_sku' => 'gone', 'product_name' => 'gone'],
        ]))->decision($this->row()));
    }

    public function test_cvik_spelling_change_does_not_withdraw_stock_or_create_another_card(): void
    {
        $row = $this->row(['brand' => 'ЦВIК']);
        $this->artisan('supplier:sync-td-komplekt', ['--file' => $this->csv([$row]), '--apply' => true, '--create-new' => true])->assertSuccessful();
        $offer = SupplierProduct::where('source_wp_id', 12345)->firstOrFail();
        $id = $offer->product_id;
        $row['brand'] = 'ЦВИК';
        $row['warehouse_all'] = '7';
        $this->artisan('supplier:sync-td-komplekt', ['--file' => $this->csv([$row]), '--apply' => true, '--create-new' => true])->assertSuccessful();
        $this->assertSame($id, $offer->fresh()->product_id);
        $this->assertTrue($offer->fresh()->in_stock);
        $this->assertSame('matched', $offer->fresh()->match_status);
        $this->assertSame(7, $offer->fresh()->stock_quantity);
    }

    public function test_repeated_ean_does_not_block_an_independent_exact_brand_and_article_match(): void
    {
        $brand = Brand::create(['name' => 'AV Engineering', 'slug' => 'av-exact-duplicate-ean']);
        $p = Product::create(['name' => 'Exact article', 'sku' => 'AV-12345', 'slug' => 'exact-article-ean', 'brand_id' => $brand->id,
            'category_id' => Category::where('slug', 'rezbovye-fitingi')->value('id'), 'price' => 20, 'is_active' => true]);
        $this->artisan('supplier:sync-td-komplekt', ['--file' => $this->csv([$this->row(), $this->row(['id' => '67890', 'vendor_code' => 'OTHER-456'])]), '--apply' => true, '--create-new' => true])->assertSuccessful();
        $this->assertSame($p->id, SupplierProduct::where('source_wp_id', 12345)->value('product_id'));
        $this->assertNull(SupplierProduct::where('source_wp_id', 67890)->value('product_id'));
    }
}
