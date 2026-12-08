<?php

namespace App\Filament\Resources\YandexShipments;

use App\Filament\Resources\Orders\OrderResource;
use App\Models\Order;
use App\Models\YandexShipment;
use App\Services\Shipping\YandexDeliveryTariffs;
use App\Services\Shipping\YandexShipmentPayload;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class YandexShipmentResource extends Resource
{
    protected static ?string $model = YandexShipment::class;

    protected static ?string $slug = 'yandex-shipments';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-truck';

    protected static ?string $navigationLabel = 'Яндекс Доставка';

    protected static ?string $modelLabel = 'Доставка Яндексом';

    protected static ?string $pluralModelLabel = 'Яндекс Доставка';

    public static function getNavigationGroup(): ?string
    {
        return 'Доставки';
    }

    public static function canViewAny(): bool
    {
        $u = auth()->user()?->fresh();

        return $u?->is_active && $u->isManager();
    }

    public static function canCreate(): bool
    {
        return static::canViewAny();
    }

    public static function canView(Model $record): bool
    {
        return static::canViewAny() && $record->order && OrderResource::canView($record->order);
    }

    public static function canOperate(Model $record): bool
    {
        return static::canViewAny() && $record->order && OrderResource::canEdit($record->order);
    }

    public static function canEdit(Model $record): bool
    {
        return static::canOperate($record) && ($record->editable() || $record->amendable());
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Заказ и маршрут')->description('Предварительный расчёт не создаёт доставку и не вызывает курьера. Для отправки товар должен быть оплачен. Доставку оплачиваем с корпоративного баланса.')->columns(2)->schema([
                Select::make('order_id')->label('Заказ KOTLOV')->required()->searchable()->live()->disabledOn('edit')
                    ->getSearchResultsUsing(fn (string $search) => OrderResource::getEloquentQuery()->where('number', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%')->latest('id')->limit(30)->get()->filter(fn (Order $o) => OrderResource::canEdit($o))->pluck('number', 'id')->all())
                    ->getOptionLabelUsing(function ($value) {
                        $o = OrderResource::getEloquentQuery()->find($value);

                        return $o && OrderResource::canEdit($o) ? $o->number : null;
                    })
                    ->afterStateUpdated(function ($state, Set $set) {
                        $o = OrderResource::getEloquentQuery()->find($state);
                        if ($o && OrderResource::canEdit($o)) {
                            foreach (app(YandexShipmentPayload::class)->defaults($o) as $key => $value) {
                                $set($key, $value);
                            }
                        }
                    }),
                Select::make('pickup_point')->label('Откуда забрать')->options(['warehouse' => 'Склад — Селицкого, 23/10 · +375445041140', 'office' => 'Офис — Селицкого, 39Б · +375293512982'])->default('warehouse')->required(),
                TextInput::make('sender_name')->label('Контакт на точке забора')->required()->maxLength(100),
                TextInput::make('sender_email')->label('Email отправителя')->email()->required()->maxLength(150),
                TextInput::make('recipient_name')->label('Получатель')->required()->maxLength(150),
                TextInput::make('recipient_phone')->label('Телефон получателя')->tel()->required()->placeholder('+375291234567')->maxLength(30),
                Textarea::make('destination')->label('Город, улица и дом получателя')->helperText('Яндекс определит адрес. Квартиру, этаж и домофон укажите отдельно.')->required()->maxLength(500)->columnSpanFull(),
                TextInput::make('porch')->label('Подъезд')->maxLength(30), TextInput::make('floor')->label('Этаж')->maxLength(30), TextInput::make('flat')->label('Квартира / офис')->maxLength(30), TextInput::make('door_code')->label('Домофон')->maxLength(100),
                Textarea::make('comment')->label('Пожелания получателя для курьера')->maxLength(1500)->columnSpanFull(),
            ]),
            Section::make('Тариф и время')->columns(2)->schema([
                Select::make('tariff')->label('Тариф')->options(['courier' => 'Курьер — до 10 кг', 'express' => 'Экспресс — до 20 кг', 'cargo' => 'Грузовой — до 1400 кг'])->default('express')->required()->live(),
                Select::make('cargo_type')->label('Размер кузова')->options(YandexDeliveryTariffs::cargoOptions())->default('van')->live()->visible(fn (Get $get) => $get('tariff') === 'cargo')->required(),
                Select::make('cargo_loaders')->label('Грузчики')->options([0 => 'Не нужны', 1 => 'Один', 2 => 'Два'])->default(0)->visible(fn (Get $get) => $get('tariff') === 'cargo'),
                View::make('filament.resources.yandex-shipments.tariff-help')->viewData(fn (Get $get) => ['tariff' => $get('tariff') ?: 'express', 'cargoType' => $get('cargo_type') ?: 'van', 'packages' => $get('packages') ?: []])->columnSpanFull(),
                DateTimePicker::make('pickup_at')->label('Забрать не раньше (Минск)')->timezone('Europe/Minsk')->seconds(false)->helperText('Необязательно: оставьте пустым для ближайшего времени.'),
                Toggle::make('notify_client')->label('Уведомления Яндекса получателю')->default(true)->helperText('При настоящей доставке Яндекс может сообщать получателю о курьере. Расчёт сообщений не отправляет.'),
            ]),
            Section::make('Грузовые места')->description('Укажите реальные вес и габариты в упаковке. Одной строкой можно добавить несколько одинаковых мест.')->schema([
                Repeater::make('packages')->hiddenLabel()->minItems(1)->maxItems(30)->live(debounce: 500)->columns(3)->schema([
                    TextInput::make('title')->label('Содержимое места')->required()->maxLength(200)->columnSpanFull(),
                    TextInput::make('quantity')->label('Одинаковых мест')->numeric()->integer()->minValue(1)->maxValue(50)->required()->default(1),
                    TextInput::make('weight')->label('Вес одного места, кг')->numeric()->minValue(0.01)->maxValue(1400)->required(),
                    TextInput::make('cost_value')->label('Стоимость содержимого одного места, BYN')->numeric()->minValue(0)->required(),
                    TextInput::make('length')->label('Длина, см')->numeric()->minValue(1)->maxValue(380)->required(),
                    TextInput::make('width')->label('Ширина, см')->numeric()->minValue(1)->maxValue(180)->required(),
                    TextInput::make('height')->label('Высота, см')->numeric()->minValue(1)->maxValue(180)->required(),
                ])->addActionLabel('Добавить другое грузовое место')->reorderable(false),
            ]),
            Section::make('Уточнить точку получателя')->description('Необязательно. Заполните только если требуется уточнить расположение дома на карте.')->collapsed()->columns(2)->schema([
                TextInput::make('longitude')->label('Долгота')->numeric()->minValue(23)->maxValue(33), TextInput::make('latitude')->label('Широта')->numeric()->minValue(51)->maxValue(57),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('id')->label('Запись')->sortable(), TextColumn::make('order.number')->label('Заказ')->searchable(),
            TextColumn::make('kind')->label('Тип')->state(fn (YandexShipment $record) => $record->claim_id ? 'Заявка' : 'Расчёт')->badge(),
            TextColumn::make('status')->label('Этап')->formatStateUsing(fn ($state) => YandexShipment::LABELS[$state] ?? 'Уточняется')->badge(),
            TextColumn::make('quote_price')->label('Предварительно')->money('BYN'), TextColumn::make('price')->label('Предложение Яндекса')->money('BYN'),
            TextColumn::make('last_checked_at')->label('Проверено')->dateTime('d.m H:i', 'Europe/Minsk'),
        ])->defaultSort('id', 'desc')->filters([SelectFilter::make('status')->label('Этап')->options(YandexShipment::LABELS)])
            ->recordActions([ViewAction::make()])->toolbarActions([]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListYandexShipments::route('/'), 'create' => Pages\CreateYandexShipment::route('/create'), 'view' => Pages\ViewYandexShipment::route('/{record}'), 'edit' => Pages\EditYandexShipment::route('/{record}/edit')];
    }
}
