<?php

namespace App\Services\Orders;

use App\Models\Product;
use Illuminate\Support\Facades\Http;

/** No catalogue writes or AI-generated listings: only public Serper search results. */
class OrderItemPublicSources
{
    public function search(Product $product): array
    {
        $query = trim($product->sku.' '.$product->name);
        $result = ['status' => 'unavailable', 'checked_at' => now()->toIso8601String(), 'query' => null, 'results' => []];
        $key = (string) config('services.serper.key', '');
        if ($key === '') {
            return $result;
        }
        if (mb_strlen($query) > 220 || preg_match('/https?:|@|[+]?\d[\d ()-]{9,}\d/u', $query)) {
            return $result;
        }
        $result['query'] = $query;
        try {
            $response = Http::timeout(8)->withHeaders(['X-API-KEY' => $key])->post('https://google.serper.dev/search', ['q' => $query, 'num' => 3, 'gl' => 'by', 'hl' => 'ru']);
            if (! $response->successful()) {
                return $result;
            }
            foreach (array_slice((array) $response->json('organic', []), 0, 3) as $row) {
                $url = (string) ($row['link'] ?? '');
                $host = parse_url($url, PHP_URL_HOST);
                if (strlen($url) > 2048 || parse_url($url, PHP_URL_SCHEME) !== 'https' || ! $host || parse_url($url, PHP_URL_USER) || filter_var($host, FILTER_VALIDATE_IP) || ! str_contains($host, '.') || preg_match('/(?:localhost|\.local$)/i', $host)) {
                    continue;
                }
                $result['results'][] = ['title' => mb_substr(strip_tags((string) ($row['title'] ?? $host)), 0, 160), 'url' => $url, 'confirmed' => 'Найдена публичная страница. Точная модель, наличие, цена и оптовые условия не подтверждены.'];
            }
            $result['status'] = $result['results'] ? 'unverified' : 'not_found';
        } catch (\Throwable) { /* No raw provider error or customer data in UI/logs. */
        }

        return $result;
    }
}
