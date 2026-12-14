<?php

namespace App\Filament\Actions;

use App\Services\Suppliers\TskExportLink;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;

class TskExportLinkAction
{
    public static function make(): Action
    {
        return Action::make('tskExportLink')
            ->label('Ссылка выгрузки ТСК')
            ->icon('heroicon-o-link')
            ->visible(fn (): bool => auth()->user()?->isAdmin() === true)
            ->authorize(fn (): bool => auth()->user()?->isAdmin() === true)
            ->modalHeading('Выгрузка товаров ТСК Насосы')
            ->modalDescription(function (): string {
                $masked = app(TskExportLink::class)->masked();

                return 'Личная ссылка из кабинета tsk-nasosy.by → «Выгрузка товаров» → JSON. Хранится зашифрованной и нигде не показывается.'
                    .($masked !== '' ? " Сейчас сохранена: {$masked}." : ' Ссылка ещё не сохранена.')
                    .' ТСК меняет ссылку раз в полгода — тогда вставьте новую.';
            })
            ->modalSubmitActionLabel('Сохранить')
            ->fillForm(function (): array {
                abort_unless(auth()->user()?->isAdmin(), 403);

                return ['url' => ''];
            })
            ->schema([
                TextInput::make('url')->label('Ссылка (JSON)')->password()->revealable(false)->autocomplete('off')
                    ->required(fn (): bool => app(TskExportLink::class)->url() === '')
                    ->rule(fn () => function (string $attribute, mixed $value, \Closure $fail): void {
                        if (filled($value) && ! TskExportLink::isValidUrl((string) $value)) {
                            $fail('Нужна ссылка вида https://tsk-nasosy.by/vygruzka/….json');
                        }
                    })
                    ->helperText('При повторной настройке оставьте пустым, чтобы сохранить прежнюю ссылку.'),
            ])
            ->action(function (array $data): void {
                abort_unless(auth()->user()?->isAdmin(), 403);
                app(TskExportLink::class)->save($data['url'] ?? null);
                Notification::make()->success()->title('Ссылка выгрузки ТСК сохранена')
                    ->body('Цены и наличие обновляются из выгрузки каждый час с 07:20 до 20:20.')->send();
            });
    }
}
