<?php

namespace App\Services\Marketplaces\Ozon;

use DateTimeInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use LogicException;
use RuntimeException;
use Throwable;

/** Ozon Seller API (docs.ozon.ru/api/seller, read on 28.12.2026). Every method is a POST with a JSON body. */
class OzonClient
{
    public function isConfigured(): bool
    {
        return $this->setting('client_id') !== '' && $this->setting('api_key') !== '';
    }

    /** @return array<string, mixed> company, ratings, subscription */
    public function sellerInfo(): array
    {
        return $this->read('/v1/seller/info');
    }

    /** @return array<string, mixed> expires_at, roles */
    public function roles(): array
    {
        return $this->read('/v1/roles');
    }

    /** @return array<string, mixed> */
    public function limits(): array
    {
        return $this->read('/v4/product/info/limit');
    }

    /** @return list<array<string, mixed>> */
    public function warehouses(): array
    {
        return array_values((array) ($this->read('/v2/warehouse/list', ['limit' => 200])['warehouses'] ?? []));
    }

    /** @return list<array<string, mixed>> */
    public function categoryTree(): array
    {
        return array_values((array) ($this->read('/v1/description-category/tree', ['language' => 'DEFAULT'])['result'] ?? []));
    }

    /** @return list<array<string, mixed>> */
    public function attributes(int $categoryId, int $typeId): array
    {
        return array_values((array) ($this->read('/v1/description-category/attribute',
            ['description_category_id' => $categoryId, 'type_id' => $typeId, 'language' => 'DEFAULT'])['result'] ?? []));
    }

    /** @return list<array<string, mixed>> */
    public function searchAttributeValues(int $categoryId, int $typeId, int $attributeId, string $value): array
    {
        return array_values((array) ($this->read('/v1/description-category/attribute/values/search', [
            'description_category_id' => $categoryId, 'type_id' => $typeId, 'attribute_id' => $attributeId, 'value' => $value, 'limit' => 100,
        ])['result'] ?? []));
    }

    /**
     * @param  list<string>  $offerIds
     * @return list<array<string, mixed>>
     */
    public function products(array $offerIds): array
    {
        return $offerIds === [] ? [] : array_values((array) ($this->read('/v3/product/info/list', ['offer_id' => $offerIds])['items'] ?? []));
    }

    /** @param  list<array<string, mixed>>  $items */
    public function importProducts(array $items): int
    {
        $task = (int) data_get($this->write('/v3/product/import', ['items' => $items]), 'result.task_id', 0);
        if ($task === 0) {
            throw new RuntimeException('Ozon не вернул номер задания на загрузку.');
        }

        return $task;
    }

    /** @return list<array<string, mixed>> */
    public function importInfo(int $taskId): array
    {
        return array_values((array) data_get($this->read('/v1/product/import/info', ['task_id' => $taskId]), 'result.items', []));
    }

    /**
     * @return array<string, list<string>> characteristics of a card as Ozon keeps them now: id => values
     */
    public function productAttributes(string $offerId): array
    {
        $rows = (array) ($this->read('/v4/product/info/attributes', ['filter' => ['offer_id' => [$offerId], 'visibility' => 'ALL'], 'limit' => 100])['result'] ?? []);
        $result = [];
        foreach ((array) (collect($rows)->firstWhere('offer_id', $offerId)['attributes'] ?? []) as $attribute) {
            $result[(string) $attribute['id']] = array_map('strval', array_column((array) ($attribute['values'] ?? []), 'value'));
        }

        return $result;
    }

    /**
     * @param  list<string>  $offerIds
     * @return array<string, float> litres of the packed goods, as Ozon keeps the size of the package
     */
    public function volumes(array $offerIds): array
    {
        $result = [];
        foreach ((array) ($this->read('/v4/product/info/attributes', ['filter' => ['offer_id' => $offerIds, 'visibility' => 'ALL'], 'limit' => 1000])['result'] ?? []) as $row) {
            $millimetres = ['mm' => 1.0, 'cm' => 10.0, 'in' => 25.4][$row['dimension_unit'] ?? ''] ?? null;
            $volume = (float) ($row['depth'] ?? 0) * (float) ($row['width'] ?? 0) * (float) ($row['height'] ?? 0);
            if ($millimetres !== null && $volume > 0) {
                $result[(string) $row['offer_id']] = round($volume * $millimetres ** 3 / 1_000_000, 3);
            }
        }

        return $result;
    }

    /**
     * @param  list<string>  $offerIds
     * @return list<array<string, mixed>> price, commissions, acquiring
     */
    public function prices(array $offerIds): array
    {
        return array_values((array) ($this->read('/v5/product/info/prices', ['cursor' => '', 'filter' => ['offer_id' => $offerIds, 'visibility' => 'ALL'], 'limit' => 1000])['items'] ?? []));
    }

    /** @param  list<array<string, mixed>>  $attributes  only these change */
    public function updateAttributes(string $offerId, array $attributes): int
    {
        return $this->task('/v1/product/attributes/update', ['offer_id' => $offerId, 'attributes' => $attributes]);
    }

    /**
     * Replaces all the pictures of a card, the first one is the main. It is sent on its own:
     * without primary_image Ozon keeps the old main picture in front of the new ones.
     *
     * @param  list<string>  $images
     */
    public function importPictures(string $offerId, array $images): int
    {
        return $this->task('/v2/product/pictures/import', ['offer_id' => $offerId, 'primary_image' => $images[0], 'images' => array_slice($images, 1)]);
    }

    /** @param  array<string, mixed>  $item */
    private function task(string $path, array $item): int
    {
        $task = (int) ($this->write($path, ['items' => [$item]])['task_id'] ?? 0);
        if ($task === 0) {
            throw new RuntimeException('Ozon не вернул номер задания на обновление.');
        }

        return $task;
    }

    /** Only the price: the crossed-out price, promotions and VAT stay as they are. */
    public function updatePrice(string $offerId, float $price, string $currency): void
    {
        $answer = $this->write('/v1/product/import/prices', ['prices' => [['offer_id' => $offerId, 'price' => number_format($price, 2, '.', ''), 'currency_code' => $currency]]]);
        $row = (array) collect((array) ($answer['result'] ?? []))->firstWhere('offer_id', $offerId);
        if (($row['updated'] ?? false) !== true) {
            throw new RuntimeException('Ozon не принял цену: '.(data_get($row, 'errors.0.message') ?: data_get($row, 'errors.0.code') ?: 'причина не указана'));
        }
    }

    public function contentRating(int $sku): ?float
    {
        // A card being created has no SKU yet, and no rating.
        if ($sku <= 0) {
            return null;
        }
        $rating = data_get($this->read('/v1/product/rating-by-sku', ['skus' => [(string) $sku]]), 'products.0.rating');

        return is_numeric($rating) ? (float) $rating : null;
    }

    /**
     * @param  list<int>  $skus
     * @return array<int, float>
     */
    public function contentRatings(array $skus): array
    {
        $result = [];
        foreach (array_chunk($skus, 100) as $chunk) {
            foreach ((array) ($this->read('/v1/product/rating-by-sku', ['skus' => array_map('strval', $chunk)])['products'] ?? []) as $row) {
                if (is_numeric($row['rating'] ?? null)) {
                    $result[(int) ($row['sku'] ?? 0)] = (float) $row['rating'];
                }
            }
        }

        return $result;
    }

    /**
     * Ties barcodes to cards; the ones a card already has stay.
     *
     * @param  list<array{barcode: string, sku: int}>  $barcodes  at most 100
     * @return list<array{barcode: string, message: string}> the refused ones
     */
    public function addBarcodes(array $barcodes): array
    {
        $answer = $this->write('/v1/barcode/add', ['barcodes' => array_map(fn (array $row): array => ['barcode' => $row['barcode'], 'sku' => $row['sku']], $barcodes)]);

        return array_values(array_map(fn (array $error): array => ['barcode' => (string) ($error['barcode'] ?? ''),
            'message' => (string) (($error['error'] ?? null) ?: ($error['message'] ?? null) ?: ($error['code'] ?? ''))], (array) ($answer['errors'] ?? [])));
    }

    /** @return list<array<string, mixed>> FBS orders of the period (a year at most) */
    public function postings(DateTimeInterface $since, DateTimeInterface $to): array
    {
        $rows = [];
        $cursor = '';
        for ($page = 0; $page < 50; $page++) {
            $answer = $this->read('/v4/posting/fbs/list', ['cursor' => $cursor, 'limit' => 100, 'sort_dir' => 'DESC',
                'filter' => ['since' => gmdate('Y-m-d\TH:i:s\Z', $since->getTimestamp()), 'to' => gmdate('Y-m-d\TH:i:s\Z', $to->getTimestamp())]]);
            array_push($rows, ...array_values((array) ($answer['postings'] ?? [])));
            $next = (string) ($answer['cursor'] ?? '');
            if (! ($answer['has_next'] ?? false)) {
                return $rows;
            }
            if ($next === '' || $next === $cursor) {
                break;
            }
            $cursor = $next;
        }

        throw new RuntimeException('Ozon не отдал список заказов полностью.');
    }

    /** @return array<string, array<string, mixed>> stock lines of a warehouse by offer_id */
    public function warehouseStocks(int $warehouseId): array
    {
        $rows = [];
        $cursor = '';
        for ($page = 0; $page < 50; $page++) {
            $answer = $this->read('/v1/product/info/warehouse/stocks', ['warehouse_id' => $warehouseId, 'limit' => 1000, 'cursor' => $cursor]);
            foreach ((array) ($answer['stocks'] ?? []) as $row) {
                $rows[(string) ($row['offer_id'] ?? '')] = $row;
            }
            $next = (string) ($answer['cursor'] ?? '');
            if (! ($answer['has_next'] ?? false)) {
                return $rows;
            }
            if ($next === '' || $next === $cursor) {
                break;
            }
            $cursor = $next;
        }

        // A part of the reserves would let us promise goods that are already sold.
        throw new RuntimeException('Ozon не отдал остатки склада полностью.');
    }

    /**
     * @param  list<array{offer_id: string, stock: int, warehouse_id: int}>  $stocks  at most 100
     * @return list<array<string, mixed>>
     */
    public function updateStocks(array $stocks): array
    {
        return array_values((array) ($this->write('/v2/products/stocks', ['stocks' => $stocks])['result'] ?? []));
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function read(string $path, array $body = []): array
    {
        return $this->send($path, $body, 3);
    }

    /**
     * One attempt: a repeated write could start a second import.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function write(string $path, array $body): array
    {
        return $this->send($path, $body, 1);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function send(string $path, array $body, int $tries): array
    {
        if (! $this->isConfigured()) {
            throw new LogicException('OZON_CLIENT_ID и OZON_API_KEY не настроены.');
        }

        /** @var Response $response */
        $response = Http::acceptJson()
            ->withHeaders(['Client-Id' => $this->setting('client_id'), 'Api-Key' => $this->setting('api_key')])
            ->connectTimeout((int) config('services.ozon.connect_timeout', 5))
            ->timeout((int) config('services.ozon.timeout', 30))
            ->retry($tries, 500, fn (Throwable $e): bool => $e instanceof ConnectionException
                || in_array($e->getCode(), [429, 500, 502, 503, 504], true), throw: false)
            ->withBody(json_encode($body === [] ? (object) [] : $body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'application/json')
            ->post(rtrim($this->setting('base_url'), '/').$path);

        $payload = $response->json();
        if (! $response->successful() || ! is_array($payload)) {
            $reason = is_array($payload) ? trim((string) ($payload['message'] ?? '')) : '';

            throw new RuntimeException('Ozon '.$path.': ответ '.$response->status().($reason !== '' ? ' — '.$reason : ''));
        }

        return $payload;
    }

    private function setting(string $key): string
    {
        return trim((string) config('services.ozon.'.$key));
    }
}
