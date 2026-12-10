<?php

namespace App\Filament\Resources\Orders\Actions;

use App\Filament\Resources\Orders\OrderResource;
use App\Models\OneCReference;
use App\Models\User;
use App\Services\Integrations\OneCBridge\OneCOrderImport;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

final class ImportOneCOrderAction
{
    public static function make(): Action
    {
        $allowed = fn (): bool => auth()->user() instanceof User && auth()->user()->is_active && auth()->user()->isManager() && OrderResource::canCreate();
        $needsInput = function (Get $get): bool {
            $ref = self::ref($get);
            if (! $ref || app(OneCOrderImport::class)->existing($ref)) {
                return false;
            }
            try {
                app(OneCOrderImport::class)->preview($ref);

                return true;
            } catch (DomainException) {
                return false;
            }
        };

        return Action::make('importOneCOrder')->label('Добавить из 1С')->icon('heroicon-o-arrow-down-tray')
            ->visible($allowed)->authorize($allowed)->modalWidth('4xl')
            ->modalDescription('Выберите уже созданный заказ 1С. Проверьте товары и данные из комментария. Перенос создаёт только карточку CRM: не отправляет СМС, не меняет резерв и не оформляет посылку.')
            ->modalSubmitActionLabel('Перенести / открыть заказ')
            ->schema([
                Select::make('reference')->label('Заказ 1С — поиск по номеру')->searchable()->live()->required()
                    ->getSearchResultsUsing(fn (string $search): array => mb_strlen(trim($search)) < 3 ? [] : OneCReference::where('kind', 'order')->where('deletion_mark', false)
                        ->where('description', 'like', '%'.trim($search).'%')->orderByDesc('code')->limit(30)->get()->mapWithKeys(fn ($ref) => [$ref->ref_key => $ref->description.' от '.$ref->code])->all())
                    ->getOptionLabelUsing(fn ($value): ?string => OneCReference::where('kind', 'order')->where('ref_key', $value)->value('description'))
                    ->afterStateUpdated(function ($state, Set $set): void {
                        foreach (['customer_name', 'customer_phone', 'delivery_address', 'fingerprint'] as $field) {
                            $set($field, null);
                        }
                        $set('reviewed', false);
                        $ref = OneCReference::where('kind', 'order')->where('ref_key', $state)->first();
                        if (! $ref || app(OneCOrderImport::class)->existing($ref)) {
                            return;
                        }
                        try {
                            $preview = app(OneCOrderImport::class)->preview($ref);
                            foreach (['customer_name', 'customer_phone', 'delivery_address', 'fingerprint'] as $field) {
                                $set($field, $preview[$field]);
                            }
                        } catch (DomainException) {
                            // The preview below explains the blocker; nothing is imported.
                        }
                    }),
                Placeholder::make('source_preview')->label('Проверка заказа')->content(function (Get $get) {
                    $ref = self::ref($get);
                    if (! $ref) {
                        return 'Найдите заказ, например МПУТ-000806. Пустой поиск не доказывает отсутствие заказа в 1С.';
                    }
                    if ($existing = app(OneCOrderImport::class)->existing($ref)) {
                        return 'Уже перенесён: '.$existing->number.'. Нажатие откроет существующую карточку без изменений.';
                    }
                    try {
                        return view('filament.resources.orders.onec-import-preview', ['preview' => app(OneCOrderImport::class)->preview($ref), 'ref' => $ref]);
                    } catch (DomainException $e) {
                        return $e->getMessage();
                    }
                }),
                Hidden::make('fingerprint'),
                TextInput::make('customer_phone')->label('Телефон клиента для статусов и СМС')->tel()->required()->maxLength(40)->visible($needsInput)
                    ->helperText('Из комментария 1С. Проверьте номер: он сохранится в обычном поле клиента. При переносе СМС не отправляется.'),
                TextInput::make('customer_name')->label('ФИО клиента')->required()->maxLength(255)->visible($needsInput),
                Textarea::make('delivery_address')->label('Адрес из комментария — проверить')->maxLength(1000)->visible($needsInput)
                    ->helperText('Это подсказка. Отделение Европочты выбирается в карточке заказа по справочнику перевозчика.'),
                Select::make('delivery_type')->label('Доставка')->options(['evropochta' => 'Европочта', 'pickup' => 'Самовывоз'])->default('evropochta')->required()->visible($needsInput),
                Select::make('payment_type')->label('Способ оплаты — проверить')->options(['evropochta_cod' => 'Наложенный платёж Европочты', 'bank_transfer' => 'Безналичная предоплата', 'cash' => 'Наличные при самовывозе', 'card' => 'Карта при самовывозе'])->required()->visible($needsInput)
                    ->helperText('Проведение в 1С не означает оплату. Перенос не ставит отметку «Оплачен»; перед оформлением проверьте фактическую оплату.'),
                Checkbox::make('reviewed')->label('Сверил товары, суммы в BYN, телефон и данные клиента с заказом 1С')->accepted()->required()->visible($needsInput),
            ])
            ->action(function (array $data, Action $action) {
                try {
                    $order = app(OneCOrderImport::class)->create($data['reference'], $data);

                    return redirect(OrderResource::getUrl('view', ['record' => $order]));
                } catch (DomainException $e) {
                    Notification::make()->danger()->title('Заказ не перенесён')->body($e->getMessage())->send();
                    $action->halt();
                }
            });
    }

    private static function ref(Get $get): ?OneCReference
    {
        $key = $get('reference');

        return $key ? OneCReference::where('kind', 'order')->where('ref_key', $key)->first() : null;
    }
}
