<?php

namespace App\Filament\Resources\InstallerApplications\Pages;

use App\Filament\Resources\InstallerApplications\Actions\AcceptInstallerApplication;
use App\Filament\Resources\InstallerApplications\InstallerApplicationResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewInstallerApplication extends ViewRecord
{
    protected static string $resource = InstallerApplicationResource::class;

    protected function getHeaderActions(): array
    {
        return [AcceptInstallerApplication::make(), AcceptInstallerApplication::openProfile(), EditAction::make()];
    }
}
