<?php

namespace App\Services\OfficeAudit;

use Illuminate\Support\Facades\DB;

final class OfficeSuppliersAudit
{
    public function run(OfficeAuditReport $r): void
    {
        $q = DB::table('suppliers')->where('is_active', true)->orderBy('id');
        if ($r->options->supplierId) {
            $q->where('id', $r->options->supplierId);
        }
        $suppliers = $r->read('suppliers', $q, ['id', 'b2b_stock_max_age_hours'], null)->keyBy('id');
        $sources = $r->read('supplier_sources', DB::table('supplier_sources')->whereIn('supplier_id', $suppliers->keys())->where('is_active', true)->orderBy('id'), ['id', 'supplier_id', 'last_run_at'], null)->keyBy('id');
        foreach ($sources as $s) {
            if (! $s->last_run_at || $s->last_run_at < $r->options->until->subHours(max(1, (int) ($suppliers[$s->supplier_id]->b2b_stock_max_age_hours ?? 24)))->toDateTimeString()) {
                $r->add('supplier', $s->supplier_id, 'supplier.source_stale', ['source_id' => $s->id, 'last_run_at' => $s->last_run_at], null, null, 'Проверить свежесть конкретного канала; не обнулять остатки.');
            }
        }
        $runs = $r->read('supplier_import_runs', DB::table('supplier_import_runs')->whereIn('source_id', $sources->keys())->orderBy('id'), ['id', 'source_id', 'status', 'file_hash'])->keyBy('id');
        $seen = [];
        foreach ($runs as $a) {
            $supplier = $sources[$a->source_id]->supplier_id;
            if (in_array($a->status, ['error', 'failed'], true)) {
                $r->add('supplier', $supplier, 'supplier.import_failed', ['run_id' => $a->id, 'source_id' => $a->source_id], null, null, 'Проверить ошибку в защищённом журнале импорта; не публиковать частичный файл.');
            }
            if ($a->file_hash) {
                $key = $a->source_id.':'.$a->file_hash;
                if (isset($seen[$key])) {
                    $r->add('supplier', $supplier, 'supplier.duplicate_file', ['run_ids' => [$seen[$key], $a->id], 'source_id' => $a->source_id], null, null, 'Проверить повтор той же версии файла; не применять повторно.');
                } else {
                    $seen[$key] = $a->id;
                }
            }
        }
        $preview = $r->read('supplier_preview_items', DB::table('supplier_import_preview_items as p')->whereIn('p.run_id', $runs->keys())->leftJoin('supplier_products as sp', 'sp.id', '=', 'p.matched_supplier_product_id')->orderBy('p.id'), ['p.id', 'p.run_id', 'p.matched_product_id', 'p.applied_at', 'p.parsed_price_byn', 'sp.price_byn as old_price', 'sp.supplier_id as matched_supplier_id'], null);
        foreach ($preview as $a) {
            $supplier = $sources[$runs[$a->run_id]->source_id]->supplier_id;
            $add = fn ($code, $e, $action) => $r->add('supplier', $supplier, $code, ['run_id' => $a->run_id, 'preview_item_id' => $a->id] + $e, null, null, $action);
            if (! $a->matched_product_id) {
                $add('supplier.sku_unmatched', [], 'Сверить точный артикул и утверждённую связь; не создавать товар по имени.');
            }
            if ($a->matched_supplier_id && $a->matched_supplier_id !== $supplier) {
                $add('supplier.match_conflict', [], 'Проверить связь с другим поставщиком до применения.');
            }
            if (! $a->applied_at && $a->parsed_price_byn !== null) {
                $change = (float) $a->old_price > 0 ? round(((float) $a->parsed_price_byn / (float) $a->old_price - 1) * 100, 2) : null;
                if ((float) $a->parsed_price_byn <= 0 || ($change !== null && abs($change) >= 50)) {
                    $add('supplier.price_change_review', ['change_percent' => $change, 'nonpositive' => (float) $a->parsed_price_byn <= 0], 'Проверить валюту, единицу и полный diff; порог 50% — сигнал, не разрешение применения.');
                }
            }
        }
        $imports = $r->read('supplier_price_imports', DB::table('supplier_price_imports')->whereIn('supplier_id', $suppliers->keys())->orderBy('id'), ['id', 'supplier_id', 'status', 'unmatched']);
        foreach ($imports as $a) {
            if (in_array($a->status, ['error', 'failed'], true)) {
                $r->add('supplier', $a->supplier_id, 'supplier.legacy_import_failed', ['import_id' => $a->id], null, null, 'Проверить защищённый журнал; не повторять применение автоматически.');
            }
            if ($a->unmatched > 0) {
                $r->add('supplier', $a->supplier_id, 'supplier.legacy_sku_unmatched', ['import_id' => $a->id, 'unmatched_count' => $a->unmatched], null, null, 'Проверить несопоставленные SKU; не связывать по похожему названию.');
            }
        }
        $priceRows = $r->read('supplier_price_items', DB::table('supplier_price_items')->whereIn('import_id', $imports->pluck('id'))->orderBy('id'), ['id', 'supplier_id', 'import_id', 'article', 'product_id', 'match_status', 'match_method'], null);
        $articles = [];
        foreach ($priceRows as $a) {
            if ($a->match_method === 'name' && $a->product_id) {
                $r->add('supplier', $a->supplier_id, 'supplier.name_match_review', ['import_id' => $a->import_id, 'price_item_id' => $a->id], null, null, 'Проверить точный SKU и модификацию; совпадение названия не подтверждает связь.');
            }
            $article = trim($a->article);
            if ($article === '') {
                continue;
            }
            $key = $a->supplier_id.':'.$a->import_id.':'.$article;
            if (isset($articles[$key])) {
                $r->add('supplier', $a->supplier_id, 'supplier.duplicate_sku', ['import_id' => $a->import_id, 'price_item_ids' => [$articles[$key], $a->id]], null, null, 'Сверить строки одного артикула и единицы; не выбирать цену автоматически.');
            } else {
                $articles[$key] = $a->id;
            }
        }
        $offers = $r->read('supplier_products', DB::table('supplier_products')->whereIn('supplier_id', $suppliers->keys())->whereRaw("COALESCE((SELECT ct.status FROM supplier_channel_transitions ct WHERE ct.supplier_id=supplier_products.supplier_id ORDER BY ct.id DESC LIMIT 1),'') <> 'legacy_disabled'")->orderBy('id'), ['id', 'supplier_id', 'last_stock_synced_at', 'last_synced_at'], null);
        foreach ($offers as $a) {
            $at = $a->last_stock_synced_at ?: $a->last_synced_at;
            if (! $at || $at < $r->options->until->subHours(max(1, (int) ($suppliers[$a->supplier_id]->b2b_stock_max_age_hours ?? 24)))->toDateTimeString()) {
                $r->add('supplier', $a->supplier_id, 'supplier.stock_unverified', ['supplier_product_id' => $a->id, 'channel' => 'legacy', 'last_checked_at' => $at], null, null, 'Подтвердить актуальный остаток конкретного предложения; старый остаток не равен нулю.');
            }
        }
        $integrations = $r->read('supplier_integrations', DB::table('integration_sources')->whereIn('supplier_id', $suppliers->keys())->where('is_active', true)->orderBy('id'), ['id', 'supplier_id'], null);
        foreach ($integrations as $a) {
            $last = DB::table('integration_exchange_runs')->where('integration_source_id', $a->id)->where('created_at', '<=', $r->options->until)->orderByDesc('id')->first(['id', 'status', 'finished_at']);
            if (! $last || in_array($last->status, ['error', 'failed'], true) || ! $last->finished_at || $last->finished_at < $r->options->until->subHours(max(1, (int) ($suppliers[$a->supplier_id]->b2b_stock_max_age_hours ?? 24)))->toDateTimeString()) {
                $r->add('supplier', $a->supplier_id, 'supplier.integration_attention', ['integration_source_id' => $a->id, 'run_id' => $last?->id], null, null, 'Проверить актуальный обмен именно этого канала; не запускать синхронизацию из аудита.');
            }
        }
    }
}
