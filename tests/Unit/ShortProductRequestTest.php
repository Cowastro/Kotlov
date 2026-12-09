<?php

namespace Tests\Unit;

use App\Services\OfficeAssistant\ShortProductRequest;
use PHPUnit\Framework\TestCase;

class ShortProductRequestTest extends TestCase
{
    public function test_cyrillic_product_name_is_preserved_as_valid_unicode(): void
    {
        $request = (new ShortProductRequest)->inspect('Фильтр — 2 шт.');
        $this->assertSame('Фильтр', $request['name']);
        $this->assertSame(2.0, $request['quantity']);
        $this->assertStringContainsString('«Фильтр»', $request['question']);
        $this->assertNotFalse(json_encode($request, JSON_UNESCAPED_UNICODE));
    }
}
