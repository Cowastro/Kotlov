<?php

namespace App\Services\Marketplaces\Ozon;

use App\Models\OneCAgentTask;
use App\Models\OneCItem;
use App\Models\Product;
use App\Services\Integrations\OneCBridge\ODataReadTaskHandler;
use App\Services\Integrations\OneCBridge\OneCAgentTasks;
use App\Services\Integrations\OneCBridge\OneCReferences;
use DomainException;
use Illuminate\Support\Collection;

/** Barcodes 1C already has for our Ozon goods. None is ever made up, and 1C is only read. */
class OzonBarcodes
{
    private const REGISTER = 'InformationRegister_ШтрихкодыНоменклатуры';

    private const CHUNK = 12;

    private const TOP = 501;

    private const FRESH_HOURS = 24;

    /** Ozon takes these beginnings for its own codes. */
    private const RESERVED = '/^(BP|BX|CB|CL|OZN|II|PL|SC|SR|US)/';

    public function __construct(private readonly OzonCatalog $catalog, private readonly OneCAgentTasks $tasks) {}

    public function enqueue(): OneCAgentTask
    {
        $keys = $this->items()->flatten()->pluck('ref_key')->map(fn (mixed $key): string => strtolower((string) $key))->unique()->sort()->values();
        if ($keys->isEmpty()) {
            throw new DomainException('Товары Ozon не привязаны к 1С.');
        }
        $queries = [];
        foreach ($keys->chunk(self::CHUNK)->values() as $index => $chunk) {
            $queries['codes_'.$index] = ODataReadTaskHandler::path(self::REGISTER, [
                '$filter' => $chunk->map(fn (string $key): string => "Номенклатура_Key eq guid'".$key."'")->implode(' or '), '$top' => (string) self::TOP]);
        }

        return $this->tasks->enqueue(ODataReadTaskHandler::TYPE, null, 'Штрихкоды 1С для Ozon', null, ['queries' => $queries, 'ozon_barcodes' => true, 'item_keys' => $keys->all()]);
    }

    /**
     * @return array<string, array{codes: list<string>, reason: string}> by offer_id; reason: ok, none, no_1c_item, link_conflict, not_read, package, format or duplicate
     */
    public function plan(): array
    {
        [$rows, $read] = $this->read();
        $plan = [];
        foreach ($this->items() as $offerId => $items) {
            $plan[$offerId] = $this->choose($items, $rows, $read);
        }
        // One code on two cards: nobody knows which of them it belongs to.
        $owners = array_count_values(array_merge(...array_values(array_map(fn (array $row): array => $row['codes'], $plan)) ?: [[]]));
        foreach ($plan as $offerId => $row) {
            if (array_filter($row['codes'], fn (string $code): bool => $owners[$code] > 1) !== []) {
                $plan[$offerId] = ['codes' => [], 'reason' => 'duplicate'];
            }
        }

        return $plan;
    }

    /** Ozon accepts EAN-8, UPC-12, EAN-13 and GTIN-14 with a right check digit, or Code 39 with a letter. */
    public static function valid(string $code): bool
    {
        if (preg_match('/^\d+$/D', $code)) {
            if (! in_array(strlen($code), [8, 12, 13, 14], true)) {
                return false;
            }
            $sum = 0;
            foreach (str_split(strrev(substr($code, 0, -1))) as $i => $digit) {
                $sum += (int) $digit * ($i % 2 === 0 ? 3 : 1);
            }

            return (10 - $sum % 10) % 10 === (int) substr($code, -1);
        }

        return (bool) preg_match('#^[A-Z0-9.$/+%-]{3,30}$#D', $code) && ! preg_match(self::RESERVED, $code);
    }

    /**
     * @param  Collection<int, OneCItem>  $items
     * @param  array<string, list<array<string, mixed>>>  $rows
     * @param  list<string>  $read
     * @return array{codes: list<string>, reason: string}
     */
    private function choose(Collection $items, array $rows, array $read): array
    {
        if ($items->isEmpty()) {
            return ['codes' => [], 'reason' => 'no_1c_item'];
        }
        if ($items->contains(fn (OneCItem $item): bool => (bool) $item->link_conflict)) {
            return ['codes' => [], 'reason' => 'link_conflict'];
        }
        $keys = $items->map(fn (OneCItem $item): string => strtolower((string) $item->ref_key))->all();
        if (array_diff($keys, $read) !== []) {
            return ['codes' => [], 'reason' => 'not_read'];
        }
        $found = array_merge(...array_map(fn (string $key): array => $rows[$key] ?? [], $keys));
        if ($found === []) {
            return ['codes' => [], 'reason' => 'none'];
        }
        // The code of a box of ten must not stand on one piece.
        $pieces = array_filter($found, fn (array $row): bool => strtolower((string) ($row['Характеристика_Key'] ?? '')) === OneCReferences::ZERO
            && strtolower((string) ($row['Упаковка_Key'] ?? $row['ЕдиницаИзмерения_Key'] ?? '')) === OneCReferences::ZERO);
        if ($pieces === []) {
            return ['codes' => [], 'reason' => 'package'];
        }
        $codes = array_values(array_unique(array_filter(array_map(fn (array $row): string => trim((string) ($row['Штрихкод'] ?? '')), $pieces), self::valid(...))));

        return ['codes' => $codes, 'reason' => $codes === [] ? 'format' : 'ok'];
    }

    /** @return array{array<string, list<array<string, mixed>>>, list<string>} rows by the 1C item, and the items that were asked for */
    private function read(): array
    {
        $task = OneCAgentTask::query()->where('type', ODataReadTaskHandler::TYPE)->where('payload->ozon_barcodes', true)->where('status', OneCAgentTask::DONE)->latest('id')->first();
        if (! $task?->finished_at || $task->finished_at->lt(now()->subHours(self::FRESH_HOURS))) {
            throw new DomainException('Штрихкоды из 1С ещё не прочитаны.');
        }
        $rows = [];
        foreach (array_keys((array) data_get($task->payload, 'queries')) as $name) {
            $part = ODataReadTaskHandler::part($task, $name);
            $value = $part['json']['value'] ?? null;
            if ($part['code'] !== 200 || ! is_array($value) || count($value) >= self::TOP || isset($part['json']['odata.nextLink']) || isset($part['json']['@odata.nextLink'])) {
                throw new DomainException('1С не отдала штрихкоды полностью.');
            }
            foreach ($value as $row) {
                $rows[strtolower((string) ($row['Номенклатура_Key'] ?? ''))][] = $row;
            }
        }

        return [$rows, array_values((array) data_get($task->payload, 'item_keys', []))];
    }

    /** @return Collection<string, Collection<int, OneCItem>> by offer_id */
    private function items(): Collection
    {
        $catalog = $this->catalog->all();
        $products = Product::query()->whereIn('slug', array_column($catalog, 'slug'))->pluck('id', 'slug');
        $items = OneCItem::query()->whereIn('product_id', $products->values())->where('is_folder', false)->where('deletion_mark', false)->get()->groupBy('product_id');

        return collect($catalog)->map(fn (array $entry): Collection => $items->get($products[$entry['slug']] ?? 0, collect()));
    }
}
