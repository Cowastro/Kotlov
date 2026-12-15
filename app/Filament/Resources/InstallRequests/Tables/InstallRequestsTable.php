<?php

namespace App\Filament\Resources\InstallRequests\Tables;

use App\Filament\Resources\InstallRequests\Actions\SendToInstallersAction;
use App\Models\InstallerProfile;
use App\Models\InstallRequestLead;
use App\Support\AdminPhoneLinks;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;

class InstallRequestsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['leads', 'product', 'installerProfile']))
            ->columns([
                TextColumn::make('customer_name')
                    ->label('Клиент')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('customer_phone')
                    ->label('Телефон')
                    ->formatStateUsing(fn (?string $state): ?HtmlString => AdminPhoneLinks::render($state))
                    ->html()
                    ->searchable(),
                TextColumn::make('customer_email')
                    ->label('Email')
                    ->searchable()
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('specialization')
                    ->label('Тип работ')
                    ->badge()
                    ->color(fn ($state) => match ($state) {
                        'heating' => 'warning',
                        'heatpump' => 'info',
                        'fireplace' => 'danger',
                        'chimney' => 'gray',
                        'sauna' => 'success',
                        'service' => 'primary',
                        'commissioning' => 'primary',
                        'engineering' => 'info',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn ($state) => match ($state) {
                        'heating' => 'Монтаж котла',
                        'heatpump' => 'Монтаж насоса',
                        'solid_fuel' => 'Монтаж твердотопливного котла',
                        'pellet' => 'Монтаж пеллетного котла',
                        'radiators' => 'Монтаж радиаторов',
                        'underfloor' => 'Монтаж тёплого пола',
                        'fireplace' => 'Монтаж камина',
                        'chimney' => 'Монтаж дымохода',
                        'sauna' => 'Монтаж банной печи',
                        'service' => 'Сервис',
                        'commissioning' => 'Пусконаладка',
                        'engineering' => 'Инженерный подбор',
                        'other' => 'Другое',
                        default => $state,
                    })
                    ->placeholder('-'),
                TextColumn::make('city')
                    ->label('Город')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('product_context')
                    ->label('Товар')
                    ->state(fn ($record) => $record->installationProductName())
                    ->description(fn ($record) => $record->installationProductSku())
                    ->limit(44)
                    ->tooltip(fn ($state) => $state)
                    ->placeholder('—'),
                TextColumn::make('address')
                    ->label('Адрес')
                    ->searchable()
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('installerProfile.company_name')
                    ->label('Монтажник')
                    ->searchable()
                    ->placeholder('-')
                    ->sortable(),
                // Whether the request reached the installer: e-mail sent, link opened, request taken.
                TextColumn::make('installer_delivery')
                    ->label('Передана монтажнику')
                    ->state(function ($record): ?string {
                        $leads = $record->leads;
                        if ($leads->isEmpty()) {
                            return $record->installer_placement_id ? 'Не отправлена' : null;
                        }
                        $taken = $leads->whereNotNull('taken_at')->count();
                        $opened = $leads->whereNotNull('opened_at')->count();
                        $sent = $leads->whereNotNull('notified_at')->count();

                        return match (true) {
                            $taken > 0 => 'Взята'.($leads->count() > 1 ? " ({$taken})" : ''),
                            $opened > 0 => 'Открыта',
                            $sent > 0 => 'Отправлена '.$leads->max('notified_at')?->format('d.m H:i'),
                            default => 'Не отправлена',
                        };
                    })
                    ->badge()
                    ->color(fn (?string $state): string => match (true) {
                        str_starts_with((string) $state, 'Взята') => 'success',
                        $state === 'Открыта' => 'info',
                        str_starts_with((string) $state, 'Отправлена') => 'warning',
                        default => 'danger',
                    })
                    ->placeholder('-'),
                // The installer's report after the call (page from the lead e-mail).
                TextColumn::make('installer_outcome')
                    ->label('Итог монтажника')
                    ->state(fn ($record): ?string => $record->leads
                        ->whereNotNull('outcome')->sortByDesc('outcome_at')->first()?->outcomeLabel()
                        ?? ($record->leads->whereNotNull('taken_at')->isNotEmpty() ? 'Нет отметки' : null))
                    ->badge()
                    ->color(fn (?string $state): string => match ($state) {
                        InstallRequestLead::OUTCOMES['agreed'] => 'success',
                        InstallRequestLead::OUTCOMES['contacted'] => 'info',
                        InstallRequestLead::OUTCOMES['not_reached'] => 'warning',
                        InstallRequestLead::OUTCOMES['refused'] => 'danger',
                        default => 'gray',
                    })
                    ->placeholder('-'),
                TextColumn::make('status')
                    ->label('Статус')
                    ->badge()
                    ->color(fn ($state) => match ($state) {
                        'new' => 'info',
                        'accepted' => 'warning',
                        'in_progress' => 'primary',
                        'done' => 'success',
                        'cancelled' => 'danger',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn ($state) => match ($state) {
                        'new' => 'Новая',
                        'accepted' => 'Принята',
                        'in_progress' => 'В работе',
                        'done' => 'Выполнена',
                        'cancelled' => 'Отменена',
                        default => $state,
                    })
                    ->sortable(),
                TextColumn::make('budget')
                    ->label('Бюджет, BYN')
                    ->numeric()
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('source')
                    ->label('Источник')
                    ->formatStateUsing(fn ($state) => match ($state) {
                        'installers_page' => 'Монтажники',
                        'installer_profile' => 'Профиль',
                        'heat_pump_installation' => 'Монтаж тепловых насосов',
                        'heat_pump_catalog' => 'Каталог тепловых насосов',
                        'fireplace_installation' => 'Монтаж каминов',
                        'product_engineering_calculation' => 'Инженерный расчёт из товара',
                        'pellet_burner_promo' => 'Акция KOTLOV XO',
                        'pellet_burner_evo_promo' => 'Распродажа KOTLOV XO EVO',
                        'pellet_burner_hotta_promo' => 'Распродажа HOTTA Ceramik',
                        'product_page' => 'Карточка товара',
                        'cart' => 'Корзина',
                        'admin' => 'Админка',
                        'other' => 'Другое',
                        default => $state,
                    })
                    ->placeholder('-'),
                TextColumn::make('preferred_date')
                    ->label('Дата')
                    ->date('d.m.Y')
                    ->sortable()
                    ->placeholder('-'),
                TextColumn::make('created_at')
                    ->label('Создана')
                    ->dateTime('d.m.Y H:i')
                    ->sortable(),
                // Скрытые searchable-колонки
                TextColumn::make('notes')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Статус')
                    ->options([
                        'new' => 'Новая',
                        'accepted' => 'Принята',
                        'in_progress' => 'В работе',
                        'done' => 'Выполнена',
                        'cancelled' => 'Отменена',
                    ]),
                SelectFilter::make('specialization')
                    ->label('Тип работ')
                    ->options([
                        'heating' => 'Монтаж котла',
                        'heatpump' => 'Монтаж теплового насоса',
                        'solid_fuel' => 'Монтаж твердотопливного котла',
                        'pellet' => 'Монтаж пеллетного котла',
                        'radiators' => 'Монтаж радиаторов',
                        'underfloor' => 'Монтаж тёплого пола',
                        'fireplace' => 'Монтаж камина',
                        'chimney' => 'Монтаж дымохода',
                        'sauna' => 'Монтаж банной печи',
                        'service' => 'Сервис',
                        'commissioning' => 'Пусконаладка',
                        'engineering' => 'Инженерный подбор',
                        'other' => 'Другое',
                    ]),
                SelectFilter::make('source')
                    ->label('Источник')
                    ->options([
                        'installers_page' => 'Страница монтажников',
                        'installer_profile' => 'Профиль монтажника',
                        'heat_pump_installation' => 'Страница монтажа тепловых насосов',
                        'heat_pump_catalog' => 'Каталог тепловых насосов',
                        'fireplace_installation' => 'Страница монтажа каминов',
                        'product_engineering_calculation' => 'Инженерный расчёт из карточки товара',
                        'pellet_burner_promo' => 'Акция KOTLOV XO Ceramic PRO',
                        'pellet_burner_evo_promo' => 'Распродажа KOTLOV XO EVO 26 кВт',
                        'pellet_burner_hotta_promo' => 'Распродажа HOTTA Ceramik 20/30 кВт',
                        'product_page' => 'Карточка товара',
                        'cart' => 'Корзина',
                        'admin' => 'Админка',
                        'other' => 'Другое',
                    ]),
                SelectFilter::make('installer_profile_id')
                    ->label('Монтажник')
                    ->options(
                        InstallerProfile::query()
                            ->get()
                            ->mapWithKeys(fn ($p) => [
                                $p->id => $p->company_name
                                    ?: ($p->contact_name ?: "Монтажник #{$p->id}"),
                            ])
                    ),
                SelectFilter::make('city')
                    ->label('Город')
                    ->options([
                        'Минск' => 'Минск',
                        'Гродно' => 'Гродно',
                        'Брест' => 'Брест',
                        'Витебск' => 'Витебск',
                        'Гомель' => 'Гомель',
                        'Могилёв' => 'Могилёв',
                    ]),
            ])
            ->recordActions([
                ViewAction::make(),
                SendToInstallersAction::make(),
                Action::make('accepted')
                    ->label('Принята')
                    ->icon('heroicon-o-phone')
                    ->color('warning')
                    ->visible(fn ($record) => $record->status === 'new')
                    ->action(fn ($record) => $record->update(['status' => 'accepted'])),
                Action::make('in_progress')
                    ->label('В работе')
                    ->icon('heroicon-o-wrench-screwdriver')
                    ->color('primary')
                    ->visible(fn ($record) => in_array($record->status, ['new', 'accepted']))
                    ->action(fn ($record) => $record->update(['status' => 'in_progress'])),
                Action::make('done')
                    ->label('Выполнена')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn ($record) => in_array($record->status, ['new', 'accepted', 'in_progress']))
                    ->action(fn ($record) => $record->update(['status' => 'done'])),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('created_at', 'desc');
    }
}
