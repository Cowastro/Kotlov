<?php

namespace App\Services;

use App\Models\SupplierSyncRun;
use App\Services\Suppliers\ChistyBeregPriceList;
use App\Services\Suppliers\TdKomplektFeed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Console\Input\InputInterface;

class SupplierSyncJournalRecorder
{
    private const COMMAND_SUPPLIER_CODES = [
        'supplier:sync-chisty-bereg' => 'chisty_bereg',
        'supplier:sync-blk7' => 'blk7',
        'supplier:sync-euroterm' => 'euroterm',
        'supplier:sync-td-komplekt' => 'td_komplekt',
        'supplier:sync-rusklimat' => 'rusklimat',
        'supplier:sync-rusklimat-pricelist' => 'rusklimat',
        'supplier:sync-svah-group' => 'svah_group',
        'supplier:sync-belomo-pricelist' => 'sanbusinessgroup',
        'supplier:sync-teplouchet' => 'teplouchet',
    ];

    /** @var array<int, array{command:string, run_id:int, started_at:float, source_candidates:array<int, string>}> */
    private array $runs = [];

    /** @var array<int, string> Commands invoked inside another tracked sync. */
    private array $nestedCommands = [];

    public function __construct(private readonly SupplierSyncSourceArchive $sourceArchive) {}

    public function start(?string $command, InputInterface $input): void
    {
        if (! $this->shouldTrack($command) || ! $this->tablesExist()) {
            return;
        }

        // Composite commands (for example RN-Profi split by sheet tabs) call
        // other supplier:sync-* commands internally. Keep one journal row for
        // the complete daily run instead of one row per nested sheet.
        if ($this->runs !== []) {
            $this->nestedCommands[] = (string) $command;

            return;
        }

        $supplierCode = self::COMMAND_SUPPLIER_CODES[$command] ?? null;
        $supplierName = $supplierCode ? DB::table('suppliers')->where('code', $supplierCode)->value('name') : null;
        $candidates = $this->sourceCandidates((string) $command, $input);
        // The file the run starts with: a file replaced during the run must not be credited to it.
        $startHash = $this->firstSourceHash($candidates);
        $run = SupplierSyncRun::query()->create([
            'command' => $command,
            'status' => 'running',
            'started_at' => now(),
            'context' => $this->safeContext($input) + ($startHash ? ['source_sha256_at_start' => $startHash] : []),
            'supplier_names' => $supplierName,
        ]);

        $this->runs[] = [
            'command' => $command,
            'run_id' => (int) $run->id,
            'supplier_name' => $supplierName,
            'started_at' => microtime(true),
            'source_candidates' => $candidates,
            'source_sha256_at_start' => $startHash,
        ];
    }

    public function finish(?string $command, int $exitCode): void
    {
        if (! $this->shouldTrack($command) || ! $this->tablesExist()) {
            return;
        }

        $nestedPosition = $this->findNestedCommandPosition((string) $command);
        if ($nestedPosition !== null) {
            array_splice($this->nestedCommands, $nestedPosition, 1);

            return;
        }

        $position = $this->findRunPosition((string) $command);
        if ($position === null) {
            return;
        }

        $active = $this->runs[$position];
        array_splice($this->runs, $position, 1);

        try {
            if ($exitCode === 0 && isset($active['skip_reason'])) {
                SupplierSyncRun::whereKey($active['run_id'])->update([
                    'status' => 'skipped', 'finished_at' => now(), 'exit_code' => 0,
                    'duration_ms' => (int) round((microtime(true) - $active['started_at']) * 1000),
                    'changes_count' => 0, 'price_changes_count' => 0, 'stock_changes_count' => 0,
                    'context' => [...(SupplierSyncRun::find($active['run_id'])?->context ?? []), 'skip_reason' => $active['skip_reason']],
                ]);

                return;
            }
            $summary = $this->captureChanges((int) $active['run_id'], (string) $active['command']);

            SupplierSyncRun::query()->whereKey($active['run_id'])->update([
                'status' => $exitCode === 0 ? 'success' : 'failed',
                'finished_at' => now(),
                'duration_ms' => (int) round((microtime(true) - $active['started_at']) * 1000),
                'exit_code' => $exitCode,
                'changes_count' => $summary['changes'],
                'price_changes_count' => $summary['prices'],
                'stock_changes_count' => $summary['stock'],
                'supplier_names' => $summary['suppliers'] ?: ($active['supplier_name'] ?? null),
                'updated_at' => now(),
            ]);

            $run = SupplierSyncRun::query()->find($active['run_id']);
            if (! empty($active['source_attached'])) {
                $run = null; // the imported copy is already archived with its own hash
            }
            $endHash = $run ? $this->firstSourceHash($active['source_candidates']) : null;
            if ($run && ($active['source_sha256_at_start'] ?? null) && $endHash !== $active['source_sha256_at_start']) {
                // Replaced during the run: which file was applied is not provable, so no source is attached.
                $run->forceFill(['context' => [...($run->context ?? []), 'source_changed_during_run' => true]])->save();
                $run = null;
            }
            if ($run) {
                try {
                    $this->sourceArchive->archiveFirst($run, $active['source_candidates']);
                } catch (\Throwable $e) {
                    // A source archive failure must not hide the actual sync result.
                    report($e);
                }
            }
        } catch (\Throwable $e) {
            report($e);
            SupplierSyncRun::query()->whereKey($active['run_id'])->update([
                'status' => 'journal_error',
                'finished_at' => now(),
                'duration_ms' => (int) round((microtime(true) - $active['started_at']) * 1000),
                'exit_code' => $exitCode,
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * The command imports from an immutable copy: archive exactly those bytes now, so the run's
     * source_file_sha256 is the hash of the imported data, whatever happens to the uploaded file meanwhile.
     */
    public function attachSource(string $command, string $path, ?string $originalName = null): bool
    {
        $position = $this->findRunPosition($command);
        if ($position === null || ! $this->tablesExist()) {
            return false;
        }
        $run = SupplierSyncRun::query()->find($this->runs[$position]['run_id']);
        if (! $run || ! $this->sourceArchive->archive($run, $path, $originalName)) {
            return false;
        }
        $this->runs[$position]['source_attached'] = true;

        return true;
    }

    /** Add facts the command established (e.g. the price date) to the context of its run in progress. */
    public function annotate(string $command, array $facts): void
    {
        $id = $this->activeRunId($command);
        $run = $id && $this->tablesExist() ? SupplierSyncRun::query()->find($id) : null;
        $run?->forceFill(['context' => [...($run->context ?? []), ...array_filter($facts, fn ($value) => $value !== null)]])->save();
    }

    /** The journal row of the run of this command in progress in this process, if any. */
    public function activeRunId(string $command): ?int
    {
        $position = $this->findRunPosition($command);

        return $position === null ? null : (int) $this->runs[$position]['run_id'];
    }

    /** A scheduled check did not perform an import: do not scan or advance the journal baseline. */
    public function skip(string $command, string $reason): void
    {
        $position = $this->findRunPosition($command);
        if ($position !== null) {
            $this->runs[$position]['skip_reason'] = $reason;
        }
    }

    public function establishBaseline(bool $reset = false): int
    {
        if (! $this->tablesExist()) {
            return 0;
        }

        if ($reset) {
            DB::table('supplier_sync_states')->truncate();
        }

        $states = $this->currentStates();
        $now = now();

        foreach (array_chunk(array_values($states), 500) as $chunk) {
            DB::table('supplier_sync_states')->upsert(
                array_map(fn (array $state): array => $this->statePayload($state, $now), $chunk),
                ['supplier_product_id'],
                [
                    'supplier_id', 'product_id', 'supplier_name', 'supplier_article',
                    'product_sku', 'product_name', 'supplier_price', 'retail_price',
                    'in_stock', 'stock_quantity', 'stock_status',
                    'availability_status', 'observed_at', 'updated_at',
                ]
            );
        }

        return count($states);
    }

    /** @return array{changes:int, prices:int, stock:int, suppliers:?string} */
    private function captureChanges(int $runId, string $command): array
    {
        $current = $this->currentStates();
        $previous = DB::table('supplier_sync_states')
            ->get()
            ->keyBy('supplier_product_id');
        $now = now();
        $changes = [];
        $changedStates = [];
        $priceCount = 0;
        $stockCount = 0;
        $supplierNames = [];
        $scopedSupplierId = $this->scopedSupplierId($command);

        foreach ($current as $supplierProductId => $state) {
            $before = $previous->get($supplierProductId);
            $flags = $before ? $this->changeFlags($before, $state) : ['link_created'];

            if ($flags === []) {
                continue;
            }

            // Always advance the global baseline. Product-level retail and
            // availability changes are reflected in every supplier link, but
            // a supplier-specific command must record only its own link.
            $changedStates[] = $this->statePayload($state, $now);

            if ($scopedSupplierId !== null && $state['supplier_id'] !== $scopedSupplierId) {
                continue;
            }

            $priceChanged = (bool) array_intersect($flags, ['supplier_price', 'retail_price']);
            $stockChanged = (bool) array_intersect($flags, [
                'in_stock', 'stock_quantity', 'stock_status', 'availability_status',
            ]);
            $priceCount += $priceChanged ? 1 : 0;
            $stockCount += $stockChanged ? 1 : 0;
            $supplierNames[$state['supplier_name'] ?: 'Без поставщика'] = true;

            $changes[] = $this->changePayload($runId, $before, $state, $flags, $now);
        }

        $removedIds = $previous->keys()->diff(array_keys($current));
        foreach ($removedIds as $supplierProductId) {
            $before = $previous->get($supplierProductId);
            if ($scopedSupplierId !== null && (int) $before->supplier_id !== $scopedSupplierId) {
                continue;
            }
            $supplierNames[$before->supplier_name ?: 'Без поставщика'] = true;
            $changes[] = $this->changePayload($runId, $before, null, ['link_removed'], $now);
        }

        foreach (array_chunk($changes, 500) as $chunk) {
            DB::table('supplier_sync_changes')->insert($chunk);
        }

        foreach (array_chunk($changedStates, 500) as $chunk) {
            DB::table('supplier_sync_states')->upsert(
                $chunk,
                ['supplier_product_id'],
                [
                    'supplier_id', 'product_id', 'supplier_name', 'supplier_article',
                    'product_sku', 'product_name', 'supplier_price', 'retail_price',
                    'in_stock', 'stock_quantity', 'stock_status',
                    'availability_status', 'observed_at', 'updated_at',
                ]
            );
        }

        if ($removedIds->isNotEmpty()) {
            DB::table('supplier_sync_states')->whereIn('supplier_product_id', $removedIds)->delete();
        }

        return [
            'changes' => count($changes),
            'prices' => $priceCount,
            'stock' => $stockCount,
            'suppliers' => $supplierNames === []
                ? null
                : mb_substr(implode(', ', array_keys($supplierNames)), 0, 255),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function currentStates(): array
    {
        return DB::table('supplier_products as sp')
            ->leftJoin('suppliers as s', 's.id', '=', 'sp.supplier_id')
            ->leftJoin('products as p', 'p.id', '=', 'sp.product_id')
            ->select([
                'sp.id as supplier_product_id', 'sp.supplier_id', 'sp.product_id',
                's.name as supplier_name', 'sp.supplier_article', 'sp.price_byn as supplier_price',
                'sp.in_stock', 'sp.stock_quantity', 'sp.stock_status',
                'p.sku as product_sku', 'p.name as product_name', 'p.price as retail_price',
                'p.availability_status',
            ])
            ->get()
            ->mapWithKeys(fn (object $row): array => [
                (int) $row->supplier_product_id => [
                    'supplier_product_id' => (int) $row->supplier_product_id,
                    'supplier_id' => $row->supplier_id !== null ? (int) $row->supplier_id : null,
                    'product_id' => $row->product_id !== null ? (int) $row->product_id : null,
                    'supplier_name' => $row->supplier_name,
                    'supplier_article' => $row->supplier_article,
                    'product_sku' => $row->product_sku,
                    'product_name' => $row->product_name,
                    'supplier_price' => $this->money($row->supplier_price),
                    'retail_price' => $this->money($row->retail_price),
                    'in_stock' => $row->in_stock === null ? null : (bool) $row->in_stock,
                    'stock_quantity' => $row->stock_quantity === null ? null : (int) $row->stock_quantity,
                    'stock_status' => $row->stock_status,
                    'availability_status' => $row->availability_status,
                ],
            ])
            ->all();
    }

    /** @return array<int, string> */
    private function changeFlags(object $before, array $after): array
    {
        $flags = [];
        $comparisons = [
            'supplier_price' => [$this->money($before->supplier_price), $after['supplier_price']],
            'retail_price' => [$this->money($before->retail_price), $after['retail_price']],
            'in_stock' => [$before->in_stock === null ? null : (bool) $before->in_stock, $after['in_stock']],
            'stock_quantity' => [$before->stock_quantity === null ? null : (int) $before->stock_quantity, $after['stock_quantity']],
            'stock_status' => [$before->stock_status, $after['stock_status']],
            'availability_status' => [$before->availability_status, $after['availability_status']],
            'product_link' => [$before->product_id === null ? null : (int) $before->product_id, $after['product_id']],
        ];

        foreach ($comparisons as $field => [$old, $new]) {
            if ($old !== $new) {
                $flags[] = $field;
            }
        }

        return $flags;
    }

    private function statePayload(array $state, $now): array
    {
        return [
            ...$state,
            'observed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    private function changePayload(int $runId, ?object $before, ?array $after, array $flags, $now): array
    {
        return [
            'supplier_sync_run_id' => $runId,
            'supplier_id' => $after['supplier_id'] ?? $before?->supplier_id,
            'supplier_product_id' => $after['supplier_product_id'] ?? $before?->supplier_product_id,
            'product_id' => $after['product_id'] ?? $before?->product_id,
            'supplier_name' => $after['supplier_name'] ?? $before?->supplier_name,
            'supplier_article' => $after['supplier_article'] ?? $before?->supplier_article,
            'product_sku' => $after['product_sku'] ?? $before?->product_sku,
            'product_name' => $after['product_name'] ?? $before?->product_name,
            'change_flags' => json_encode($flags, JSON_UNESCAPED_UNICODE),
            'supplier_price_before' => $before?->supplier_price,
            'supplier_price_after' => $after['supplier_price'] ?? null,
            'retail_price_before' => $before?->retail_price,
            'retail_price_after' => $after['retail_price'] ?? null,
            'in_stock_before' => $before?->in_stock,
            'in_stock_after' => $after['in_stock'] ?? null,
            'stock_quantity_before' => $before?->stock_quantity,
            'stock_quantity_after' => $after['stock_quantity'] ?? null,
            'stock_status_before' => $before?->stock_status,
            'stock_status_after' => $after['stock_status'] ?? null,
            'availability_before' => $before?->availability_status,
            'availability_after' => $after['availability_status'] ?? null,
            'created_at' => $now,
        ];
    }

    private function money(mixed $value): ?string
    {
        return $value === null ? null : number_format((float) $value, 2, '.', '');
    }

    private function scopedSupplierId(string $command): ?int
    {
        $code = self::COMMAND_SUPPLIER_CODES[$command] ?? null;
        if ($code === null) {
            return null;
        }

        $id = DB::table('suppliers')->where('code', $code)->value('id');

        return $id !== null ? (int) $id : null;
    }

    private function shouldTrack(?string $command): bool
    {
        return is_string($command) && str_starts_with($command, 'supplier:sync-');
    }

    private function tablesExist(): bool
    {
        return Schema::hasTable('supplier_sync_runs')
            && Schema::hasTable('supplier_sync_changes')
            && Schema::hasTable('supplier_sync_states');
    }

    private function findRunPosition(string $command): ?int
    {
        for ($i = count($this->runs) - 1; $i >= 0; $i--) {
            if ($this->runs[$i]['command'] === $command) {
                return $i;
            }
        }

        return null;
    }

    private function findNestedCommandPosition(string $command): ?int
    {
        for ($i = count($this->nestedCommands) - 1; $i >= 0; $i--) {
            if ($this->nestedCommands[$i] === $command) {
                return $i;
            }
        }

        return null;
    }

    private function safeContext(InputInterface $input): array
    {
        $safe = [];
        // Whether a run applies is recorded either way, so a dry run is provably a run that wrote nothing.
        if ($input->hasOption('apply')) {
            $safe['apply'] = (bool) $input->getOption('apply');
        }
        foreach (['sheet', 'brand', 'only-existing', 'only-linked', 'sync-retail-prices'] as $name) {
            if ($input->hasOption($name)) {
                $value = $input->getOption($name);
                if ($value !== null && $value !== false && $value !== '') {
                    $safe[$name] = $value;
                }
            }
        }

        return $safe;
    }

    private function firstSourceHash(array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && is_file($candidate) && is_readable($candidate)) {
                $hash = hash_file('sha256', $candidate);

                return is_string($hash) ? $hash : null;
            }
        }

        return null;
    }

    /** @return array<int, string> */
    private function sourceCandidates(string $command, InputInterface $input): array
    {
        $values = [];
        if ($command === 'supplier:sync-chisty-bereg' && (! $input->hasOption('file') || ! $input->getOption('file'))) {
            $values[] = ChistyBeregPriceList::storedPath();
        }
        if ($command === 'supplier:sync-td-komplekt') {
            $values[] = Storage::disk('local')->path(TdKomplektFeed::DIRECTORY.'/latest.csv');
        }

        foreach ([$input->getOptions(), $input->getArguments()] as $collection) {
            foreach ($collection as $value) {
                foreach (is_array($value) ? $value : [$value] as $candidate) {
                    if (is_string($candidate)
                        && preg_match('/\.(?:csv|xlsx?|ods|xml|json|zip)$/i', trim($candidate))) {
                        $values[] = trim($candidate);
                    }
                }
            }
        }

        if ($command === 'supplier:sync-svah-group') {
            $values[] = storage_path('app/pricelists/svah-group/latest.xlsx');
            $values[] = storage_path('app/pricelists/svah-group/latest.xls');
        }

        if ($command === 'supplier:sync-belomo-pricelist') {
            $values[] = database_path('data/supplier-price-lists/belomo-2026-09-15.csv');
        }

        return array_values(array_unique(array_filter($values)));
    }
}
