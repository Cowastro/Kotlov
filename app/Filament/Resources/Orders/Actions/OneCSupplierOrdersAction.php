<?php

namespace App\Filament\Resources\Orders\Actions;

use App\Filament\Resources\OneCOrderProfiles\OneCOrderProfileResource;
use App\Models\OneCOrderProfile;
use App\Models\Order;
use App\Services\Integrations\OneCBridge\OneCOrderExport;
use App\Services\Integrations\OneCBridge\OneCReferences;
use App\Services\Integrations\OneCBridge\OneCSupplierOrderExport;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Width;
use Illuminate\Support\HtmlString;

/**
 * «Заказы поставщикам в 1С»: the lines of the order bought from suppliers, one «Заказ поставщику» per supplier.
 * The supplier and its contract are found in 1C by УНП (or chosen), the lines go at their purchase prices.
 */
class OneCSupplierOrdersAction
{
    public static function make(): Action
    {
        return Action::make('onecSupplierOrders')
            ->label(fn (Order $record): string => self::label($record))
            ->icon('heroicon-o-truck')
            ->color(fn (Order $record): string => self::pending($record) > 0 ? 'warning' : 'success')
            ->visible(fn (Order $record): bool => (bool) auth()->user()?->isManager()
                && (app(OneCSupplierOrderExport::class)->canPrepare($record) || filled($record->onec_order_guid))
                && app(OneCSupplierOrderExport::class)->groups($record) !== [])
            ->modalHeading('Заказы поставщикам в 1С')
            ->modalDescription(new HtmlString('По одному непроведённому «Заказу поставщику» на каждого поставщика: позиции этого заказа с маршрутом «Закупить у поставщика». '
                .'Контрагент подбирается по связи CRM, УНП или проведённым закупкам. Если входная цена неизвестна, отправляется условная цена 1 BYN с НДС за единицу. Замените её в 1С перед проведением. Остальное — из схемы заказа поставщику.'))
            ->modalWidth(Width::FiveExtraLarge)
            ->modalSubmitActionLabel('Отправить в 1С')
            ->modalSubmitAction(fn (Order $record, Action $action, array $arguments) => self::pending($record, $arguments) > 0 ? $action : false)
            ->fillForm(fn (Order $record, array $arguments): array => self::defaults($record, $arguments))
            ->schema(fn (Order $record, array $arguments): array => self::schema($record, $arguments))
            ->action(function (Order $record, array $data, array $arguments): void {
                $export = app(OneCSupplierOrderExport::class);
                $sent = [];
                $errors = [];
                $singleSupplier = self::pending($record, $arguments) === 1;
                foreach (self::groups($record, $arguments) as $supplierId => $group) {
                    $key = 's'.$supplierId;
                    if (OneCSupplierOrderExport::sent($group['record']) || (! $singleSupplier && ! ($data['send'][$key] ?? false))) {
                        continue;
                    }
                    try {
                        $export->enqueue($record, $supplierId, ['profile_id' => $data['profile_id'] ?? null, 'counterparty' => $data['counterparty'][$key] ?? null,
                            'contract' => $data['contract'][$key] ?? null, 'prices_with_vat' => (bool) ($data['prices_with_vat'] ?? true)], auth()->user());
                        $sent[] = $group['supplier']->name;
                    } catch (DomainException $e) {
                        $errors[] = $e->getMessage();
                    }
                }
                if ($sent !== []) {
                    Notification::make()->success()->title('В очереди агента 1С: '.implode(', ', $sent))
                        ->body('Запрос принят. Ожидаем создание документа в 1С, обычно до 5 минут. Номер появится в «Следующем шаге» автоматически.')
                        ->persistent()->send();
                }
                if ($errors !== []) {
                    Notification::make()->danger()->title('Не отправлено')->body(implode("\n", $errors))->persistent()->send();
                }
                if ($sent === [] && $errors === []) {
                    Notification::make()->warning()->title('Заказы не отправлены')
                        ->body('Выберите поставщиков для отправки. Уже отправленные заказы повторно не создаются.')->persistent()->send();
                }
            });
    }

    private static function groups(Order $order, array $arguments): array
    {
        $groups = app(OneCSupplierOrderExport::class)->groups($order);
        if (! array_key_exists('supplierId', $arguments)) {
            return $groups;
        }

        return array_intersect_key($groups, [(int) $arguments['supplierId'] => true]);
    }

    private static function pending(Order $order, array $arguments = []): int
    {
        return collect(self::groups($order, $arguments))->reject(fn (array $g): bool => OneCSupplierOrderExport::sent($g['record']))->count();
    }

    private static function label(Order $order): string
    {
        $groups = app(OneCSupplierOrderExport::class)->groups($order);
        $done = collect($groups)->filter(fn (array $g): bool => OneCSupplierOrderExport::sent($g['record']))->count();

        return 'Поставщикам в 1С: '.$done.' из '.count($groups);
    }

    /** @return array<string, mixed> */
    private static function defaults(Order $order, array $arguments): array
    {
        $export = app(OneCSupplierOrderExport::class);
        $profileId = array_key_first($export->profiles());
        $org = $profileId ? strtolower((string) (OneCOrderProfile::query()->find($profileId)?->header['Организация_Key'] ?? '')) : null;
        $data = ['profile_id' => $profileId, 'prices_with_vat' => true, 'send' => [], 'counterparty' => [], 'contract' => []];
        foreach (self::groups($order, $arguments) as $supplierId => $group) {
            $key = 's'.$supplierId;
            $data['send'][$key] = ! OneCSupplierOrderExport::sent($group['record']);
            $data['counterparty'][$key] = $group['counterparty']?->ref_key;
            $data['contract'][$key] = $export->singleContract($group['counterparty']?->ref_key, $org);
        }

        return $data;
    }

    private static function schema(Order $order, array $arguments): array
    {
        $export = app(OneCSupplierOrderExport::class);
        $refs = app(OneCReferences::class);
        $profiles = $export->profiles();
        $fields = [
            Select::make('profile_id')->label('Схема заказа поставщику')->options($profiles)->required()->live()
                ->afterStateUpdated(function (Get $get, Set $set, $state) use ($export): void {
                    $org = OneCOrderProfile::find($state)?->header['Организация_Key'] ?? null;
                    foreach ((array) $get('counterparty') as $key => $party) {
                        $set('contract.'.$key, $export->singleContract($party, $org));
                    }
                })
                ->helperText(new HtmlString($profiles === [] ? '<span style="color:#b91c1c">Схемы нет: создайте её в <a href="'.e(OneCOrderProfileResource::getUrl('index'))
                    .'" style="text-decoration:underline">Схемы заказов 1С</a> по образцу заказа поставщику (тип «Заказ поставщику»).</span>' : 'Организация, склад, НДС, оплата — из схемы.')),
            Toggle::make('prices_with_vat')->label('Входные цены позиций — с НДС')
                ->helperText('Обычно цены поставщиков в Беларуси с НДС. Если выключить, НДС добавится к цене.'),
        ];
        foreach (self::groups($order, $arguments) as $supplierId => $group) {
            $key = 's'.$supplierId;
            $sent = OneCSupplierOrderExport::sent($group['record']);
            $rows = collect($group['lines'])->map(fn (array $l): string => '<tr><td style="padding:3px 8px">'.e($l['name']).'</td><td style="padding:3px 8px">'
                .($l['key'] ? '<span style="color:#16a34a">✓ '.e((string) $l['onec_code']).'</span>' : '<span style="color:#b91c1c">'.e((string) $l['problem']).'</span>')
                .'</td><td style="padding:3px 8px;text-align:right">'.e((string) $l['qty']).'</td><td style="padding:3px 8px;text-align:right">'
                .($l['purchase_price'] !== null ? e(number_format((float) $l['purchase_price'], 2, ',', ' '))
                    : '<span style="color:#d97706">1,00 BYN с НДС · условная цена</span>').'</td></tr>')->implode('');
            $state = $sent
                ? '<p style="margin:6px 0 0;color:#16a34a">В 1С: '.e($group['record']->onec_order_number ?: 'в очереди агента')
                    .($group['record']->onec_order_number ? ($group['record']->onec_posted ? ' · проведён' : ' · не проведён') : '').'</p>'
                : '';
            $children = [Placeholder::make('lines_'.$key)->hiddenLabel()->content(new HtmlString(
                '<table style="width:100%;font-size:13px"><tr style="color:#6b7280;text-align:left"><th style="padding:3px 8px">Позиция</th><th style="padding:3px 8px">Товар 1С</th>'
                .'<th style="padding:3px 8px;text-align:right">Кол-во</th><th style="padding:3px 8px;text-align:right">Вход</th></tr>'.$rows.'</table>'.$state))];
            if (! $sent) {
                if (self::pending($order, $arguments) > 1) {
                    $children[] = Toggle::make('send.'.$key)->label('Отправить заказ этому поставщику')->default(true);
                }
                $children[] = Select::make('counterparty.'.$key)->label('Поставщик в 1С (контрагент)')->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => $refs->search('counterparty', $search))
                    ->getOptionLabelUsing(fn ($value): ?string => $refs->label('counterparty', $value))->live()
                    ->afterStateUpdated(function (Get $get, Set $set, $state) use ($key, $export): void {
                        $org = OneCOrderProfile::find($get('profile_id'))?->header['Организация_Key'] ?? null;
                        $set('contract.'.$key, $export->singleContract($state, $org));
                    })
                    ->helperText(fn (Get $get): string => filled($get('counterparty.'.$key))
                        ? 'Контрагент 1С выбран.'
                        : 'Выберите существующего контрагента 1С. Для автоматического подбора свяжите поставщика с карточкой CRM, в которой указан УНП.');
                $children[] = Select::make('contract.'.$key)->label('Договор')
                    ->options(function (Get $get) use ($key): array {
                        $org = strtolower((string) (OneCOrderProfile::query()->find($get('profile_id'))?->header['Организация_Key'] ?? ''));

                        return app(OneCOrderExport::class)->contracts($get('counterparty.'.$key), $org ?: null);
                    });
            }
            $provisional = collect($group['lines'])->contains(fn (array $line): bool => $line['purchase_price'] === null);
            $fields[] = Section::make($group['supplier']->name.' · '.number_format($group['total'], 2, ',', ' ').' BYN'
                .($provisional ? ' · есть условные цены' : ''))->compact()->schema($children);
        }

        return $fields;
    }
}
