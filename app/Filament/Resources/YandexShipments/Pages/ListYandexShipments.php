<?php

namespace App\Filament\Resources\YandexShipments\Pages;

use App\Filament\Resources\YandexShipments\YandexShipmentResource;
use App\Services\Shipping\YandexDeliveryConnection;
use App\Services\Shipping\YandexDeliverySettings;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Livewire\Attributes\Locked;

class ListYandexShipments extends ListRecords
{
    protected static string $resource = YandexShipmentResource::class;

    #[Locked]
    public ?array $checkResult = null;

    private function canManageConnection(): bool
    {
        $user = auth()->user()?->fresh();

        return $user?->is_active && $user->isAdmin();
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Рассчитать доставку заказа'),
            ActionGroup::make([
                Action::make('connection')->label('Настройки подключения')->icon('heroicon-o-key')
                    ->authorize(fn (): bool => $this->canManageConnection())
                    ->modalDescription('Токен хранится зашифрованным. Поле можно оставить пустым, чтобы сохранить прежний. Точка ниже используется для проверки API; точку забора каждого заказа выбирайте в его расчёте.')
                    ->modalSubmitActionLabel('Сохранить')
                    ->fillForm(function (): array {
                        abort_unless($this->canManageConnection(), 403);

                        return ['token' => '', 'pickup_point' => app(YandexDeliverySettings::class)->summary()['pickup_point']];
                    })
                    ->schema([
                        Select::make('pickup_point')->label('Точка забора для проверки подключения')
                            ->options(collect(YandexDeliverySettings::PICKUP_POINTS)->mapWithKeys(fn ($p, $key) => [$key => $p['name'].' — '.$p['address'].' · '.$p['phone']])->all())->required(),
                        TextInput::make('token')->label('API-токен Яндекс Доставки')->password()->autocomplete('new-password')->maxLength(4096)
                            ->required(fn (): bool => ! app(YandexDeliverySettings::class)->summary()['configured']),
                    ])
                    ->action(function (array $data): void {
                        abort_unless($this->canManageConnection(), 403);
                        try {
                            app(YandexDeliverySettings::class)->save($data['token'] ?? null, $data['pickup_point']);
                            $this->checkResult = null;
                            Notification::make()->success()->title('Настройки сохранены')->send();
                        } catch (\RuntimeException $error) {
                            Notification::make()->danger()->title($error->getMessage())->send();
                        }
                    }),
                Action::make('checkConnection')->label('Проверить API')->icon('heroicon-o-signal')
                    ->authorize(fn (): bool => $this->canManageConnection())
                    ->action(fn () => $this->checkConnection()),
            ])->label('Подключение')->icon('heroicon-o-cog-6-tooth')->button()->color('gray')->visible(fn (): bool => $this->canManageConnection()),
        ];
    }

    public function checkConnection(): void
    {
        abort_unless($this->canManageConnection(), 403);
        $this->checkResult = null;
        try {
            $this->checkResult = app(YandexDeliveryConnection::class)->check();
            $point = app(YandexDeliverySettings::class)->summary();
            $message = $point['name'].' — '.$point['address'].'. '.($this->checkResult['tariffs'] ? 'Тарифы: '.implode(', ', $this->checkResult['tariffs']).'.' : 'Яндекс ответил, но доступные тарифы для точки не перечислил.');
            Notification::make()->success()->title('Проверка API завершена')->body($message.' Заявка не создавалась, курьер не вызван.')->persistent()->send();
        } catch (\RuntimeException $error) {
            Notification::make()->danger()->title($error->getMessage())->send();
        }
    }
}
