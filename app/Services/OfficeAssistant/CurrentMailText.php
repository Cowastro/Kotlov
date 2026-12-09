<?php

namespace App\Services\OfficeAssistant;

use App\Models\CrmMailMessage;
use App\Services\CrmMail\CrmMailMessagePreview;

final class CurrentMailText
{
    /** Quotes are context, never a new customer's instruction. Forwarded content stays available separately. */
    public function extract(CrmMailMessage $message): array
    {
        $full = app(CrmMailMessagePreview::class)->plainText($message, 60000);
        $new = $full;
        if ($message->html_body) {
            $html = mb_substr((string) $message->html_body, 0, 300000);
            // Stored bodies are already decoded UTF-8. A stale Outlook MIME charset
            // (e.g. koi8-r) must not re-encode DOM output before Unicode filtering.
            $html = preg_replace('/<meta\b[^>]*>/iu', '', $html);
            $dom = new \DOMDocument('1.0', 'UTF-8');
            if (@$dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                $xpath = new \DOMXPath($dom);
                foreach ($xpath->query('//blockquote | //*[contains(concat(" ",normalize-space(@class)," ")," gmail_quote ") or contains(concat(" ",normalize-space(@class)," ")," yahoo_quoted ")]') as $node) {
                    $node->parentNode?->removeChild($node);
                }
                $html = $dom->saveHTML();
            }
            $copy = clone $message;
            $copy->html_body = $html;
            $copy->text_body = null;
            $new = app(CrmMailMessagePreview::class)->plainText($copy, 40000);
        }
        $lines = preg_split('/\R/u', $new);
        $keep = [];
        foreach ($lines as $line) {
            if (preg_match('/^\s*>/u', $line)) {
                continue;
            }
            if (preg_match('/^\s*(?:>|[-_]{2,}\s*(?:Original|Forwarded|Исходное|Пересылаемое|Пересланное)|(?:From|От|Отправлено|Sent|Кому|To):|.*(?:wrote|писал[аи]?)\s*:)\s*/iu', $line)) {
                break;
            }
            $keep[] = $line;
        }
        $new = trim(implode("\n", $keep));

        return ['new_text' => $new, 'context_text' => $full, 'quoted_text_present' => $new !== trim($full)];
    }
}
