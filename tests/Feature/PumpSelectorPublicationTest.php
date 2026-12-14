<?php

namespace Tests\Feature;

use App\Models\BlogPost;
use App\Support\KnowledgeBase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PumpSelectorPublicationTest extends TestCase
{
    use RefreshDatabase;

    public function test_release_news_is_an_editable_unpublished_draft_and_rerun_preserves_editor_choices(): void
    {
        $post = BlogPost::where('slug', 'novyy-podbor-nasosov-qh-kotlov')->firstOrFail();
        $this->assertFalse($post->is_published);
        $this->assertNull($post->published_at);
        $this->assertStringContainsString('/tools/pump-selector', $post->content);
        $this->assertStringContainsString('/baza-znaniy/podbor-nasosa-po-rabochey-tochke', $post->content);
        $this->get('/blog/'.$post->slug)->assertNotFound();
        $post->update(['title' => 'Редакторская правка', 'is_published' => true, 'published_at' => now()]);
        $migration = require database_path('migrations/2026_12_14_130000_prepare_pump_selector_news_draft.php');
        $migration->up();
        $this->assertSame('Редакторская правка', $post->fresh()->title);
        $this->assertTrue($post->fresh()->is_published);
    }

    public function test_knowledge_guide_is_searchable_and_links_to_the_existing_and_new_tools(): void
    {
        $items = KnowledgeBase::filter(null, null, 'насос расход');
        $this->assertTrue($items->contains('slug', 'podbor-nasosa-po-rabochey-tochke'));
        $this->get('/baza-znaniy?q=насос')->assertOk()->assertSee('/baza-znaniy/podbor-nasosa-po-rabochey-tochke');
        $this->get('/baza-znaniy/podbor-nasosa-po-rabochey-tochke')->assertOk()
            ->assertSee('/tools/pump-selector')->assertSee('/tools/circulation-pump-calculator')
            ->assertSee('Вне диапазона кривой')->assertSee('Нет достоверной кривой');
    }

    public function test_release_check_is_read_only_until_explicit_publication_and_keeps_publication_date(): void
    {
        $this->artisan('pumps:selector-release')->assertSuccessful();
        $post = BlogPost::where('slug', 'novyy-podbor-nasosov-qh-kotlov')->firstOrFail();
        $this->assertFalse($post->is_published);
        $this->artisan('pumps:selector-release', ['--publish-news' => true])->assertSuccessful();
        $post->refresh();
        $this->assertTrue($post->is_published);
        $date = $post->published_at->toAtomString();
        $this->artisan('pumps:selector-release', ['--publish-news' => true])->assertSuccessful();
        $this->assertSame($date, $post->fresh()->published_at->toAtomString());
    }
}
