<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EcokaminDecemberPromotionsArticleTest extends TestCase
{
    use RefreshDatabase;

    public function test_article_is_published_with_cover_table_and_faq(): void
    {
        $this->get('/blog/akcii-ekokamin-dekabr-2026-skidki-do-30')->assertOk()
            ->assertSee('img/blog/ecokamin-akcii-dekabr/cover.webp', false)
            ->assertSee('FAQPage', false)
            ->assertSee('До какого числа действуют акции ЭкоКамин?', false)
            ->assertSee('/akcii/ecokamin-skidki', false);
    }
}
