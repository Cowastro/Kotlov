<?php

namespace App\Filament\Resources\YandexShipments\Pages;

use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\YandexShipments\YandexShipmentResource;
use App\Services\Shipping\YandexDeliveryException;
use App\Services\Shipping\YandexShipmentWorkflow;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;

class ViewYandexShipment extends ViewRecord
{
    protected static string $resource = YandexShipmentResource::class;

    public function getTitle(): string
    {
        return ($this->record->claim_id ? 'Заявка Яндекс Доставки · ' : 'Расчёт Яндекс Доставки · ').$this->record->order->number;
    }

    public function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Доставка')->columns(2)->schema([
                TextEntry::make('next_step')->label('Что дальше')->state(fn () => $this->nextStep())->columnSpanFull(),
                TextEntry::make('order.number')->label('Заказ')->url(fn () => OrderResource::getUrl('view', ['record' => $this->record->order])),
                TextEntry::make('status')->label('Этап')->formatStateUsing(fn () => $this->record->label())->badge(),
                TextEntry::make('quote_price')->label('Предварительный расчёт')->money('BYN')->placeholder('—'),
                TextEntry::make('price')->label('Предложение / тариф Яндекса')->money('BYN')->placeholder('—'),
                TextEntry::make('final_price')->label('Фактическая стоимость Яндекса')->money('BYN')->placeholder('Пока не рассчитана'),
                TextEntry::make('last_checked_at')->label('Последнее обновление (Минск)')->dateTime('d.m.Y H:i:s', 'Europe/Minsk')->placeholder('—'),
                TextEntry::make('offer_expires_at')->label('Подтвердить до (Минск)')->dateTime('d.m.Y H:i', 'Europe/Minsk')->placeholder('—'),
                TextEntry::make('claim_id')->label('Номер заявки Яндекса')->copyable()->placeholder('Ещё не создана'),
                TextEntry::make('operation')->label('Последняя операция')->formatStateUsing(fn ($state) => $state ? 'Результат уточняется — обновите статус' : '—')->placeholder('—'),
                TextEntry::make('fit_warning')->label('Груз не помещается')->state('Яндекс отклонил габариты или вес. Измените тариф или размер кузова; вызов курьера заблокирован.')->color('danger')->visible(fn () => (bool) ($this->record->details['not_fit_in_car'] ?? false)),
                TextEntry::make('error_code')->label('Проверка')->formatStateUsing(fn ($state) => $state ? 'Последний запрос не подтверждён. Обновите статус; не создавайте другую заявку.' : '—')->placeholder('—'),
                TextEntry::make('tracking_url')->label('Отслеживание курьера')->formatStateUsing(fn ($state) => $state ? 'Открыть карту курьера' : '—')
                    ->url(fn ($state) => app(YandexShipmentWorkflow::class)->safeLink($state) ? $state : null)->openUrlInNewTab()->placeholder('Пока недоступно'),
            ]),
            Section::make('Маршрут и груз')->schema([
                TextEntry::make('route')->hiddenLabel()->state(fn () => collect($this->record->payload['route_points'])->map(fn ($p) => ($p['type'] === 'source' ? 'Забрать: ' : 'Доставить: ').$p['address']['fullname'].' · '.$p['contact']['name'].' · '.$p['contact']['phone'])->implode("\n"))->extraAttributes(['class' => 'whitespace-pre-line']),
                TextEntry::make('resolved_route')->label('Адреса, распознанные Яндексом')->state(fn () => collect($this->record->details['resolved_route'] ?? [])->pluck('address')->filter()->implode(' → '))->placeholder('Появятся после оценки заявки'),
                TextEntry::make('cargo')->hiddenLabel()->state(fn () => collect($this->record->payload['items'])->map(fn ($i) => $i['title'].' · '.$i['quantity'].' мест · '.$i['weight'].' кг/место · '.implode(' × ', array_map(fn ($v) => round($v * 100, 1), $i['size'])).' см')->implode("\n"))->extraAttributes(['class' => 'whitespace-pre-line']),
                TextEntry::make('payer')->hiddenLabel()->state('Товар оплачен заранее. Доставку оплачиваем с корпоративного баланса; Яндекс не принимает деньги за товар.'),
            ]),
            Section::make('Курьер и отмена')->columns(2)->schema([
                TextEntry::make('details.courier.courier_name')->label('Курьер')->placeholder('Ещё не назначен'),
                TextEntry::make('car')->label('Автомобиль')->state(fn () => collect($this->record->details['courier'] ?? [])->except('courier_name')->implode(' · '))->placeholder('—'),
                TextEntry::make('cancel_preview')->label('Последние условия отмены')->state(fn () => isset($this->record->details['cancel_preview']) ? match ($this->record->details['cancel_preview']['state']) {
                    'free' => 'Бесплатно','paid' => 'Платно: '.$this->record->details['cancel_preview']['price'].' BYN',default => 'Через поддержку Яндекса'
                } : 'Нажмите «Условия отмены»'),
            ]),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('editQuote')->label(fn () => $this->record->claim_id ? 'Изменить заявку' : 'Изменить расчёт')->url(fn () => YandexShipmentResource::getUrl('edit', ['record' => $this->record]))->visible(fn () => YandexShipmentResource::canEdit($this->record)),
            $this->action('createClaim', 'Создать заявку без вызова курьера')->label(fn () => in_array($this->record->status, ['creating', 'create_uncertain'], true) ? 'Уточнить результат создания' : 'Создать заявку без вызова курьера')->visible(fn () => ! $this->record->claim_id && in_array($this->record->status, ['quoted', 'creating', 'create_uncertain'], true))
                ->modalDescription('Создаём заявку у Яндекса для получения окончательного предложения. Курьер будет вызван отдельной кнопкой после проверки стоимости. Повтор при неясном результате использует ту же заявку.')
                ->schema([Checkbox::make('goods_ready')->label(fn () => in_array($this->record->status, ['creating', 'create_uncertain'], true) ? 'Получить результат той же заявки без вызова курьера' : 'Весь товар оплачен, собран и готов к передаче')->accepted()->required()])
                ->action(fn (array $data, Action $action) => $this->run($action, fn ($w) => $w->create($this->record, auth()->user(), (bool) ($data['goods_ready'] ?? false)))),
            $this->action('refreshClaim', 'Обновить статус')->visible(fn () => filled($this->record->claim_id))->action(fn (Action $action) => $this->run($action, fn ($w) => $w->refresh($this->record, auth()->user()))),
            $this->action('acceptClaim', 'Вызвать курьера')->visible(fn () => $this->record->status === 'ready_for_approval')->disabled(fn () => (bool) ($this->record->details['not_fit_in_car'] ?? false))->requiresConfirmation()
                ->modalDescription(fn () => 'Стоимость с нашего баланса: '.$this->record->price.' BYN. Маршрут: '.collect($this->record->details['resolved_route'] ?? [])->pluck('address')->filter()->implode(' → ').'. Проверьте адрес, груз и время. Подтверждение запускает поиск настоящего курьера.')
                ->fillForm(fn () => ['expected_version' => $this->record->version, 'expected_price' => $this->record->price])
                ->schema([Hidden::make('expected_version')->required(), Hidden::make('expected_price')->required()])
                ->action(fn (array $data, Action $action) => $this->run($action, fn ($w) => $w->accept($this->record, auth()->user(), (int) $data['expected_version'], (string) $data['expected_price']))),
            $this->action('tracking', 'Получить ссылку отслеживания')->visible(fn () => filled($this->record->claim_id) && ! $this->record->terminal())
                ->action(fn (Action $action) => $this->run($action, fn ($w) => $w->tracking($this->record, auth()->user()))),
            $this->action('driverPhone', 'Телефон курьера')->visible(fn () => filled($this->record->claim_id) && ! $this->record->terminal())
                ->modalContent(fn () => $this->providerModal('contact', fn () => app(YandexShipmentWorkflow::class)->driver($this->record, auth()->user())))->modalSubmitAction(false),
            $this->action('confirmationCode', 'Код передачи товара')->visible(fn () => in_array($this->record->status, ['ready_for_pickup_confirmation', 'ready_for_return_confirmation'], true))
                ->modalDescription('Назовите код только после фактической передачи товара курьеру или приёма возврата на складе.')
                ->modalContent(fn () => $this->providerModal('confirmation', fn () => app(YandexShipmentWorkflow::class)->confirmation($this->record, auth()->user())))->modalSubmitAction(false),
            $this->action('cancelInfo', 'Условия отмены')->visible(fn () => filled($this->record->claim_id) && ! $this->record->terminal())
                ->action(fn (Action $action) => $this->run($action, fn ($w) => $w->cancellation($this->record, auth()->user()))),
            $this->action('cancelClaim', 'Отменить доставку')->color('danger')->requiresConfirmation()
                ->visible(fn () => filled($this->record->claim_id) && ! $this->record->terminal() && in_array($this->record->details['cancel_preview']['state'] ?? null, ['free', 'paid'], true))
                ->modalDescription(fn () => ($this->record->details['cancel_preview']['state'] === 'paid' ? 'Платная отмена: '.$this->record->details['cancel_preview']['price'].' BYN.' : 'Бесплатная отмена.').' Перед отменой повторно проверим условия; при изменении списания потребуется новое подтверждение.')
                ->fillForm(fn () => ['cancel_state' => $this->record->details['cancel_preview']['state'], 'cancel_price' => $this->record->details['cancel_preview']['price']])
                ->schema([Hidden::make('cancel_state')->required(), Hidden::make('cancel_price')->required()])
                ->action(fn (array $data, Action $action) => $this->run($action, fn ($w) => $w->cancel($this->record, auth()->user(), $data['cancel_state'], (string) $data['cancel_price']))),
            $this->action('closeDraft', 'Закрыть расчёт')->color('gray')->requiresConfirmation()->visible(fn () => $this->record->editable())
                ->action(fn (Action $action) => $this->run($action, fn ($w) => $w->closeDraft($this->record, auth()->user()))),
        ];
    }

    private function nextStep(): string
    {
        if (! $this->record->claim_id) {
            if ($this->record->status === 'closed') {
                return 'Расчёт закрыт. Для новой доставки откройте быстрый расчёт или расчёт по заказу.';
            }
            if (in_array($this->record->status, ['creating', 'create_uncertain'], true)) {
                return 'Результат создания ещё не подтверждён. Нажмите «Уточнить результат создания» — повторную заявку оформлять не нужно.';
            }
            if (in_array($this->record->status, ['draft', 'create_rejected'], true)) {
                return 'Нужно уточнить параметры. Откройте «Изменить расчёт» и получите стоимость заново.';
            }
            if ($this->record->quoted_at?->lt(now()->subMinutes(10))) {
                return 'Цена устарела. Нажмите «Изменить расчёт» и пересчитайте стоимость перед оформлением.';
            }

            return $this->record->order->payment_status !== 'paid'
                ? 'Это только расчёт. Для оформления сначала подтвердите оплату товара в заказе, затем подготовьте его к передаче.'
                : 'Это расчёт, доставка ещё не оформлена. Проверьте маршрут, контакты и груз. Когда товар собран, нажмите «Создать заявку без вызова курьера».';
        }
        if ($this->record->terminal()) {
            return 'Заявка закрыта. Итоговый этап и стоимость указаны ниже.';
        }

        return match ($this->record->status) {
            'ready_for_approval' => 'Заявка создана. Проверьте окончательную цену и подтвердите вызов курьера отдельной кнопкой.',
            'new', 'estimating' => 'Заявка создана. Яндекс уточняет стоимость — обновите статус перед вызовом курьера.',
            default => 'Следите за текущим этапом доставки. Телефон и код передачи появятся при готовности курьера.',
        };
    }

    private function action(string $name, string $label): Action
    {
        return Action::make($name)->label($label)->authorize(fn () => YandexShipmentResource::canOperate($this->record));
    }

    private function providerModal(string $key, callable $call): View
    {
        try {
            return view('filament.resources.yandex-shipments.provider-details', [$key => $call()]);
        } catch (YandexDeliveryException|ValidationException $error) {
            return view('filament.resources.yandex-shipments.provider-details', ['message' => $error instanceof ValidationException ? $error->validator->errors()->first() : $error->getMessage()]);
        }
    }

    private function run(Action $action, callable $call): void
    {
        try {
            $call(app(YandexShipmentWorkflow::class));
            $this->record->refresh();
            Notification::make()->success()->title('Заявка обновлена')->send();
        } catch (YandexDeliveryException|ValidationException $error) {
            $this->record->refresh();
            Notification::make()->danger()->title('Действие не завершено')->body($error instanceof ValidationException ? $error->validator->errors()->first() : $error->getMessage())->send();
            $action->halt();
        }
    }
}
