<?php

namespace App\Filament\Resources\YandexShipments\Pages;

use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\YandexShipments\YandexShipmentResource;
use App\Models\Order;
use App\Services\Shipping\YandexDeliveryConnection;
use App\Services\Shipping\YandexDeliveryException;
use App\Services\Shipping\YandexDeliverySettings;
use App\Services\Shipping\YandexDeliveryTariffs;
use App\Services\Shipping\YandexQuickCalculator;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class ListYandexShipments extends ListRecords
{
    protected static string $resource = YandexShipmentResource::class;

    #[Locked]
    public ?array $checkResult = null;

    protected string $view = 'filament.resources.yandex-shipments.index';

    public ?array $calculatorData = [];

    #[Locked]
    public string $screen = 'calculator';

    #[Locked]
    public ?array $quickQuote = null;

    public function mount(): void
    {
        parent::mount();
        $this->calculatorForm->fill(['pickup_point' => 'warehouse', 'tariff' => 'express', 'cargo_type' => 'van', 'cargo_loaders' => 0, 'quantity' => 1]);
    }

    public function showScreen(string $screen): void
    {
        abort_unless(in_array($screen, ['calculator', 'history'], true), 422);
        $this->screen = $screen;
    }

    public function updatedCalculatorData(): void
    {
        $this->quickQuote = null;
    }

    public function calculatorForm(Schema $schema): Schema
    {
        return $schema->statePath('calculatorData')->components([
            Section::make('Быстрый расчёт')->description('Узнайте цену без заказа, телефона покупателя и создания заявки.')->columns(3)->schema([
                Select::make('pickup_point')->label('Откуда')->live()->options(collect(YandexDeliverySettings::PICKUP_POINTS)->mapWithKeys(fn ($p, $key) => [$key => $p['name'].' — '.$p['address']])->all())->required(),
                Textarea::make('destination')->label('Куда доставить — город, улица, дом')->live(onBlur: true)->required()->minLength(8)->maxLength(500)->rows(1)->columnSpan(2),
                Select::make('tariff')->label('Тариф')->options(['courier' => 'Курьер — до 10 кг', 'express' => 'Экспресс — до 20 кг', 'cargo' => 'Грузовой — до 1400 кг'])->required()->live(),
                Select::make('cargo_type')->label('Кузов')->options(YandexDeliveryTariffs::cargoOptions())->visible(fn (Get $get) => $get('tariff') === 'cargo')->required()->live(),
                Select::make('cargo_loaders')->label('Грузчики')->live()->options([0 => 'Не нужны', 1 => 'Один', 2 => 'Два'])->visible(fn (Get $get) => $get('tariff') === 'cargo'),
                TextInput::make('weight')->label('Вес одного места, кг')->numeric()->minValue(0.01)->maxValue(1400)->required()->live(onBlur: true),
                TextInput::make('quantity')->label('Одинаковых мест')->numeric()->integer()->minValue(1)->maxValue(50)->required()->live(onBlur: true),
                TextInput::make('length')->label('Длина упаковки, см')->numeric()->minValue(1)->maxValue(380)->required()->live(onBlur: true),
                TextInput::make('width')->label('Ширина, см')->numeric()->minValue(1)->maxValue(180)->required()->live(onBlur: true),
                TextInput::make('height')->label('Высота, см')->numeric()->minValue(1)->maxValue(180)->required()->live(onBlur: true),
                View::make('filament.resources.yandex-shipments.quick-tariff-help')->viewData(fn (Get $get) => [
                    'tariff' => $get('tariff') ?: 'express', 'cargoType' => $get('cargo_type') ?: 'van',
                    'packages' => [collect(['weight', 'quantity', 'length', 'width', 'height'])->mapWithKeys(fn ($key) => [$key => $get($key)])->all()],
                ])->columnSpanFull(),
            ]),
        ]);
    }

    public function calculate(): void
    {
        $this->quickQuote = null;
        try {
            $data = $this->calculatorForm->getState();
            $input = array_intersect_key($data, array_flip(['pickup_point', 'destination', 'tariff', 'cargo_type', 'cargo_loaders']));
            $input['packages'] = [array_intersect_key($data, array_flip(['weight', 'quantity', 'length', 'width', 'height']))];
            $this->quickQuote = app(YandexQuickCalculator::class)->calculate($input, auth()->user());
        } catch (YandexDeliveryException|ValidationException $error) {
            Notification::make()->danger()->title('Не удалось рассчитать стоимость')->body($error instanceof ValidationException ? $error->validator->errors()->first() : $error->getMessage())->send();
        }
    }

    public function prepareOrderAction(): Action
    {
        return Action::make('prepareOrder')->label('Оформить из этого расчёта')->icon('heroicon-o-arrow-right')
            ->visible(fn () => $this->quickQuote !== null)
            ->modalHeading('Продолжить оформление по заказу')
            ->modalDescription('Подставим параметры расчёта и проверим цену для выбранного заказа. Заявка у Яндекса пока не создаётся; вызов курьера потребует отдельного подтверждения.')
            ->modalSubmitActionLabel('Продолжить оформление')
            ->schema([
                Select::make('order_id')->label('Заказ CRM')->required()->searchable()->live()
                    ->getSearchResultsUsing(fn (string $search) => OrderResource::getEloquentQuery()->where('number', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%')->latest('id')->limit(30)->get()->filter(fn (Order $o) => OrderResource::canEdit($o))->pluck('number', 'id')->all())
                    ->getOptionLabelUsing(function ($value) {
                        $order = OrderResource::getEloquentQuery()->find($value);

                        return $order && OrderResource::canEdit($order) ? $order->number : null;
                    })
                    ->afterStateUpdated(function ($state, Set $set): void {
                        $order = OrderResource::getEloquentQuery()->find($state);
                        if ($order && OrderResource::canEdit($order)) {
                            $set('recipient_name', $order->customer_name);
                            $set('recipient_phone', $order->customer_phone);
                        }
                    }),
                TextInput::make('recipient_name')->label('Получатель')->required()->maxLength(150),
                TextInput::make('recipient_phone')->label('Телефон получателя')->tel()->required()->maxLength(30),
                Section::make('Уточнить адрес')->collapsed()->schema([
                    TextInput::make('porch')->label('Подъезд')->maxLength(30), TextInput::make('floor')->label('Этаж')->maxLength(30),
                    TextInput::make('flat')->label('Квартира / офис')->maxLength(30), Textarea::make('comment')->label('Пожелания для курьера')->maxLength(1500),
                ]),
            ])
            ->action(function (array $data, Action $action): void {
                try {
                    if (! $this->quickQuote) {
                        throw ValidationException::withMessages(['calculator' => 'Сначала рассчитайте стоимость.']);
                    }
                    $record = app(YandexQuickCalculator::class)->prepare(Order::findOrFail($data['order_id']), $this->quickQuote, $data, auth()->user());
                    $this->redirect(YandexShipmentResource::getUrl('view', ['record' => $record]));
                } catch (YandexDeliveryException|ValidationException $error) {
                    Notification::make()->danger()->title('Оформление не продолжено')->body($error instanceof ValidationException ? $error->validator->errors()->first() : $error->getMessage())->send();
                    $action->halt();
                }
            });
    }

    private function canManageConnection(): bool
    {
        $user = auth()->user()?->fresh();

        return $user?->is_active && $user->isAdmin();
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Расчёт по заказу')->color('gray'),
            ActionGroup::make([
                \App\Filament\Actions\YandexMapsKeyAction::make(),
                Action::make('connection')->label('Настройки подключения')->icon('heroicon-o-key')
                    ->authorize(fn (): bool => $this->canManageConnection())
                    ->modalDescription('Токен хранится зашифрованным. Поле можно оставить пустым, чтобы сохранить прежний. Точка ниже используется для проверки API; точку забора каждого заказа выбирайте в его расчёте.')
                    ->modalSubmitActionLabel('Сохранить')
                    ->fillForm(function (): array {
                        abort_unless($this->canManageConnection(), 403);

                        return ['token' => '', 'pickup_point' => app(YandexDeliverySettings::class)->summary()['pickup_point']];
                    })
                    ->schema([
                        Select::make('pickup_point')->label('Точка забора для проверки подключения')
                            ->options(collect(YandexDeliverySettings::PICKUP_POINTS)->mapWithKeys(fn ($p, $key) => [$key => $p['name'].' — '.$p['address'].' · '.$p['phone']])->all())->required(),
                        TextInput::make('token')->label('API-токен Яндекс Доставки')->password()->autocomplete('new-password')->maxLength(4096)
                            ->required(fn (): bool => ! app(YandexDeliverySettings::class)->summary()['configured']),
                    ])
                    ->action(function (array $data): void {
                        abort_unless($this->canManageConnection(), 403);
                        try {
                            app(YandexDeliverySettings::class)->save($data['token'] ?? null, $data['pickup_point']);
                            $this->checkResult = null;
                            Notification::make()->success()->title('Настройки сохранены')->send();
                        } catch (\RuntimeException $error) {
                            Notification::make()->danger()->title($error->getMessage())->send();
                        }
                    }),
                Action::make('checkConnection')->label('Проверить API')->icon('heroicon-o-signal')
                    ->authorize(fn (): bool => $this->canManageConnection())
                    ->action(fn () => $this->checkConnection()),
            ])->label('Подключение')->icon('heroicon-o-cog-6-tooth')->button()->color('gray')->visible(fn (): bool => $this->canManageConnection()),
        ];
    }

    public function checkConnection(): void
    {
        abort_unless($this->canManageConnection(), 403);
        $this->checkResult = null;
        try {
            $this->checkResult = app(YandexDeliveryConnection::class)->check();
            $point = app(YandexDeliverySettings::class)->summary();
            $message = $point['name'].' — '.$point['address'].'. '.($this->checkResult['tariffs'] ? 'Тарифы: '.implode(', ', $this->checkResult['tariffs']).'.' : 'Яндекс ответил, но доступные тарифы для точки не перечислил.');
            Notification::make()->success()->title('Проверка API завершена')->body($message.' Заявка не создавалась, курьер не вызван.')->persistent()->send();
        } catch (\RuntimeException $error) {
            Notification::make()->danger()->title($error->getMessage())->send();
        }
    }
}
