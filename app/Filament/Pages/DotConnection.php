<?php

namespace App\Filament\Pages;

use App\Models\CrmMailbox;
use App\Models\DotReviewConnection;
use App\Services\DotReview\DotReview;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

final class DotConnection extends Page
{
    protected static ?string $title = 'Связь с текущим Dot';

    protected static ?string $slug = 'dot-connection';

    protected string $view = 'filament.dot-review.connection';

    public static function canAccess(): bool
    {
        return auth()->user()?->is_active && auth()->user()?->isAdmin();
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Интеграции';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('configureDot')->label('Настроить текущий Dot')->modalSubmitActionLabel('Сохранить настройки')->authorize(fn (): bool => self::canAccess())
                ->modalDescription('Используется текущий бот и рабочая группа CRM. Telegram передаёт только ID задания, тип и ссылку. Получение Dot на Windows и запись рекомендации проверяются отдельно. Новых моделей, получателей обновлений и вебхуков нет.')
                ->fillForm(fn (): array => DotReviewConnection::settings()->only(['enabled', 'mailbox_ids', 'event_types']))
                ->schema([
                    Toggle::make('enabled')->label('Передавать новые письма на разбор текущему Dot'),
                    CheckboxList::make('mailbox_ids')->label('Разрешённые общие ящики')->required()
                        ->options(fn (): array => CrmMailbox::where('is_enabled', true)->whereDoesntHave('users')->get()
                            ->reject(fn ($m) => $m->isServiceMailbox())->pluck('email', 'id')->all()),
                    CheckboxList::make('event_types')->label('Новые события')->required()->options([
                        'customer_message' => 'Письмо клиента', 'supplier_reply' => 'Ответ поставщика',
                    ]),
                    Checkbox::make('confirm_channel')->label('Подтверждаю текущего бота и рабочую группу; обработчик — существующий Dot')->accepted(),
                ])
                ->action(function (array $data): void {
                    app(DotReview::class)->configure(auth()->user(), $data);
                    Notification::make()->success()->title('Настройки сохранены')->body('Старая почта не поднимается. Доставка сигнала не означает готовность рекомендации.')->send();
                }),
        ];
    }
}
