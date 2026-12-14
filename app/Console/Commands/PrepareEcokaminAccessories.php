<?php

namespace App\Console\Commands;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductAccessory;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class PrepareEcokaminAccessories extends Command
{
    protected $signature = 'catalog:prepare-ecokamin-accessories {--apply : Сохранить разделы, шесть черновиков и непроверенные связи}';

    protected $description = 'Подготовить выбранные аксессуары ЭкоКамина, без публикации, цен, остатков, заказов и резервов';

    public const ROWS = [
        ['KDMN174', 'Кожух дополнительный чёрный для Мюнхена PKN174, 1230 мм', 'kozhuhi-dlya-kaminov', ['PS-011.425'], 113],
        ['KDPKN194', 'Кожух дополнительный чёрный для Мюнхена Гигант, 1200 мм', 'kozhuhi-dlya-kaminov', ['PS-008.973'], 114],
        ['KD031', 'Кожух дополнительный чёрный для Баварии Три стекла, 1230 мм', 'kozhuhi-dlya-kaminov', ['PS-008.969'], 101],
        ['KDKPN 202', 'Кожух дополнительный чёрный для Праги Три стекла NEW, 1230 мм', 'kozhuhi-dlya-kaminov', ['PS-012.218'], 117],
        ['LP001', 'Лист каминный №1, 650×990 мм', 'kaminnye-listy', ['PS-005.435', 'PS-008.958'], 123],
        ['LP002', 'Лист каминный №2, 600×800 мм', 'kaminnye-listy', ['PS-005.436', 'PS-005.503', 'PS-005.122', 'PS-008.920'], 124],
    ];

    public function handle(): int
    {
        DB::beginTransaction();
        try {
            $root = Category::where('slug', 'kaminy')->firstOrFail();
            $category = Category::firstOrNew(['slug' => 'aksessuary-kaminy']);
            if ($category->exists && (int) $category->parent_id !== (int) $root->id) {
                throw new RuntimeException('Существующий раздел расположен в другой ветке.');
            }
            $category->fill(['parent_id' => $root->id, 'name' => 'Аксессуары и комплектующие для каминов', 'h1' => 'Аксессуары и комплектующие для каминов']);
            if (! $category->exists) {
                $category->is_active = true;
            }
            $category->save();
            $cats = [];
            foreach (['kozhuhi-dlya-kaminov' => 'Кожухи для каминов', 'kaminnye-listy' => 'Каминные листы'] as $slug => $name) {
                $c = Category::firstOrNew(['slug' => $slug]);
                if ($c->exists && (int) $c->parent_id !== (int) $category->id) {
                    throw new RuntimeException('Подраздел уже используется в другой ветке.');
                }
                if (! $c->exists) {
                    $c->fill(['parent_id' => $category->id, 'name' => $name, 'h1' => $name, 'is_active' => true])->save();
                }$cats[$slug] = $c;
            }
            $supplier = Supplier::where('code', 'sanbusinessgroup')->where('is_active', true)->firstOrFail();
            $brand = Brand::where('slug', 'ecokamin')->firstOrFail();
            $created = 0;
            $links = 0;
            foreach (self::ROWS as [$article,$name,$slug,$models,$row]) {
                $matches = SupplierProduct::where('supplier_id', $supplier->id)->where('supplier_article', $article)->lockForUpdate()->get();
                if ($matches->count() > 1) {
                    throw new RuntimeException('Неоднозначный артикул '.$article);
                }
                $p = $matches->first()?->product;
                $sku = 'ECOKAMIN-'.str_replace(' ', '', $article);
                $p ??= Product::where('sku', $sku)->first();
                if ($p && (int) $p->brand_id !== (int) $brand->id) {
                    throw new RuntimeException('Артикул занят товаром другого бренда.');
                }
                if (! $p) {
                    $p = Product::create(['sku' => $sku, 'slug' => Str::slug($sku), 'name' => $name, 'h1' => $name, 'category_id' => $cats[$slug]->id, 'brand_id' => $brand->id,
                        'price' => 0, 'currency' => 'BYN', 'unit' => 'шт', 'is_active' => false, 'is_archived' => false, 'requires_price_confirmation' => true, 'created_via' => Product::CREATED_VIA_AWAITING_PHOTOS, 'availability_status' => Product::AVAILABILITY_CHECK]);
                    $created++;
                } else {
                    DB::table('products')->where('id', $p->id)->update(['category_id' => $cats[$slug]->id]);
                }
                $offer = SupplierProduct::firstOrNew(['supplier_id' => $supplier->id, 'supplier_article' => $article]);
                if (! $offer->exists || ! $offer->product_id) {
                    $offer->fill(['product_id' => $p->id, 'product_sku' => $p->sku, 'supplier_name' => $name, 'match_status' => 'matched', 'match_confidence' => 'reviewed_accessory_article'])->save();
                }
                foreach ($models as $sku) {
                    $model = Product::where('sku', $sku)->where('brand_id', $brand->id)->first();
                    if (! $model) {
                        $this->warn('Нет точной базовой модели '.$sku.'; связь не создана.');

                        continue;
                    }
                    $link = ProductAccessory::firstOrCreate(['product_id' => $model->id, 'accessory_product_id' => $p->id], ['kind' => 'option', 'compatibility_note' => $name,
                        'evidence' => 'Ведомость ЭкоКамина 11.12.2026, строка '.$row.'. Назначение по наименованию поставщика; требуется техническая проверка перед публикацией.', 'is_confirmed' => false]);
                    $links += (int) $link->wasRecentlyCreated;
                }
            }
            $this->info('Новых черновиков: '.$created.'. Новых связей на проверку: '.$links.'. Цены, остатки, заказы и резервы не менялись.');
            if ($this->option('apply')) {
                DB::commit();
                $this->info('Подготовка сохранена. Товары и совместимость не публиковались.');
            } else {
                DB::rollBack();
                $this->info('Предпросмотр: изменения отменены. Для сохранения --apply.');
            }

            return self::SUCCESS;
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error($e instanceof RuntimeException ? $e->getMessage() : 'Подготовка отменена.');

            return self::FAILURE;
        }
    }
}
