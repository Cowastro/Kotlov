<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Services\Brands\BrandLogoPack;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BrandLogoPackTest extends TestCase
{
    use RefreshDatabase;

    public function test_pack_fills_empty_and_broken_logos_but_keeps_working_ones(): void
    {
        $empty = Brand::query()->create(['name' => 'a-five', 'slug' => 'a-five', 'logo' => null, 'is_active' => true]);
        $broken = Brand::query()->create(['name' => 'ZOTA', 'slug' => 'zota', 'logo' => 'img/brands/missing-zota.png', 'is_active' => true]);
        $working = Brand::query()->create(['name' => 'Tenko', 'slug' => 'tenko', 'logo' => 'img/brands/tenko.png', 'is_active' => true]);

        $path = tempnam(sys_get_temp_dir(), 'logos');
        file_put_contents($path, json_encode([
            'a-five' => ['logo' => 'img/brands/logos/a-five.svg'],
            'zota' => ['logo' => 'img/brands/logos/zota.png'],
            'tenko' => ['logo' => 'img/brands/logos/zota.png'],
            'no-such-brand' => ['logo' => 'img/brands/logos/zota.png'],
            'gone' => ['logo' => 'img/brands/logos/not-there.png'],
        ]));

        $stats = app(BrandLogoPack::class)->apply($path);

        $this->assertSame(['updated' => 2, 'kept' => 1, 'missing_brand' => 1, 'missing_file' => 1], $stats);
        $this->assertSame('img/brands/logos/a-five.svg', $empty->fresh()->logo);
        $this->assertSame('img/brands/logos/zota.png', $broken->fresh()->logo);
        $this->assertSame('img/brands/tenko.png', $working->fresh()->logo);
    }

    public function test_every_logo_in_the_shipped_pack_exists(): void
    {
        foreach (glob(database_path('data/brand_logos_*.json')) as $file) {
            $pack = json_decode(file_get_contents($file), true);
            $this->assertNotEmpty($pack, basename($file));
            foreach ($pack as $slug => $entry) {
                $this->assertFileExists(public_path($entry['logo']), basename($file).': '.$slug);
            }
        }
        foreach (glob(public_path('img/brands/logos/*.svg')) as $svg) {
            $this->assertDoesNotMatchRegularExpression('/<script|\son\w+\s*=|javascript:|foreignObject/i', file_get_contents($svg), basename($svg));
        }
    }
}
