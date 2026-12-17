<?php

namespace App\Filament\Resources\ContactRequests\Pages;

use App\Filament\Pages\LeadChannelSettings;
use App\Filament\Resources\ContactRequests\ContactRequestResource;
use App\Filament\Resources\SupportConversations\SupportConversationResource;
use App\Models\ContactRequest;
use App\Models\SupportChatSetting;
use App\Services\SupportChatAutoResponder;
use Filament\Notifications\Notification;
use Filament\Actions\Action;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Locked;

class ListContactRequests extends ListRecords
{
    protected static string $resource = ContactRequestResource::class;

    #[Locked]
    public string $columnsLayoutVersion = 'compact-v1';

    protected ?array $relatedOrdersCache = null;

    public function relatedOrdersFor(ContactRequest $record): array
    {
        if ($this->relatedOrdersCache === null) {
            $page = $this->getTableRecords();
            $records = $page instanceof \Illuminate\Support\Collection ? $page : $page->getCollection();
            $this->relatedOrdersCache = app(\App\Services\Crm\ContactRequestContext::class)->ordersForPage($records, auth()->user());
        }
        return $this->relatedOrdersCache[$record->id] ?? ['orders' => [], 'orders_more' => false];
    }

    public function mount(): void
    {
        $this->columnsLayoutVersion = 'compact-v3';
        parent::mount();
    }

    public function getMaxContentWidth(): Width|string|null
    {
        return Width::Full;
    }

    public function getTableColumnsSessionKey(): string
    {
        return parent::getTableColumnsSessionKey().'.'.$this->columnsLayoutVersion;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('boilerRoomInstallPrices')
                ->visible(fn (): bool => auth()->user()?->isManager() ?? false)
                ->label('Котельная под ключ: монтаж')
                ->icon('heroicon-o-wrench-screwdriver')
                ->color('gray')
                ->modalHeading('Цены монтажа «от» для /kotelnaya-pod-klyuch')
                ->modalDescription('Пустое поле — клиент видит «Монтаж — посчитает монтажник». Заполненное — «Монтаж от … BYN» и итог «под ключ от …».')
                ->fillForm(fn (): array => collect(\App\Services\BoilerRoomKitBuilder::FUELS)
                    ->mapWithKeys(fn (string $label, string $fuel): array => [$fuel => \App\Models\Setting::get(\App\Services\BoilerRoomKitBuilder::INSTALL_SETTING.$fuel, '')])
                    ->all())
                ->schema(collect(\App\Services\BoilerRoomKitBuilder::FUELS)
                    ->map(fn (string $label, string $fuel) => \Filament\Forms\Components\TextInput::make($fuel)->label($label.', BYN')->numeric()->minValue(0)->maxValue(100000))
                    ->values()->all())
                ->action(function (array $data): void {
                    foreach (array_keys(\App\Services\BoilerRoomKitBuilder::FUELS) as $fuel) {
                        \App\Models\Setting::set(\App\Services\BoilerRoomKitBuilder::INSTALL_SETTING.$fuel, filled($data[$fuel] ?? null) ? (string) $data[$fuel] : '');
                    }
                    Notification::make()->success()->title('Цены монтажа сохранены')->send();
                }),
            Action::make('channelSettings')
                ->label('Каналы обращений')
                ->icon('heroicon-o-cog-6-tooth')
                ->visible(fn (): bool => LeadChannelSettings::canAccess())
                ->url(fn (): string => LeadChannelSettings::getUrl()),
            Action::make('toggleAiReplies')
                ->visible(fn (): bool => SupportConversationResource::canViewAny())
                ->label(fn (): string => SupportChatSetting::aiEnabled()
                    ? 'AI чата включён'
                    : 'AI чата выключен')
                ->icon(fn (): string => SupportChatSetting::aiEnabled()
                    ? 'heroicon-o-bolt'
                    : 'heroicon-o-sparkles')
                ->color(fn (): string => SupportChatSetting::aiEnabled() ? 'success' : 'gray')
                ->requiresConfirmation()
                ->modalHeading(fn (): string => SupportChatSetting::aiEnabled()
                    ? 'Выключить AI-ответы?'
                    : 'Включить безопасные AI-ответы?')
                ->modalDescription(fn (): string => SupportChatSetting::aiEnabled()
                    ? 'После выключения новые сообщения будут ждать живого консультанта.'
                    : 'ИИ уточнит запрос в новых чатах и передаст его менеджеру. Если в диалоге уже отвечает сотрудник, вернуть автоответы можно кнопкой «Передать ИИ» внутри переписки.')
                ->action(function (): void {
                    $setting = SupportChatSetting::current();
                    $enabled = ! $setting->ai_enabled;

                    if ($enabled && ! SupportChatAutoResponder::configured()) {
                        Notification::make()
                            ->danger()
                            ->title('DeepSeek не настроен')
                            ->body('Добавьте AI_API_KEY и AI_API_URL на сервере.')
                            ->send();

                        return;
                    }

                    $setting->update([
                        'ai_enabled' => $enabled,
                        'enabled_by' => $enabled ? auth()->id() : null,
                        'enabled_at' => $enabled ? now() : null,
                    ]);

                    Notification::make()
                        ->success()
                        ->title($enabled ? 'AI-ответы включены' : 'AI-ответы выключены')
                        ->body($enabled
                            ? 'AI уточняет потребность, но не придумывает цены, наличие и характеристики.'
                            : 'Новые сообщения будут ждать ответа сотрудника.')
                        ->send();
                }),
            Action::make('toggleNightAi')
                ->visible(fn (): bool => SupportConversationResource::canViewAny())
                ->label(fn (): string => SupportChatSetting::nightAiEnabled() ? 'Ночной AI включён' : 'Ночной AI выключен')
                ->icon('heroicon-o-moon')
                ->color(fn (): string => SupportChatSetting::nightAiEnabled() ? 'success' : 'gray')
                ->requiresConfirmation()
                ->modalHeading(fn (): string => SupportChatSetting::nightAiEnabled() ? 'Выключить ночного AI-консультанта?' : 'Включить ночного AI-консультанта?')
                ->modalDescription(fn (): string => SupportChatSetting::nightAiEnabled()
                    ? 'В нерабочее время чат будет ждать менеджера до утра.'
                    : 'В нерабочее время (по графику магазина) AI отвечает в чате, подбирает товары только из каталога с нашими ценами и наличием и ставит звонок менеджеру на утро.')
                ->action(function (): void {
                    $enabled = ! SupportChatSetting::nightAiEnabled();
                    if ($enabled && ! SupportChatAutoResponder::configured()) {
                        Notification::make()->danger()->title('DeepSeek не настроен')->body('Добавьте AI_API_KEY и AI_API_URL на сервере.')->send();

                        return;
                    }
                    SupportChatSetting::current()->update(['night_ai_enabled' => $enabled]);
                    Notification::make()->success()->title($enabled ? 'Ночной AI включён' : 'Ночной AI выключен')->send();
                }),
        ];
    }

    public function getTabs(): array
    {
        if (! ContactRequest::inboxStateAvailable()) {
            return [];
        }

        return [
            'attention' => Tab::make('Требуют реакции')
                ->modifyQueryUsing(fn (Builder $query) => $query->needsAttention())
                ->excludeQueryWhenResolvingRecord()
                ->badge(ContactRequest::query()->needsAttention()->count() ?: null)
                ->badgeColor('danger'),
            'active' => Tab::make('Активные')
                ->modifyQueryUsing(fn (Builder $query) => $query->activeInbox())
                ->excludeQueryWhenResolvingRecord(),
            'archive' => Tab::make('Архив')
                ->modifyQueryUsing(fn (Builder $query) => $query->archivedInbox())
                ->excludeQueryWhenResolvingRecord(),
        ];
    }
}
