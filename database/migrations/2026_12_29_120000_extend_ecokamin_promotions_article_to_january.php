<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The December article stays under its address: it now says that ЭкоКамин extended the promotions to 31.01.2027. */
return new class extends Migration
{
    private const NOTE = '<p><strong>Обновлено 29.12.2026: акции продлены до 31 января 2027 года.</strong> Скидки прежние, кроме двух: с 1 января на угловые левые камины Прага — −20%, на угловые топки Дельта — −25% с белым шамотом без шибера из наличия и −20% на остальные. Цены в таблице ниже — на 16.12.2026, точная цена — на странице товара.</p>';

    public function up(): void
    {
        if (! Schema::hasTable('blog_posts')) {
            return;
        }
        $post = DB::table('blog_posts')->where('slug', 'akcii-ekokamin-dekabr-2026-skidki-do-30')->first();
        if (! $post || str_contains((string) $post->content, 'акции продлены до 31 января 2027')) {
            return;
        }
        DB::table('blog_posts')->where('id', $post->id)->update([
            'title' => 'Акции ЭкоКамин продлены до 31 января 2027: скидки на топки, камины и печи-камины',
            'excerpt' => 'ЭкоКамин продлил акции до 31 января 2027: −25% на камины Родос, Мадрид Гигант и Мюнхен Гигант, топки Вега и Дельта с белым шамотом, −20% на Прагу, Мадрид, Рио и Крит, −15% на Баварию.',
            'content' => self::NOTE."\n".$post->content,
            'meta_title' => 'Акции ЭкоКамин январь 2027: скидки на камины и топки | KOTLOV.BY',
            'meta_description' => 'Скидки ЭкоКамин до 31.01.2027: Вега и Дельта до −25%, камины Родос и Мадрид Гигант −25%, Прага −20%, Бавария −15%, Деревенька −25%. Цены в BYN.',
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Keep the published article.
    }
};
