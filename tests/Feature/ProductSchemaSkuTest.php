<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProductSchemaSkuTest extends TestCase
{
    use RefreshDatabase;

    public static function skus(): array
    {
        return [
            'ordinary' => ['PS-012.203', true],
            'leading zeroes' => ['00131848', true],
            'single zero' => ['0', true],
            'fifty' => [str_repeat('A', 50), true],
            'fifty unicode characters' => [str_repeat('Я', 50), true],
            'fifty-one' => [str_repeat('A', 51), false],
            'GSC Fireway 53' => ['FIREWAY-DVER-STEKLIANNAIA-FIREWAY-2X08-GRAFIT-MATOVYI', false],
            'null' => [null, false],
            'empty' => ['', false],
            'space' => [' ', false],
            'embedded space' => ['SKU 123', false],
            'leading space' => [' SKU-1', false],
            'trailing space' => ['SKU-1 ', false],
            'tab' => ["SKU\t1", false],
            'newline' => ["SKU\n1", false],
            'nonbreaking space' => ["SKU\u{00A0}1", false],
            'narrow nonbreaking space' => ["SKU\u{202F}1", false],
            'unicode next line' => ["SKU\u{0085}1", false],
            'zero width joiner' => ["SKU\u{200D}1", false],
            'control' => ["SKU\x01", false],
        ];
    }

    #[DataProvider('skus')]
    public function test_card_json_ld_preserves_valid_skus_and_omits_invalid_ones_without_other_changes(?string $sku, bool $valid): void
    {
        $category = Category::create(['name' => 'Тест разметки', 'slug' => 'schema-category', 'parent_id' => 0, 'is_active' => true]);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Тестовый товар',
            'slug' => 'schema-sku-product', 'sku' => 'BASELINE-1', 'price' => 544, 'currency' => 'BYN', 'is_active' => true]);
        $supplier = Supplier::create(['name' => 'Тест', 'code' => 'schema-sku-supplier', 'is_active' => true]);
        SupplierProduct::create(['supplier_id' => $supplier->id, 'product_id' => $product->id,
            'supplier_article' => 'SOURCE-1', 'in_stock' => true, 'stock_quantity' => 3, 'purchase_price' => 400]);
        $url = 'https://kotlov.by/schema-category/schema-sku-product';
        $baselineResponse = $this->get($url)->assertOk();
        $baseline = $this->productNodes($baselineResponse->getContent());
        $product->update(['sku' => $sku]);
        $response = $this->get($url)->assertOk();
        $nodes = $this->productNodes($response->getContent());
        $this->assertCount(1, $nodes);
        foreach ($nodes as $index => $node) {
            if ($valid) {
                $this->assertArrayHasKey('sku', $node);
                $this->assertIsString($node['sku']);
                $this->assertSame($sku, $node['sku']);
            } else {
                $this->assertArrayNotHasKey('sku', $node);
            }
            // mpn retains the existing independent behaviour in this ticket.
            if (filled($sku)) {
                $this->assertSame($sku, $node['mpn']);
            } else {
                $this->assertArrayNotHasKey('mpn', $node);
            }
            $this->assertSame($baseline[$index]['offers'], $node['offers']);
            $this->assertSame($baseline[$index]['url'], $node['url']);
            unset($node['sku'], $node['mpn'], $baseline[$index]['sku'], $baseline[$index]['mpn']);
            $this->assertSame($baseline[$index], $node);
        }
        preg_match('/<link rel="canonical" href="([^"]+)"/', $baselineResponse->getContent(), $beforeCanonical);
        preg_match('/<link rel="canonical" href="([^"]+)"/', $response->getContent(), $afterCanonical);
        $this->assertNotEmpty($beforeCanonical[1]);
        $this->assertSame($beforeCanonical, $afterCanonical);
        $this->assertSame($sku, $product->fresh()->sku);
    }

    private function productNodes(string $html): array
    {
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        $nodes = [];
        $walk = function (mixed $value) use (&$walk, &$nodes): void {
            if (! is_array($value)) {
                return;
            }
            if (in_array('Product', (array) ($value['@type'] ?? []), true)) {
                $nodes[] = $value;
            }
            foreach ($value as $child) {
                if (is_array($child)) {
                    $walk($child);
                }
            }
        };
        foreach ($document->getElementsByTagName('script') as $script) {
            if ($script->getAttribute('type') === 'application/ld+json') {
                $walk(json_decode($script->textContent, true, 512, JSON_THROW_ON_ERROR));
            }
        }

        return $nodes;
    }
}
