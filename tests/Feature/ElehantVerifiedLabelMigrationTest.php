<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ElehantVerifiedLabelMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_main_photo_is_replaced_by_the_labelled_one(): void
    {
        $category = Category::query()->firstOrCreate(['slug' => 'schetchiki-gaza'], ['name' => 'Счетчики газа', 'is_active' => true]);
        $product = Product::query()->create([
            'category_id' => $category->id,
            'name' => 'Счетчик газа бытовой Элехант СГБ-1,8',
            'slug' => 'schetchik-gaza-bytovoj-yelexant-sgb-18',
            'sku' => 'PS-007.059',
            'price' => 128,
            'images' => ['295-sgb1.jpg', '258-sgb2.jpg'],
            'is_active' => true,
        ]);
        $migration = require database_path('migrations/2026_12_28_230000_add_verified_label_photo_to_elehant_sgb18.php');
        $photo = 'img/products/elehant/sgb-1-8-poveren-v-rb.jpg';

        $migration->up();
        $migration->up();

        $product->refresh();
        $this->assertSame([$photo, '258-sgb2.jpg'], $product->imagePaths());
        $this->assertSame('/'.$photo, $product->imageUrl(0));
        $this->assertFileExists(public_path($photo));
        $this->assertEquals(128, $product->price);

        $migration->down();
        $this->assertSame(['product/007/007059/295-sgb1.jpg', '258-sgb2.jpg'], $product->refresh()->imagePaths());

        DB::table('products')->where('id', $product->id)->update(['images' => json_encode(json_encode(['007/007059/295-sgb1.jpg', '538-sgb3.jpg']))]);
        $migration->up();
        $this->assertSame([$photo, '538-sgb3.jpg'], $product->refresh()->imagePaths());
    }

    public function test_card_text_and_warranty_follow_the_passport(): void
    {
        $category = Category::query()->firstOrCreate(['slug' => 'schetchiki-gaza'], ['name' => 'Счетчики газа', 'is_active' => true]);
        $product = Product::query()->create(['category_id' => $category->id, 'name' => 'Счетчик газа бытовой Элехант СГБ-1,8',
            'slug' => 'schetchik-gaza-bytovoj-yelexant-sgb-18', 'price' => 128, 'is_active' => true, 'content' => '<p>Гарантия 8 лет</p>',
            'specs' => [['key' => 'Гарантия', 'value' => '8 лет']]]);

        $this->artisan('catalog:apply-card-content', ['file' => 'elehant_sgb18_content', '--apply' => true])
            ->expectsOutputToContain('metric.card_content.updated=1')->assertSuccessful();

        $product->refresh();
        $this->assertSame([['key' => 'Гарантия', 'value' => '6 лет']], $product->specs);
        $this->assertStringContainsString('№ 15609', $product->content);
        $this->assertStringNotContainsString('8 лет', $product->content.$product->short_description);
        $this->assertEquals(128, $product->price);
    }
}
