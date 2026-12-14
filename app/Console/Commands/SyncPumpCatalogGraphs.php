<?php

namespace App\Console\Commands;

use App\Models\PumpCatalogGraph;
use App\Services\PumpGraphSync;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;

class SyncPumpCatalogGraphs extends Command
{
    protected $signature = 'pumps:sync-catalog-graphs {--export : Export pending public images for the automatic worker} {--apply : Apply the automatic worker result file} {--status : Aggregate status only} {--limit=50}';

    protected $description = 'Automatically refresh changed pump graph readings; never edits products, prices, stock or orders';

    public function handle(PumpGraphSync $sync): int
    {
        if ($this->option('status')) {
            foreach (['ready', 'review', 'pending'] as $status) {
                $this->line('graph_sync_'.$status.'='.PumpCatalogGraph::where('status', $status)->count());
            }

            return self::SUCCESS;
        }
        if ((bool) $this->option('export') === (bool) $this->option('apply')) {
            $this->error('Choose --export, --apply or --status.');

            return self::FAILURE;
        }
        $lock = Cache::lock('pump-catalog-graph-auto-sync', 300);
        if (! $lock->get()) {
            $this->line('graph_sync_busy=1');

            return self::FAILURE;
        }
        $folder = storage_path('app/pumps');
        File::ensureDirectoryExists($folder);
        try {
            if ($this->option('export')) {
                [$rows, $counts] = $sync->export(max(1, min(100, (int) $this->option('limit'))));
                $target = $folder.'/auto-pending.json';
                file_put_contents($target.'.tmp', json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                rename($target.'.tmp', $target);
                foreach ([...$counts, 'exported' => count($rows)] as $key => $count) {
                    $this->line('graph_sync_'.$key.'='.$count);
                }
            } else {
                $path = $folder.'/auto-results.jsonl';
                if (! is_file($path) || filesize($path) > 16 * 1024 * 1024) {
                    throw new \RuntimeException('Expected bounded worker result file.');
                }
                $counts = ['applied' => 0, 'skipped' => 0];
                $seen = [];
                $handle = fopen($path, 'rb');
                try {
                    while (($line = fgets($handle, 1024 * 1024)) !== false) {
                        if (trim($line) === '') {
                            continue;
                        }
                        $row = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                        if (! is_array($row) || isset($seen[$row['product_id'] ?? 0]) || count($seen) >= 100) {
                            throw new \RuntimeException('Invalid automatic batch.');
                        }
                        $seen[$row['product_id'] ?? 0] = true;
                        $applied = $sync->apply($row, function ($record) use ($folder) {
                            $file = tempnam($folder, 'import-');
                            try {
                                file_put_contents($file, json_encode([$record], JSON_THROW_ON_ERROR));

                                return $this->callSilent('pumps:import-catalog-graphs', ['file' => $file, '--apply' => true]) === self::SUCCESS;
                            } finally {
                                unlink($file);
                            }
                        });
                        $counts[$applied ? 'applied' : 'skipped']++;
                    }
                } finally {
                    fclose($handle);
                }
                foreach ($counts as $key => $count) {
                    $this->line('graph_sync_'.$key.'='.$count);
                }
            }

            return self::SUCCESS;
        } catch (\Throwable $e) {
            report($e);
            $this->error('Automatic graph refresh failed. See the application log.');

            return self::FAILURE;
        } finally {
            $lock->release();
        }
    }
}
