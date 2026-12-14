<?php

namespace App\Filament\Resources\InstallerPlacements\Tables;

use App\Models\InstallerPlacement;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class InstallerPlacementsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['installerProfile', 'city', 'category'])->withCount([
                'events as impressions_count' => fn (Builder $q) => $q->where('event', InstallerPlacement::EVENT_IMPRESSION),
                'events as profile_clicks_count' => fn (Builder $q) => $q->where('event', InstallerPlacement::EVENT_PROFILE),
                'events as requests_count' => fn (Builder $q) => $q->where('event', InstallerPlacement::EVENT_REQUEST),
            ]))
            ->columns([
                TextColumn::make('installerProfile.company_name')->label('Исполнитель')
                    ->description(fn (InstallerPlacement $record) => $record->note),
                TextColumn::make('city.name')->label('Город'),
                TextColumn::make('category.name')->label('Категория')
                    ->description(fn (InstallerPlacement $record) => '/'.$record->category?->slug.' и подкатегории'),
                IconColumn::make('is_active')->label('Показ')->boolean(),
                IconColumn::make('is_advertisement')->label('Реклама')->boolean(),
                TextColumn::make('starts_at')->label('С')->dateTime('d.m.Y')->placeholder('—'),
                TextColumn::make('ends_at')->label('По')->dateTime('d.m.Y')->placeholder('—'),
                TextColumn::make('impressions_count')->label('Показы блока')->numeric(),
                TextColumn::make('profile_clicks_count')->label('Переходы в профиль')->numeric(),
                TextColumn::make('requests_count')->label('Заявки на звонок')->numeric(),
            ])
            ->filters([
                SelectFilter::make('city_id')->label('Город')->relationship('city', 'name'),
            ])
            ->recordActions([EditAction::make()])
            ->defaultSort('sort');
    }
}
