<?php

namespace App\Filament\Resources\CompetitorPrices;

use App\Filament\Resources\CompetitorPrices\Pages\ListCompetitorPrices;
use App\Models\MarketPriceObservation;
use App\Models\MarketPriceSource;
use App\Services\Market\CompetitorPriceComparison;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class CompetitorPriceResource extends Resource
{
    protected static ?string $model = MarketPriceObservation::class;

    protected static ?string $slug = 'competitor-prices';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedScale;

    protected static ?string $navigationLabel = 'Цены конкурентов';

    protected static ?string $modelLabel = 'цена конкурента';

    protected static ?string $pluralModelLabel = 'Цены конкурентов';

    protected static ?int $navigationSort = 2;

    /** @var array<int, array<string, mixed>> */
    private static array $analysis = [];

    public static function getNavigationGroup(): ?string
    {
        return 'Аналитика';
    }

    public static function getEloquentQuery(): Builder
    {
        return app(CompetitorPriceComparison::class)->latestQuery()
            ->with(['product:id,name,slug,price,category_id,brand_id,requires_price_confirmation', 'product.category:id,slug', 'product.brand:id,name', 'source:id,name']);
    }

    public static function table(Table $table): Table
    {
        $money = fn (?float $value): string => $value === null ? '—' : number_format($value, 2, '.', ' ').' BYN';

        return $table
            ->columns([
                TextColumn::make('product.name')->label('Наш товар')->wrap()->searchable()
                    ->description(fn (MarketPriceObservation $record): ?string => $record->product?->brand?->name)
                    ->url(fn (MarketPriceObservation $record): string => url('/'.($record->product->category?->slug ?: 'catalog').'/'.$record->product->slug))
                    ->openUrlInNewTab(),
                TextColumn::make('source.name')->label('Конкурент')->badge()
                    ->description(fn (MarketPriceObservation $record): string => $record->is_confirmed ? 'сопоставление подтверждено' : 'по названию — проверьте'),
                TextColumn::make('external_name')->label('У конкурента')->wrap()->limit(90)
                    ->url(fn (MarketPriceObservation $record): string => $record->url)->openUrlInNewTab()
                    ->description(fn (MarketPriceObservation $record): string => $record->availabilityLabel()),
                TextColumn::make('our_price')->label('Наша цена')
                    ->state(fn (MarketPriceObservation $record): string => $money(self::analysis($record)['our_price'])),
                TextColumn::make('price_byn')->label('Их цена')->sortable()
                    ->formatStateUsing(fn ($state): string => $money((float) $state)),
                TextColumn::make('diff')->label('Разница')
                    ->state(fn (MarketPriceObservation $record): string => ($diff = self::analysis($record)['diff_percent']) === null ? '—' : ($diff > 0 ? '+' : '').number_format($diff, 1, ',', '').'%')
                    ->badge()
                    ->color(fn (MarketPriceObservation $record): string => match (self::analysis($record)['status']) {
                        'dearer' => 'danger', 'cheaper' => 'success', default => 'gray',
                    }),
                TextColumn::make('purchase')->label('Закупка / маржа сейчас')
                    ->state(fn (MarketPriceObservation $record): string => self::analysis($record)['purchase_price'] === null
                        ? 'нет входной цены'
                        : $money(self::analysis($record)['purchase_price']).' · '.number_format((float) self::analysis($record)['current_margin_percent'], 1, ',', '').'%'),
                TextColumn::make('suggested')->label('Предложение')
                    ->state(fn (MarketPriceObservation $record): string => self::analysis($record)['suggested_price'] === null
                        ? '—'
                        : $money(self::analysis($record)['suggested_price'])
                            .(self::analysis($record)['suggested_margin_percent'] !== null ? ' · маржа '.number_format((float) self::analysis($record)['suggested_margin_percent'], 1, ',', '').'%' : ''))
                    ->description(fn (MarketPriceObservation $record): string => self::analysis($record)['note'])
                    ->wrap(),
                TextColumn::make('observed_at')->label('Проверено')->since()->sortable(),
            ])
            ->filters([
                SelectFilter::make('market_price_source_id')->label('Конкурент')
                    ->options(fn (): array => MarketPriceSource::query()->where('kind', 'competitor')->pluck('name', 'id')->all()),
                SelectFilter::make('brand')->label('Бренд')
                    ->relationship('product.brand', 'name')->searchable()->preload(),
                TernaryFilter::make('is_confirmed')->label('Сопоставление')
                    ->trueLabel('Подтверждено')->falseLabel('Нужно проверить'),
            ])
            ->recordActions([
                Action::make('confirm')->label('Верно')->icon(Heroicon::OutlinedCheck)->color('success')
                    ->visible(fn (MarketPriceObservation $record): bool => ! $record->is_confirmed)
                    ->action(function (MarketPriceObservation $record): void {
                        $record->forceFill([
                            'is_confirmed' => true,
                            'is_comparable' => true,
                            'validation_flags' => ['confirmed_by_manager'],
                        ])->save();
                        Notification::make()->success()->title('Сопоставление подтверждено')->body('Следующие сборы этой страницы сразу будут подтверждёнными.')->send();
                    }),
                Action::make('reject')->label('Не тот товар')->icon(Heroicon::OutlinedXMark)->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('Эта страница конкурента больше не будет сопоставляться с нашей карточкой.')
                    ->action(function (MarketPriceObservation $record): void {
                        $record->forceFill([
                            'is_confirmed' => false,
                            'is_comparable' => false,
                            'validation_flags' => ['rejected_match'],
                        ])->save();
                        Notification::make()->success()->title('Сопоставление отклонено')->send();
                    }),
            ])
            ->defaultSort('observed_at', 'desc')
            ->emptyStateHeading('Сравнений пока нет')
            ->emptyStateDescription('Сбор цен hot.by и teplodvor.by идёт по расписанию каждый час небольшими порциями.');
    }

    /** @return array<string, mixed> */
    private static function analysis(MarketPriceObservation $record): array
    {
        return self::$analysis[$record->id] ??= app(CompetitorPriceComparison::class)->analyse($record);
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->isManager() ?? false;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return ['index' => ListCompetitorPrices::route('/')];
    }
}
