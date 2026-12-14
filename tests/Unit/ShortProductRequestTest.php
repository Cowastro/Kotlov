<?php

namespace Tests\Unit;

use App\Services\OfficeAssistant\ShortProductRequest;
use PHPUnit\Framework\TestCase;

class ShortProductRequestTest extends TestCase
{
    public function test_delivery_preface_and_explicit_quantity_phrase_keep_only_the_literal_product(): void
    {
        $request = (new ShortProductRequest)->inspect("Добрый день!\n\nПрошу рассмотреть возможность поставки в адрес ОАО ПОКУПАТЕЛЬ:\n\nРеле потока CALEFFI 626 в количестве 1 шт.\n\nС уважением,\nPRIVATE");
        $this->assertNotNull($request);
        $this->assertSame('Реле потока CALEFFI 626', $request['name']);
        $this->assertSame(1.0, $request['quantity']);
    }

    public function test_preface_never_hides_a_second_product_marketing_or_missing_quantity(): void
    {
        $prefix = "Прошу рассмотреть возможность поставки в адрес ПОКУПАТЕЛЬ:\n";
        foreach ([
            $prefix.'Реле потока CALEFFI 626 в количестве 1 шт.'."\n".'Насос MODEL-50 — 2 шт.',
            'Предлагаем по акции!'."\n".$prefix.'Реле потока CALEFFI 626 в количестве 1 шт.',
            $prefix.'Реле потока CALEFFI 626',
            $prefix.'Реле потока CALEFFI 626 в количестве 0 шт.',
            $prefix.'Реле потока CALEFFI 626 в количестве 1.5 шт.',
        ] as $text) {
            $this->assertNull((new ShortProductRequest)->inspect($text));
        }
    }

    public function test_single_list_marker_does_not_change_the_product_or_quantity(): void
    {
        foreach (['-', '- '] as $marker) {
            $request = (new ShortProductRequest)->inspect($marker.'Реле потока CALEFFI 626 в количестве 1 шт.');
            $this->assertNotNull($request);
            $this->assertSame('Реле потока CALEFFI 626', $request['name']);
            $this->assertSame(1.0, $request['quantity']);
        }
        foreach (['--Реле потока CALEFFI 626 в количестве 1 шт.', '-Не реле потока CALEFFI 626 в количестве 1 шт.', "-Реле потока CALEFFI 626 в количестве 1 шт.\n-Насос MODEL-50 — 2 шт."] as $ambiguous) {
            $this->assertNull((new ShortProductRequest)->inspect($ambiguous));
        }
    }

    public function test_cyrillic_product_name_is_preserved_as_valid_unicode(): void
    {
        $request = (new ShortProductRequest)->inspect('Фильтр — 2 шт.');
        $this->assertSame('Фильтр', $request['name']);
        $this->assertSame(2.0, $request['quantity']);
        $this->assertStringContainsString('«Фильтр»', $request['question']);
        $this->assertNotFalse(json_encode($request, JSON_UNESCAPED_UNICODE));
    }
}
