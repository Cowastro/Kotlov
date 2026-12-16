<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The ПРАЙМ guide's comparison table after the 16.12.2026 price update from ecokamin.ru. */
return new class extends Migration
{
    private const PRICES = [
        'около 14 470 BYN' => 'около 14 680 BYN',
        'около 19 330 BYN' => 'около 19 360 BYN',
        'около 22 620 BYN' => 'около 22 660 BYN',
    ];

    public function up(): void
    {
        $post = DB::table('blog_posts')->where('slug', 'topki-ekokamin-praim-kak-vybrat-model')->first(['id', 'content']);
        if ($post) {
            DB::table('blog_posts')->where('id', $post->id)->update(['content' => strtr((string) $post->content, self::PRICES), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
    }
};
