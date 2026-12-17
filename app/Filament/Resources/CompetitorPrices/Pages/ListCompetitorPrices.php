<?php

namespace App\Filament\Resources\CompetitorPrices\Pages;

use App\Filament\Resources\CompetitorPrices\CompetitorPriceResource;
use App\Services\Market\CompetitorPriceComparison;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Builder;

class ListCompetitorPrices extends ListRecords
{
    protected static string $resource = CompetitorPriceResource::class;

    public function getMaxContentWidth(): Width|string|null
    {
        return Width::Full;
    }

    public function getTitle(): string
    {
        return 'Цены конкурентов';
    }

    public function getSubheading(): ?string
    {
        return 'hot.by и teplodvor.by собираются автоматически каждый день. Цены на сайте не меняются сами — решение за вами. '
            .'Сопоставления «по названию» проверьте кнопкой «Верно» / «Не тот товар».';
    }

    public function getTabs(): array
    {
        $comparison = app(CompetitorPriceComparison::class);
        $digest = $comparison->digest();
        $tab = fn (string $label, string $status, int $count): Tab => Tab::make($label)
            ->badge($count)
            ->modifyQueryUsing(fn (Builder $query): Builder => $comparison->whereStatus($query, $status));

        return [
            'dearer' => $tab('Мы дороже', 'dearer', $digest['dearer'])->badgeColor('danger'),
            'cheaper' => $tab('Можно поднять', 'cheaper', $digest['cheaper'])->badgeColor('success'),
            'same' => $tab('Цена как у них', 'same', $digest['same']),
            'all' => Tab::make('Все')->badge($digest['total']),
        ];
    }
}
