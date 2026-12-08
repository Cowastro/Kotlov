<?php

namespace App\Filament\Resources\InstallerApplications\Actions;

use App\Filament\Resources\InstallerApplications\InstallerApplicationResource;
use App\Filament\Resources\InstallerProfiles\InstallerProfileResource;
use App\Models\InstallerApplication;
use App\Services\InstallerApplicationConverter;
use App\Services\InstallerB2bConversion;
use App\Services\PhoneVerificationService;
use App\Services\SmsByClient;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Throwable;

final class AcceptInstallerApplication
{
    public static function make(): Action
    {
        return Action::make('approved')
            ->label(fn (InstallerApplication $record): string => $record->installer_profile_id ? 'Отправить уведомления' : 'Принять')
            ->icon('heroicon-o-check-circle')
            ->color('success')
            ->authorize(fn (InstallerApplication $record): bool => InstallerApplicationResource::canEdit($record))
            ->visible(fn (InstallerApplication $record): bool => ! $record->installer_profile_id
                || ! $record->installerProfile?->b2b_invited_at || ! $record->approval_sms_id)
            ->requiresConfirmation()
            ->modalDescription('Подготовим черновик и откроем редактор профиля. Монтажнику отправим SMS и, при наличии e-mail для входа, письмо с инструкциями.')
            ->action(function (InstallerApplication $record, Action $action) {
                try {
                    $profile = app(InstallerApplicationConverter::class)->convert($record, false);
                } catch (ValidationException $exception) {
                    Notification::make()->danger()->title('Заявка не принята')->body($exception->getMessage())->send();
                    $action->halt();
                }

                $invitation = app(InstallerB2bConversion::class);
                $notice = Notification::make()->title('Заявка принята, профиль готов к заполнению');

                try {
                    $sent = Cache::store('file')->lock('installer-onboarding-invite:'.$profile->id, 120)
                        ->block(3, function () use ($profile, $record, $invitation): bool {
                            $profile->refresh()->load('user.b2bClient');
                            if ($profile->b2b_invited_at) {
                                return true;
                            }
                            $user = $profile->user;
                            if (! $user?->is_active || ! $user->isInstaller() || $user->b2bClient?->status !== 'approved') {
                                return false;
                            }
                            if (filter_var($record->email, FILTER_VALIDATE_EMAIL)
                                && str_ends_with($user->email, '@profiles.kotlov.by')
                                && ! str_ends_with(strtolower($record->email), '@profiles.kotlov.by')
                                && ! $user->newQuery()->where('email', $record->email)->whereKeyNot($user->id)->exists()) {
                                $user->forceFill(['email' => $record->email, 'email_verified_at' => null])->save();
                                $profile->forceFill(['email' => $record->email])->save();
                            }
                            $email = $invitation->email($profile);
                            if (! $email || strcasecmp($email, $user->email) !== 0
                                || ($record->email && strcasecmp($record->email, $email) !== 0)) {
                                return false;
                            }
                            $invitation->invite($profile, onboarding: true);

                            return true;
                        });
                } catch (Throwable $exception) {
                    report($exception);
                    $sent = false;
                }

                try {
                    $smsSent = Cache::store('file')->lock('installer-onboarding-sms:'.$record->id, 120)
                        ->block(3, function () use ($record, $profile): bool {
                            if ($record->refresh()->approval_sms_id) {
                                return true;
                            }
                            $sms = app(SmsByClient::class);
                            if (! $sms->configuredForSms() || ! $profile->user?->is_active
                                || ! $profile->user->isInstaller() || $profile->user->b2bClient?->status !== 'approved') {
                                return false;
                            }
                            $phone = app(PhoneVerificationService::class)->normalize((string) $record->phone);
                            $message = 'KOTLOV.BY: заявка принята. Заполните профиль: kotlov.by/b2b/cabinet';
                            $id = $sms->sendSms($phone, (string) config('services.sms_by.alphaname_id'), $message);
                            $record->forceFill(['approval_sms_id' => $id])->save();

                            return true;
                        });
                } catch (ValidationException) {
                    $smsSent = false;
                } catch (Throwable $exception) {
                    report($exception);
                    $smsSent = false;
                }

                $sent && $smsSent ? $notice->success() : $notice->warning();
                $notice->body(implode(' ', [
                    $sent ? 'Письмо отправлено.' : 'Отправка письма не подтверждена. Проверьте e-mail и доступ к B2B.',
                    $smsSent ? 'SMS принято сервисом отправки.' : 'Отправка SMS не подтверждена. Проверьте телефон и настройки SMS.',
                ]))->send();

                return redirect(InstallerProfileResource::getUrl('edit', ['record' => $profile]));
            });
    }

    public static function openProfile(): Action
    {
        return Action::make('openInstallerProfile')
            ->label('Редактировать профиль')
            ->icon('heroicon-o-identification')
            ->visible(fn (InstallerApplication $record): bool => $record->installerProfile
                && InstallerProfileResource::canEdit($record->installerProfile))
            ->url(fn (InstallerApplication $record): ?string => $record->installer_profile_id
                ? InstallerProfileResource::getUrl('edit', ['record' => $record->installer_profile_id])
                : null);
    }
}
