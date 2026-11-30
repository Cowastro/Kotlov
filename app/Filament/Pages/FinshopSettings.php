<?php

namespace App\Filament\Pages;

use App\Services\Orders\FinshopPortal;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use DomainException;

class FinshopSettings extends Page
{
    protected static ?string $title = 'Finshop';

    protected static ?string $slug = 'finshop-settings';

    protected string $view = 'filament.pages.finshop-settings';

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() === true;
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Интеграции';
    }

    protected function getHeaderActions(): array
    {
        $portal = app(FinshopPortal::class);

        return [
            Action::make('configureFinshop')
                ->label('Настроить подключение')
                ->authorize(fn (): bool => static::canAccess())
                ->fillForm(fn (): array => ['login' => $portal->loginName(), 'enabled' => $portal->enabled()])
                ->schema([
                    TextInput::make('login')->label('Логин')->required()->maxLength(255),
                    TextInput::make('password')->label('Пароль')->password()->maxLength(255)
                        ->helperText('При сохранении того же логина пустое поле сохраняет текущий пароль.'),
                    Toggle::make('enabled')->label('Читать статусы заявок автоматически'),
                ])
                ->action(function (array $data, Action $action) use ($portal): void {
                    try {
                        $portal->save($data['login'], $data['password'] ?? null, (bool) $data['enabled']);
                    } catch (DomainException $error) {
                        Notification::make()->danger()->title($error->getMessage())->send();
                        $action->halt();
                    }
                    Notification::make()->success()->title('Подключение Finshop сохранено')->send();
                }),
            Action::make('checkFinshop')
                ->label('Проверить подключение')
                ->authorize(fn (): bool => static::canAccess())
                ->visible(fn (): bool => $portal->loginName() !== null)
                ->action(function () use ($portal): void {
                    try {
                        $portal->check();
                        Notification::make()->success()->title('Finshop подтвердил вход')->send();
                    } catch (DomainException $error) {
                        Notification::make()->danger()->title($error->getMessage())->send();
                    }
                }),
        ];
    }
}
