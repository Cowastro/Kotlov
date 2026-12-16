<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EcokaminPrimeGuideTest extends TestCase
{
    use RefreshDatabase;

    public function test_guide_is_published_with_faq_and_linked_from_the_cards_once(): void
    {
        $category = Category::query()->create(['name' => 'Топки', 'slug' => 'topki', 'parent_id' => 0, 'is_active' => true]);
        $card = Product::query()->create([
            'category_id' => $category->id,
            'name' => 'Топка ДЕЛЬТА ПРАЙМ 1100',
            'sku' => 'KOTLOV-034566',
            'slug' => 'topka-delta-praim-1100-tri-stekla-futerovka-cugun-siber-vstroennyi-ramka-dekorativnaia',
            'content' => '<p>Описание</p>',
        ]);

        $migration = require database_path('migrations/2026_12_16_100000_publish_ecokamin_prime_buyers_guide.php');
        $migration->up();
        $migration->up();

        $content = (string) $card->fresh()->content;
        $this->assertSame(1, substr_count($content, 'data-guide="prime"'));
        $this->assertStringContainsString('/blog/topki-ekokamin-praim-kak-vybrat-model', $content);

        $page = $this->get('/blog/topki-ekokamin-praim-kak-vybrat-model')->assertOk();
        $page->assertSee('img/blog/ecokamin-prime/prime-guide-cover.webp', false);
        $page->assertSee('FAQPage', false)->assertSee('Что означают буквы P и B', false)->assertSee('ДЕЛЬТА ПРАЙМ 1100');
    }
}
