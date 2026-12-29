<?php

namespace App\Services\Marketplaces\Ozon;

use App\Models\OzonListing;
use App\Models\OzonPosting;
use App\Services\Integrations\OneCBridge\HistoricalPurchaseRate;
use App\Services\TelegramApi;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Ozon → site: state of our listed goods and the orders. Only reads from Ozon. */
class OzonPull
{
    private const STATE = 'ozon.pull';

    private const ORDER_DAYS = 60;

    public function __construct(private readonly OzonClient $client, private readonly OzonCatalog $catalog, private readonly TelegramApi $telegram, private readonly OzonIndexWatch $index) {}

    /** @return array{listings: int, fees: int, ratings: int, postings: int, notified: int, errors: list<string>} */
    public function run(): array
    {
        $result = ['listings' => 0, 'fees' => 0, 'ratings' => 0, 'postings' => 0, 'notified' => 0, 'errors' => []];
        // One part failing (a key without the needed role) must not hide the other.
        foreach (['listings', 'fees', 'ratings', 'postings'] as $part) {
            try {
                $result[$part] = $this->{$part}();
            } catch (Throwable $e) {
                report($e);
                $result['errors'][] = $e->getMessage();
            }
        }
        $result['notified'] = $this->notify();
        try {
            // After the fees: they carry the rate for a competitor's price in roubles.
            $this->index->record(OzonListing::query()->whereIn('offer_id', array_map('strval', array_keys($this->catalog->all())))->get());
            $this->index->digest();
        } catch (Throwable $e) {
            report($e);
            $result['errors'][] = 'История индекса цен не записана.';
        }
        Cache::forever(self::STATE, ['at' => now()->toIso8601String(), 'errors' => $result['errors']]);

        return $result;
    }

    /** @return array{at: ?Carbon, errors: list<string>} */
    public static function state(): array
    {
        $state = (array) Cache::get(self::STATE, []);

        return ['at' => isset($state['at']) ? Carbon::parse($state['at']) : null, 'errors' => $state['errors'] ?? []];
    }

    private function listings(): int
    {
        $items = [];
        foreach (array_chunk(array_map('strval', array_keys($this->catalog->all())), 100) as $offers) {
            array_push($items, ...$this->client->products($offers));
        }
        foreach ($items as $item) {
            $stocks = collect((array) data_get($item, 'stocks.stocks', []));
            $index = OzonPriceIndex::parse($item);
            OzonListing::query()->updateOrCreate(['offer_id' => (string) $item['offer_id']], [
                ...($index ? ['price_index' => $index] : []),
                // No such field in the answer is «not known», an empty one is «no barcode».
                ...(is_array($item['barcodes'] ?? null) ? ['barcodes' => array_values(array_filter(array_map('strval', $item['barcodes'])))] : []),
                'sku' => (int) ($item['sku'] ?? 0) ?: null,
                'name' => mb_substr((string) ($item['name'] ?? ''), 0, 500),
                'status' => (string) data_get($item, 'statuses.status_name') ?: null,
                'status_note' => (string) data_get($item, 'statuses.status_description') ?: null,
                'price' => is_numeric($item['price'] ?? null) ? $item['price'] : null,
                'currency' => (string) ($item['currency_code'] ?? '') ?: null,
                'present' => max(0, (int) $stocks->sum('present')),
                'reserved' => max(0, (int) $stocks->sum('reserved')),
                'problems' => collect((array) ($item['errors'] ?? []))
                    ->map(fn (array $e): string => (string) (data_get($e, 'texts.message') ?: data_get($e, 'texts.description') ?: ($e['code'] ?? '')))
                    ->filter()->unique()->values()->all(),
                'synced_at' => now(),
            ]);
        }

        return count($items);
    }

    /** Commission, handling and package size for the margin in /admin/ozon; without all of them the old ones stay. */
    private function fees(): int
    {
        $saved = 0;
        $rate = null;
        foreach (array_chunk(array_map('strval', array_keys($this->catalog->all())), 100) as $offers) {
            $volumes = $this->client->volumes($offers);
            foreach ($this->client->prices($offers) as $row) {
                $price = (float) data_get($row, 'price.price');
                $percent = data_get($row, 'commissions.sales_percent_fbs');
                $listing = OzonListing::query()->where('offer_id', (string) ($row['offer_id'] ?? ''))->first();
                if (! $listing || $price <= 0 || ! is_numeric($percent) || (float) $percent <= 0 || ! isset($volumes[$listing->offer_id])
                    || $listing->currency !== 'BYN' || data_get($row, 'price.currency_code') !== 'BYN') {
                    continue;
                }
                $rate ??= HistoricalPurchaseRate::rub(now('Europe/Minsk')->toDateString());
                $listing->update(['fees' => [
                    'percent' => (float) $percent,
                    'acquiring_percent' => round((float) ($row['acquiring'] ?? 0) / $price * 100, 4),
                    'handling' => round((float) data_get($row, 'commissions.fbs_first_mile_max_amount') + (float) data_get($row, 'commissions.fbs_deliv_to_customer_amount'), 2),
                    'volume_l' => $volumes[$listing->offer_id],
                    'rub_rate' => round($rate, 6),
                ]]);
                $saved++;
            }
        }

        return $saved;
    }

    /** How full Ozon finds the cards, 0–100. */
    private function ratings(): int
    {
        $listings = OzonListing::query()->whereIn('offer_id', array_map('strval', array_keys($this->catalog->all())))->where('sku', '>', 0)->get();
        $ratings = $this->client->contentRatings($listings->pluck('sku')->map(fn (mixed $sku): int => (int) $sku)->all());
        foreach ($listings as $listing) {
            if (isset($ratings[(int) $listing->sku])) {
                $listing->update(['content_rating' => $ratings[(int) $listing->sku]]);
            }
        }

        return count($ratings);
    }

    private function postings(): int
    {
        $rows = $this->client->postings(now()->subDays(self::ORDER_DAYS), now()->addDay());
        foreach ($rows as $row) {
            OzonPosting::query()->updateOrCreate(['posting_number' => (string) $row['posting_number']], [
                'status' => (string) ($row['status'] ?? 'unknown'),
                'products' => collect((array) ($row['products'] ?? []))->map(fn (array $p): array => [
                    'offer_id' => (string) ($p['offer_id'] ?? ''), 'name' => (string) ($p['name'] ?? ''), 'quantity' => (int) ($p['quantity'] ?? 0),
                    'price' => (string) data_get($p, 'price.amount', ''), 'currency' => (string) data_get($p, 'price.currency', ''),
                ])->all(),
                'ordered_at' => $this->time($row['in_process_at'] ?? null),
                'ship_by' => $this->time($row['shipment_date'] ?? null),
            ]);
        }

        return count($rows);
    }

    /** Each order waiting for us is announced once; a failed message is tried again on the next pull. */
    private function notify(): int
    {
        $chat = config('services.telegram.orders_chat_id');
        if (! config('services.telegram.bot_token') || ! $chat) {
            return 0;
        }
        $sent = 0;
        foreach (OzonPosting::query()->whereNull('notified_at')->whereIn('status', OzonPosting::TO_SHIP)->orderBy('id')->limit(20)->get() as $posting) {
            $lines = collect($posting->products)->map(fn (array $p): string => '  • '.e($p['name']).' ['.e($p['offer_id']).'] × '.$p['quantity'].' шт., '.e(trim($p['price'].' '.$p['currency'])));
            $answer = $this->telegram->sendMessage($chat, implode("\n", array_filter([
                '🛒 <b>Новый заказ Ozon '.e($posting->posting_number).'</b>',
                $lines->implode("\n"),
                $posting->ship_by ? '📦 Отгрузить до '.$posting->ship_by->setTimezone('Europe/Minsk')->format('d.m.Y H:i') : null,
                'Внесите продажу в 1С, проведите и отметьте «Внесён в 1С» на странице Ozon.',
                url('/admin/ozon'),
            ])), ['parse_mode' => 'HTML']);
            if ($answer['ok'] ?? false) {
                $posting->update(['notified_at' => now()]);
                $sent++;
            }
        }

        return $sent;
    }

    private function time(mixed $value): ?Carbon
    {
        return filled($value) ? Carbon::parse((string) $value)->setTimezone(config('app.timezone')) : null;
    }
}
