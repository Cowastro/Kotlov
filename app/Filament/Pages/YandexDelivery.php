<?php

namespace App\Filament\Pages;

use App\Services\Shipping\YandexDeliveryConnection;
use App\Services\Shipping\YandexDeliverySettings;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Locked;

class YandexDelivery extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static ?string $title = 'Яндекс Доставка';

    protected static ?string $navigationLabel = 'Подключение Яндекс Доставки';

    protected static ?string $slug = 'yandex-delivery';

    protected string $view = 'filament.pages.yandex-delivery';

    public string $pickupPoint = 'warehouse';

    #[Locked]
    public array $connection = [];

    #[Locked]
    public ?array $checkResult = null;

    public static function getNavigationGroup(): ?string
    {
        return 'Доставки';
    }

    public static function canAccess(): bool
    {
        $user = auth()->user()?->fresh();

        return $user?->is_active && $user->isAdmin();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->connection = app(YandexDeliverySettings::class)->summary();
        $this->pickupPoint = $this->connection['pickup_point'];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('connection')->label('Настройки подключения')->icon('heroicon-o-key')
                ->authorize(fn (): bool => static::canAccess())
                ->modalDescription('Токен хранится зашифрованным и не отображается повторно. Расчёт и оформление доставки доступны в разделе «Заявки Яндекс Доставки».')
                ->modalSubmitActionLabel('Сохранить')
                ->fillForm(function (): array {
                    abort_unless(static::canAccess(), 403);

                    return ['token' => ''];
                })
                ->schema([
                    TextInput::make('token')->label('API-токен Яндекс Доставки')->password()->autocomplete('new-password')->maxLength(4096)
                        ->required(fn (): bool => ! app(YandexDeliverySettings::class)->summary()['configured'])
                        ->helperText('При замене вставьте новый токен. Пустое поле сохраняет прежний.'),
                ])
                ->action(function (array $data): void {
                    abort_unless(static::canAccess(), 403);
                    try {
                        app(YandexDeliverySettings::class)->save($data['token'] ?? null, app(YandexDeliverySettings::class)->summary()['pickup_point']);
                        $this->connection = app(YandexDeliverySettings::class)->summary();
                        $this->checkResult = null;
                        Notification::make()->success()->title('Настройки сохранены')->body('Теперь нажмите «Проверить подключение».')->send();
                    } catch (\RuntimeException $e) {
                        Notification::make()->danger()->title($e->getMessage())->send();
                    }
                }),
        ];
    }

    public function updatedPickupPoint(string $value): void
    {
        abort_unless(static::canAccess(), 403);
        app(YandexDeliverySettings::class)->selectPickupPoint($value);
        $this->connection = app(YandexDeliverySettings::class)->summary();
        $this->checkResult = null;
    }

    public function checkConnection(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->checkResult = null;
        try {
            $this->checkResult = app(YandexDeliveryConnection::class)->check();
            $this->connection = app(YandexDeliverySettings::class)->summary();
            Notification::make()->success()->title('Яндекс ответил на проверку подключения')->send();
        } catch (\RuntimeException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();
        }
    }
}
