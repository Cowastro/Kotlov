<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\CommercialDocument;
use App\Models\CommercialDocumentPortalLink;
use App\Models\IntegrationProduct;
use App\Models\IntegrationSource;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Services\CommercialDocuments\CommercialDocumentPortal;
use App\Services\CommercialDocuments\PublicCommercialOffer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PublicCommercialOfferProductDetailsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        config(['services.telegram.bot_token' => null, 'services.sms_by.enabled' => false]);
    }

    private function fixture(): array
    {
        $actor = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $category = Category::create(['name' => 'Насосы', 'slug' => 'public-pumps', 'is_active' => true]);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Ballu DEMO 32-80', 'sku' => 'DEMO-PUMP',
            'slug' => 'demo-pump', 'price' => 999, 'unit' => 'шт.', 'is_active' => true, 'images' => ['/img/demo-pump.jpg']]);
        $supplier = Supplier::create(['code' => 'public-detail-test', 'name' => 'PRIVATE SUPPLIER', 'contact' => 'secret-supplier@example.test', 'is_active' => true]);
        $stock = SupplierProduct::create(['product_id' => $product->id, 'supplier_id' => $supplier->id,
            'supplier_article' => 'PRIVATE-ARTICLE', 'price_byn' => 13.37, 'in_stock' => true, 'stock_quantity' => 2,
            'stock_status' => 'in_stock', 'last_stock_synced_at' => now(), 'match_status' => 'matched']);
        $doc = CommercialDocument::create(['type' => 'quote', 'status' => 'sent', 'manager_id' => $actor->id, 'created_by' => $actor->id,
            'client_name' => 'PRIVATE RECIPIENT', 'client_email' => 'private-recipient@example.test', 'client_address' => 'PRIVATE ADDRESS',
            'currency' => 'BYN', 'valid_until' => today()->addDays(3)]);
        $doc->items()->create(['product_id' => $product->id, 'name' => $product->name, 'sku' => $product->sku, 'unit' => 'шт.', 'quantity' => 2, 'unit_price' => 85]);
        $link = app(CommercialDocumentPortal::class)->publish($doc, $actor, CommercialDocumentPortalLink::LINK);

        return [$doc->fresh('items'), $product, $stock, $link, $supplier];
    }

    public function test_preexisting_shared_link_gets_current_catalogue_photo_and_status_without_any_write(): void
    {
        [$doc, $product, $stock, $link] = $this->fixture();
        $link->forceFill(['created_at' => now()->subDay()])->save();
        $before = [$doc->getRawOriginal(), $doc->items->map->getRawOriginal()->all(), $link->fresh()->getRawOriginal(), $stock->fresh()->getRawOriginal()];
        $product->update(['images' => ['/img/current-pump.jpg']]);
        foreach ([1, 2] as $browser) {
            $this->flushSession();
            $html = $this->get(route('commercial-portal.show', $link->public_id))->assertOk()
                ->assertSee('src="/img/current-pump.jpg"', false)->assertSee('В наличии')->assertSee('170,00')
                ->assertSee('Сохранить предложение')->assertSee('Резерв не оформлен.')->assertSee('https://kotlov.by/')
                ->assertDontSee('PRIVATE SUPPLIER')->assertDontSee('private-recipient@example.test')->assertDontSee('PRIVATE ADDRESS')
                ->assertDontSee('PRIVATE-ARTICLE')->assertDontSee('13.37')->assertDontSee('stock_quantity')->getContent();
            $this->assertStringContainsString('referrerpolicy="no-referrer"', $html);
        }
        $this->assertSame($before, [$doc->fresh()->getRawOriginal(), $doc->items()->get()->map->getRawOriginal()->all(), $link->fresh()->getRawOriginal(), $stock->fresh()->getRawOriginal()]);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('commercial_document_account_saves', 0);
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Notification::assertNothingSent();
    }

    public static function statuses(): array
    {
        return [
            'whole quantity' => [[], [], 'шт.', 'В наличии'],
            'insufficient quantity' => [[], ['stock_quantity' => 1], 'шт.', 'Наличие уточняется'],
            'stale quantity' => [[], ['last_stock_synced_at' => 'stale'], 'шт.', 'Наличие уточняется'],
            'undated quantity is not confirmed by row updated_at' => [[], ['last_stock_synced_at' => null, 'last_synced_at' => null], 'шт.', 'Наличие уточняется'],
            'unknown quantity including always-available flag' => [[], ['stock_quantity' => null, 'stock_status' => 'always_available'], 'шт.', 'Наличие уточняется'],
            'zero is not explicit out-of-stock' => [[], ['stock_quantity' => 0, 'in_stock' => false], 'шт.', 'Наличие уточняется'],
            'fresh preorder' => [[], ['stock_quantity' => 0, 'in_stock' => false, 'stock_status' => 'preorder'], 'шт.', 'Под заказ'],
            'stale preorder' => [[], ['stock_quantity' => 0, 'in_stock' => false, 'stock_status' => 'preorder', 'last_stock_synced_at' => 'stale'], 'шт.', 'Наличие уточняется'],
            'explicit unavailable' => [['availability_status' => 'out_of_stock'], [], 'шт.', 'Нет в наличии'],
            'inactive product' => [['is_active' => false], [], 'шт.', 'Нет в наличии'],
            'archived product' => [['is_archived' => true], [], 'шт.', 'Нет в наличии'],
            'pricing confirmation required' => [['requires_price_confirmation' => true], [], 'шт.', 'Наличие уточняется'],
            'different units' => [[], [], 'уп.', 'Наличие уточняется'],
            'exact file unit differs' => [[], ['stock_text' => 'На складе Тест: 0.5 тыс шт'], 'шт.', 'Наличие уточняется'],
            'manual confirmed quantity' => [['manual_stock_management' => true, 'availability_status' => 'in_stock', 'in_stock' => true, 'stock_qty' => 2], [], 'шт.', 'В наличии'],
            'manual quantity insufficient' => [['manual_stock_management' => true, 'availability_status' => 'in_stock', 'in_stock' => true, 'stock_qty' => 1], [], 'шт.', 'Наличие уточняется'],
        ];
    }

    #[DataProvider('statuses')]
    public function test_public_status_covers_full_requested_quantity_and_freshness(array $productChanges, array $stockChanges, string $unit, string $expected): void
    {
        [$doc, $product, $stock, $link] = $this->fixture();
        if (($stockChanges['last_stock_synced_at'] ?? null) === 'stale') {
            $stockChanges['last_stock_synced_at'] = now()->subDays(3);
        }
        $product->update($productChanges);
        $stock->update($stockChanges);
        $doc->items->first()->update(['unit' => $unit]);
        $data = app(PublicCommercialOffer::class)->screenData($doc->fresh());
        $this->assertSame($expected, $data['items'][0]['availability_label']);
        $this->get(route('commercial-portal.show', $link->public_id))->assertOk()->assertSee($expected);
    }

    public function test_duplicate_product_lines_require_stock_for_their_combined_quantity(): void
    {
        [$doc, , $stock] = $this->fixture();
        $stock->update(['stock_quantity' => 3]);
        $doc->items()->create($doc->items->first()->only(['product_id', 'name', 'sku', 'unit', 'quantity', 'unit_price']));
        $labels = array_column(app(PublicCommercialOffer::class)->screenData($doc->fresh())['items'], 'availability_label');
        $this->assertSame(['Наличие уточняется', 'Наличие уточняется'], $labels);
    }

    public function test_inactive_supplier_or_source_does_not_confirm_stock(): void
    {
        [$doc, $product, $stock, , $supplier] = $this->fixture();
        $stock->update(['stock_quantity' => 0, 'in_stock' => false]);
        $source = IntegrationSource::create(['code' => 'public-offer-test', 'name' => 'SECRET SOURCE', 'supplier_id' => $supplier->id, 'is_active' => true]);
        IntegrationProduct::create(['product_id' => $product->id, 'integration_source_id' => $source->id, 'external_id' => 'test', 'name' => 'SECRET INTEGRATION', 'match_status' => 'matched', 'stock_quantity' => 10, 'stock_confirmed_at' => now()]);
        $this->assertSame('in_stock', app(PublicCommercialOffer::class)->screenData($doc->fresh())['items'][0]['availability']);
        $supplier->update(['is_active' => false]);
        $this->assertSame('unknown', app(PublicCommercialOffer::class)->screenData($doc->fresh())['items'][0]['availability']);
        $supplier->update(['is_active' => true]);
        $source->update(['is_active' => false]);
        $this->assertSame('unknown', app(PublicCommercialOffer::class)->screenData($doc->fresh())['items'][0]['availability']);
    }

    public function test_manual_row_and_absent_or_unsafe_photo_do_not_emit_broken_or_unsafe_image(): void
    {
        [$doc, $product, , $link] = $this->fixture();
        foreach ([[], ['javascript:alert(1)']] as $images) {
            $product->update(['images' => $images]);
            $this->get(route('commercial-portal.show', $link->public_id))->assertOk()->assertDontSee('<img', false);
        }
        $product->update(['images' => ['/img/missing.jpg']]);
        $this->get(route('commercial-portal.show', $link->public_id))->assertSee('onerror=', false);
        $doc->items->first()->update(['product_id' => null]);
        $this->get(route('commercial-portal.show', $link->public_id))->assertOk()->assertSee('Наличие уточняется')->assertDontSee('<img', false);
    }

    public function test_print_projection_and_pdf_html_stay_unchanged_when_live_catalogue_details_change(): void
    {
        [$doc, $product, $stock] = $this->fixture();
        $service = app(PublicCommercialOffer::class);
        $data = $service->data($doc);
        $pdf = $service->pdfHtml($doc);
        $product->update(['images' => ['/img/changed.jpg'], 'price' => 333]);
        $stock->update(['stock_quantity' => 0, 'stock_status' => 'preorder', 'in_stock' => false]);
        $this->assertSame($data, $service->data($doc->fresh()));
        $this->assertSame($pdf, $service->pdfHtml($doc->fresh()));
        $this->assertStringNotContainsString('image_url', json_encode($service->data($doc->fresh())));
        $this->assertStringNotContainsString('availability', $pdf);
    }
}
