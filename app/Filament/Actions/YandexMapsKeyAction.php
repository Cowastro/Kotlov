<?php

namespace App\Filament\Actions;

use App\Services\Maps\YandexMapsKey;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;

class YandexMapsKeyAction
{
    public static function make(): Action
    {
        return Action::make('yandexMapsKey')
            ->label('Ключ Яндекс Карт')
            ->icon('heroicon-o-map')
            ->visible(fn (): bool => auth()->user()?->isAdmin() === true)
            ->authorize(fn (): bool => auth()->user()?->isAdmin() === true)
            ->modalHeading('Ключ Яндекс Карт (JavaScript API)')
            ->modalDescription(function (): string {
                $masked = app(YandexMapsKey::class)->masked();

                return 'Нужен для выбора отделения Европочты на карте (калькулятор, карточка товара, оформление заказа). '
                    .'Ключ получают в кабинете разработчика Яндекса: «JavaScript API и HTTP Геокодер». '
                    .'В настройках ключа укажите ограничение по HTTP Referer: kotlov.by и *.kotlov.by. Хранится зашифрованным.'
                    .($masked !== '' ? " Сейчас сохранён ключ {$masked}." : ' Ключ ещё не сохранён — на сайте работает только поиск.');
            })
            ->modalSubmitActionLabel('Сохранить')
            ->fillForm(function (): array {
                abort_unless(auth()->user()?->isAdmin(), 403);

                return ['key' => ''];
            })
            ->schema([
                TextInput::make('key')->label('Ключ')->password()->revealable(false)->autocomplete('off')->required()
                    ->rule(fn () => function (string $attribute, mixed $value, \Closure $fail): void {
                        if (! YandexMapsKey::isValid((string) $value)) {
                            $fail('Ключ — строка из латинских букв, цифр и дефисов, как в кабинете Яндекса.');
                        }
                    }),
            ])
            ->action(function (array $data): void {
                abort_unless(auth()->user()?->isAdmin(), 403);
                app(YandexMapsKey::class)->save((string) $data['key']);
                Notification::make()->success()->title('Ключ Яндекс Карт сохранён')
                    ->body('На сайте появилась кнопка «Выбрать на карте» у выбора отделения Европочты.')->send();
            });
    }
}
