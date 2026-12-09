<?php

namespace App\Filament\Resources\CrmMailThreads\Actions;

use App\Models\CrmMailAssessment;
use App\Models\CrmMailThread;
use App\Models\OfficeAssistantCase;
use App\Models\OfficeAssistantDraft;
use App\Models\User;
use App\Services\OfficeAssistant\AssistantConversationGuard;
use App\Services\OfficeAssistant\AssistantOwnership;
use App\Services\OfficeAssistant\AssistantWorkflow;
use App\Services\OfficeAssistant\SupplierOfferCoverage;
use App\Services\OfficeAssistant\MeaningReplyReview;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\HtmlString;
use RuntimeException;

final class OfficeAssistantActions
{
    public static function reviewMeaning(): Action
    {
        return Action::make('reviewMeaning')->label('Проверить ответ закупок')->icon('heroicon-o-document-check')
            ->visible(fn (CrmMailThread $record): bool => config('mail_intent.enabled') && CrmMailAssessment::where('thread_id', $record->id)->where('category', 'cooperation')->whereNull('approved_at')->exists())
            ->schema([
                Placeholder::make('meaning')->label('Черновик')->content(function (CrmMailThread $record): string {
                    $a = CrmMailAssessment::where('thread_id', $record->id)->latest('message_id')->first();
                    $p = $a?->payload['reply_draft'] ?? null;

                    return $p ? ($p['body']."\n\n".$p['signature']) : 'Для этой карточки нет подготовленного ответа. Действующего ответственного сохраняем.';
                }),
                Checkbox::make('sign_as_self')->label('Подписать моим именем')->default(false),
            ])->modalHeading('Проверка ответа — без отправки')->modalSubmitActionLabel('Создать почтовый черновик')
            ->action(function (CrmMailThread $record, array $data): void {
                $a = CrmMailAssessment::where('thread_id', $record->id)->latest('message_id')->firstOrFail();
                try {
                    $mail = app(MeaningReplyReview::class)->approve($a->id, auth()->user(), (bool) ($data['sign_as_self'] ?? false));
                } catch (RuntimeException $e) {
                    Notification::make()->warning()->title('Нужна проверка')->body($e->getMessage())->send();

                    return;
                }
                Notification::make()->success()->title('Черновик сохранён, письмо не отправлено')->actions([Action::make('open')->label('Открыть черновик')->url(url('/admin/crm-mail-threads/'.$mail->id))])->send();
            });
    }

    public static function start(): Action
    {
        return Action::make('startVirtualAssistant')->label('Виртуальный ассистент')->icon('heroicon-o-sparkles')
            ->visible(function (CrmMailThread $record): bool {
                if (! config('office_assistant.enabled') || ! app(AssistantOwnership::class)->isOpen($record)) {
                    return false;
                }
                $assistant = User::where('service_key', AssistantOwnership::SERVICE_KEY)->value('id');

                return ! $record->assigned_user_id || (int) $record->assigned_user_id === (int) $assistant || ((int) config('office_assistant.former_manager_id') > 0 && (int) $record->assigned_user_id === (int) config('office_assistant.former_manager_id'));
            })
            ->action(function (CrmMailThread $record): void {
                $case = app(AssistantWorkflow::class)->start($record->id, auth()->user());
                Notification::make()->title($case ? 'Заявка передана ассистенту' : 'Заявка пропущена')->body($case ? 'Разбор выполняется в CRM. Отправка писем потребует проверки.' : (app(AssistantConversationGuard::class)->inspect($record)['reason'] ?? 'Проверьте владельца и настройки.'))->send();
            });
    }

    public static function reanalyse(): Action
    {
        return Action::make('reanalyseVirtualAssistant')->label('Повторно разобрать описание')->icon('heroicon-o-arrow-path')
            ->visible(fn (CrmMailThread $record): bool => auth()->user() && app(AssistantWorkflow::class)->canReanalyseDescription($record, auth()->user()))
            ->modalHeading('Повторный разбор только этой карточки')
            ->modalDescription('Подготовим только внутренний запрос поставщику на проверку. Ответственный сохранится. Писем, СМС, счетов и резервов не будет; общая очередь не запускается.')
            ->fillForm(function (CrmMailThread $record): array {
                $case = OfficeAssistantCase::where('mail_thread_id', $record->id)->firstOrFail();

                return ['version' => $case->version, 'message_id' => $case->processed_message_id];
            })
            ->schema([Hidden::make('version')->required(), Hidden::make('message_id')->required()])
            ->modalSubmitActionLabel('Разобрать эту карточку')
            ->action(function (CrmMailThread $record, array $data): void {
                try {
                    $case = app(AssistantWorkflow::class)->reanalyseDescription($record->id, (int) $data['version'], (int) $data['message_id'], auth()->user());
                } catch (RuntimeException $e) {
                    Notification::make()->warning()->title('Повторный разбор не выполнен')->body($e->getMessage())->send();

                    return;
                }
                $record->refresh();
                Notification::make()->title($case->state === 'supplier_review' ? 'Внутренний запрос готов к проверке' : 'Проверьте уточнения в карточке')->body('Ничего не отправлено. Ответственный не изменён.')->send();
            });
    }

    public static function selectSupply(): Action
    {
        return Action::make('selectSupplierOffers')->label('Выбрать предложения')->icon('heroicon-o-check-circle')
            ->visible(function (CrmMailThread $record): bool {
                $case = OfficeAssistantCase::where('mail_thread_id', $record->id)->first();
                return $case && auth()->user()?->isManager() && app(AssistantOwnership::class)->owned($case, $record)
                    && $case->drafts()->where('kind', 'supplier_request')->where('version', $case->version)->count() > 0;
            })
            ->modalHeading('Выбранный комплект поставки — без отправки')
            ->modalDescription('Выберите альтернативу целиком или несколько подтверждённых частей. Проверяется весь комплект; количество заказа не меняется.')
            ->fillForm(function (CrmMailThread $record): array {
                $case = OfficeAssistantCase::where('mail_thread_id', $record->id)->firstOrFail();
                return ['version' => $case->version, 'evidence' => app(SupplierOfferCoverage::class)->fingerprint($case), 'draft_ids' => $case->payload['selected_supplier_draft_ids'] ?? []];
            })
            ->schema([
                Hidden::make('version')->required(), Hidden::make('evidence')->required(),
                Select::make('draft_ids')->label('Предложения поставщиков')->multiple()->required()->options(function (CrmMailThread $record): array {
                    $case = OfficeAssistantCase::where('mail_thread_id', $record->id)->firstOrFail();
                    return $case->drafts()->where('version', $case->version)->where('kind', 'supplier_request')->where('state', 'sent')->get()->mapWithKeys(fn ($d) => [$d->id => 'Запрос №'.$d->id.' · '.($d->payload['recipient'] ?? 'без адресата').' · '.collect($case->payload['supplier_replies'][(string) $d->id]['confirmations'] ?? [])->sum('quantity').' шт. подтверждено'])->all();
                }),
            ])->modalSubmitActionLabel('Проверить выбранный комплект')
            ->action(function (CrmMailThread $record, array $data): void {
                $case = OfficeAssistantCase::where('mail_thread_id', $record->id)->firstOrFail();
                try {
                    app(AssistantWorkflow::class)->selectSupplierOffers($case->id, (int) $data['version'], $data['evidence'], $data['draft_ids'], auth()->user());
                    Notification::make()->success()->title('Комплект проверен. Внутренние черновики готовы к проверке')->send();
                } catch (RuntimeException $e) {
                    Notification::make()->warning()->title('Комплект не выбран')->body($e->getMessage())->send();
                }
            });
    }

    public static function supplierTerms(): Action
    {
        return Action::make('confirmSupplierTerms')->label('Страна и валюта поставщика')->icon('heroicon-o-currency-dollar')
            ->visible(fn (CrmMailThread $record): bool => auth()->user()?->isManager() && ($case = OfficeAssistantCase::where('mail_thread_id', $record->id)->first()) && app(AssistantOwnership::class)->owned($case, $record))
            ->modalHeading('Проверка условий — без отправки')->modalWidth('3xl')
            ->modalDescription('Страну подтверждаем по проверенному источнику, не по домену. Курс относится только к выбранной цене за единицу. Подтверждение не выпускает счёт.')
            ->fillForm(function (CrmMailThread $record): array {
                $case = OfficeAssistantCase::where('mail_thread_id', $record->id)->firstOrFail();
                return ['version' => $case->version, 'fingerprint' => app(SupplierOfferCoverage::class)->fingerprint($case), 'mode' => 'country'];
            })
            ->schema([
                Hidden::make('version')->required(), Hidden::make('fingerprint')->required(),
                Select::make('mode')->label('Что проверяем')->options(['country' => 'Страна для нового запроса', 'conversion' => 'Курс и итоговая закупочная цена в BYN'])->required()->live(),
                Select::make('draft_id')->label('Запрос поставщику')->options(function (CrmMailThread $record): array {
                    $case = OfficeAssistantCase::where('mail_thread_id', $record->id)->firstOrFail();
                    return $case->drafts()->where('version', $case->version)->where('kind', 'supplier_request')->where('state', '!=', 'superseded')->get()->mapWithKeys(fn ($d) => [$d->id => '№'.$d->id.' · '.($d->payload['recipient'] ?? 'без адресата')])->all();
                })->required()->live(),
                Select::make('country')->label('Подтверждённая страна')->options(['belarus' => 'Беларусь', 'foreign' => 'Другая страна'])->visible(fn (Get $get) => $get('mode') === 'country')->required(fn (Get $get) => $get('mode') === 'country'),
                Select::make('product_id')->label('Исходная цена за единицу')->options(function (Get $get, CrmMailThread $record): array {
                    $case = OfficeAssistantCase::where('mail_thread_id', $record->id)->firstOrFail();
                    return collect($case->payload['supplier_replies'][(string) $get('draft_id')]['confirmations'] ?? [])->mapWithKeys(fn ($q, $id) => [$id => ($q['sku'] ?? $id).' · '.($q['original_amount'] ?? '?').' '.($q['original_currency'] ?? 'валюта не указана').' · входящее №'.($q['message_id'] ?? '?')])->all();
                })->visible(fn (Get $get) => $get('mode') === 'conversion')->required(fn (Get $get) => $get('mode') === 'conversion'),
                TextInput::make('rate')->label('Подтверждённый курс: BYN за 1 единицу валюты')->numeric()->gt(0)->visible(fn (Get $get) => $get('mode') === 'conversion')->required(fn (Get $get) => $get('mode') === 'conversion'),
                TextInput::make('amount')->label('Подтверждённая итоговая цена за единицу в BYN')->numeric()->gt(0)->visible(fn (Get $get) => $get('mode') === 'conversion')->required(fn (Get $get) => $get('mode') === 'conversion'),
                Textarea::make('evidence')->label('Источник и основание подтверждения')->minLength(5)->maxLength(500)->required(),
            ])->modalSubmitActionLabel('Сохранить внутреннее подтверждение')
            ->action(function (CrmMailThread $record, array $data): void {
                $case = OfficeAssistantCase::where('mail_thread_id', $record->id)->firstOrFail();
                try {
                    $workflow = app(AssistantWorkflow::class);
                    if ($data['mode'] === 'country') {
                        $workflow->confirmSupplierCountry($case->id, (int) $data['version'], (int) $data['draft_id'], $data['country'], $data['evidence'], auth()->user());
                    } elseif ($data['mode'] === 'conversion') {
                        $workflow->confirmSupplierConversion($case->id, (int) $data['version'], $data['fingerprint'], (int) $data['draft_id'], (int) $data['product_id'], (float) $data['rate'], (float) $data['amount'], $data['evidence'], auth()->user());
                    } else {
                        throw new RuntimeException('Выберите вид проверки.');
                    }
                    Notification::make()->success()->title('Подтверждение сохранено. Проверьте запрос или выберите комплект')->body('Ничего не отправлено. Счёт не выпущен.')->send();
                } catch (RuntimeException $e) {
                    Notification::make()->warning()->title('Нужна проверка')->body($e->getMessage())->send();
                }
            });
    }

    public static function review(): Action
    {
        return Action::make('reviewVirtualAssistant')->label('Проверить подготовленное')->icon('heroicon-o-document-check')
            ->visible(fn (CrmMailThread $record): bool => config('office_assistant.enabled') && OfficeAssistantCase::where('mail_thread_id', $record->id)->exists() && ! app(AssistantConversationGuard::class)->inspect($record))
            ->modalHeading('Проверка черновика — без отправки')->modalWidth('4xl')
            ->schema([
                Select::make('draft_id')->label('Черновик')->options(fn (CrmMailThread $record) => OfficeAssistantDraft::whereHas('officeCase', fn ($q) => $q->where('mail_thread_id', $record->id))->where('state', 'review')->whereIn('kind', ['supplier_request', 'customer_mail'])->get()->mapWithKeys(fn ($d) => [$d->id => match ($d->kind) {
                    'supplier_request' => 'Запрос поставщику','invoice' => 'Черновик счёта',default => 'Письмо клиенту'
                }.' №'.$d->id]))->live()->required()
                    ->afterStateUpdated(fn ($state, Set $set) => $set('version', OfficeAssistantDraft::find($state)?->version)),
                Hidden::make('version')->required(),
                Checkbox::make('sign_as_self')->label('Подписать письмо моим именем')->default(false)->helperText('По умолчанию — отдел продаж или отдел закупок KOTLOV.BY.'),
                Placeholder::make('preview')->label('Адресат и содержание')->content(function (Get $get, CrmMailThread $record): string|HtmlString {
                    $draft = OfficeAssistantDraft::whereHas('officeCase', fn ($q) => $q->where('mail_thread_id', $record->id))->find($get('draft_id'));
                    if (! $draft) {
                        return 'Выберите черновик.';
                    }

                    return new HtmlString(view('filament.infolists.virtual-assistant-draft', ['draft' => $draft])->render());
                }),
            ])
            ->modalSubmitActionLabel('Подтвердить почтовый черновик в CRM')
            ->action(function (array $data, CrmMailThread $record): void {
                $draft = OfficeAssistantDraft::whereHas('officeCase', fn ($q) => $q->where('mail_thread_id', $record->id))->findOrFail($data['draft_id']);
                if ($draft->kind === 'invoice') {
                    Notification::make()->warning()->title('Это предложение счёта для проверки')->body('Проверьте продавца, реквизиты, НДС и доставку. Выпуск документа выполняется штатным действием CRM.')->send();

                    return;
                }
                $mail = app(AssistantWorkflow::class)->approveMailDraft($draft->id, (int) $data['version'], auth()->user(), (bool) ($data['sign_as_self'] ?? false));
                Notification::make()->success()->title('Почтовый черновик готов')->body('Письмо не отправлено. Отправка — отдельным действием в карточке черновика.')->actions([Action::make('openDraft')->label('Открыть черновик')->url(url('/admin/crm-mail-threads/'.$mail->id))])->send();
            });
    }
}
