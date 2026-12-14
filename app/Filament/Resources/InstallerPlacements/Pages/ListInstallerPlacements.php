<?php

namespace App\Filament\Resources\InstallerPlacements\Pages;

use App\Filament\Resources\InstallerPlacements\InstallerPlacementResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListInstallerPlacements extends ListRecords
{
    protected static string $resource = InstallerPlacementResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
