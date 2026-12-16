<?php

namespace App\Services\ProductLabels;

use App\Models\OneCAgentTask;
use App\Models\Order;
use App\Models\ProductLabelDocument;
use App\Services\Integrations\OneCBridge\ODataReadTaskHandler;
use App\Services\Integrations\OneCBridge\OneCReferences;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/** Private, reviewed label templates. Company contacts always come from the bridge. */
final class LabelLibrary
{
    private const SHARED = ['maker', 'country', 'seller', 'factory', 'org', 'inn', 'unp'];

    private const NATIVE = ['manufacturer' => 'maker', 'country' => 'country', 'importer' => 'seller'];

    private function path(string $org, string $item): string
    {
        return storage_path('app/private/label-products/'.hash('sha256', $org.'|'.$item).'.json');
    }

    public function ferrit(array $line): bool
    {
        return str_starts_with($line['article'] ?? '', 'TS.')
            && preg_match('/(?<![\pL\d])(?:AISI\s*)?430(?!\d)/iu', $line['name'] ?? '') === 1
            && preg_match('/(?<!\d)(?:304|316|321|201|409|439)(?!\d)/u', $line['name'] ?? '') !== 1;
    }

    private function reviewed(string $org): array
    {
        $items = [];
        foreach (glob(storage_path('app/private/label-parties/*.json')) ?: [] as $path) {
            $p = app(LabelParties::class)->profile(basename($path, '.json'));
            if (! $p || $p['org'] !== $org) {
                continue;
            }
            $entries = $p['additional_lines'] ?? [];
            unset($p['additional_lines']);
            foreach ([$p, ...$entries] as $entry) {
                if ($entry['org'] !== $org || ! str_starts_with($entry['source'], 'https://')) {
                    continue;
                }
                unset($entry['line'],$entry['document']);
                $items[$entry['item']][hash('sha256', json_encode($entry))] = $entry;
            }
        }

        return $items;
    }

    public function templates(string $org): array
    {
        $options = [];
        foreach (glob(storage_path('app/private/label-parties/*.json')) ?: [] as $path) {
            $p = app(LabelParties::class)->profile(basename($path, '.json'));
            if (! $p || $p['org'] !== $org || empty($p['compact']['maker_name']) || empty($p['compact']['seller_name'])) {
                continue;
            }
            $id = hash('sha256', json_encode(array_intersect_key($p, array_flip(self::SHARED))));
            unset($p['additional_lines']);
            $options[$id] = $p;
        }

        return $options;
    }

    public function bindings(string $key, string $org, array $rows): ?array
    {
        $p = app(LabelParties::class)->profile($key);
        $approved = $this->reviewed($org);
        foreach ($rows as $i => $row) {
            $item = $row['item_key'] ?? $row['Номенклатура_Key'] ?? '';
            $line = (string) ($row['line_key'] ?? $row['LineNumber'] ?? ($i + 1));
            if (! Str::isUuid($item)) {
                continue;
            }
            if ($p && app(LabelParties::class)->forLine($p, ['line_key' => $line, 'item_key' => $item])) {
                continue;
            }
            $file = $this->path($org, $item);
            if (is_file($file)) {
                $q = json_decode(file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
            } elseif (count($approved[$item] ?? []) === 1) {
                $q = reset($approved[$item]);
            } else {
                continue;
            }
            if ($q['org'] !== $org || $q['item'] !== $item) {
                continue;
            }
            if ($p && array_intersect_key($q, array_flip(self::SHARED)) != array_intersect_key($p, array_flip(self::SHARED))) {
                continue;
            }
            $q['document'] = $key;
            $q['line'] = $line;
            if ($p) {
                $p['additional_lines'][] = $q;
            } else {
                $p = $q;
            }
        }

        return $p;
    }

    public function save(ProductLabelDocument $document, array $input): OneCAgentTask
    {
        return DB::transaction(function () use ($document, $input) {
            $doc = ProductLabelDocument::whereKey($document->id)->lockForUpdate()->firstOrFail();
            $sync = app(LabelSync::class);
            $task = $sync->source($doc, auth()->user());
            foreach (Order::where('onec_order_guid', $doc->document_key)->get() as $linked) {
                abort_unless(auth()->user()->isAdmin() || auth()->user()->can('update', $linked), 403);
            }
            if (! hash_equals($doc->fingerprint, $input['fingerprint']) || ! $task->finished_at || $task->finished_at->lt(now()->subMinutes(15))) {
                throw new DomainException('Обновите документ из 1С и сверьте значения ещё раз.');
            }
            $org = $doc->snapshot['organization_key'];
            $line = collect($doc->snapshot['lines'])->firstWhere('line_key', $input['line']);
            $p = $this->templates($org)[$input['template']] ?? null;
            if (! $p || ! $line || $line['line_key'] !== $input['line'] || ! str_starts_with($line['article'], 'TS.') ||
                $line['characteristic_key'] !== OneCReferences::ZERO || $line['package_key'] !== OneCReferences::ZERO ||
                ($line['barcode']['origin'] ?? null) !== 'onec_exact' || ! empty($line['marking']['confirmed'])) {
                throw new DomainException('Нужны точная штучная позиция и подтверждённый код 1С.');
            }
            if (! empty($input['ferrit']) && ! $this->ferrit($line)) {
                throw new DomainException('Не подтверждена сталь 430.');
            }
            $b = $line['barcode'];
            app(LabelBarcode::class)->layout($b['code'], $b['type'] ?? '', 300, '70x100');
            foreach (['item_key', 'characteristic_key', 'package_key'] as $key) {
                if (($b[$key] ?? null) !== $line[$key]) {
                    throw new DomainException('Проверьте связь штрихкода.');
                }
            }
            $item = collect(ODataReadTaskHandler::part($task, 'label_items')['json']['value'] ?? [])->sole('Ref_Key', $line['item_key']);
            $values = [];
            $map = app(LabelOneCFields::class)->mapping();
            foreach (self::NATIVE as $field => $role) {
                $native = LabelOneCFields::NATIVE[$field]['field'];
                if (($map[$field]['kind'] ?? null) !== 'native' || ! isset($item[$native])) {
                    throw new DomainException('Нужно включить штатные поля 1С в обмене.');
                }
                if ($item[$native] === OneCReferences::ZERO) {
                    $values[$field] = $p[$role];
                } elseif ($item[$native] !== $p[$role]) {
                    throw new DomainException('Выбранные реквизиты противоречат карточке 1С. Существующие значения не изменены.');
                }
            }
            $p['item'] = $line['item_key'];
            $p['article'] = $line['article'];
            $p['code'] = $b['code'];
            $p['name'] = $line['name'];
            $p['source'] = $input['source'];
            $p['compact']['title'] = $input['title'];
            $p['compact']['spec'] = $input['spec'];
            if (mb_strlen($input['title']) > 65 || mb_strlen($input['spec']) > 90) {
                throw new DomainException('Сократите текст для малой этикетки.');
            }
            $p['reviewed_by'] = auth()->id();
            $p['reviewed_at'] = now()->toIso8601String();
            $f = $line['marking']['fields'];
            $p['purpose'] = filled($f['purpose'] ?? null) ? $f['purpose'] : $input['purpose'];
            $p['warranty'] = filled($f['warranty'] ?? null) ? $f['warranty'] : $input['warranty'];
            if (! filled($f['warranty'] ?? null) && ! empty($input['ferrit'])) {
                $p['warranty'] = '12 мес. (продавец)';
            }
            foreach (['purpose', 'warranty'] as $field) {
                if (isset($map[$field]) && blank($f[$field] ?? null) && ! ($field === 'warranty' && (! empty($input['ferrit']) || str_contains($p['warranty'], 'продавец')))) {
                    $values[$field] = $p[$field];
                }
            }
            $path = $this->path($org, $line['item_key']);
            $bound = app(LabelParties::class)->forLine($this->bindings($doc->document_key, $org, $doc->snapshot['lines']), $line);
            if ($bound && ! is_file($path)) {
                foreach (['item', 'article', 'name', 'code', 'maker', 'country', 'seller', 'factory', 'org'] as $field) {
                    if ($bound[$field] !== $p[$field]) {
                        throw new DomainException('Исполнение или компания отличается от шаблона. Нужна сверка.');
                    }
                }
                $values = array_intersect_key($values, self::NATIVE);

                return $values ? $sync->propose($doc, $line['item_key'], $values, array_fill_keys(array_keys($values), $p['source']), $doc->fingerprint, true, $input['nonce']) : $sync->refresh($doc);
            }
            if (is_file($path)) {
                $saved = json_decode(file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
                foreach (['item', 'article', 'name', 'code', 'maker', 'country', 'seller', 'factory', 'org', 'purpose', 'warranty'] as $field) {
                    if ($saved[$field] !== $p[$field]) {
                        throw new DomainException('Для товара уже сохранён другой шаблон. Сверьте номенклатуру в 1С.');
                    }
                }
            }
            $next = $values ? $sync->propose($doc, $line['item_key'], $values, array_fill_keys(array_keys($values), $p['source']), $doc->fingerprint, true, $input['nonce']) : null;
            $this->storeNew($p);

            return $next ?? $sync->refresh($doc);
        });
    }

    /** Profiles are immutable. Never overwrite another manager's approval. */
    public function storeNew(array $p): void
    {
        $path = $this->path($p['org'], $p['item']);
        if (! is_file($path)) {
            File::ensureDirectoryExists(dirname($path), 0700);
            $tmp = tempnam(dirname($path), 'pending-');
            try {
                $json = json_encode($p, JSON_THROW_ON_ERROR);
                if (file_put_contents($tmp, $json) !== strlen($json) || ! link($tmp, $path)) {
                    throw new DomainException('Не удалось сохранить подтверждение. Обновите страницу.');
                }
            } finally {
                if (is_file($tmp)) {
                    unlink($tmp);
                }
            }
        }
    }
}
