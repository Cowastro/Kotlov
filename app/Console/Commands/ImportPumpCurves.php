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
                $data['article'] = $data['sku'];
                unset($data['sku']);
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

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
