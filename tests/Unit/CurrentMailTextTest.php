<?php

namespace Tests\Unit;

use App\Models\CrmMailMessage;
use App\Services\OfficeAssistant\CurrentMailText;
use Tests\TestCase;

class CurrentMailTextTest extends TestCase
{
    public function test_decoded_utf8_outlook_body_survives_stale_mime_charset_and_quote_removal(): void
    {
        foreach (['koi8-r', 'windows-1251', 'UTF-8'] as $charset) {
            $message = new CrmMailMessage(['html_body' => '<html><head><meta http-equiv="Content-Type" content="text/html; charset='.$charset.'"><style><!-- p.MsoNormal { margin:0; } --></style></head><body><p>Добрый день!</p><p>Реле потока CALEFFI 626 в количестве 1 шт.</p><blockquote><p>Старый запрос: 99 шт.</p></blockquote></body></html>']);
            $result = app(CurrentMailText::class)->extract($message);
            $this->assertStringContainsString('Реле потока CALEFFI 626 в количестве 1 шт.', $result['new_text'], $charset);
            $this->assertTrue(mb_check_encoding($result['new_text'], 'UTF-8'), $charset);
            $this->assertStringNotContainsString('99 шт.', $result['new_text'], $charset);
            $this->assertStringContainsString('99 шт.', $result['context_text'], $charset);
            $this->assertTrue($result['quoted_text_present'], $charset);
        }
    }

    public function test_quoted_only_outlook_message_never_falls_back_to_old_product_request(): void
    {
        $message = new CrmMailMessage(['html_body' => '<html><head><meta charset="koi8-r"></head><body><div class="gmail_quote"><p>Реле потока CALEFFI 626 в количестве 99 шт.</p></div></body></html>']);
        $result = app(CurrentMailText::class)->extract($message);
        $this->assertSame('', $result['new_text']);
        $this->assertStringContainsString('99 шт.', $result['context_text']);
    }
}
