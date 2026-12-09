<?php

namespace App\Services\Orders;

use App\Models\OneCItem;
use App\Models\OrderItem;
use App\Models\SupplierProduct;
use App\Models\SupplierSync;
use App\Models\SupplierSyncRun;
use App\Services\Integrations\OneCBridge\OneCStock;
use App\Services\Suppliers\SafeMailWorkbook;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Reads existing applied evidence only. No fetching, importing or stock/price writes. */
final class OrderAssistantEvidence
{
    private array $files = [];

    public function read(OrderItem $item): array
    {
        $base = ['source' => 'Источник не подтверждён', 'observed_at' => null, 'source_date' => null,
            'free_quantity' => null, 'reserved_for_order' => null, 'source_reserved' => null,
            'supplier_id' => null, 'supplier_name' => 'Поставщик не подтверждён', 'supplier_article' => null,
            'unit' => $item->product?->unit, 'reason' => 'source_required', 'historical_quantity' => null];
        if (! $item->product_id) {
            return $base;
        }
        $own = $item->product?->integrationProducts()->where('match_status', 'matched')
            ->whereHas('source', fn ($q) => $q->where('code', 'onec')->where('is_active', true))->get() ?? collect();
        if ($own->count() === 1 && ! str_contains($own->first()->external_id, '#') && $this->exactLink($own->first()->match_method)) {
            $stock = OneCItem::fromExchangeKey($own->first()->external_id);
            if (OneCStock::fresh($stock) && ! $stock->stock_synced_at->isFuture()) {
                return $this->validate($base, array_replace($base, ['unit' => $own->first()->payload['unit'] ?? null, 'source' => 'Сохранённый остаток 1С · '.$stock->ref_key,
                    'observed_at' => $stock->stock_synced_at->toIso8601String(), 'source_date' => $stock->stock_synced_at->toDateString(),
                    'supplier_name' => 'Наш склад / 1С', 'supplier_article' => $item->product_sku,
                    'free_quantity' => $base['unit'] ? OneCStock::free($stock) : null,
                    'source_reserved' => $stock->stock_reserved,
                    'reason' => null]));
            }
        }
        $offers = SupplierProduct::with('supplier')->where('product_id', $item->product_id)
            ->where('match_status', 'matched')->whereHas('supplier', fn ($q) => $q->where('is_active', true))->get();
        if ($item->supplier_product_id) {
            $offers = $offers->where('id', $item->supplier_product_id);
        } elseif ($item->supply_supplier_id) {
            $offers = $offers->where('supplier_id', $item->supply_supplier_id);
        }
        // A fresh online observation is preferred only with explicit free/unit semantics.
        $online = $item->product?->integrationProducts()->with('source.supplier')
            ->where('match_status', 'matched')->get()->filter(fn ($o) => $o->source?->is_active && $o->source?->supplier?->is_active
                && $o->source->code !== 'onec' && (! $item->supply_supplier_id || $o->source->supplier_id === $item->supply_supplier_id)
                && $o->stock_confirmed_at && ! $o->stock_confirmed_at->isFuture() && $o->hasFreshStock()
                && $this->exactLink($o->match_method) && filled($o->external_sku ?: $o->external_code)
                && ($o->payload['quantity_kind'] ?? null) === 'free' && ! empty($o->payload['unit'])
                && is_numeric($o->getRawOriginal('stock_quantity'))) ?? collect();
        if ($online->count() > 1) {
            return array_replace($base, ['reason' => 'ambiguous_supplier']);
        }
        if ($online->count() === 1) {
            $o = $online->first();

            return $this->validate($base, array_replace($base, ['supplier_id' => $o->source->supplier_id,
                'supplier_name' => $o->source->supplier->name, 'supplier_article' => $o->external_sku ?: $o->external_code,
                'source' => 'Онлайн: '.$o->source->name.' · наблюдение №'.$o->id,
                'observed_at' => $o->stock_confirmed_at->toIso8601String(), 'source_date' => $o->stock_confirmed_at->toDateString(),
                'free_quantity' => (float) $o->getRawOriginal('stock_quantity'), 'unit' => $o->payload['unit'], 'reason' => null]));
        }
        if ($offers->count() !== 1) {
            return array_replace($base, ['reason' => $offers->count() > 1 || $online->count() > 1 ? 'ambiguous_supplier' : 'source_required']);
        }
        $offer = $offers->first();
        $base = array_replace($base, ['supplier_id' => $offer->supplier_id, 'supplier_name' => $offer->supplier->name,
            'supplier_article' => $offer->supplier_article, 'historical_quantity' => $offer->getRawOriginal('stock_quantity')]);
        if (! $this->exactLink($offer->match_confidence)) {
            return array_replace($base, ['reason' => 'exact_link_required']);
        }
        if ($offer->supplier->code === 'chisty_bereg') {
            $file = $this->bereg();
            $base = array_replace($base, array_intersect_key($file, array_flip(['source', 'source_date', 'observed_at', 'source_hash'])));
            if (! empty($file['reason'])) {
                return array_replace($base, ['reason' => $file['reason']]);
            }
            $rows = collect($file['rows'])->where('article', $offer->supplier_article)->values();
            if ($rows->count() !== 1) {
                return array_replace($base, ['reason' => $rows->isEmpty() ? 'absent_in_file' : 'duplicate_article']);
            }

            return $this->validate($base, array_replace($base, $rows->first(), ['reason' => null]));
        }
        // Generic applied feeds must explicitly preserve free quantity, unit and run provenance.
        $sync = $offer->supplierSync;
        $run = $sync ? SupplierSyncRun::where('command', $sync->command)->where('status', 'success')
            ->whereNotNull('finished_at')->latest('finished_at')->latest('id')->first() : null;
        if ($run && $sync->last_status === 'updated' && (int) $sync->last_exit_code === 0 && $sync->last_run_at
            && $sync->last_run_at->betweenIncluded($run->started_at, $run->finished_at) && $run->started_at && ! $run->finished_at->isFuture() && $offer->last_stock_synced_at
            && $offer->last_stock_synced_at->betweenIncluded($run->started_at, $run->finished_at)
            && ($offer->raw['quantity_kind'] ?? null) === 'free'
            && ! ($offer->raw['missing_from_feed'] ?? false) && $offer->stock_text !== 'Нет в файле поставщика') {
            return $this->validate($base, array_replace($base, ['source' => 'Применённая загрузка №'.$run->id,
                'observed_at' => $offer->last_stock_synced_at->toIso8601String(), 'source_date' => $run->finished_at->toDateString(),
                'free_quantity' => $offer->getRawOriginal('stock_quantity'), 'unit' => $offer->raw['unit'] ?? null, 'reason' => null]));
        }

        return $base;
    }

    private function exactLink(?string $method): bool
    {
        return str_starts_with((string) $method, 'manual_') || in_array($method, ['manual', 'exact_sku', 'exact_article', 'exact_barcode', 'maker_code', 'onec_bridge'], true);
    }

    private function validate(array $base, array $row): array
    {
        $unit = fn ($v) => mb_strtolower(rtrim(trim((string) $v), '.'));
        if (! $unit($base['unit']) || $unit($base['unit']) !== $unit($row['unit'])) {
            return array_replace($row, ['free_quantity' => null, 'reason' => 'unit_requires_review']);
        }
        if (! is_numeric($row['free_quantity']) || ! is_finite((float) $row['free_quantity']) || (float) $row['free_quantity'] < 0) {
            return array_replace($row, ['free_quantity' => null, 'reason' => 'quantity_unknown']);
        }
        $date = CarbonImmutable::parse($row['source_date'], 'Europe/Minsk');
        if ($date->isFuture() || $date->lt(now('Europe/Minsk')->subHours(config('order_assistant.stock_max_age_hours', 24)))) {
            return array_replace($row, ['free_quantity' => null, 'reason' => 'source_stale']);
        }

        return array_replace($row, ['free_quantity' => (float) $row['free_quantity']]);
    }

    private function bereg(): array
    {
        if (isset($this->files['bereg'])) {
            return $this->files['bereg'];
        }
        $sync = SupplierSync::where('key', 'chisty_bereg_price')->where('command', 'supplier:sync-chisty-bereg')->first();
        // SUCCESS also describes dry runs. Only the importer's own applied marker proves a load.
        $run = $sync && $sync->last_status === 'updated' && (int) $sync->last_exit_code === 0 && $sync->last_run_at
            ? SupplierSyncRun::where('command', 'supplier:sync-chisty-bereg')->where('status', 'success')
                ->where('started_at', '<=', $sync->last_run_at)->where('finished_at', '>=', $sync->last_run_at)
                ->latest('finished_at')->latest('id')->first() : null;
        $out = ['reason' => 'applied_source_unavailable', 'source' => 'Последняя успешная загрузка Чистого Берега'];
        try {
            if (! $run || $run->finished_at->isFuture() || ! $run->hasArchivedSource() || ! $run->source_file_sha256
                || ! preg_match('/(?<!\d)(\d{2})(\d{2})(\d{4})(?!\d)/u', $run->source_file_name, $d)) {
                return $this->files['bereg'] = $out;
            }
            if (DB::table('supplier_mail_batches')->join('supplier_mail_profiles', 'supplier_mail_profiles.id', '=', 'supplier_mail_batches.profile_id')
                ->where('supplier_mail_profiles.supplier_id', $sync->supplier_id)->where('supplier_mail_batches.state', 'applied')
                ->where('supplier_mail_batches.applied_at', '>', $run->finished_at)->exists()) {
                return $this->files['bereg'] = $out; // A newer applied mail version cannot be replaced with this older archive.
            }
            $disk = Storage::disk('local');
            $path = $disk->path($run->source_file_path);
            $root = realpath($disk->path('supplier-sync-sources'));
            if (! $root || ! str_starts_with(realpath($path) ?: '', $root.DIRECTORY_SEPARATOR)) {
                return $this->files['bereg'] = $out;
            }
            if (! hash_equals($run->source_file_sha256, hash_file('sha256', $path))) {
                return $this->files['bereg'] = array_replace($out, ['reason' => 'source_hash_mismatch']);
            }
            $date = CarbonImmutable::createSafe((int) $d[3], (int) $d[2], (int) $d[1], 0, 0, 0, 'Europe/Minsk');
            if ($date->gt($run->finished_at) || ! $run->started_at) {
                return $this->files['bereg'] = $out;
            }
            $table = app(SafeMailWorkbook::class)->read($path, 'Список');
            if (! hash_equals($run->source_file_sha256, $table['sha256'])) {
                return $this->files['bereg'] = array_replace($out, ['reason' => 'source_hash_mismatch']);
            }
            $header = null;
            $rows = [];
            foreach ($table['rows'] as $cells) {
                if ($header === null) {
                    if (in_array('Код', $cells, true) && in_array('Свободно', $cells, true) && in_array('Единица измерения', $cells, true)) {
                        $header = array_flip(array_map('strval', $cells));
                    }

                    continue;
                }
                $get = fn ($name) => isset($header[$name]) ? ($cells[$header[$name]] ?? null) : null;
                if (trim((string) $get('Код')) !== '') {
                    $rows[] = ['article' => trim((string) $get('Код')), 'unit' => $get('Единица измерения'),
                        'free_quantity' => $get('Свободно'), 'source_reserved' => $get('Резерв')];
                }
            }
            if (! $header || ! $rows) {
                return $this->files['bereg'] = $out;
            }

            return $this->files['bereg'] = ['reason' => null, 'rows' => $rows,
                'source' => 'Применённый XLS №'.$run->id.' · '.$run->source_file_name,
                'observed_at' => $run->finished_at->toIso8601String(), 'source_date' => $date->toDateString(), 'source_hash' => $table['sha256']];
        } catch (\Throwable) {
            return $this->files['bereg'] = $out;
        }
    }
}
