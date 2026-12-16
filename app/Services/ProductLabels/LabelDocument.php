<?php

namespace App\Services\ProductLabels;

use App\Models\OneCAgentTask;
use App\Models\Order;
use App\Models\ProductLabelDocument;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** Whitelisted export contract. No catalogue barcode inheritance, fuzzy match or order writes. */
final class LabelDocument
{
    public function save(array $input, ?OneCAgentTask $source = null, ?User $actor = null): ProductLabelDocument
    {
        app(LabelPreview::class)->authorize(null, $actor);
        $d = Validator::make($input, [
            'version' => 'required|in:1', 'document_key' => 'required|uuid', 'number' => 'required|string|max:60', 'date' => 'required|date',
            'exported_at' => 'required|date', 'organization_key' => 'required|uuid', 'organization' => 'required|string|max:150',
            'source' => 'required|string|max:250', 'lines' => 'required|array|min:1|max:200',
            'lines.*.line_key' => 'required|string|max:60|distinct', 'lines.*.item_key' => 'required|uuid',
            'lines.*.characteristic_key' => 'required|uuid', 'lines.*.package_key' => 'required|uuid', 'lines.*.unit' => 'required|in:шт',
            'lines.*.quantity' => 'required|integer|min:1|max:500', 'lines.*.name' => 'required|string|max:500',
            'lines.*.variant' => 'present|string|max:250', 'lines.*.article' => 'required|string|max:100',
            'lines.*.category' => 'required|in:teplov-suhov',
            'lines.*.barcode' => 'nullable|array', 'lines.*.barcode.code' => 'nullable|string|max:100',
            'lines.*.barcode.type' => 'nullable|string|max:20', 'lines.*.barcode.item_key' => 'nullable|uuid',
            'lines.*.barcode.characteristic_key' => 'nullable|uuid', 'lines.*.barcode.package_key' => 'nullable|uuid',
            'lines.*.barcode.origin' => 'nullable|in:onec_exact,manufacturer_exact,inherited',
            'lines.*.barcode.evidence' => 'nullable|string|max:250',
            'lines.*.marking' => 'nullable|array', 'lines.*.marking.origin' => 'nullable|in:onec_nomenclature', 'lines.*.marking.item_key' => 'nullable|uuid', 'lines.*.marking.characteristic_key' => 'nullable|uuid', 'lines.*.marking.package_key' => 'nullable|uuid', 'lines.*.marking.confirmed' => 'nullable|boolean',
            'lines.*.marking.document' => 'nullable|string|max:250', 'lines.*.marking.lines' => 'nullable|array|max:15',
            'lines.*.marking.lines.*' => 'required|string|max:300',
        ] + collect(LabelMarking::FIELDS)->mapWithKeys(fn ($label, $key) => ['lines.*.marking.fields.'.$key => 'nullable|string|max:500'])->all())->validate();
        foreach (Order::where('onec_order_guid', strtolower($d['document_key']))->get() as $linked) {
            app(LabelPreview::class)->authorize($linked, $actor);
        }
        if (CarbonImmutable::parse($d['exported_at'])->isFuture()) {
            throw new DomainException('Дата выгрузки в будущем.');
        }
        // Laravel array validation preserves unknown child keys: whitelist explicitly.
        $d = array_intersect_key($d, array_flip(['version', 'document_key', 'number', 'date', 'exported_at', 'organization_key', 'organization', 'source', 'lines']));
        $d['document_key'] = strtolower($d['document_key']);
        $d['lines'] = array_map(function ($l) {
            $l = array_intersect_key($l, array_flip(['line_key', 'item_key', 'characteristic_key', 'package_key', 'unit', 'quantity', 'name', 'variant', 'article', 'category', 'barcode', 'marking']));
            foreach (['item_key', 'characteristic_key', 'package_key'] as $k) {
                $l[$k] = strtolower($l[$k]);
            }
            if (isset($l['barcode'])) {
                $l['barcode'] = array_intersect_key($l['barcode'], array_flip(['code', 'type', 'item_key', 'characteristic_key', 'package_key', 'origin', 'evidence']));
                foreach (['item_key', 'characteristic_key', 'package_key'] as $k) {
                    if (isset($l['barcode'][$k])) {
                        $l['barcode'][$k] = strtolower($l['barcode'][$k]);
                    }
                }
            }
            if (isset($l['marking'])) {
                $l['marking'] = array_intersect_key($l['marking'], array_flip(['confirmed', 'document', 'lines', 'fields', 'origin', 'item_key', 'characteristic_key', 'package_key']));
            }

            foreach (['item_key', 'characteristic_key', 'package_key'] as $key) {
                if (isset($l['marking'][$key])) {
                    $l['marking'][$key] = strtolower($l['marking'][$key]);
                }
            }
            if (isset($l['marking']['fields'])) {
                $l['marking']['fields'] = array_intersect_key($l['marking']['fields'], LabelMarking::FIELDS);
            }

            return $l;
        }, $d['lines']);

        return DB::transaction(function () use ($d, $source) {
            $old = ProductLabelDocument::where('document_key', $d['document_key'])->lockForUpdate()->first();
            $hash = hash('sha256', json_encode($d, JSON_UNESCAPED_UNICODE));
            if ($old && $old->fingerprint === $hash) {
                return $old;
            }
            if ($old && ((($source && $old->source_task_id && $source->id < $old->source_task_id) || ($source && CarbonImmutable::parse($d['exported_at'])->lt(CarbonImmutable::parse($old->snapshot['exported_at'])))) || (! $source && CarbonImmutable::parse($d['exported_at'])->lte(CarbonImmutable::parse($old->snapshot['exported_at']))))) {
                throw new DomainException('Более старый или другой снимок с той же датой не заменяет документ.');
            }

            return ProductLabelDocument::updateOrCreate(['document_key' => $d['document_key']], ['snapshot' => $d, 'fingerprint' => $hash, 'source_task_id' => $source?->id]);
        });
    }
}
