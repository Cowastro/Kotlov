<?php

namespace App\Filament\Resources\Orders\Actions;

use App\Filament\Resources\Orders\OrderResource;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Services\Orders\CustomerOrderReturns;
use App\Services\Orders\CustomerReturnAccess;
use App\Services\Orders\CustomerReturnReceipt;
use App\Services\Orders\CustomerReturnSeller;
use App\Services\Orders\CustomerReturnSms;
use App\Services\Shipping\EvropochtaRecipient;
use App\Services\Shipping\EvropochtaShipmentException;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use RuntimeException;

class ManageCustomerReturn
{
    public static function shareLink(): Action
    {
        return Action::make('shareCustomerReturnLink')
            ->label('Ссылка на возврат')->icon('heroicon-o-link')
            ->authorize(fn (Order $record): bool => OrderResource::canEdit($record))
            ->visible(fn (Order $record): bool => OrderReturn::allowsRequest($record) && filled($record->evropochta_tracking_number))
            ->modalHeading('Ссылка для клиента')
            ->modalDescription('Ссылка действует 24 часа. Передайте её покупателю в вашем диалоге.')
            ->modalContent(fn (Order $record) => view('filament.resources.orders.customer-return-link', [
                'url' => app(CustomerReturnAccess::class)->managerLink($record),
            ]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Закрыть');
    }

    public static function sendLink(): Action
    {
        return Action::make('sendCustomerReturnSms')
            ->label('Отправить ссылку по СМС')->icon('heroicon-o-chat-bubble-left-ellipsis')
            ->authorize(fn (Order $record): bool => OrderResource::canEdit($record))
            ->visible(fn (Order $record): bool => app(CustomerReturnAccess::class)->canShare($record) && filled($record->customer_phone))
            ->requiresConfirmation()
            ->modalDescription(fn (Order $record): string => 'Отправим ссылку на форму возврата на номер '.$record->customer_phone.' из заказа.')
            ->modalSubmitActionLabel('Отправить СМС')
            ->action(function (Order $record, CustomerReturnSms $sms, Action $action): void {
                try {
                    $sms->send($record);
                } catch (RuntimeException $error) {
                    Notification::make()->danger()->title($error->getMessage())->send();
                    $action->halt();
                }
                $record->unsetRelation('statusSms');
                Notification::make()->success()->title('СМС принято сервисом отправки')->send();
            });
    }

    public static function bankDetails(): Action
    {
        return Action::make('customerReturnBankDetails')->label('Реквизиты для выплаты')
            ->authorize(fn (Order $record): bool => OrderResource::canEdit($record))
            ->visible(fn (Order $record): bool => $record->latestCustomerReturn?->status === 'received'
                && filled($record->latestCustomerReturn->getRawOriginal('refund_bank_details')))
            ->modalDescription('Сверьте получателя с заявкой и согласованным способом возврата.')
            ->modalContent(fn (Order $record) => view('filament.resources.orders.customer-return-bank-details', [
                'details' => $record->latestCustomerReturn->refund_bank_details,
            ]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Закрыть');
    }

    public static function issueLabel(): Action
    {
        return self::action('createReturnLabel', 'Оформить обратную посылку', 'requested')
            ->modalDescription('Европочта создаст отправление на Селицкого без наложенного платежа. После подтверждения трек и этикетка появятся в заказе клиента.')
            ->fillForm(function (Order $record): array {
                $request = $record->latestCustomerReturn;
                $contact = EvropochtaRecipient::defaults($record);
                $parcel = $record->evropochta_quote['parcel'] ?? [];

                return [
                    'return_id' => $request?->id, 'branch_id' => $request?->branch_id ?? ($record->evropochta_quote['store_id_finish'] ?? null),
                    'sender_name' => $contact['receiver_name'], 'sender_surname' => $contact['receiver_surname'],
                    'sender_phone' => $contact['receiver_phone_number'],
                ] + array_intersect_key($parcel, array_flip(['weight', 'length', 'width', 'height']));
            })
            ->schema([
                Hidden::make('return_id')->required()->rule('integer'),
                Select::make('branch_id')->label('Отделение, куда клиент сдаст посылку')->searchable()->required()
                    ->options(fn (CustomerOrderReturns $returns): array => $returns->branches()),
                Select::make('shipment_payer')->label('Кто оплачивает пересылку')->required()
                    ->options([1 => 'KOTLOV', 0 => 'Покупатель']),
                Grid::make(2)->schema([
                    TextInput::make('sender_name')->label('Имя покупателя')->required()->minLength(2)->maxLength(100),
                    TextInput::make('sender_surname')->label('Фамилия покупателя')->required()->minLength(2)->maxLength(100),
                    TextInput::make('sender_phone')->label('Телефон покупателя')->tel()->required()->maxLength(30),
                    TextInput::make('sender_address')->label('Адрес покупателя')->required()->maxLength(255),
                    TextInput::make('sender_house')->label('Номер дома покупателя')->required()->maxLength(40),
                    TextInput::make('receiver_name')->label('Имя получателя от KOTLOV')->required()->minLength(2)->maxLength(100),
                    TextInput::make('receiver_surname')->label('Фамилия получателя от KOTLOV')->required()->minLength(2)->maxLength(100),
                    TextInput::make('receiver_phone_number')->label('Телефон получателя от KOTLOV')->tel()->required()->maxLength(30),
                    TextInput::make('weight')->label('Вес в упаковке, кг')->numeric()->minValue(0.01)->maxValue(100)->required(),
                    TextInput::make('length')->label('Длина коробки, см')->numeric()->minValue(1)->maxValue(600)->required(),
                    TextInput::make('width')->label('Ширина коробки, см')->numeric()->minValue(1)->maxValue(600)->required(),
                    TextInput::make('height')->label('Высота коробки, см')->numeric()->minValue(1)->maxValue(600)->required(),
                ]),
            ])
            ->action(function (Order $record, array $data, CustomerOrderReturns $returns, Action $action): void {
                try {
                    $returns->createLabel($record, (int) $data['return_id'], $data, auth()->id());
                } catch (EvropochtaShipmentException $error) {
                    Notification::make()->danger()->title($error->getMessage())->send();
                    $action->halt();
                }
                self::refresh($record, 'Обратная посылка оформлена');
            });
    }

    public static function mark(string $next, string $label, string $from): Action
    {
        $fields = match ($next) {
            'received' => self::receiptFields(),
            'refunded' => [
                Checkbox::make('refund_confirmed')->label('Бухгалтерия подтвердила возврат денег покупателю')->accepted()->required(),
                TextInput::make('refund_amount')->label('Возвращено, BYN')->numeric()->minValue(0.01)->step(0.01)->required(),
                TextInput::make('refund_reference')->label('Номер платёжного документа')->required()->maxLength(255),
            ],
            default => [Textarea::make('resolution')->label('Причина для покупателя')->required()->maxLength(1500)],
        };

        return self::action('markCustomerReturn'.ucfirst($next), $label, $from)
            ->color(in_array($next, ['rejected', 'closed'], true) ? 'gray' : 'primary')
            ->modalDescription(fn (Order $record): ?string => match ($next) {
                'received' => app(CustomerReturnSeller::class)->description($record),
                'refunded' => 'Продавец по сохранённому акту: '.($record->latestCustomerReturn?->receipt_seller['short_name'] ?? 'акт ещё не оформлен').'. Бухгалтерия сверяет плательщика с исходной оплатой.',
                default => null,
            })
            ->fillForm(fn (Order $record): array => ['return_id' => $record->latestCustomerReturn?->id, 'refund_amount' => $record->latestCustomerReturn?->receipt_refund_amount])
            ->schema([Hidden::make('return_id')->required()->rule('integer'), ...$fields])
            ->action(function (Order $record, array $data, CustomerOrderReturns $returns) use ($next, $label): void {
                $returns->resolve($record, (int) $data['return_id'], $next, $data, auth()->id());
                self::refresh($record, $label);
            });
    }

    public static function receipt(): Action
    {
        return self::action('createCustomerReturnReceipt', 'Оформить акт приёма', 'received')
            ->visible(fn (Order $record): bool => $record->latestCustomerReturn?->status === 'received'
                && ! $record->latestCustomerReturn->receipt_path)
            ->modalDescription(fn (Order $record): string => app(CustomerReturnSeller::class)->description($record).' Для ранее принятого товара дата фактического приёма останется прежней.')
            ->fillForm(fn (Order $record): array => ['return_id' => $record->latestCustomerReturn?->id])
            ->schema([Hidden::make('return_id')->required()->rule('integer'), ...self::receiptFields()])
            ->action(function (Order $record, array $data, CustomerReturnReceipt $receipts): void {
                $receipts->record($record, (int) $data['return_id'], $data, auth()->id(), receive: false);
                self::refresh($record, 'Акт приёма сохранён');
            });
    }

    public static function instructions(): Action
    {
        return Action::make('customerReturnInstructions')->label('Как оформить возврат')
            ->icon('heroicon-o-book-open')
            ->authorize(fn (Order $record): bool => OrderResource::canEdit($record))
            ->modalHeading('Инструкция менеджеру: возврат товара')
            ->modalContent(fn () => view('filament.resources.orders.customer-return-instructions'))
            ->modalSubmitAction(false)->modalCancelActionLabel('Закрыть');
    }

    private static function receiptFields(): array
    {
        return [
            Checkbox::make('receipt_confirmed')->label('Все товары из заявки фактически приняты и осмотрены')->accepted()->required(),
            Textarea::make('receipt_notes')->label('Состояние, комплектность, серийные номера и основание суммы')
                ->helperText('Укажите результат осмотра и расчёт суммы, включая согласованные расходы. Если количество отличается от заявки, сначала разберите расхождение.')
                ->required()->maxLength(1500),
            TextInput::make('receipt_refund_amount')->label('Согласовано к возврату, BYN')
                ->helperText('Сохранится в акте. Ноль — если возврат денег не согласован. Кнопка не перечисляет деньги.')
                ->numeric()->minValue(0)->step(0.01)->required(),
        ];
    }

    private static function action(string $name, string $label, string $from): Action
    {
        return Action::make($name)->label($label)
            ->authorize(fn (Order $record): bool => OrderResource::canEdit($record))
            ->visible(fn (Order $record): bool => $record->latestCustomerReturn?->status === $from);
    }

    private static function refresh(Order $record, string $title): void
    {
        $record->unsetRelation('latestCustomerReturn');
        Notification::make()->success()->title($title)->send();
    }
}
