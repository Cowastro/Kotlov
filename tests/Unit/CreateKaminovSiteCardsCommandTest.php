<?php

namespace Tests\Unit;

use App\Console\Commands\CreateKaminovSiteCardsCommand;
use PHPUnit\Framework\TestCase;

class CreateKaminovSiteCardsCommandTest extends TestCase
{
    public function test_reads_listing_products_from_json_ld(): void
    {
        $html = '<script type="application/ld+json">{"@context": "http://schema.org", "@type": "Product", "name": "Печь-камин BULIK 150", "sku": "", "offers": {"@type": "Offer", "availability": "http://schema.org/InStock", "price": "937.50", "url": "/p153105806-pech-kamin-otopitelno.html"}}</script>'
            .'<script type="application/ld+json">{"@type": "BreadcrumbList"}</script>';

        $items = (new CreateKaminovSiteCardsCommand)->products($html);

        $this->assertCount(1, $items);
        $this->assertSame('153105806', $items[0]['deal_id']);
        $this->assertSame('Печь-камин BULIK 150', $items[0]['name']);
        $this->assertSame(937.5, $items[0]['price']);
        $this->assertTrue($items[0]['in_stock']);
    }

    public function test_model_key_ignores_generic_words_word_order_and_lookalike_letters(): void
    {
        $command = new CreateKaminovSiteCardsCommand;

        $this->assertSame(
            $command->modelKey('Stoker "Садовая 70-ОВ"', 'Stoker'),
            $command->modelKey('Отопительная печь Stoker Cадовая 70-ОВ', 'Stoker'),
        );
        $this->assertNotSame(
            $command->modelKey('Отопительная печь Stoker TERMO 300 (2024)', 'Stoker'),
            $command->modelKey('Отопительная печь Stoker TERMO 300-C (2024)', 'Stoker'),
        );
    }
}
