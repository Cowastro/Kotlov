<?php

namespace App\Console\Commands;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductPurchasePriceSource;
use App\Models\Supplier;
use App\Support\Suppliers\EcokaminChannel;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * The first «Распродажа» set: five ЭкоКамин units from the supplier's XLSX (CRM №1618).
 * Every unit is its own draft card (is_active = false) in the «Распродажа» section: two «Мюнхен» with one
 * supplier article stay two cards. No retail price is written: price 0 with «requires price confirmation»
 * until a manager sets the agreed BYN price and publishes the card in the admin. The wholesale price is
 * only the admin's purchase price: a supplier price document (CRM №1618) of СанБизнесГруп, the ЭкоКамин
 * supplier, which also makes the card orderable once published — and the manual purchase price (RUB × НБРБ,
 * without delivery). Never shown to buyers; no supplier_products link, so no ЭкоКамин sync touches it.
 * Existing cards (same SKU) are left as they are: a rerun does not overwrite the admin's edits.
 */
class PrepareEcokaminClearanceCommand extends Command
{
    protected $signature = 'catalog:prepare-ecokamin-clearance
        {--apply : Create the draft cards}
        {--rate= : RUB rate per 100 RUB (default: the rate in the data file)}';

    protected $description = 'ЭкоКамин из XLSX распродажи (CRM 1618): черновики карточек в разделе «Распродажа» и таблица цен для согласования';

    public const DATA = 'database/data/ecokamin_clearance_2026-12.json';

    public const SKU_PREFIX = 'EKK-RASP-';

    public function handle(): int
    {
        $data = json_decode((string) file_get_contents(base_path(self::DATA)), true, flags: JSON_THROW_ON_ERROR);
        $rate = (float) ($this->option('rate') ?: $data['rub_rate_per_100']);
        $category = Category::query()->where('slug', 'pechi-kaminy')->first();
        $brand = Brand::query()->where('name', 'ЭкоКамин')->first();
        $supplier = Supplier::query()->where('code', EcokaminChannel::SUPPLIER_CODE)->where('is_active', true)->first();
        if (! $category || ! $supplier) {
            $this->error(! $category ? 'Нет категории pechi-kaminy.' : 'Нет активного поставщика '.EcokaminChannel::SUPPLIER_CODE.'.');

            return self::FAILURE;
        }

        $rows = [];
        $stats = ['items' => 0, 'created' => 0, 'kept' => 0, 'missing_images' => 0];
        foreach ($data['items'] as $item) {
            $stats['items']++;
            $purchase = round($item['wholesale_rub'] * $rate / 100, 2);
            $retail = self::recommendedRetail($purchase);
            $sku = self::SKU_PREFIX.Str::upper($item['key']);
            $missing = array_filter($item['images'], fn (string $path): bool => ! is_file(public_path($path)));
            $stats['missing_images'] += count($missing);
            $existing = Product::query()->where('sku', $sku)->first();
            $action = $existing ? 'kept' : ($this->option('apply') ? 'created' : 'would_create');
            if (! $existing && $this->option('apply')) {
                $existing = $this->createDraft($item, $sku, $purchase, $rate, $category->id, $brand?->id, $supplier, $data);
                $stats['created']++;
            } elseif ($existing) {
                $stats['kept']++;
            }
            $rows[] = [$item['xlsx_row'], $item['xlsx_name'], $item['supplier_article'], number_format($item['wholesale_rub'], 0, ',', ' '), number_format($purchase, 2, ',', ' '), number_format($retail, 0, ',', ' '), $action.($existing ? ' #'.$existing->id : '')];
            $this->line(sprintf('audit.ecokamin_clearance.item=%s:%s:%d:%d', $item['key'], $action, (int) round($purchase), $retail));
        }

        $this->table(['Строка', 'Позиция XLSX', 'Артикул', 'Опт, RUB', 'Опт по курсу, BYN', 'Розница (рекомендация), BYN', 'Карточка'], $rows);
        $this->line(sprintf('Курс: %s BYN за 100 RUB. Розница — рекомендация для согласования: на сайт не пишется.', $rate));
        foreach ($stats as $key => $value) {
            $this->line("metric.ecokamin_clearance.{$key}={$value}");
        }
        if (! $this->option('apply')) {
            $this->warn('Сухой прогон: ничего не записано. Для создания черновиков: --apply');
        }

        return $stats['missing_images'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** Purchase × 1.12 (delivery and customs, estimate) × 1.20 (import VAT) × 1.25 (margin), up to 10 BYN. */
    public static function recommendedRetail(float $purchaseByn): int
    {
        return (int) (ceil($purchaseByn * 1.12 * 1.20 * 1.25 / 10) * 10);
    }

    private function createDraft(array $item, string $sku, float $purchase, float $rate, int $categoryId, ?int $brandId, Supplier $supplier, array $data): Product
    {
        $specs = [['key' => 'Артикул производителя', 'value' => $item['supplier_article']]];
        foreach ($item['specs'] as $key => $value) {
            $specs[] = ['key' => $key, 'value' => $value];
        }
        $specs[] = ['key' => 'Производитель', 'value' => 'ЭкоКамин, Россия'];
        $title = $item['name'];

        $product = Product::query()->create([
            'category_id' => $categoryId,
            'brand_id' => $brandId,
            'name' => $title,
            'h1' => $title,
            'slug' => $this->uniqueSlug($item['slug'] ?? Str::slug($title)),
            'sku' => $sku,
            // No retail until it is agreed: the card is a draft and asks for the price.
            'price' => 0,
            'price_old' => null,
            'requires_price_confirmation' => true,
            'manual_purchase_price_byn' => $purchase,
            'currency' => 'BYN',
            'short_description' => Str::limit('Единичный экземпляр из распродажи ЭкоКамин. '.collect($item['specs'])->map(fn ($v, $k) => $k.': '.mb_strtolower($v))->implode('; ').'.', 250, ''),
            'content' => self::content($item),
            'images' => $item['images'],
            'specs' => $specs,
            'unit' => 'шт',
            'is_active' => false,
            'is_archived' => false,
            'is_sale' => true,
            'sale_campaign' => Product::SALE_CLEARANCE,
            'sale_ends_at' => null,
            'availability_status' => Product::AVAILABILITY_CHECK,
            'meta_title' => Str::limit($title, 60, '').' купить в %city%',
            'meta_description' => Str::limit($title.' — распродажа, цена в BYN, доставка по Беларуси.', 175, ''),
        ]);
        ProductPurchasePriceSource::query()->create([
            'product_id' => $product->id, 'supplier_id' => $supplier->id,
            'source_type' => ProductPurchasePriceSource::TYPE_SUPPLIER_PRICE_DOCUMENT,
            'supplier_name' => 'ЭкоКамин', 'document_number' => 'CRM №1618, строка '.$item['xlsx_row'],
            'document_date' => '2026-12-10', 'source_price' => $item['wholesale_rub'], 'currency' => 'RUB',
            'currency_rate' => round($rate / 100, 6), 'price_byn' => $purchase,
            'notes' => 'Распродажа ЭкоКамин, «'.$item['xlsx_name'].'», артикул '.$item['supplier_article'].'. Опт из XLSX ('.$data['source'].'). '
                .'Курс НБРБ на '.$data['rub_rate_date'].'. Без доставки; НДС, условия ввоза и наличие не подтверждены.',
            'is_active' => true, 'confirmed_at' => now(),
        ]);

        return $product;
    }

    /** A factual description: what the unit is and what is still to be confirmed — no wholesale, no invented claims. */
    public static function content(array $item): string
    {
        $rows = collect($item['specs'])->map(fn ($value, $key) => '<li><strong>'.e($key).':</strong> '.e($value).'</li>')->implode('');

        return '<p>'.e($item['name']).' — единичный экземпляр ЭкоКамин из распродажи (артикул производителя '.e($item['supplier_article']).'). '
            .'Продаётся один раз: после заявки менеджер подтвердит наличие, состояние и срок доставки.</p>'
            .'<ul>'.$rows.'</ul>'
            .'<p>Экземпляр может отличаться от серийной модели исполнением или комплектацией. Подберём дымоход под патрубок и рассчитаем монтаж.</p>';
    }

    private function uniqueSlug(string $wanted): string
    {
        $base = Str::limit($wanted, 90, '');
        $slug = $base;
        for ($i = 2; Product::query()->where('slug', $slug)->exists(); $i++) {
            $slug = $base.'-'.$i;
        }

        return $slug;
    }
}
