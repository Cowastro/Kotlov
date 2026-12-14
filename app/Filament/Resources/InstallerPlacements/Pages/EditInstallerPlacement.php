<?php

namespace App\Filament\Resources\InstallerPlacements\Pages;

use App\Filament\Resources\InstallerPlacements\InstallerPlacementResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditInstallerPlacement extends EditRecord
{
    protected static string $resource = InstallerPlacementResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }
}
