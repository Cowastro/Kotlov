<?php

namespace App\Services\OfficeAssistant;

use App\Models\CrmMailMessage;
use App\Services\Suppliers\SafeMailWorkbook;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Process\Process;
use ZipArchive;

final class AssistantInput
{
    public function read(CrmMailMessage $message): string
    {
        $sources = $this->sources($message);

        return implode("\n", [$sources['body'], ...array_column($sources['attachments'], 'text')]);
    }

    /** Keep source boundaries: buyer details must never become supplier requirements. */
    public function sources(CrmMailMessage $message, bool $currentTextOnly = false): array
    {
        $body = ($currentTextOnly || config('mail_intent.enabled') || app(AssistantPilotScope::class)->active()) ? app(CurrentMailText::class)->extract($message)['new_text'] : mb_substr($message->text_body ?: strip_tags((string) $message->html_body), 0, 40000);
        $attachments = [];
        $files = array_values($message->metadata['attachments'] ?? []);
        if (count($files) > 5) {
            throw new RuntimeException('attachments_limit');
        }
        foreach ($files as $file) {
            $path = (string) ($file['path'] ?? '');
            if (! preg_match('~^crm-mail-attachments/[\pL\pN\pM _()./-]+$~uD', $path) || str_contains($path, '..')) {
                throw new RuntimeException('attachment_path_invalid');
            }
            $disk = Storage::disk('local');
            $absolute = realpath($disk->path($path));
            $root = realpath($disk->path('crm-mail-attachments'));
            if (! $absolute || ! $root || ! str_starts_with($absolute, $root.DIRECTORY_SEPARATOR) || ! is_file($absolute) || filesize($absolute) > 10000000) {
                throw new RuntimeException('attachment_unavailable_or_large');
            }
            $ext = strtolower(pathinfo((string) ($file['name'] ?? $path), PATHINFO_EXTENSION));
            if ($ext === 'docx') {
                $content = $this->docx($absolute);
            } elseif ($ext === 'pdf') {
                $process = new Process(['pdftotext', '-f', '1', '-l', '20', '-layout', $absolute, '-']);
                $bytes = 0;
                $process->setTimeout(15)->run(function (string $type, string $buffer) use (&$bytes, $process): void {
                    $bytes += strlen($buffer);
                    if ($bytes > 200000) {
                        $process->stop(0);
                        throw new RuntimeException('pdf_text_limit');
                    }
                });
                if (! $process->isSuccessful() || trim($process->getOutput()) === '') {
                    throw new RuntimeException('pdf_text_requires_review');
                }
                $content = mb_substr($process->getOutput(), 0, 40000);
            } elseif (($currentTextOnly || config('mail_intent.enabled') || app(AssistantPilotScope::class)->active()) && in_array($ext, ['xls', 'xlsx'], true)) {
                $table = app(SafeMailWorkbook::class)->read($absolute);
                $content = mb_substr(implode("\n", array_map(fn ($cells) => implode(';', array_map(fn ($v) => is_scalar($v) ? (string) $v : '', $cells)), $table['rows'])), 0, 40000);
            } elseif (in_array($ext, ['txt', 'csv'], true)) {
                $content = mb_substr(file_get_contents($absolute), 0, 40000);
            } else {
                throw new RuntimeException('attachment_format_requires_review');
            }
            $attachments[] = ['name' => (string) ($file['name'] ?? basename($path)), 'text' => $content];
        }
        $text = implode("\n", [$body, ...array_column($attachments, 'text')]);
        if (mb_strlen($text) > 80000) {
            throw new RuntimeException('input_text_limit');
        }

        return ['body' => $body, 'attachments' => $attachments];
    }

    private function docx(string $path): string
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new RuntimeException('docx_invalid');
        }
        try {
            $size = 0;
            if ($zip->numFiles > 200) {
                throw new RuntimeException('docx_entry_limit');
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $s = $zip->statIndex($i);
                $size += $s['size'];
                if ($size > 10000000 || str_contains(strtolower($s['name']), 'vbaproject')) {
                    throw new RuntimeException('docx_unsafe_or_large');
                }
            }
            $xml = $zip->getFromName('word/document.xml');
            if (! is_string($xml) || strlen($xml) > 500000 || substr_count($xml, '<') > 20000 || str_contains($xml, '<!DOCTYPE') || str_contains($xml, '<!ENTITY')) {
                throw new RuntimeException('docx_xml_invalid');
            }
            $doc = new \DOMDocument;
            if (! @$doc->loadXML($xml, LIBXML_NONET)) {
                throw new RuntimeException('docx_xml_invalid');
            }
            $xpath = new \DOMXPath($doc);
            $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
            $lines = [];
            foreach ($xpath->query('//w:body/w:p | //w:body/w:tbl/w:tr') as $node) {
                $cells = [];
                $nodes = $node->localName === 'tr' ? $xpath->query('./w:tc', $node) : [$node];
                foreach ($nodes as $cell) {
                    $s = '';
                    foreach ($xpath->query('.//w:t', $cell) as $t) {
                        $s .= $t->textContent;
                    } $cells[] = trim($s);
                }
                $lines[] = implode(';', $cells);
            }

            return implode("\n", $lines);
        } finally {
            $zip->close();
        }
    }
}
