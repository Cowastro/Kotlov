<?php

namespace App\Services\ProductLabels;

use App\Models\OneCAgentTask;
use App\Models\OneCItem;
use App\Models\User;
use App\Services\Integrations\OneCBridge\ItemRequisitesTaskHandler;
use App\Services\Integrations\OneCBridge\ODataReadTaskHandler as Read;
use App\Services\Integrations\OneCBridge\OneCAgentTasks;
use App\Services\Integrations\OneCBridge\OneCItemRequisites;
use App\Services\Integrations\OneCBridge\OneCReferences;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class FerritLabels
{
    // Exact 1C group and approved label organisation. Never infer them from a substring.
    public const GROUP = 'f309d242-6e4d-11e9-9b7c-1c1b0d1de7c2';
    public const ORG = 'c5322188-0f48-11e9-bad6-1c1b0d1de7c2';

    public function template(): array
    {
        $templates = app(LabelLibrary::class)->templates(self::ORG);
        if (count($templates) !== 1 || reset($templates)['maker'] !== 'a536a9db-2495-11e9-b256-1c1b0d1de7c2'
            || reset($templates)['seller'] !== '77cefcd6-2470-11e9-bad6-1c1b0d1de7c2'
            || reset($templates)['country'] !== '09e8f4fd-09b8-11e9-bad6-1c1b0d1de7c2') {
            throw new DomainException('Проверьте шаблон ТиС и СанБизнесГруп для этой организации.');
        }

        return reset($templates);
    }

    public function texts(array $item): array
    {
        $name = trim($item['НаименованиеПолное'] ?? '');
        $article = $item['Артикул'] ?? '';
        // Ignore dimension tokens D310 and D250/310 only in the grade check.
        $grades = preg_replace('/(?<![\pL\d])[DД]\s*\d+(?:\s*\/\s*\d+)*/iu', ' ', $name.' '.($item['Description'] ?? ''));
        if (($item['Parent_Key'] ?? '') !== self::GROUP || ! preg_match('/^TS\.[A-Z0-9]+(?:\.[A-Z0-9]+)+$/D', $article)
            || ! preg_match('/(?:,\s*РФ)$/u', $name) || ! str_contains($item['Description'] ?? '', '430')
            || ! preg_match('/(?<![\pL\d])430(?:[- ,]+[01][.,]\d+|\/430)/u', $grades)
            || preg_match('/(?<!\d)(?:20[12]|30[149]|31[06]|321|409|439|44[14])(?:L|Ti)?(?!\d)/iu', $grades)) {
            throw new DomainException('Нужны группа Теплов и Сухов, артикул TS., сталь 430 без примесей других марок и РФ.');
        }
        $purpose = match (Str::before($name, ' ')) {
            'Тройник' => 'Для бокового подключения к дымоходу',
            'Конус' => 'Для завершения утеплённого дымохода',
            'Конденсатоотвод' => 'Для отвода конденсата из дымохода',
            'Труба' => 'Прямой участок дымохода',
            'Отвод' => 'Для изменения направления дымохода',
            'Хомут' => 'Для крепления штанги',
            'Площадка' => 'Для монтажа дымохода',
            'Заглушка' => 'Для закрытия ревизии дымохода',
            'Адаптер', 'Переход' => 'Для соединения элементов дымохода',
            'Шибер', 'Шибер-задвижка' => 'Для регулирования тяги',
            'Зонт', 'Зонт-Конус', 'Дефлектор', 'Оголовок' => 'Для установки на выходе дымохода',
            'ППШ-Б', 'Конвектор', 'Четверик' => 'Элемент дымохода',
            default => throw new DomainException('Проверьте назначение товара.'),
        };
        $short = preg_replace('/(?:,?\s*\(для тех\. установок\))?,\s*РФ$/u', '', $name);
        $short = preg_replace('/(\d)\*(?= (?:ОМ|Т|ОТ))/u', '$1°', $short);
        $short = preg_replace('/\s+/u', ' ', trim($short));
        $parts = preg_split('/\s+(?=430\b)/u', $short, 2);
        if (count($parts) !== 2) {
            throw new DomainException('Проверьте короткое название и исполнение.');
        }
        [$title, $spec] = $parts;
        if (mb_strlen($spec) > 40 || mb_strlen($title) > 33) {
            $words = explode(' ', $short);
            $title = array_shift($words);
            while (count($words) > 1 && mb_strlen($title.' '.$words[0]) <= 31) {
                $title .= ' '.array_shift($words);
            }
            $spec = implode(' ', $words);
        }
        if (str_contains($name, '(для тех. установок)')) {
            if (mb_strlen($spec) <= 23) {
                $spec .= ' · для тех. установок';
            } else {
                $purpose = 'Для технических установок';
            }
        }

        return compact('title', 'spec', 'purpose') + ['warranty' => '12 мес. (продавец)'];
    }

    public function changes(array $item, array $p): array
    {
        $this->texts($item);
        $values = ['manufacturer' => $p['maker'], 'country' => $p['country'], 'importer' => $p['seller']];
        if (($item['ПроизводительИмпортерКонтрагент_Key'] ?? null) !== OneCReferences::ZERO) {
            unset($values['importer']);
        }
        $fields = app(LabelOneCFields::class);
        $map = $fields->mapping();
        foreach (array_keys(LabelOneCFields::NATIVE) as $key) {
            if (($map[$key]['kind'] ?? '') !== 'native') {
                throw new DomainException('Проверьте настройку штатных полей 1С.');
            }
        }

        foreach ($values as $key => $value) {
            if (($item[LabelOneCFields::NATIVE[$key]['field']] ?? null) === $value) {
                unset($values[$key]);
            }
        }

        return $values ? $fields->changes($item, $values, array_intersect_key($map, LabelOneCFields::NATIVE)) : [];
    }

    public function prepare(OneCItem $record, array $p): array
    {
        $item = app(OneCItemRequisites::class)->snapshot($record);
        if (OneCAgentTask::findOrFail($record->requisites_task_id)->created_by !== auth()->id()) {
            throw new DomainException('Перечитайте карточку.');
        }
        $text = $this->texts($item);
        $changes = $this->changes($item, $p);
        $other = ! in_array($item['ПроизводительИмпортерКонтрагент_Key'], [OneCReferences::ZERO, $p['seller']], true);
        $p['item'] = $item['Ref_Key'];
        $p['article'] = $item['Артикул'];
        $p['name'] = $item['НаименованиеПолное'];
        $p['purpose'] = $text['purpose'];
        $p['warranty'] = $text['warranty'];
        $p['compact']['title'] = $text['title'];
        $p['compact']['spec'] = $text['spec'];
        unset($p['document'], $p['line'], $p['code']);
        $warning = $other ? 'Другой импортёр, сверить вручную' : null;
        $library = app(LabelLibrary::class);
        if (! $warning && $library->bindings('', self::ORG, [['item_key' => $p['item']]])) {
            $warning = 'Уже есть шаблон, сохранён без изменений';
        }
        if (! $warning) {
            $p['await_exact_barcode'] = true;
            $p['code'] = '';
            $bars = $record->native_requisites['label_barcodes'] ?? null;
            if ($bars === null) {
                throw new DomainException('Перечитайте реквизиты вместе со штрихкодами.');
            }
            $exact = collect($bars)->filter(fn ($b) => ($b['Характеристика_Key'] ?? '') === OneCReferences::ZERO
                && ($b['Упаковка_Key'] ?? '') === OneCReferences::ZERO && ($b['Номенклатура_Key'] ?? '') === $p['item']);
            if ($exact->count() !== 1 || ($item['ИспользоватьУпаковки'] ?? null) !== false || $record->characteristic_count > 0) {
                $warning = 'Проверить штрихкод, характеристику или упаковку';
            } else {
                $b = $exact->first();
                try {
                    $type = $b['ТипШтрихкода'] ?? '';
                    if (filled($type) && ! in_array($type, ['EAN13', 'EAN-13'], true)) {
                        throw new DomainException('Проверьте тип штрихкода');
                    }
                    app(LabelBarcode::class)->layout($b['Штрихкод'] ?? '', 'EAN13', 300, '40x42');
                    $p['code'] = $b['Штрихкод'];
                    unset($p['await_exact_barcode']);
                } catch (DomainException $e) {
                    $warning = $e->getMessage();
                }
            }
        }

        return ['profile' => $p, 'warning' => $warning, 'changes' => $changes, 'version' => $item['DataVersion'], 'read' => $record->requisites_task_id];
    }

    public function apply(OneCItem $record, string $digest, User $actor): array
    {
        app(OneCItemRequisites::class)->authorize($actor);

        return DB::transaction(function () use ($record, $digest, $actor) {
            $row = OneCItem::whereKey($record->id)->where('deletion_mark', false)->where('is_folder', false)->lockForUpdate()->firstOrFail();
            $plan = $this->prepare($row, $this->template());
            if (! hash_equals($digest, hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR)))) {
                throw new DomainException('Данные изменились, откройте предпросмотр заново.');
            }
            $p = $plan['profile'];
            $key = $p['item'];
            $task = null;
            if ($plan['changes']) {
                $title = 'Номенклатура · этикетка '.substr($digest, 0, 24);
                $task = OneCAgentTask::where('type', ItemRequisitesTaskHandler::TYPE)->where('title', $title)->first()
                    ?? app(OneCAgentTasks::class)->enqueue(ItemRequisitesTaskHandler::TYPE, null, $title, $actor, [
                        'approved_by' => $actor->id, 'approved_at' => now()->toIso8601String(), 'source_task_id' => $plan['read'],
                        'item_key' => $key, 'article' => $p['article'], 'data_version' => $plan['version'], 'proof' => $p['source'],
                        'ferrit_labels' => true, 'changes' => $plan['changes'],
                        'queries' => ['label_write_error' => '', 'label_item_readback' => Read::path('Catalog_Номенклатура', ['$filter' => "Ref_Key eq guid'$key'", '$top' => '2'])],
                    ]);
            }
            if (! $plan['warning'] || ! empty($p['await_exact_barcode'])) {
                $p['reviewed_by'] = $actor->id;
                $p['reviewed_at'] = now()->toIso8601String();
                app(LabelLibrary::class)->storeNew($p);
            }

            return ['task' => $task?->id, 'warning' => $plan['warning'], 'draft' => ! empty($p['await_exact_barcode'])];
        });
    }
}
