<?php

namespace App\Services\Suppliers;

use App\Models\Supplier;
use App\Models\SupplierMailBatch;
use App\Models\SupplierMailProfile;
use App\Models\SupplierProduct;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Existing ChistyBeregPriceList format, deliberately NOT the legacy retail/linking importer. */
final class BeregMailPrice
{
    public function preview(string $path, string $name, CarbonInterface $received, Supplier $supplier, ?int $messageId = null, ?array $baseline = null): array
    {
        if ($supplier->code !== 'chisty_bereg') {
            throw new RuntimeException('Не подтверждён импортёр этого поставщика.');
        }
        $table = app(SafeMailWorkbook::class)->read($path, ChistyBeregPriceList::SHEET);
        if (! preg_match('/(?<!\d)(\d{2})(\d{2})(\d{4})(?!\d)/u', $name, $d)) {
            throw new RuntimeException('В имени выгрузки отсутствует проверяемая дата ДДММГГГГ.');
        }
        try {
            $date = CarbonImmutable::createSafe((int) $d[3], (int) $d[2], (int) $d[1], 0, 0, 0, 'Europe/Minsk');
        } catch (\Throwable) {
            throw new RuntimeException('Дата выгрузки некорректна.');
        }
        $issues = [];
        $columns = null;
        $rows = [];
        $seen = [];
        if ($date->toDateString() !== $received->copy()->timezone('Europe/Minsk')->toDateString()) {
            $issues[] = 'Дата файла отличается от даты получения. Проверьте, почему прислана другая версия.';
        }
        foreach ($table['rows'] as $index => $cells) {
            $cells = array_map(fn ($v) => is_string($v) ? trim((string) preg_replace('/\s+/u', ' ', $v)) : $v, $cells);
            if ($columns === null) {
                if (in_array('Код', $cells, true) && in_array('Номенклатура', $cells, true)) {
                    $columns = array_flip(array_map(fn ($v) => is_string($v) ? str_replace('НДC', 'НДС', $v) : '', $cells));
                }

                continue;
            }
            $get = fn ($key) => isset($columns[$key]) ? ($cells[$columns[$key]] ?? null) : null;
            $code = trim((string) $get('Код'));
            $unit = trim((string) $get('Единица измерения'));
            $rawPrice = $get('Цена ОПТ с НДС, BYN');
            $rawStock = $get('Свободно');
            if (! $code || ($rawPrice === null && $rawStock === null && $unit === '')) {
                continue;
            }
            if (! preg_match('/^\d{5,}$/D', $code)) {
                $issues[] = 'Строка '.($index + 1).': некорректный артикул поставщика.';

                continue;
            }
            if (isset($seen[$code])) {
                $issues[] = 'Повторяется артикул '.$code;

                continue;
            }$seen[$code] = true;
            $price = $this->number($rawPrice);
            $stock = $this->number($rawStock);
            $rows[] = ['article' => $code, 'name' => (string) $get('Номенклатура'), 'unit' => $unit, 'price' => $price, 'stock' => $stock, 'row' => $index + 1];
        }
        if (! $columns || ! isset($columns['Цена ОПТ с НДС, BYN'],$columns['Свободно'],$columns['Единица измерения'])) {
            throw new RuntimeException('Не подтверждены колонки закупочной цены BYN с НДС, свободного остатка и единицы измерения.');
        }
        if (! $rows) {
            throw new RuntimeException('В выгрузке нет товарных строк.');
        }
        $profile = SupplierMailProfile::where('supplier_id', $supplier->id)->first();
        $settings = $profile?->settings ?? [];
        $state = 'preview';
        if ($profile) {
            if (SupplierMailBatch::where('profile_id', $profile->id)->where('source_hash', $table['sha256'])->whereIn('state', ['applied', 'reverted'])->exists()) {
                $state = 'duplicate';
            } elseif ($profile->watermark_date && $date->toDateString() <= $profile->watermark_date->toDateString()) {
                $state = 'stale';
            }
        }
        $offers = $baseline ?? SupplierProduct::where('supplier_id', $supplier->id)->get()->map(fn ($o) => ['id' => $o->id, 'supplier_article' => $o->supplier_article, 'product_id' => $o->product_id, 'price' => $o->price, 'price_byn' => $o->price_byn, 'currency' => $o->currency, 'currency_rate' => $o->currency_rate, 'stock_quantity' => $o->stock_quantity, 'in_stock' => $o->in_stock, 'last_synced_at' => $o->getRawOriginal('last_synced_at'), 'last_stock_synced_at' => $o->getRawOriginal('last_stock_synced_at'), 'raw' => $o->raw])->all();
        $byArticle = collect($offers)->groupBy('supplier_article');
        $changes = [];
        $matched = 0;
        $unmatched = 0;
        $rowIssues = [];
        foreach ($rows as $row) {
            $matches = $byArticle->get($row['article'], collect());
            if ($matches->count() !== 1) {
                $unmatched++;

                continue;
            }
            $old = $matches->first();
            $matched++;
            $unit = (string) ($old['raw']['unit'] ?? '');
            if ($row['price'] === null || $row['price'] <= 0 || $row['stock'] === null || $row['stock'] < 0 || floor($row['stock']) !== $row['stock']) {
                $rowIssues[] = 'Артикул '.$row['article'].': проверьте положительную закупочную цену и целый неотрицательный свободный остаток.';

                continue;
            }
            if ($unit === '' || mb_strtolower(rtrim($unit, '.')) !== mb_strtolower(rtrim($row['unit'], '.'))) {
                $rowIssues[] = 'Артикул '.$row['article'].': единица '.$row['unit'].' не совпадает с подтверждённой '.$unit;

                continue;
            }
            if (($old['currency'] ?? null) !== 'BYN') {
                $rowIssues[] = 'Артикул '.$row['article'].': валюта действующего предложения отличается от BYN.';

                continue;
            }
            $before = $this->snapshot($old);
            $after = $before;
            $after['price'] = $after['price_byn'] = number_format($row['price'], 2, '.', '');
            $after['stock_quantity'] = (int) $row['stock'];
            $after['in_stock'] = $row['stock'] > 0;
            if ($before['price'] === $after['price'] && $before['stock_quantity'] === $after['stock_quantity']) {
                continue;
            }
            if ((float) $before['price'] <= 0 || abs($row['price'] - (float) $before['price']) / (float) $before['price'] * 100 > ($settings['max_price_change_percent'] ?? 5)) {
                $rowIssues[] = 'Резкое изменение закупочной цены: '.$row['article'];
            }
            if (abs($row['stock'] - $before['stock_quantity']) > ($settings['max_stock_change'] ?? 500)) {
                $rowIssues[] = 'Резкое изменение остатка: '.$row['article'];
            }
            $changes[] = ['offer_id' => $old['id'], 'article' => $row['article'], 'unit' => $unit, 'before' => $before, 'after' => $after];
        }
        $formatIssues = $issues;
        if ($unmatched) {
            $issues[] = 'Без автоматической привязки: '.$unmatched.' строк. Они не изменяются.';
        }
        if ($matched === 0) {
            $rowIssues[] = 'Нет однозначно подтверждённых артикулов поставщика.';
        }
        $missing = count(array_diff(array_keys($byArticle->all()), array_keys($seen)));

        // Missing rows are NEVER set to zero here, even when a future profile declares a complete feed.
        return ['supplier_id' => $supplier->id, 'profile_id' => $profile?->id, 'importer' => 'supplier:sync-chisty-bereg', 'source_name' => $name, 'source_hash' => $table['sha256'], 'source_date' => $date->toDateString(), 'date_source' => 'filename_compared_with_received_date', 'message_id' => $messageId, 'format' => $table['format'], 'currency' => 'BYN', 'vat' => 'included_as_declared_in_column', 'state' => $state, 'rows' => count($rows), 'matched' => $matched, 'unmatched' => $unmatched, 'missing_unchanged' => $missing, 'changes' => $changes, 'issues' => array_values(array_unique(array_merge($issues, $rowIssues))), 'blocking_issues' => array_values(array_unique(array_merge($formatIssues, $rowIssues))), 'date_matches' => $date->toDateString() === $received->copy()->timezone('Europe/Minsk')->toDateString(), 'full_snapshot_confirmed' => (bool) ($settings['full_snapshot'] ?? false), 'writes' => 0];
    }

    /** Explicitly enabled future mode only; pilot calls preview(), which performs no writes. */
    public function apply(SupplierMailProfile $profile, array $preview, User $actor, bool $automatic = false): SupplierMailBatch
    {
        return DB::transaction(function () use ($profile, $preview, $actor, $automatic) {
            $profile = SupplierMailProfile::lockForUpdate()->findOrFail($profile->id);
            $settings = $profile->settings;
            if (! config('mail_intent.automatic_price_updates') || ! $actor->is_active || ! $actor->isManager() || ! $profile->approved_at || ! $profile->approved_by || ! $profile->watermark_date || ($automatic && ! $profile->automatic_updates)) {
                throw new RuntimeException('Пилот только для расчёта. Нужен утверждённый профиль, исходная версия и отдельное включение обновлений.');
            }
            if (($settings['currency'] ?? null) !== 'BYN' || ($settings['vat'] ?? null) !== 'included' || ! isset($settings['max_price_change_percent'],$settings['max_stock_change'])) {
                throw new RuntimeException('Подтвердите валюту, НДС и пределы изменений профиля.');
            }
            if ($preview['supplier_id'] !== $profile->supplier_id || $preview['profile_id'] !== $profile->id || ! $preview['date_matches'] || $preview['blocking_issues'] || ! in_array($preview['state'], ['preview'], true)) {
                throw new RuntimeException('Предварительный расчёт требует решения менеджера.');
            }
            if ($preview['source_date'] <= $profile->watermark_date->toDateString()) {
                throw new RuntimeException('Повторная или более старая версия не применяется.');
            }
            if (SupplierMailBatch::where('profile_id', $profile->id)->where('source_hash', $preview['source_hash'])->exists()) {
                throw new RuntimeException('Эта версия файла уже зарегистрирована.');
            }
            $offers = SupplierProduct::whereIn('id', array_column($preview['changes'], 'offer_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($preview['changes'] as $c) {
                $offer = $offers->get($c['offer_id']);
                if (! $offer || $offer->supplier_id !== $profile->supplier_id || $offer->supplier_article !== $c['article'] || $this->snapshot(array_replace($offer->toArray(), ['last_synced_at' => $offer->getRawOriginal('last_synced_at'), 'last_stock_synced_at' => $offer->getRawOriginal('last_stock_synced_at')])) !== $c['before']) {
                    throw new RuntimeException('Предложение изменилось после расчёта. Повторите предварительный просмотр.');
                }
            }
            foreach ($preview['changes'] as $c) {
                if (array_keys($c['after']) !== array_keys($c['before']) || array_diff(array_keys($c['after']), ['price', 'price_byn', 'stock_quantity', 'in_stock', 'last_synced_at', 'last_stock_synced_at'])) {
                    throw new RuntimeException('Обновление ограничено закупочной ценой и остатком.');
                }
                $oldPrice = (float) $c['before']['price'];
                $newPrice = (float) $c['after']['price'];
                if ($oldPrice <= 0 || $newPrice <= 0 || $newPrice !== (float) $c['after']['price_byn'] || abs($newPrice - $oldPrice) / $oldPrice * 100 > $settings['max_price_change_percent'] || abs($c['after']['stock_quantity'] - $c['before']['stock_quantity']) > $settings['max_stock_change'] || $c['after']['stock_quantity'] < 0) {
                    throw new RuntimeException('Изменения выходят за утверждённые пределы профиля.');
                }
            }
            $journal = [];
            foreach ($preview['changes'] as $c) {
                $offer = $offers[$c['offer_id']];
                $after = $c['after'];
                $after['last_synced_at'] = $after['last_stock_synced_at'] = now()->format('Y-m-d H:i:s');
                DB::table('supplier_products')->where('id', $offer->id)->update($after + ['updated_at' => now()]);
                $journal[] = $c + ['applied' => $after];
            }
            $batch = SupplierMailBatch::create(['profile_id' => $profile->id, 'message_id' => $preview['message_id'], 'source_hash' => $preview['source_hash'], 'source_date' => $preview['source_date'], 'state' => 'applied', 'approved_by' => $actor->id, 'applied_at' => now(), 'payload' => ['changes' => $journal, 'preview' => $preview, 'automatic' => $automatic, 'profile_approved_by' => $profile->approved_by]]);
            $profile->update(['watermark_date' => $preview['source_date']]);

            return $batch;
        }, 3);
    }

    public function rollback(SupplierMailBatch $batch, User $actor): void
    {
        DB::transaction(function () use ($batch, $actor) {
            $profile = SupplierMailProfile::lockForUpdate()->findOrFail($batch->profile_id);
            $batch = SupplierMailBatch::lockForUpdate()->findOrFail($batch->id);
            if (! $actor->is_active || ! $actor->isManager() || $batch->state !== 'applied') {
                throw new RuntimeException('Откат недоступен.');
            }
            $changes = $batch->payload['changes'];
            $offers = SupplierProduct::whereIn('id', array_column($changes, 'offer_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($changes as $c) {
                $o = $offers->get($c['offer_id']);
                if (! $o || $this->snapshot(array_replace($o->toArray(), ['last_synced_at' => $o->getRawOriginal('last_synced_at'), 'last_stock_synced_at' => $o->getRawOriginal('last_stock_synced_at')])) !== $c['applied']) {
                    throw new RuntimeException('После импорта предложение изменили. Автоматический откат не перезаписывает новые данные.');
                }
            }
            foreach ($changes as $c) {
                DB::table('supplier_products')->where('id', $c['offer_id'])->update($c['before'] + ['updated_at' => now()]);
            }
            $batch->update(['state' => 'reverted', 'reverted_by' => $actor->id, 'reverted_at' => now()]);
            // Watermark intentionally stays: old/reverted files cannot silently become current again.
        }, 3);
    }

    private function number(mixed $v): ?float
    {
        if ($v === null || $v === '') {
            return null;
        }$v = str_replace([' ', "\xc2\xa0", ','], ['', '', '.'], (string) $v);

        return is_numeric($v) && is_finite((float) $v) ? (float) $v : null;
    }

    private function snapshot(array $o): array
    {
        return ['price' => number_format((float) ($o['price'] ?? 0), 2, '.', ''), 'price_byn' => number_format((float) ($o['price_byn'] ?? 0), 2, '.', ''), 'stock_quantity' => (int) ($o['stock_quantity'] ?? 0), 'in_stock' => (bool) ($o['in_stock'] ?? false), 'last_synced_at' => isset($o['last_synced_at']) ? (string) $o['last_synced_at'] : null, 'last_stock_synced_at' => isset($o['last_stock_synced_at']) ? (string) $o['last_stock_synced_at'] : null];
    }
}
