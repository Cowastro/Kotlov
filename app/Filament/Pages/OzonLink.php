<?php

namespace App\Filament\Pages;

use App\Models\OneCItem;
use App\Models\OzonIndexChange;
use App\Models\OzonListing;
use App\Models\OzonPosting;
use App\Models\Product;
use App\Services\Integrations\OneCBridge\OneCStock;
use App\Services\Marketplaces\Ozon\OzonCatalog;
use App\Services\Marketplaces\Ozon\OzonClient;
use App\Services\Marketplaces\Ozon\OzonMargin;
use App\Services\Marketplaces\Ozon\OzonPriceIndex;
use App\Services\Marketplaces\Ozon\OzonPull;
use App\Services\Marketplaces\Ozon\OzonStock;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Our goods and orders on Ozon next to the site price and the 1C stock. */
class OzonLink extends Page
{
    /** A bigger change of the price, in percent, has to be confirmed: 9 instead of 90 would go to buyers. */
    private const BIG_CHANGE = 30;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingBag;

    protected static ?string $navigationLabel = 'Ozon';

    protected static ?string $title = 'Ozon';

    protected static ?string $slug = 'ozon';

    protected static ?int $navigationSort = 9;

    protected string $view = 'filament.pages.ozon-link';

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->isManager();
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Интеграции';
    }

    public static function getNavigationBadge(): ?string
    {
        $count = OzonPosting::query()->whereIn('status', OzonPosting::TO_SHIP)->count();

        return $count > 0 ? (string) $count : null;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('pull')->label('Обновить из Ozon')->icon('heroicon-o-arrow-path')
                ->visible(fn (): bool => app(OzonClient::class)->isConfigured())
                ->action(function (OzonPull $pull): void {
                    $errors = $pull->run()['errors'];
                    $errors === []
                        ? Notification::make()->title('Данные обновлены')->success()->send()
                        : Notification::make()->title('Ozon ответил с ошибкой')->body(implode("\n", $errors))->danger()->send();
                }),
        ];
    }

    /** Until this mark the pieces of the order are kept back from sale. */
    public function onecEnteredAction(): Action
    {
        return Action::make('onecEntered')
            ->label('Внесён в 1С')
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => 'Заказ '.($this->posting($arguments)?->posting_number ?? '').' внесён в 1С?')
            ->modalDescription('Отмечайте, когда продажа внесена в 1С и проведена. До этого товар заказа не выставляется на Ozon повторно.')
            ->modalSubmitActionLabel('Да, внесён и проведён')
            ->action(fn (array $arguments) => $this->posting($arguments)?->update(['onec_entered_at' => now(), 'onec_entered_by' => auth()->id()]));
    }

    public function onecNotEnteredAction(): Action
    {
        return Action::make('onecNotEntered')
            ->label('Снять отметку')
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => 'Снять отметку с заказа '.($this->posting($arguments)?->posting_number ?? '').'?')
            ->modalDescription('Товар заказа снова будет вычитаться из остатка для Ozon.')
            ->modalSubmitActionLabel('Снять отметку')
            ->action(fn (array $arguments) => $this->posting($arguments)?->update(['onec_entered_at' => null, 'onec_entered_by' => null]));
    }

    /** @param  array<string, mixed>  $arguments  come from the browser */
    private function posting(array $arguments): ?OzonPosting
    {
        return OzonPosting::query()->find((int) ($arguments['posting'] ?? 0));
    }

    public function changePriceAction(): Action
    {
        return Action::make('changePrice')
            ->label('Изменить цену')
            ->modalHeading('Цена на Ozon')
            ->modalDescription(fn (array $arguments): string => ($this->listing($arguments)?->name ?? '').'. Цена на kotlov.by не изменится.')
            ->modalSubmitActionLabel('Отправить в Ozon')
            ->modalWidth('md')
            ->fillForm(fn (array $arguments): array => ['price' => $this->listing($arguments)?->price])
            ->schema(fn (array $arguments): array => [
                TextInput::make('price')->label('Новая цена')->suffix($this->listing($arguments)?->currency)
                    ->numeric()->step(0.01)->minValue(0.01)->maxValue(100000)->required()->live(onBlur: true)
                    ->helperText(fn (Get $get): ?string => $this->marginLine($this->listing($arguments), $get('price'))),
                Checkbox::make('confirmed')
                    ->label(fn (Get $get): string => 'Да, поменять '.$this->listing($arguments)?->price.' на '.number_format((float) $get('price'), 2, '.', ''))
                    ->helperText('Новая цена отличается больше чем на '.self::BIG_CHANGE.'%.')
                    ->visible(fn (Get $get): bool => $this->isBigChange($this->listing($arguments), $get('price')))
                    ->accepted()->validationMessages(['accepted' => 'Проверьте цену и поставьте отметку.']),
            ])
            ->action(function (array $data, array $arguments, OzonClient $client): void {
                $listing = $this->listing($arguments);
                if (! $listing) {
                    Notification::make()->title('Товар не найден')->danger()->send();

                    return;
                }
                $old = $listing->price;
                try {
                    $client->updatePrice($listing->offer_id, (float) $data['price'], (string) $listing->currency);
                } catch (Throwable $e) {
                    report($e);
                    Notification::make()->title('Цена не изменена')->body($e->getMessage())->danger()->persistent()->send();

                    return;
                }
                $listing->update(['price' => $data['price']]);
                Log::info('Ozon price changed', ['offer_id' => $listing->offer_id, 'old' => $old, 'new' => $listing->price, 'user_id' => auth()->id()]);
                Notification::make()->title('Ozon принял цену '.$listing->price.' '.$listing->currency)->body('Покупатели увидят её через несколько минут.')->success()->send();
            });
    }

    /** @param  array<string, mixed>  $arguments  come from the browser */
    private function listing(array $arguments): ?OzonListing
    {
        $offerId = (string) ($arguments['offer'] ?? '');

        return array_key_exists($offerId, app(OzonCatalog::class)->all())
            ? OzonListing::query()->where('offer_id', $offerId)->whereNotNull('price')->whereNotNull('currency')->first() : null;
    }

    /** What a new price leaves, before it is sent. */
    private function marginLine(?OzonListing $listing, mixed $price): ?string
    {
        $slug = app(OzonCatalog::class)->all()[$listing?->offer_id]['slug'] ?? null;
        $margin = app(OzonMargin::class);
        $cost = $margin->cost($this->items(Product::query()->where('slug', (string) $slug)->value('id')));
        $quote = $cost && is_numeric($price) ? $margin->quote($listing?->fees, (float) $price, $cost['cost']) : null;

        return $quote ? 'Останется с одной штуки: '.collect($quote['regions'])
            ->map(fn (array $region, string $name): string => $name.' '.number_format($region['profit'], 2, '.', ''))->implode(', ').' BYN. Минимум для прибыли '.OzonMargin::MIN_MARKUP.' % от закупки: '.$margin->floor($listing?->fees, $cost['cost']).' BYN.' : null;
    }

    /** @return Collection<int, OneCItem> */
    private function items(?int $productId): Collection
    {
        return $productId ? OneCItem::query()->where('product_id', $productId)->where('is_folder', false)->where('deletion_mark', false)->get() : collect();
    }

    private function isBigChange(?OzonListing $listing, mixed $price): bool
    {
        $old = (float) $listing?->price;

        return $old > 0 && is_numeric($price) && abs((float) $price - $old) / $old * 100 > self::BIG_CHANGE;
    }

    protected function getViewData(): array
    {
        $listings = OzonListing::query()->get()->keyBy('offer_id');
        $stock = app(OzonStock::class);
        $margin = app(OzonMargin::class);
        $index = app(OzonPriceIndex::class);
        $history = OzonIndexChange::query()->where('created_at', '>=', now()->subDays(90))->orderByDesc('id')->get()->groupBy('offer_id');
        $rows = [];
        $catalog = app(OzonCatalog::class)->all();
        $products = Product::query()->whereIn('slug', array_map(fn (array $entry): string => (string) $entry['slug'], array_values($catalog)))->get()->keyBy('slug');
        foreach ($catalog as $offerId => $entry) {
            $listing = $listings->get((string) $offerId);
            $product = $products->get((string) $entry['slug']);
            $items = $this->items($product?->id);
            $cost = $margin->cost($items);
            $quote = $margin->quote($listing?->fees, (float) $listing?->price, $cost['cost'] ?? null);
            $toSend = $stock->available((string) $offerId, (array) $entry, (int) $listing?->reserved);
            $rows[] = [
                'offer_id' => (string) $offerId,
                'listing' => $listing,
                'product' => $product,
                'free' => $items->isEmpty() ? null : $items->sum(fn (OneCItem $item): float => OneCStock::free($item)),
                'to_send' => $toSend,
                'limit' => (int) $entry['stock_limit'],
                'cost' => $cost,
                'margin' => $quote,
                'floor' => $margin->floor($listing?->fees, $cost['cost'] ?? null),
                'color' => $listing?->price_index['color'] ?? null,
                'advice' => $index->advice($listing, $cost['cost'] ?? null, (bool) ($entry['keep_price'] ?? false)),
                'history' => $history->get((string) $offerId, collect())->take(6),
                'no_barcode' => $listing?->barcodes === [],
                'losses' => array_keys(array_filter($quote['regions'] ?? [], fn (array $region): bool => $region['profit'] !== null && $region['profit'] < 0)),
                'attention' => ! $product || ! $listing || ! $cost || $listing->problems || ! in_array($toSend['reason'], ['ok', 'limited'], true),
            ];
        }

        return [
            'configured' => app(OzonClient::class)->isConfigured(),
            'state' => OzonPull::state(),
            'stockOn' => (bool) config('services.ozon.stock_sync_enabled') && (int) config('services.ozon.warehouse_id') > 0,
            'rows' => $rows,
            'filters' => [
                'all' => ['Все', count($rows)],
                'attention' => ['Нужно внимание', count(array_filter(array_column($rows, 'attention')))],
                'red' => ['Невыгодные', count(array_filter($rows, fn (array $row): bool => $row['color'] === 'red'))],
                'lower' => ['Можно снизить', count(array_filter($rows, fn (array $row): bool => ($row['advice']['action'] ?? null) === 'lower'))],
                'nobarcode' => ['Без штрихкода', count(array_filter(array_column($rows, 'no_barcode')))],
                'loss' => ['Есть убыток', count(array_filter(array_column($rows, 'losses')))],
                'empty' => ['Нет остатка', count(array_filter($rows, fn (array $row): bool => ! $row['listing']?->present))],
            ],
            'indexLabels' => OzonPriceIndex::LABELS,
            'indexSources' => OzonPriceIndex::SOURCES,
            'tariffsFrom' => $margin->tariffsFrom(),
            'postings' => OzonPosting::query()->orderByDesc('ordered_at')->orderByDesc('id')->limit(100)->get(),
        ];
    }
}
