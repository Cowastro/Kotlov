<?php

namespace App\Filament\Resources\InstallerPlacements\Schemas;

use App\Models\Category;
use App\Models\City;
use App\Models\InstallerProfile;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class InstallerPlacementForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Где показывать')
                ->description('Блок «Монтаж под ключ» появляется на карточках товаров этой категории и всех её подкатегорий, когда у посетителя этот город: выбран вручную, поддомен города или определён по IP.')
                ->columns(2)
                ->schema([
                    Select::make('installer_profile_id')
                        ->label('Исполнитель')
                        ->options(fn () => InstallerProfile::query()->where('is_published', true)->where('status', 'active')
                            ->orderBy('company_name')->get()
                            ->mapWithKeys(fn (InstallerProfile $profile) => [$profile->id => ($profile->company_name ?: $profile->contact_name).' — '.$profile->city]))
                        ->searchable()
                        ->required(),
                    Select::make('city_id')
                        ->label('Город')
                        ->options(fn () => City::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id'))
                        ->searchable()
                        ->required(),
                    Select::make('category_id')
                        ->label('Категория (с подкатегориями)')
                        ->options(fn () => Category::query()->where('is_active', true)->orderBy('name')->get()
                            ->mapWithKeys(fn (Category $category) => [$category->id => $category->name.' — /'.$category->slug]))
                        ->searchable()
                        ->required(),
                    TextInput::make('sort')->label('Порядок в списке')->numeric()->default(0),
                    Toggle::make('is_active')->label('Показывать')->default(true),
                    Toggle::make('is_advertisement')->label('Платное место — пометка «Реклама»')->default(false),
                ]),
            Section::make('Период показа')
                ->description('Пусто — без ограничения.')
                ->columns(2)
                ->schema([
                    DateTimePicker::make('starts_at')->label('С'),
                    DateTimePicker::make('ends_at')->label('По')->after('starts_at'),
                ]),
            Section::make('Заметка для менеджеров')
                ->schema([
                    TextInput::make('note')->label('Заметка')->maxLength(255)
                        ->helperText('Например: исполнитель не заявлял подключение газа и первый пуск.'),
                ]),
        ]);
    }
}
