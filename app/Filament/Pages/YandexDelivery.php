<?php

namespace App\Filament\Pages;

use App\Filament\Resources\YandexShipments\YandexShipmentResource;
use Filament\Pages\Page;

/** Compatibility URL: all Yandex operations live in the shipments resource. */
class YandexDelivery extends Page
{
    protected static ?string $slug = 'yandex-delivery';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.pages.yandex-delivery';

    public static function canAccess(): bool
    {
        return YandexShipmentResource::canViewAny();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->redirect(YandexShipmentResource::getUrl(), navigate: true);
    }
}
