<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\CommercialDocument;
use App\Models\Product;
use App\Models\User;
use App\Services\CommercialDocuments\CommercialDocumentPdf;
use App\Services\CommercialDocuments\CommercialDocumentPortal;
use App\Support\ProductCanonicalUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

class CommercialDocumentProductQrTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://kotlov.by/pelletnye-gorelki/pelletnaya-gorelka-kotlov-xo-ceramic-pro-100-kvt';

    private function fixture(): array
    {
        $manager = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $category = Category::firstOrCreate(['slug' => 'pelletnye-gorelki'], ['name' => 'Горелки', 'is_active' => true]);
        $product = Product::create([
            'category_id' => $category->id, 'name' => 'KOTLOV XO Ceramic PRO 100 кВт',
            'slug' => 'pelletnaya-gorelka-kotlov-xo-ceramic-pro-100-kvt',
            'sku' => 'PS-012.203', 'is_active' => true, 'price' => 12345.67,
        ]);
        $quote = CommercialDocument::create([
            'type' => 'quote', 'status' => 'draft', 'manager_id' => $manager->id,
            'created_by' => $manager->id, 'client_name' => 'Синтетический покупатель', 'client_email' => 'buyer@example.test',
            'payment_terms' => '100% предоплата', 'delivery_terms' => 'Самовывоз со склада',
        ]);
        $quote->items()->create([
            'product_id' => $product->id, 'name' => $product->name, 'sku' => $product->sku,
            'quantity' => 1, 'unit_price' => 12345.67, 'discount_percent' => 3,
        ]);

        return [$quote->fresh(), $manager, $product];
    }

    public function test_native_pdf_endpoint_has_public_product_qr_without_publishing_or_changing_quote(): void
    {
        Mail::fake();
        [$quote, $manager] = $this->fixture();
        $manual = $quote->items()->create(['name' => 'Ручная позиция', 'sku' => 'PS-012.203', 'quantity' => 1, 'unit_price' => 10]);
        $quote->refresh();
        $before = $quote->getRawOriginal();
        $itemsBefore = $quote->items()->get()->toArray();
        $data = null;
        View::composer('pdf.commercial-document', function ($view) use (&$data) {
            $data = $view->getData();
        });
        config(['app.url' => 'https://grodno.kotlov.by']);

        $response = $this->actingAs($manager)->get(route('admin.commercial-documents.pdf', $quote));
        $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->assertArrayNotHasKey($manual->id, $data['productCards']);
        $card = $data['productCards'][$quote->items()->whereNotNull('product_id')->sole()->id];
        $this->assertSame(self::URL, $card['url']);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $card['qr']);
        $this->assertStringContainsString('Карточка товара на kotlov.by', view('pdf.commercial-document', $data)->render());
        $this->assertNull($data['portalUrl']);
        $this->assertSame($before, $quote->fresh()->getRawOriginal());
        $this->assertSame($itemsBefore, $quote->items()->get()->toArray());
        $this->assertDatabaseCount('commercial_document_portal_links', 0);
        Mail::assertNothingSent();
    }

    public function test_multiple_catalog_items_and_manual_line_keep_separate_qrs_and_existing_online_qr(): void
    {
        [$quote, $manager, $product] = $this->fixture();
        $second = $product->replicate();
        $second->slug = 'another-public-product';
        $second->sku = 'SECOND';
        $second->save();
        $quote->items()->create(['product_id' => $second->id, 'name' => 'Второй товар', 'quantity' => 2, 'unit_price' => 42]);
        // No catalog match exists for this manual line, including during portal publication.
        $manual = $quote->items()->create(['name' => 'Ручная позиция', 'sku' => 'MANUAL-NO-MATCH', 'quantity' => 3, 'unit_price' => 10]);
        $link = app(CommercialDocumentPortal::class)->publish($quote, $manager);
        $portalBefore = $link->fresh()->getRawOriginal();
        $expectedPortal = app(CommercialDocumentPortal::class)->url($link);
        $data = null;
        View::composer('pdf.commercial-document', function ($view) use (&$data) {
            $data = $view->getData();
        });

        $pdf = app(CommercialDocumentPdf::class)->render($quote->fresh());
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertCount(2, $data['productCards']);
        $this->assertArrayNotHasKey($manual->id, $data['productCards']);
        $this->assertEqualsCanonicalizing([self::URL, 'https://kotlov.by/pelletnye-gorelki/another-public-product'], array_column($data['productCards'], 'url'));
        $this->assertSame($expectedPortal, $data['portalUrl']);
        $this->assertNotEmpty($data['portalQr']);
        $this->assertSame($portalBefore, $link->fresh()->getRawOriginal());
        $this->assertDatabaseCount('commercial_document_portal_links', 1);
    }

    public function test_unavailable_cards_are_omitted_and_merged_card_uses_canonical_target(): void
    {
        [, , $product] = $this->fixture();
        $product->update(['is_active' => false, 'is_archived' => false]);
        $this->assertNull(ProductCanonicalUrl::publicUrl($product));
        $product->update(['is_archived' => true]);
        $this->assertSame(self::URL, ProductCanonicalUrl::publicUrl($product));
        $alias = $product->replicate();
        $alias->slug = 'old-product';
        $alias->sku = 'OLD';
        $alias->merged_into_product_id = $product->id;
        $alias->save();
        $this->assertSame(self::URL, ProductCanonicalUrl::publicUrl($alias));
        $product->setRelation('category', new Category(['slug' => '']));
        $this->assertNull(ProductCanonicalUrl::publicUrl($product));
        $product->forceFill(['merged_into_product_id' => $alias->id])->save();
        $this->assertNull(ProductCanonicalUrl::publicUrl($product->fresh()));
    }

    public function test_invoice_keeps_its_existing_template_without_product_qrs(): void
    {
        [$quote] = $this->fixture();
        $quote->update(['type' => 'invoice']);
        $data = null;
        View::composer('pdf.commercial-document', function ($view) use (&$data) {
            $data = $view->getData();
        });
        app(CommercialDocumentPdf::class)->render($quote);
        $this->assertSame([], $data['productCards']);
        $this->assertDatabaseCount('commercial_document_portal_links', 0);
    }

    public function test_pdf_remains_restricted_to_managers(): void
    {
        [$quote] = $this->fixture();
        $this->get(route('admin.commercial-documents.pdf', $quote))->assertRedirect();
        $client = User::factory()->create(['role' => 'client', 'is_active' => true]);
        $this->actingAs($client)->get(route('admin.commercial-documents.pdf', $quote))->assertForbidden();
        $this->assertDatabaseCount('commercial_document_portal_links', 0);
    }
}
