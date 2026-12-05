<?php

namespace App\Filament\Resources\Coupons\Pages;

use App\Filament\Resources\Coupons\CouponResource;
use App\Services\CartCouponService;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListCoupons extends ListRecords
{
    protected static string $resource = CouponResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('toggleAfterHoursOnline')
                ->label(fn (): string => app(\App\Services\AfterHoursOnline::class)->enabled() ? 'Минск: онлайн вне графика включён' : 'Минск: онлайн вне графика выключен')
                ->icon('heroicon-o-moon')
                ->color('success')
                ->requiresConfirmation()
                ->modalHeading('Онлайн-заказы в нерабочее время · Минск')
                ->modalDescription('Вне графика «'.config('shop.after_hours_online.schedule_label').'» телефоны Минска скрываются, а ONLINE3 даёт 3% за самостоятельное оформление. Борисов, Лида и другие регионы не изменяются. В рабочее время телефоны возвращаются автоматически.')
                ->action(function (): void {
                    $enabled = ! app(\App\Services\AfterHoursOnline::class)->enabled();
                    \App\Models\Setting::set(\App\Services\AfterHoursOnline::SETTING, $enabled ? '1' : '0');
                    Notification::make()->success()->title($enabled ? 'Режим Минска включён' : 'Режим Минска выключен')->send();
                }),
            // Dumping mode: the −3% online discount for everyone, on or off in one click.
            Action::make('toggleDumping')
                ->label(fn (): string => CartCouponService::onlineDiscountAlwaysPublic() ? 'Демпинг −3% включён' : 'Демпинг выключен')
                ->icon(fn (): string => CartCouponService::onlineDiscountAlwaysPublic() ? 'heroicon-o-bolt' : 'heroicon-o-pause-circle')
                ->color(fn (): string => CartCouponService::onlineDiscountAlwaysPublic() ? 'danger' : 'gray')
                ->requiresConfirmation()
                ->modalHeading(fn (): string => CartCouponService::onlineDiscountAlwaysPublic() ? 'Выключить демпинг?' : 'Включить демпинг −3%?')
                ->modalDescription(fn (): string => CartCouponService::onlineDiscountAlwaysPublic()
                    ? 'Постоянная реклама и автоматическая скидка −3% отключатся. Отдельный режим Минска вне графика продолжит работать, если он включён. Ручной ONLINE3 проверяется по действующим условиям.'
                    : 'На сайте постоянно появятся баннер и онлайн-цены −3%, скидка сама применится в корзине. Тепловые насосы, рассрочка и товары по акции не участвуют, как раньше. Режим Минска вне графика управляется отдельно.')
                ->action(function (): void {
                    $enabled = ! CartCouponService::onlineDiscountAlwaysPublic();
                    CartCouponService::setOnlineDiscount($enabled);
                    Notification::make()->success()->title($enabled ? 'Демпинг −3% включён' : 'Демпинг выключен')->send();
                }),
            CreateAction::make(),
        ];
    }
}
