<?php

use App\Providers\AppServiceProvider;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\Filament\SupplierPanelProvider;
use App\Providers\OfficeAssistantServiceProvider;

return [
    AppServiceProvider::class,
    OfficeAssistantServiceProvider::class,
    AdminPanelProvider::class,
    SupplierPanelProvider::class,
];
