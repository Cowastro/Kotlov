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

    protected static ?string $slug = 'yandex-delivery';

    protected string $view = 'filament.pages.yandex-delivery';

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
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('connection')->label('Настройки подключения')->icon('heroicon-o-key')
                ->authorize(fn (): bool => static::canAccess())
                ->modalDescription('Токен хранится зашифрованным и не отображается повторно. Пока доступны только проверка подключения и чтение тарифов.')
                ->modalSubmitActionLabel('Сохранить')
                ->fillForm(function (): array {
                    abort_unless(static::canAccess(), 403);

                    return ['token' => '', 'address' => app(YandexDeliverySettings::class)->summary()['address']];
                })
                ->schema([
                    TextInput::make('token')->label('API-токен Яндекс Доставки')->password()->autocomplete('new-password')->maxLength(4096)
                        ->required(fn (): bool => ! app(YandexDeliverySettings::class)->summary()['configured'])
                        ->helperText('При замене вставьте новый токен. Пустое поле сохраняет прежний.'),
                    TextInput::make('address')->label('Адрес забора')->required()->maxLength(500)
                        ->helperText('Город, улица и номер дома. Для проверки тарифов используется только этот адрес.'),
                ])
                ->action(function (array $data): void {
                    abort_unless(static::canAccess(), 403);
                    try {
                        app(YandexDeliverySettings::class)->save($data['token'] ?? null, $data['address']);
                        $this->connection = app(YandexDeliverySettings::class)->summary();
                        $this->checkResult = null;
                        Notification::make()->success()->title('Настройки сохранены')->body('Теперь нажмите «Проверить подключение».')->send();
                    } catch (\RuntimeException $e) {
                        Notification::make()->danger()->title($e->getMessage())->send();
                    }
                }),
        ];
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
