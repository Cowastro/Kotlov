<?php

namespace App\Filament\Resources\InstallerPlacements;

use App\Filament\Resources\InstallerPlacements\Pages\CreateInstallerPlacement;
use App\Filament\Resources\InstallerPlacements\Pages\EditInstallerPlacement;
use App\Filament\Resources\InstallerPlacements\Pages\ListInstallerPlacements;
use App\Filament\Resources\InstallerPlacements\Schemas\InstallerPlacementForm;
use App\Filament\Resources\InstallerPlacements\Tables\InstallerPlacementsTable;
use App\Models\InstallerPlacement;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

/** Which installers the product cards offer: city, category (with subcategories), installer, period, «Реклама». */
class InstallerPlacementResource extends Resource
{
    protected static ?string $model = InstallerPlacement::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWrenchScrewdriver;

    protected static ?string $navigationLabel = 'Монтажники на карточках';

    protected static ?string $modelLabel = 'монтажник на карточках';

    protected static ?string $pluralModelLabel = 'Монтажники на карточках';

    protected static ?int $navigationSort = 4;

    public static function getNavigationGroup(): ?string
    {
        return 'Партнёры';
    }

    public static function form(Schema $schema): Schema
    {
        return InstallerPlacementForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return InstallerPlacementsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListInstallerPlacements::route('/'),
            'create' => CreateInstallerPlacement::route('/create'),
            'edit' => EditInstallerPlacement::route('/{record}/edit'),
        ];
    }
}
