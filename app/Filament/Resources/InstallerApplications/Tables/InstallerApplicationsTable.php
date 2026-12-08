<?php

namespace App\Filament\Resources\InstallerApplications\Tables;

use App\Filament\Resources\InstallerApplications\Actions\AcceptInstallerApplication;
use App\Models\InstallerApplication;
use App\Services\InstallerApplicationTelegramNotifier;
use App\Support\AdminPhoneLinks;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;

class InstallerApplicationsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('contact_name')
                    ->label('Имя')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('phone')
                    ->label('Телефон')
                    ->formatStateUsing(fn (?string $state): ?HtmlString => AdminPhoneLinks::render($state))
                    ->html()
                    ->searchable(),
                TextColumn::make('email')
                    ->label('Email')
                    ->searchable()
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('city')
                    ->label('Город')
                    ->searchable()
                    ->placeholder('-'),
                TextColumn::make('company_name')
                    ->label('Компания')
                    ->searchable()
                    ->placeholder('-'),
                TextColumn::make('experience_years')
                    ->label('Опыт, лет')
                    ->placeholder('-'),
                TextColumn::make('source')
                    ->label('Источник')
                    ->formatStateUsing(fn ($state) => InstallerApplication::$sourceLabels[$state] ?? $state)
                    ->placeholder('-')
                    ->toggleable(),
                IconColumn::make('telegram_notified_at')
                    ->label('Telegram')
                    ->boolean()
                    ->getStateUsing(fn ($record) => (bool) $record->telegram_notified_at)
                    ->trueColor('success')
                    ->falseColor('danger')
                    ->toggleable(),
                TextColumn::make('status')
                    ->label('Статус')
                    ->badge()
                    ->color(fn ($state) => match ($state) {
                        'new' => 'info',
                        'contacted' => 'warning',
                        'approved' => 'success',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn ($state) => InstallerApplication::$statuses[$state] ?? $state)
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label('Дата')
                    ->dateTime('d.m.Y H:i')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Статус')
                    ->options(InstallerApplication::$statuses),
                SelectFilter::make('source')
                    ->label('Источник')
                    ->options(InstallerApplication::$sourceLabels),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('sendTelegram')
                    ->label(fn ($record) => $record->telegram_notified_at ? 'Отправить повторно' : 'В Telegram')
                    ->icon('heroicon-o-paper-airplane')
                    ->color('info')
                    ->action(function ($record) {
                        $sent = app(InstallerApplicationTelegramNotifier::class)->send($record);
                        $notification = Notification::make()
                            ->title($sent ? 'Уведомление отправлено' : 'Не удалось отправить уведомление');

                        $sent ? $notification->success() : $notification->danger();
                        $notification->send();
                    }),
                AcceptInstallerApplication::make(),
                AcceptInstallerApplication::openProfile(),
                Action::make('contacted')
                    ->label('Связались')
                    ->icon('heroicon-o-phone')
                    ->color('warning')
                    ->visible(fn ($record) => $record->status === 'new')
                    ->action(fn ($record) => $record->update(['status' => 'contacted'])),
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
