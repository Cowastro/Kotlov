<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('products')
            ->select('id', 'name', 'content', 'short_description', 'meta_description')
            ->where(function ($query) {
                $query->where('content', 'like', '%прайс%')
                    ->orWhere('content', 'like', '%; цена и наличие обновляются автоматически.%')
                    ->orWhere('short_description', 'like', '%прайс%')
                    ->orWhere('meta_description', 'like', '%прайс%')
                    ->orWhere('meta_description', 'like', '%Цена поставщика,%');
            })
            ->chunkById(200, function ($products): void {
                foreach ($products as $product) {
                    $changes = [];
                    $content = preg_replace(
                        '/Цена (?:сформирована по прайсу официального поставщика|привязана к прайсу поставщика «Сантехсклад») от \d{2}\.\d{2}\.\d{4}\.\s*/u',
                        '',
                        $product->content ?? '',
                    );
                    $content = str_replace(
                        [
                            'Цена и срок поставки получены из прайса ООО «ТЕПЛОУЧЁТ». ',
                            ' Цена и наличие обновляются автоматически по прайсу официального дистрибьютора в Беларуси.',
                            '<li>Оригинальная позиция из актуального прайса поставщика.</li>',
                            'Исполнение по прайсу производителя: ',
                            'проверить позицию по прайсу и назначению.',
                            'Прайс и точные характеристики уточняйте',
                            '; цена и наличие обновляются автоматически.',
                        ],
                        ['', '', '', 'Исполнение: ', 'проверить совместимость.', 'Цену и точные характеристики уточняйте', '.'],
                        $content,
                    );
                    if ($content !== ($product->content ?? '')) {
                        $changes['content'] = $content;
                    }

                    if ($product->short_description === 'Позиция из актуального прайса Сантехсклада. Наличие и срок поставки подтверждает менеджер.') {
                        $changes['short_description'] = $product->name;
                    }

                    $meta = $product->meta_description ?? '';
                    $cleanMeta = match (true) {
                        $meta === 'Товар BANIA.by из актуального оптового прайса. Цена и наличие обновляются по прайсу поставщика.'
                            => Str::limit(rtrim($product->name, '.').'. Актуальная цена и наличие в каталоге KOTLOV.BY.', 170, ''),
                        str_ends_with($meta, ' Цена по прайсу Сантехсклада; наличие и срок поставки подтверждает менеджер.')
                            => Str::limit(str_replace('Цена по прайсу Сантехсклада; наличие', 'Наличие', $meta), 170, ''),
                        default => preg_replace('/\s+Цена поставщика, по[^.!?]*(?:KOTLOV(?:\.BY\.?)?\.?|$)$/u', '', $meta),
                    };
                    if ($cleanMeta !== $meta) {
                        $changes['meta_description'] = $cleanMeta;
                    }

                    if ($changes !== []) {
                        DB::table('products')->where('id', $product->id)->update($changes);
                    }
                }
            });
    }

    public function down(): void {}
};
