<?php

namespace App\Filament\Pages;

use App\Models\OneCItem;
use App\Models\OzonListing;
use App\Models\OzonPosting;
use App\Models\Product;
use App\Services\Integrations\OneCBridge\OneCStock;
use App\Services\Marketplaces\Ozon\OzonCatalog;
use App\Services\Marketplaces\Ozon\OzonClient;
use App\Services\Marketplaces\Ozon\OzonPull;
use App\Services\Marketplaces\Ozon\OzonStock;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

/** Our goods and orders on Ozon next to the site price and the 1C stock. */
class OzonLink extends Page
{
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

    protected function getViewData(): array
    {
        $listings = OzonListing::query()->get()->keyBy('offer_id');
        $stock = app(OzonStock::class);
        $rows = [];
        foreach (app(OzonCatalog::class)->all() as $offerId => $entry) {
            $listing = $listings->get((string) $offerId);
            $product = Product::query()->where('slug', (string) $entry['slug'])->first();
            $items = $product ? OneCItem::query()->where('product_id', $product->id)->where('is_folder', false)->where('deletion_mark', false)->get() : collect();
            $rows[] = [
                'offer_id' => (string) $offerId,
                'listing' => $listing,
                'product' => $product,
                'free' => $items->isEmpty() ? null : $items->sum(fn (OneCItem $item): float => OneCStock::free($item)),
                'to_send' => $stock->available((array) $entry, (int) $listing?->reserved),
                'limit' => (int) $entry['stock_limit'],
            ];
        }

        return [
            'configured' => app(OzonClient::class)->isConfigured(),
            'state' => OzonPull::state(),
            'stockOn' => (bool) config('services.ozon.stock_sync_enabled') && (int) config('services.ozon.warehouse_id') > 0,
            'rows' => $rows,
            'postings' => OzonPosting::query()->orderByDesc('ordered_at')->orderByDesc('id')->limit(100)->get(),
        ];
    }
}
