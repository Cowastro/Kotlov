<?php

namespace App\Services\Integrations\OneCBridge;

use App\Models\OneCAgentTask;
use App\Models\OneCItem;
use App\Models\OneCReference;
use App\Models\User;
use App\Services\ProductLabels\LabelOneCFields;
use App\Services\ProductLabels\FerritLabels;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** A verified read cache and explicit native-reference edits; never another master of product data. */
final class OneCItemRequisites
{
    public const MAX_ITEMS = 100;

    public function authorize(User $actor): void
    {
        abort_unless($actor->is_active && $actor->isManager(), 403);
    }

    public function read(array $keys, User $actor, ?string $after = null, bool $barcodes = false): OneCAgentTask
    {
        $this->authorize($actor);
        $keys = array_values(array_unique(array_map('strtolower', $keys)));
        if (! $keys || count($keys) > self::MAX_ITEMS || collect($keys)->contains(fn ($key) => ! Str::isUuid($key))) {
            throw new DomainException('Выберите от 1 до 100 карточек, без групп.');
        }
        if (OneCItem::whereIn('ref_key', $keys)->where('is_folder', false)->where('deletion_mark', false)->count() !== count($keys)) {
            throw new DomainException('В выборе есть группа, удалённая или неизвестная карточка.');
        }
        sort($keys);
        $extra = [];
        if ($barcodes) {
            foreach (array_chunk($keys, 12) as $index => $chunk) {
                $extra['label_codes_'.$index] = ODataReadTaskHandler::path('InformationRegister_ШтрихкодыНоменклатуры', [
                    '$filter' => implode(' or ', array_map(fn ($k) => "Номенклатура_Key eq guid'$k'", $chunk)), '$top' => 501,
                ]);
            }
        }

        return app(OneCAgentTasks::class)->enqueue('odata_read', null, 'Номенклатура · реквизиты '.substr(hash('sha256', json_encode([$keys, $after, $barcodes])), 0, 20), $actor, [
            'item_requisites' => true, 'item_keys' => $keys, 'queries' => $extra + [
                'requisite_items' => ODataReadTaskHandler::path('Catalog_Номенклатура', ['$filter' => implode(' or ', array_map(fn ($k) => "Ref_Key eq guid'$k'", $keys)), '$expand' => 'Производитель,СтранаПроисхождения,ПроизводительИмпортерКонтрагент', '$top' => (string) (count($keys) + 1)]),
                'manufacturers' => ODataReadTaskHandler::path('Catalog_Производители', ['$select' => 'Ref_Key,Description,DeletionMark', '$top' => '5001']),
            ],
        ]);
    }

    private function part(OneCAgentTask $task, string $name): array
    {
        $p = ODataReadTaskHandler::part($task, $name);
        $j = $p['json'];
        if ($p['code'] !== 200 || ! is_array($j['value'] ?? null) || isset($j['odata.nextLink']) || isset($j['@odata.nextLink'])) {
            throw new DomainException('1С не отдала полный список «'.$name.'». Старые данные не заменены.');
        }

        return $j['value'];
    }

    public function imported(OneCAgentTask $task): string
    {
        $rows = $this->part($task, 'requisite_items');
        $refs = $this->part($task, 'manufacturers');
        if (count($refs) > 5000) {
            throw new DomainException('Справочник изготовителей больше 5000: нужен полный постраничный ответ.');
        }
        $expected = $task->payload['item_keys'];
        $actual = array_column($rows, 'Ref_Key');
        sort($actual);
        sort($expected);
        if ($actual !== $expected) {
            throw new DomainException('Ответ 1С содержит другой состав карточек. Перечитайте выбор.');
        }
        $codes = null;
        foreach (array_keys($task->payload['queries'] ?? []) as $name) {
            if (str_starts_with($name, 'label_codes_')) {
                $batch = $this->part($task, $name);
                if (count($batch) >= 501) {
                    throw new DomainException('Неполный ответ регистра штрихкодов.');
                }
                $codes ??= [];
                foreach ($batch as $code) {
                    $codes[$code['Номенклатура_Key']][] = $code;
                }
            }
        }
        $snapshots = [];
        foreach ($rows as $item) {
            if (($item['DeletionMark'] ?? true) !== false || ($item['IsFolder'] ?? true) !== false || ! preg_match('/^[A-Za-z0-9+\/]+={0,2}$/D', $item['DataVersion'] ?? '')) {
                throw new DomainException('Не подтверждены карточка или её версия 1С.');
            }
            foreach (LabelOneCFields::NATIVE as $native) {
                if (! Str::isUuid($item[$native['field']] ?? '')) {
                    throw new DomainException('Штатный реквизит не получен из 1С: '.$native['field']);
                }
            }
            $fields = [];
            foreach (LabelOneCFields::NATIVE as $name => $native) {
                $linked = $item[$native['navigation']] ?? [];
                $key = strtolower($item[$native['field']]);
                $fields[$name] = ['key' => $key, 'name' => $key !== OneCReferences::ZERO && ($linked['Ref_Key'] ?? null) === $key && ($linked['DeletionMark'] ?? true) === false ? ($linked['Description'] ?? '') : ''];
            }
            $snapshots[$item['Ref_Key']] = ['version' => $item['DataVersion'], 'name' => $item['Description'], 'article' => $item['Артикул'] ?? '', 'fields' => $fields];
            if ($codes !== null) {
                $snapshots[$item['Ref_Key']]['label_barcodes'] = $codes[$item['Ref_Key']] ?? [];
            }
        }
        DB::transaction(function () use ($task, $refs, $snapshots): void {
            foreach ($refs as $ref) {
                if (! Str::isUuid($ref['Ref_Key'] ?? '') || ! is_string($ref['Description'] ?? null) || ! is_bool($ref['DeletionMark'] ?? null)) {
                    throw new DomainException('Неполный справочник изготовителей.');
                }
                OneCReference::updateOrCreate(['kind' => 'manufacturer', 'ref_key' => $ref['Ref_Key']], ['description' => $ref['Description'], 'deletion_mark' => $ref['DeletionMark'], 'synced_at' => $task->finished_at ?? now()]);
            }
            foreach ($snapshots as $key => $snapshot) {
                $record = OneCItem::where('ref_key', $key)->lockForUpdate()->firstOrFail();
                if (($record->requisites_task_id ?? 0) <= $task->id) {
                    $record->forceFill(['native_requisites' => $snapshot, 'requisites_task_id' => $task->id, 'requisites_read_at' => $task->finished_at ?? now()])->save();
                }
            }
        });

        return 'Штатные реквизиты прочитаны из 1С: '.count($snapshots).'. Записи в 1С не было.';
    }

    public function snapshot(OneCItem $record): array
    {
        $task = OneCAgentTask::find($record->requisites_task_id);
        if (! $task || $task->status !== OneCAgentTask::DONE || ! data_get($task->payload, 'item_requisites') || ! $task->finished_at || $task->finished_at->lt(now()->subMinutes(15))) {
            throw new DomainException('Сначала прочитайте реквизиты выбранных карточек из 1С (свежесть до 15 минут).');
        }
        $item = collect($this->part($task, 'requisite_items'))->firstWhere('Ref_Key', $record->ref_key);
        if (! $item || ($item['DeletionMark'] ?? true) !== false || ($item['IsFolder'] ?? true) !== false || ($item['DataVersion'] ?? null) !== data_get($record->native_requisites, 'version')) {
            throw new DomainException('Исходная карточка/версия не подтверждена. Перечитайте выбор.');
        }

        return $item;
    }

    public function assignManufacturer(array $keys, string $manufacturer, string $proof, bool $replace, string $nonce, User $actor): array
    {
        $this->authorize($actor);
        if (! Str::isUuid($nonce) || ! Str::isUuid($manufacturer) || ! trim($proof) || mb_strlen($proof) > 250 || ! $keys || count($keys) > self::MAX_ITEMS || count(array_unique($keys)) !== count($keys)) {
            throw new DomainException('Нужны точный изготовитель 1С, источник, ID подтверждения и от 1 до 100 карточек.');
        }
        $ref = OneCReference::where('kind', 'manufacturer')->where('ref_key', $manufacturer)->where('deletion_mark', false)->first();
        if (! $ref || ! trim($ref->description) || in_array(mb_strtolower(trim($ref->description)), ['рф', 'россия', 'китай', 'беларусь'], true)) {
            throw new DomainException('Выберите существующего изготовителя, а не страну.');
        }

        return DB::transaction(function () use ($keys, $manufacturer, $proof, $replace, $nonce, $actor): array {
            $tasks = [];
            $unchanged = 0;
            foreach ($keys as $key) {
                $record = OneCItem::where('ref_key', $key)->where('is_folder', false)->where('deletion_mark', false)->lockForUpdate()->first();
                if (! $record) {
                    throw new DomainException('Выбор содержит неизвестную/удалённую карточку или группу.');
                }
                $item = $this->snapshot($record);
                $old = $item['Производитель_Key'];
                if ($old === $manufacturer) {
                    $unchanged++;

                    continue;
                }
                if ($old !== OneCReferences::ZERO && ! $replace) {
                    throw new DomainException('Есть заполненный изготовитель. Подтвердите его замену отдельно.');
                }
                $title = 'Номенклатура · изготовитель '.substr(hash('sha256', json_encode([$actor->id, $key, $manufacturer, $nonce])), 0, 24);
                $existing = OneCAgentTask::where('type', ItemRequisitesTaskHandler::TYPE)->where('title', $title)->where('created_by', $actor->id)->first();
                $tasks[] = $existing ?? app(OneCAgentTasks::class)->enqueue(ItemRequisitesTaskHandler::TYPE, null, $title, $actor, [
                    'approved_by' => $actor->id, 'approved_at' => now()->toIso8601String(), 'source_task_id' => $record->requisites_task_id,
                    'item_key' => $key, 'article' => $item['Артикул'] ?? '', 'data_version' => $item['DataVersion'], 'proof' => $proof,
                    'changes' => [['kind' => 'reference', 'field' => 'manufacturer', 'target' => 'Производитель_Key', 'entity' => 'Catalog_Производители', 'expected' => $old, 'value' => $manufacturer]],
                    'queries' => ['label_write_error' => '', 'label_item_readback' => ODataReadTaskHandler::path('Catalog_Номенклатура', ['$filter' => "Ref_Key eq guid'$key'", '$top' => '2'])],
                ]);
            }

            return ['tasks' => $tasks, 'unchanged' => $unchanged];
        });
    }

    public function authorizeTask(OneCAgentTask $task): void
    {
        $actor = User::find($task->created_by);
        if (! $actor || ($task->payload['approved_by'] ?? null) !== $actor->id || ! filled($task->payload['proof'] ?? null) || empty($task->payload['approved_at']) || CarbonImmutable::parse($task->payload['approved_at'])->lt(now()->subMinutes(30))) {
            throw new DomainException('Подтверждение записи недействительно или устарело.');
        }
        $this->authorize($actor);
        $source = OneCAgentTask::find($task->payload['source_task_id'] ?? null);
        $item = $source && $source->status === OneCAgentTask::DONE && data_get($source->payload, 'item_requisites') ? collect($this->part($source, 'requisite_items'))->firstWhere('Ref_Key', $task->payload['item_key']) : null;
        $changes = $task->payload['changes'] ?? [];
        if (($task->payload['ferrit_labels'] ?? false) === true) {
            $service = app(FerritLabels::class);
            if (! $item || ! $changes || $item['DataVersion'] !== $task->payload['data_version']
                || $item['Артикул'] !== $task->payload['article'] || $item['DeletionMark'] || $item['IsFolder']
                || $source->created_by !== $actor->id || $changes != $service->changes($item, $service->template())) {
                throw new DomainException('Нельзя подтвердить заполнение штатных полей для этикеток.');
            }

            return;
        }
        $change = $changes[0] ?? [];
        if (! $item || ($item['DataVersion'] ?? null) !== $task->payload['data_version'] || count($changes) !== 1 || ($change['field'] ?? '') !== 'manufacturer' || ($change['target'] ?? '') !== 'Производитель_Key' || ($change['kind'] ?? '') !== 'reference' || ($change['entity'] ?? '') !== 'Catalog_Производители' || ($change['expected'] ?? null) !== ($item['Производитель_Key'] ?? null) || ! Str::isUuid($change['value'] ?? '')) {
            throw new DomainException('Нет точного исходного значения/версии изготовителя.');
        }
    }
}
