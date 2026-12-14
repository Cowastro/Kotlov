<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\PumpPerformanceCurve;
use App\Services\PumpDutyPoint;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class ImportPumpCurves extends Command
{
    protected $signature = 'pumps:import-curves {file : Reviewed local JSON file} {--apply : Write validated records; default is dry run}';

    protected $description = 'Import exact-SKU, source-attested paired Q/H curves (no remote downloads)';

    public function handle(): int
    {
        try {
            $rows = json_decode(file_get_contents($this->argument('file')), true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($rows) || ! array_is_list($rows) || count($rows) > 500) {
                throw new \RuntimeException('Expected an array of at most 500 records.');
            }
            $records = [];
            foreach ($rows as $row) {
                $data = Validator::make($row, [
                    'product_id' => 'required|integer', 'brand' => 'required|string', 'sku' => 'required|string',
                    'version' => 'required|string|max:255', 'frequency_hz' => ['required', Rule::in([50, 60])],
                    'speed_rpm' => 'required|integer|min:1|max:100000', 'impeller_mm' => 'nullable|numeric|gt:0|max:10000',
                    'points' => 'required|array|min:2|max:500', 'source_url' => 'required|url:https|max:2048',
                    'source_revision' => 'required|string|max:255', 'source_page' => 'required|string|max:255',
                    'source_kind' => ['required', Rule::in(['manufacturer'])],
                    'expected_product_name' => 'required_with:digitization|string|max:500',
                    'pump_type' => ['sometimes', Rule::in(array_keys(\App\Support\Catalog\PumpCatalog::SELECTOR_TYPES))],
                    'head_uncertainty_m' => 'required_with:digitization|numeric|gt:0|max:20',
                    'digitization' => 'sometimes|array:manufacturer_article,source_sha256,method,note',
                    'digitization.manufacturer_article' => 'required_with:digitization|string|max:100',
                    'digitization.source_sha256' => ['required_with:digitization', 'regex:/^[a-f0-9]{64}$/'],
                    'digitization.method' => ['required_with:digitization', Rule::in(['graph_digitization'])],
                    'digitization.note' => 'required_with:digitization|string|max:1500',
                    'documents' => 'sometimes|array|max:30', 'documents.*.title' => 'required|string|max:255',
                    'documents.*.url' => 'required|url:https|max:2048', 'documents.*.redistributable' => 'required|accepted',
                    'documents.*.rights' => 'required|string|max:500',
                    'installation' => 'sometimes|array:voltage,power_kw,orientation,inlet,outlet,connection',
                    'installation.voltage' => ['sometimes', Rule::in(['220', '380', 'three220'])],
                    'installation.power_kw' => 'sometimes|numeric|gt:0|max:100000',
                    'installation.orientation' => ['sometimes', Rule::in(['horizontal', 'vertical'])],
                    'installation.inlet' => 'sometimes|string|max:30', 'installation.outlet' => 'sometimes|string|max:30',
                    'installation.connection' => ['sometimes', Rule::in(['threaded', 'flanged'])],
                ])->validate();
                $product = Product::with('brand')->findOrFail($data['product_id']);
                if ($product->sku !== $data['sku'] || $product->brand?->name !== $data['brand'] || ! PumpDutyPoint::valid($data['points'])) {
                    throw new \RuntimeException('Exact brand / SKU mismatch or invalid paired points for product '.$product->id);
                }
                if (isset($data['expected_product_name']) && $product->name !== $data['expected_product_name']) {
                    throw new \RuntimeException('Product execution changed; review required for '.$product->sku);
                }
                if (isset($data['digitization'])) {
                    if ($data['source_revision'] !== 'SHA256:'.$data['digitization']['source_sha256']) {
                        throw new \RuntimeException('Digitized source revision must match the reviewed PDF checksum.');
                    }
                    $article = preg_quote($data['digitization']['manufacturer_article'], '~');
                    $drawings = json_encode($product->drawings ?? [], JSON_UNESCAPED_SLASHES);
                    if (! preg_match('~grafik-'.$article.'[-.]~', $drawings)) {
                        throw new \RuntimeException('Manufacturer article is not matched to existing product graph for '.$product->sku);
                    }
                }
                $data['article'] = $data['sku'];
                unset($data['sku'], $data['expected_product_name']);
                $data['impeller_mm'] ??= null;
                $data['identity_hash'] = PumpPerformanceCurve::identity($product);
                $data['verified_at'] = now();
                $records[] = $data;
            }
            if ($this->option('apply')) {
                DB::transaction(function () use ($records) {
                    foreach ($records as $record) {
                        PumpPerformanceCurve::updateOrCreate(collect($record)->only(['product_id', 'version', 'frequency_hz', 'speed_rpm', 'impeller_mm'])->all(), $record);
                    }
                });
            }
            $this->info(count($records).' validated curve(s). '.($this->option('apply') ? 'Applied.' : 'Dry run; nothing written.'));
            $this->line('curves_validated='.count($records));
            $this->line('curves_applied='.($this->option('apply') ? count($records) : 0));

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
