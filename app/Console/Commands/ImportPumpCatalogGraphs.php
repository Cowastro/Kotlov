<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\PumpCatalogGraph;
use App\Models\PumpPerformanceCurve;
use App\Services\PumpCatalogMaterials;
use App\Services\PumpDutyPoint;
use App\Support\Catalog\PumpCatalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class ImportPumpCatalogGraphs extends Command
{
    protected $signature = 'pumps:import-catalog-graphs {file} {--apply : Write only the checked catalogue-graph records}';

    protected $description = 'Import SHA-pinned readings of existing product graphs; no prices, stock or product edits';

    public function handle(): int
    {
        try {
            if (! is_file($this->argument('file')) || filesize($this->argument('file')) > 64 * 1024 * 1024) {
                throw new \RuntimeException('Expected a local manifest under 64 MB.');
            }
            $path = $this->argument('file');
            $ids = [];
            foreach ($this->rows($path) as $row) {
                $ids[] = $row['product_id'] ?? null;
                if (count($ids) > 10000) {
                    throw new \RuntimeException('Expected at most 10000 graph records.');
                }
            }
            $products = Product::with('brand')->whereIn('id', $ids)->get(['id', 'sku', 'name', 'brand_id', 'drawings'])->keyBy('id');
            $counts = DB::transaction(function () use ($path, $products) {
                $seen = [];
                $counts = ['validated' => 0, 'ready' => 0, 'review' => 0, 'applied' => 0];
                foreach ($this->rows($path) as $row) {
                    $data = Validator::make($row, [
                        'product_id' => 'required|integer|distinct', 'sku' => 'required|string', 'brand' => 'required|string',
                        'expected_product_name' => 'required|string|max:500', 'identity_hash' => ['required', 'regex:/^[a-f0-9]{64}$/'],
                        'pump_type' => ['required', Rule::in(array_keys(PumpCatalog::SELECTOR_TYPES))],
                        'source_url' => 'required|string|max:2048', 'source_sha256' => ['required', 'regex:/^[a-f0-9]{64}$/'],
                        'status' => ['required', Rule::in(['ready', 'review'])], 'reason' => 'nullable|string|max:255',
                        'frequency_hz' => ['nullable', Rule::in([50, 60])], 'speed_rpm' => 'nullable|integer|min:1|max:100000',
                        'lines' => 'present|array|max:9', 'lines.*' => 'array:color,label,points,head_uncertainty_m,flow_uncertainty_m3h,pixel_domain',
                        'lines.*.color' => ['required', Rule::in(['blue', 'orange', 'green', 'red', 'purple', 'brown', 'pink', 'olive', 'cyan'])],
                        'lines.*.label' => 'required|string|max:100', 'lines.*.points' => 'required|array|min:2|max:500',
                        'lines.*.head_uncertainty_m' => 'required|numeric|gt:0|max:1000', 'lines.*.flow_uncertainty_m3h' => 'required|numeric|gt:0|max:10000',
                        'lines.*.pixel_domain' => 'required|array|size:2', 'calibration' => 'nullable|array',
                        'installation' => 'sometimes|array:voltage,power_kw,inlet,outlet,connection,orientation',
                        'installation.voltage' => ['sometimes', Rule::in(['220', '380', 'three220'])],
                        'installation.power_kw' => 'sometimes|numeric|gt:0|max:100000',
                        'installation.inlet' => 'sometimes|string|max:30', 'installation.outlet' => 'sometimes|string|max:30',
                        'installation.connection' => ['sometimes', Rule::in(['threaded', 'flanged'])],
                        'installation.orientation' => ['sometimes', Rule::in(['horizontal', 'vertical'])],
                    ])->validate();
                    $product = $products->get($data['product_id']);
                    if (! $product || $product->sku !== $data['sku'] || $product->brand?->name !== $data['brand']
                        || $product->name !== $data['expected_product_name'] || ! hash_equals(PumpPerformanceCurve::identity($product), $data['identity_hash'])) {
                        throw new \RuntimeException('Exact product identity changed: '.$data['product_id']);
                    }
                    if (isset($seen[$product->id])) {
                        throw new \RuntimeException('Duplicate product binding.');
                    }
                    $graph = collect(app(PumpCatalogMaterials::class)->forProduct($product)['drawings'])
                        ->first(fn ($image) => $image['is_graph'] && $image['url'] === $data['source_url']);
                    $imagePath = PumpCatalogGraph::localPath($data['source_url']);
                    if (! $graph || ! $imagePath || ! is_file($imagePath) || ! hash_equals($data['source_sha256'], hash_file('sha256', $imagePath))) {
                        throw new \RuntimeException('Graph missing, replaced or bound to a different product: '.$product->sku);
                    }
                    if (($data['status'] === 'ready' && empty($data['lines'])) || collect($data['lines'])->contains(fn ($line) => ! PumpDutyPoint::valid($line['points']))) {
                        throw new \RuntimeException('Invalid solid-line paired points: '.$product->sku);
                    }
                    unset($data['expected_product_name']);
                    $seen[$product->id] = true;
                    $record = [...$data, 'source_bytes' => filesize($imagePath), 'source_mtime' => filemtime($imagePath), 'imported_at' => now()];
                    $counts['validated']++;
                    $counts[$data['status']]++;
                    if ($this->option('apply')) {
                        PumpCatalogGraph::updateOrCreate(['product_id' => $record['product_id']], $record);
                        $counts['applied']++;
                    }
                }

                return $counts;
            });
            foreach ($counts as $key => $count) {
                $this->line('catalog_graphs_'.$key.'='.$count);
            }

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    /** JSONL keeps a whole-catalogue import bounded in memory; small reviewed JSON arrays remain supported. */
    private function rows(string $path): \Generator
    {
        if (str_ends_with($path, '.jsonl')) {
            $handle = fopen($path, 'rb');
            try {
                while (($line = fgets($handle, 1024 * 1024)) !== false) {
                    if (trim($line) !== '') {
                        $row = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                        if (! is_array($row)) {
                            throw new \RuntimeException('Invalid JSONL record.');
                        }
                        yield $row;
                    }
                }
            } finally {
                fclose($handle);
            }
        } else {
            $rows = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($rows) || ! array_is_list($rows)) {
                throw new \RuntimeException('Expected a JSON array or JSONL manifest.');
            }
            yield from $rows;
        }
    }
}
