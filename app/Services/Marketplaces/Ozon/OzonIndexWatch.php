<?php

namespace App\Services\Marketplaces\Ozon;

use App\Models\OzonIndexChange;
use App\Models\OzonListing;
use App\Services\TelegramApi;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Keeps the history of the price index and tells the orders chat, once a day at most, what became worse. */
class OzonIndexWatch
{
    private const TIMEZONE = 'Europe/Minsk';

    private const HOUR = 10;

    private const LINES = 15;

    public function __construct(private readonly TelegramApi $telegram) {}

    /** @param  Collection<int, OzonListing>  $listings */
    public function record(Collection $listings): void
    {
        $last = $this->latest(OzonIndexChange::query()->whereIn('offer_id', $listings->pluck('offer_id')));
        foreach ($listings as $listing) {
            if (! $listing->price_index) {
                continue;
            }
            $now = ['color' => $listing->price_index['color'], 'price' => $this->money($listing->price), 'rival_price' => $this->money(OzonPriceIndex::rival($listing))];
            if ($last->get($listing->offer_id)?->only(array_keys($now)) !== $now) {
                OzonIndexChange::query()->create(['offer_id' => $listing->offer_id] + $now);
            }
        }
    }

    /** @return int goods in the message */
    public function digest(): int
    {
        $chat = config('services.telegram.orders_chat_id');
        $today = now(self::TIMEZONE)->startOfDay();
        if (! $chat || ! config('services.telegram.bot_token') || now(self::TIMEZONE)->hour < self::HOUR
            || OzonIndexChange::query()->where('notified_at', '>=', $today->setTimezone(config('app.timezone')))->exists()) {
            return 0;
        }
        $new = OzonIndexChange::query()->whereNull('notified_at')->orderBy('id')->get();
        if ($new->isEmpty()) {
            return 0;
        }
        $before = $this->latest(OzonIndexChange::query()->whereNotNull('notified_at')->whereIn('offer_id', $new->pluck('offer_id')->unique()));
        $names = OzonListing::query()->whereIn('offer_id', $new->pluck('offer_id')->unique())->pluck('name', 'offer_id');
        $lines = $new->keyBy('offer_id')->map(function (OzonIndexChange $now) use ($before, $names): ?string {
            $old = $before->get($now->offer_id);
            $red = $now->color === 'red' && $old && $old->color !== 'red';
            $cheaper = $now->rival_price !== null && $old?->rival_price !== null && (float) $now->rival_price <= $old->rival_price * 0.99
                && (float) $now->rival_price < (float) $now->price;
            if (! $red && ! $cheaper) {
                return null;
            }

            return '• '.e(($names[$now->offer_id] ?? null) ?: $now->offer_id).': '.implode(', ', array_filter([
                $red ? 'стал невыгодным' : null,
                $cheaper ? 'конкурент снизил цену '.$old->rival_price.' → '.$now->rival_price : null,
                'у нас '.$now->price.' BYN',
            ]));
        })->filter()->values();

        if ($lines->isNotEmpty()) {
            $answer = $this->telegram->sendMessage($chat, implode("\n", array_filter([
                '📉 <b>Ozon: цены хуже, чем у конкурентов</b>',
                $lines->take(self::LINES)->implode("\n"),
                $lines->count() > self::LINES ? 'И ещё '.($lines->count() - self::LINES).'.' : null,
                'Что можно сделать — на странице Ozon, фильтр «Невыгодные».',
                url('/admin/ozon'),
            ])), ['parse_mode' => 'HTML']);
            if (! ($answer['ok'] ?? false)) {
                return 0;
            }
        }
        OzonIndexChange::query()->whereIn('id', $new->modelKeys())->update(['notified_at' => now()]);

        return $lines->count();
    }

    /** @return Collection<string, OzonIndexChange> the last change of every good */
    private function latest(Builder $query): Collection
    {
        return OzonIndexChange::query()->whereIn('id', $query->selectRaw('max(id)')->groupBy('offer_id'))->get()->keyBy('offer_id');
    }

    private function money(mixed $value): ?string
    {
        return $value === null ? null : number_format((float) $value, 2, '.', '');
    }
}
