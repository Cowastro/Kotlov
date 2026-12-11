<?php

namespace App\Filament\Actions;

use App\Services\Suppliers\TskExportLink;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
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

                $stored = app(TskExportLink::class)->get();

                return ['url' => '', 'enabled' => $stored['enabled'], 'purchase_from_export' => $stored['purchase_from_export']];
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
                Toggle::make('enabled')->label('Обновлять цены и наличие из этой выгрузки')
                    ->helperText('Выключено — по-прежнему работает старая Google-таблица.'),
                Toggle::make('purchase_from_export')->label('Брать закупку из выгрузки («Ваша цена»)')
                    ->helperText('Выключено — у привязанных позиций закупка остаётся прежней (Опт 1), выгрузка обновляет наличие, остаток, срок и МРЦ. Включите, когда ТСК назначит правильную категорию цены.'),
            ])
            ->action(function (array $data): void {
                abort_unless(auth()->user()?->isAdmin(), 403);
                app(TskExportLink::class)->save($data['url'] ?? null, (bool) ($data['enabled'] ?? false), (bool) ($data['purchase_from_export'] ?? false));
                Notification::make()->success()->title('Ссылка выгрузки ТСК сохранена')
                    ->body(($data['enabled'] ?? false) ? 'Цены и наличие будут обновляться из выгрузки по расписанию.' : 'Автообновление из выгрузки пока выключено.')->send();
            });
    }
}
