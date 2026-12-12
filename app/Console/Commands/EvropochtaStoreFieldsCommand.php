<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/**
 * Diagnostic: which fields Europochta returns per branch (names only, no values),
 * e.g. to know whether branches carry coordinates for a map picker.
 */
class EvropochtaStoreFieldsCommand extends Command
{
    protected $signature = 'shipping:evropochta-store-fields';

    protected $description = 'Print the field names of Europochta branch objects (no values)';

    public function handle(): int
    {
        $response = Http::baseUrl('https://api-kassa.evropochta.by/api/external')
            ->acceptJson()->withHeader('Token', (string) config('services.evropochta.token'))
            ->withoutRedirecting()->connectTimeout(5)->timeout(20)->get('stores');
        $this->line('metric.evropochta_stores.http_status='.$response->status());
        $stores = array_values(array_filter((array) $response->json(), 'is_array'));
        $this->line('metric.evropochta_stores.count='.count($stores));

        $keys = [];
        $withCoordinates = 0;
        foreach ($stores as $store) {
            foreach ($store as $key => $value) {
                $keys[$key] = ($keys[$key] ?? 0) + 1;
                // One level deeper (e.g. working hours or coordinates as objects); first element of lists.
                $inner = is_array($value) && array_is_list($value) ? ($value[0] ?? null) : $value;
                if (is_array($inner)) {
                    foreach (array_keys($inner) as $child) {
                        $keys[$key.'__'.$child] = ($keys[$key.'__'.$child] ?? 0) + 1;
                    }
                }
            }
            $lat = $store['latitude'] ?? $store['lat'] ?? $store['gps_lat'] ?? $store['coord_lat'] ?? null;
            $lng = $store['longitude'] ?? $store['lng'] ?? $store['lon'] ?? $store['gps_lon'] ?? $store['coord_lon'] ?? null;
            if (is_numeric($lat) && is_numeric($lng)) {
                $withCoordinates++;
            }
        }
        ksort($keys);
        foreach ($keys as $key => $count) {
            $name = strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '_', (string) $key));
            $this->line("metric.evropochta_stores.key_{$name}={$count}");
        }
        $this->line('metric.evropochta_stores.with_coordinates='.$withCoordinates);

        return self::SUCCESS;
    }
}
