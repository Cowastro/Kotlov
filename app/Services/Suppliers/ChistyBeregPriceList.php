<?php

namespace App\Services\Suppliers;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Shared\OLERead;

/**
 * «Остатки и цены Чистого берега на ДДММГГГГ.xls» — sent every morning. The flat sheet «Список»:
 * Код (the supplier's 8-digit code, also «Артикул» on bereg.by), Категория, Бренд, Номенклатура,
 * Код производителя, Единица, Кол-во в упаковке, Остаток, Резерв, Свободно, Цена ОПТ с НДС, РРЦ с НДС.
 * The uploaded file stays on the server only (private disk), never in the repository.
 */
class ChistyBeregPriceList
{
    public const FILE = 'suppliers/chisty-bereg/latest.xls';

    public const SHEET = 'Список';

    /** @return list<array{code:string,category:string,brand:string,name:string,maker_code:string,unit:string,pack:mixed,stock:float,reserve:float,free:float,wholesale:float,rrc:float}> */
    public static function parse(string $path): array
    {
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $reader->setLoadSheetsOnly([self::SHEET]);
        $sheet = $reader->load($path)->getSheetByName(self::SHEET);
        if (! $sheet) {
            return [];
        }

        $rows = [];
        $columns = null;
        foreach ($sheet->toArray(null, true, false, false) as $cells) {
            $cells = array_map(fn ($cell) => is_string($cell) ? trim((string) preg_replace('/\s+/u', ' ', $cell)) : $cell, $cells);
            // The header row names the columns; the report may shift them.
            if ($columns === null) {
                if (in_array('Код', $cells, true) && in_array('Номенклатура', $cells, true)) {
                    $columns = array_flip(array_filter($cells, fn ($cell) => is_string($cell) && $cell !== ''));
                }

                continue;
            }
            $cell = fn (string $name) => isset($columns[$name]) ? ($cells[$columns[$name]] ?? null) : null;
            $code = trim((string) $cell('Код'));
            $name = trim((string) $cell('Номенклатура'));
            if (! preg_match('/^\d{5,}$/', $code) || $name === '') {
                continue;
            }
            $price = $cell('Цена ОПТ с НДC, BYN') ?? $cell('Цена ОПТ с НДС, BYN');
            // An empty cell is not an explicit zero: the number() below would turn it into 0. «Резерв» is
            // empty for most rows of real files and is not required.
            $blank = array_keys(array_filter(['Остаток' => $cell('Остаток'), 'Свободно' => $cell('Свободно'), 'Цена ОПТ с НДС, BYN' => $price, 'РРЦ с НДС, BYN' => $cell('РРЦ с НДС, BYN')],
                fn ($value) => $value === null || trim((string) $value) === ''));
            $rows[] = [
                'code' => $code,
                'blank' => $blank,
                'category' => (string) $cell('Категория'),
                'brand' => (string) $cell('Бренд'),
                'name' => $name,
                'maker_code' => trim((string) $cell('Код производителя')),
                'unit' => (string) $cell('Единица измерения'),
                'pack' => $cell('Кол-во в упаковке'),
                'stock' => self::number($cell('Остаток')),
                'reserve' => self::number($cell('Резерв')),
                'free' => self::number($cell('Свободно')),
                'wholesale' => round(self::number($price), 2),
                'rrc' => round(self::number($cell('РРЦ с НДС, BYN')), 2),
            ];
        }

        return $rows;
    }

    /** Columns the import relies on: a file without one of them would silently write zeros. */
    public const REQUIRED_COLUMNS = ['Код', 'Категория', 'Бренд', 'Номенклатура', 'Код производителя', 'Единица измерения', 'Остаток', 'Резерв', 'Свободно', 'Цена ОПТ с НДС, BYN', 'РРЦ с НДС, BYN'];

    /**
     * Schema check without loading the whole workbook: the header row of «Список» in its first rows.
     * Returns the missing required columns (НДC with a Latin C counts as НДС); all of them when there is no such sheet.
     *
     * @return list<string>
     */
    public static function missingColumns(string $path): array
    {
        try {
            $reader = IOFactory::createReaderForFile($path);
            if (! in_array(self::SHEET, $reader->listWorksheetNames($path), true)) {
                return self::REQUIRED_COLUMNS;
            }
            $reader->setReadDataOnly(true);
            $reader->setLoadSheetsOnly([self::SHEET]);
            $reader->setReadFilter(new class implements IReadFilter
            {
                public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
                {
                    return $row <= 12;
                }
            });
            $sheet = $reader->load($path)->getSheetByName(self::SHEET);
        } catch (\Throwable) {
            return self::REQUIRED_COLUMNS;
        }
        foreach ($sheet?->toArray(null, false, false, false) ?? [] as $cells) {
            $cells = array_map(fn ($cell) => is_string($cell) ? str_replace('НДC', 'НДС', trim((string) preg_replace('/\s+/u', ' ', $cell))) : $cell, $cells);
            if (in_array('Код', $cells, true) && in_array('Номенклатура', $cells, true)) {
                return array_values(array_diff(self::REQUIRED_COLUMNS, $cells));
            }
        }

        return self::REQUIRED_COLUMNS;
    }

    /**
     * When the supplier's system produced the file: the «last saved» (else «created») time the 1C export
     * writes into the workbook's own properties (OLE SummaryInformation for .xls, docProps/core.xml for .xlsx).
     * Upload and file-system times are not the price date. Null when the file carries no such time or it is
     * implausible (before 2020 or more than a day ahead): such a file must not be applied automatically.
     */
    public static function priceDate(string $path): ?CarbonImmutable
    {
        try {
            $head = (string) @file_get_contents($path, false, null, 0, 8);
            $date = match (true) {
                $head === hex2bin('d0cf11e0a1b11ae1') => self::oleSavedAt($path), // OLE compound file (.xls)
                str_starts_with($head, hex2bin('504b0304')) => self::xlsxSavedAt($path), // zip (.xlsx)
                default => null,
            };
        } catch (\Throwable) {
            $date = null;
        }
        if ($date && ($date->year < 2020 || $date->gt(CarbonImmutable::now()->addDay()))) {
            $date = null;
        }

        return $date;
    }

    private static function oleSavedAt(string $path): ?CarbonImmutable
    {
        $ole = new OLERead;
        $ole->read($path);
        $stream = $ole->summaryInformation === null ? null : $ole->getStream($ole->summaryInformation);
        if (! $stream || strlen($stream) < 48) {
            return null;
        }
        $u32 = fn (int $at): int => $at + 4 <= strlen($stream) ? unpack('V', substr($stream, $at, 4))[1] : 0;
        $section = $u32(44);
        $count = $u32($section + 4);
        $times = [];
        for ($i = 0; $i < min($count, 64); $i++) {
            $id = $u32($section + 8 + $i * 8);
            $at = $section + $u32($section + 12 + $i * 8);
            // PIDSI_CREATE_DTM = 12, PIDSI_LASTSAVE_DTM = 13, type VT_FILETIME = 0x40
            if (in_array($id, [12, 13], true) && $u32($at) === 0x40 && $at + 12 <= strlen($stream)) {
                $filetime = $u32($at + 4) + $u32($at + 8) * 4294967296;
                if ($filetime > 0) {
                    $times[$id] = CarbonImmutable::createFromTimestampUTC(intdiv($filetime, 10000000) - 11644473600);
                }
            }
        }

        return $times[13] ?? $times[12] ?? null;
    }

    private static function xlsxSavedAt(string $path): ?CarbonImmutable
    {
        $zip = new \ZipArchive;
        if ($zip->open($path) !== true) {
            return null;
        }
        $core = (string) $zip->getFromName('docProps/core.xml');
        $zip->close();
        foreach (['modified', 'created'] as $tag) {
            if (preg_match('~<dcterms:'.$tag.'[^>]*>([^<]+)</dcterms:'.$tag.'>~', $core, $m)) {
                return CarbonImmutable::parse(trim($m[1]))->utc();
            }
        }

        return null;
    }

    public static function store(string $uploadedPath): void
    {
        Storage::disk('local')->put(self::FILE, (string) file_get_contents($uploadedPath));
    }

    /**
     * Put the file on the supplier card unless the card already holds a newer price: an upload made while
     * the assistant was applying an older mail file is not overwritten. Same date with other bytes keeps the
     * card's file too (the newer one cannot be told). Returns whether the file was stored.
     */
    public static function storeUnlessNewer(string $path): bool
    {
        return (bool) Cache::lock('chisty-bereg:card-file', 30)->block(30, function () use ($path): bool {
            $current = self::storedPath();
            if ($current && hash_file('sha256', $current) === hash_file('sha256', $path)) {
                return true;
            }
            $ours = self::priceDate($path);
            $theirs = $current ? self::priceDate($current) : null;
            if ($current && (! $ours || ($theirs && $theirs->gte($ours)))) {
                return false;
            }
            self::store($path);

            return true;
        });
    }

    public static function storedPath(): ?string
    {
        return Storage::disk('local')->exists(self::FILE) ? Storage::disk('local')->path(self::FILE) : null;
    }

    private static function number(mixed $value): float
    {
        return is_numeric($value) ? (float) $value : (float) str_replace([' ', "\xc2\xa0", ','], ['', '', '.'], (string) $value);
    }
}
