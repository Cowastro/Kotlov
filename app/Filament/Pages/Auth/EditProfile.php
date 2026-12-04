<?php

namespace App\Filament\Pages\Auth;

use App\Models\User;
use App\Services\ManagerTelegramLinking;
use Filament\Auth\Pages\EditProfile as BaseEditProfile;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Livewire\Attributes\Locked;

class EditProfile extends BaseEditProfile
{
    #[Locked]
    public ?string $telegramStartUrl = null;

    private function telegramActor(): User
    {
        return User::findOrFail(Filament::auth()->id());
    }

    public function telegramLinkState(): array
    {
        return app(ManagerTelegramLinking::class)->state($this->telegramActor());
    }

    public function startTelegramLink(): void
    {
        $this->telegramStartUrl = app(ManagerTelegramLinking::class)->start($this->telegramActor());
    }

    public function confirmTelegramLink(): void
    {
        app(ManagerTelegramLinking::class)->confirm($this->telegramActor());
        $this->telegramStartUrl = null;
        Notification::make()->success()->title('Личный Telegram подключён')->send();
    }

    public function disconnectTelegram(): void
    {
        app(ManagerTelegramLinking::class)->disconnect($this->telegramActor());
        $this->telegramStartUrl = null;
        Notification::make()->success()->title('Личный Telegram отключён')->send();
    }

    public static function getLabel(): string
    {
        return 'Мой профиль';
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Данные сотрудника')
                ->description('Эти данные используются в персональной подписи писем, отправленных через общий ящик компании.')
                ->columns(2)
                ->schema([
                    $this->getNameFormComponent()->label('Имя и фамилия'),
                    $this->getEmailFormComponent()->label('Email для входа'),
                    TextInput::make('job_title')
                        ->label('Должность')
                        ->placeholder('Например: менеджер по продажам')
                        ->maxLength(255),
                    TextInput::make('phone')
                        ->label('Рабочий телефон')
                        ->tel()
                        ->maxLength(255),
                ]),
            Section::make('Личный Telegram')
                ->description('Получайте личные уведомления о готовности заказов, за которые вы отвечаете.')
                ->visible(fn (): bool => $this->telegramActor()->is_active && $this->telegramActor()->isManager())
                ->schema([View::make('filament.auth.manager-telegram-link')]),
            Section::make('Безопасность')
                ->description('Оставьте пароль пустым, если менять его не нужно.')
                ->schema([
                    $this->getPasswordFormComponent(),
                    $this->getPasswordConfirmationFormComponent(),
                    $this->getCurrentPasswordFormComponent(),
                ]),
        ]);
    }
}
