<?php

namespace App\Filament\Resources\CommercialDocuments\Actions;

use App\Models\OneCItem;
use App\Services\B2bSpecificationOcrService;
use App\Services\Integrations\OneCBridge\OneCOrderExport;
use App\Services\Integrations\OneCBridge\OneCSearch;
use App\Services\Integrations\OneCBridge\OneCSupplierOrderExport;
use App\Services\Integrations\OneCBridge\QuickPurchase;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class QuickPurchaseAction
{
    public static function make(bool $receipt): Action
    {
        $s = app(QuickPurchase::class);
        $contracts = function (Get $get) use ($s) {
            try {
                return $s->choices($get('profile'), $get('unp'));
            } catch (DomainException) {
                return [];
            }
        };
        $fill = function (array $data, Set $set, Get $get) use ($contracts) {
            foreach ($data as $field => $value) {
                $set($field, $value);
            }
            $options = $contracts($get);
            $set('contract', $data['contract'] ?? (count($options) === 1 ? array_key_first($options) : null));
            $set('checked', false);
        };
        $schema = [Select::make('profile')->label('Организация и склад по схеме поставщика')->options(fn () => app(OneCSupplierOrderExport::class)->profiles())->default(fn () => array_key_first(app(OneCSupplierOrderExport::class)->profiles()))->live()->afterStateUpdated(fn (Set $set) => $set('contract', null))->required()];
        if ($receipt) {
            $schema[] = FileUpload::make('scan')->label('Скан накладной · PDF, JPG или PNG')->helperText('При загрузке документ передаётся в DeepSeek для распознавания. Проверьте все строки по оригиналу.')->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png'])->maxSize(15360)->storeFiles(false)->dehydrated(false)->live()->afterStateUpdated(function ($state, Get $get, Set $set) use ($s, $fill) {
                abort_unless(auth()->user()->isAdmin(), 403);
                $file = is_array($state) ? reset($state) : $state;
                $set('checked', false);
                if (! $file instanceof TemporaryUploadedFile) {
                    return;
                }
                foreach (['number', 'date', 'unp', 'currency', 'gross', 'vat', 'contract'] as $name) {
                    $set($name, null);
                }
                $set('rows', []);
                try {
                    validator(['file' => $file], ['file' => 'required|file|mimes:pdf,jpg,jpeg,png|max:15360'])->validate();
                    $path = $file->getRealPath();
                    $response = app(B2bSpecificationOcrService::class)->recognizeFile($path, $file->guessExtension(), 'receipt:'.auth()->id().':'.hash_file('sha256', $path), true);
                    $fill($s->recognize($response['rows']), $set, $get);
                } catch (\RuntimeException $e) {
                    Notification::make()->warning()->title($e->getMessage())->send();
                }
            });
            $schema[] = TextInput::make('number')->label('Серия и номер накладной')->required();
            $schema[] = DatePicker::make('date')->label('Дата накладной')->required();
            $schema[] = TextInput::make('currency')->label('Валюта')->required()->in(['BYN']);
            $schema[] = TextInput::make('gross')->label('Итого с НДС')->required();
            $schema[] = TextInput::make('vat')->label('Всего НДС')->required();
        } else {
            $schema[] = TextInput::make('year')->label('Год')->default(now()->year)->numeric()->required();
            $schema[] = TextInput::make('origin')->label('Номер поступления 1С')->required()->live(onBlur: true)->suffixAction(Action::make('loadPurchase')->label('Подобрать')->button()->action(function (Get $get, Set $set) use ($s, $fill) {
                $set('rows', []);
                try {
                    $fill($s->repeat((int) $get('profile'), (string) $get('origin'), (int) $get('year')), $set, $get);
                } catch (DomainException $e) {
                    Notification::make()->warning()->title($e->getMessage())->send();
                }
            }));
        }
        $schema[] = TextInput::make('unp')->label('УНП поставщика')->required()->live(onBlur: true)->afterStateUpdated(function (Get $get, Set $set) use ($contracts) {
            $options = $contracts($get);
            $set('contract', count($options) === 1 ? array_key_first($options) : null);
        });
        $schema[] = Placeholder::make('vendor')->label('Поставщик 1С')->content(fn (Get $get) => app(OneCOrderExport::class)->counterpartyByTaxId((string) $get('unp'))?->description ?? 'Проверьте УНП');
        $schema[] = Select::make('contract')->label('Договор поставщика в 1С')->options($contracts)->required();
        $fields = [TextInput::make('name')->label('По документу')->columnSpan(3),
            Select::make('key')->label('Карточка 1С')->columnSpan(3)->required()->searchable()->getSearchResultsUsing(fn (string $search) => OneCSearch::constrain(OneCItem::where('deletion_mark', false)->where('is_folder', false), $search, 'description', ['article', 'code'])->limit(40)->get()->mapWithKeys(fn ($m) => [$m->ref_key => $m->code.' · '.$m->description])->all())->getOptionLabelUsing(function ($value) {
                $m = OneCItem::where('ref_key', $value)->first();

                return $m ? $m->code.' · '.$m->description : null;
            })];
        foreach (['quantity' => 'Кол-во', 'unit' => 'Ед.'] + ($receipt ? ['net' => 'Без НДС', 'rate' => 'Ставка %', 'vat' => 'НДС', 'gross' => 'С НДС'] : ['price' => 'Цена с НДС']) as $field => $title) {
            $fields[] = TextInput::make($field)->label($title)->required();
        }
        $schema[] = Repeater::make('rows')->label('Товары')->columns(6)->schema($fields)->defaultItems(0)->reorderable(false)->addable($receipt)->minItems(1)->maxItems(100)->required()->addActionLabel('Добавить строку');
        $schema[] = Checkbox::make('checked')->label('Проверил поставщика, карточки, количество и суммы. Создать черновик в 1С без проведения.')->accepted();

        return Action::make($receipt ? 'scan_purchase' : 'repeat_purchase')->visible(fn () => auth()->user()->isAdmin())->label($receipt ? 'Приход по скану' : 'Заказ по поступлению')->color('gray')->modalDescription($receipt ? 'Одна накладная в BYN. Для отправки нужен агент версии 26. Склад изменится только после проведения в 1С.' : 'Удалите ненужные строки, уточните количества и закупочные цены с НДС. Один повтор по поступлению в день.')->modalWidth('6xl')->modalSubmitActionLabel('Создать черновик в 1С')->schema($schema)->action(function (array $data, Action $action) use ($receipt, $s) {
            try {
                $task = $s->queue($data, $receipt, auth()->user());
                Notification::make()->success()->title('Задача моста №'.$task->id.' в очереди')->send();
            } catch (DomainException $e) {
                Notification::make()->warning()->title($e->getMessage())->send();
                $action->halt();
            }
        });
    }
}
