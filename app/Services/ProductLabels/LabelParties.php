<?php

namespace App\Services\ProductLabels;

use App\Services\Integrations\OneCBridge\ODataReadTaskHandler as Read;
use DomainException;
use Illuminate\Support\Str;

/** Server-only, reviewed document/line bindings. Never accept these from an upload. */
final class LabelParties
{
    private const TABLES = ['factory' => 'Контрагенты', 'seller' => 'Контрагенты', 'org' => 'Организации'];

    public function profile(string $key): ?array
    {
        if (! Str::isUuid($key)) {
            return null;
        }
        $file = storage_path('app/private/label-parties/'.$key.'.json');
        if (! is_file($file)) {
            return null;
        }
        $p = json_decode(file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
        if ($p['document'] !== $key || ! Str::startsWith($p['source'], 'https://')) {
            throw new DomainException('Проверьте документ и источник гарантии.');
        }

        return $p;
    }

    /** Keep each line's approval hash independent of other lines on this shipment. */
    public function forLine(?array $profile, array $line): ?array
    {
        if (! $profile) {
            return null;
        }
        $extra = $profile['additional_lines'] ?? [];
        unset($profile['additional_lines']);
        $selected = null;
        foreach ([$profile, ...$extra] as $entry) {
            if ($entry['line'] !== $line['line_key']) {
                continue;
            }
            if ($selected !== null) {
                throw new DomainException('У строки несколько профилей печати.');
            }
            foreach (['document', 'factory', 'seller', 'org', 'inn', 'unp'] as $shared) {
                if ($entry[$shared] !== $profile[$shared]) {
                    throw new DomainException('Несовместимые ссылки на документ или компании.');
                }
            }
            if (! str_starts_with($entry['source'], 'https://')) {
                throw new DomainException('Не указан источник гарантии.');
            }
            $selected = $entry;
        }

        return $selected && $selected['item'] === $line['item_key'] ? $selected : null;
    }

    public function queries(array $queries, ?array $p): array
    {
        foreach (self::TABLES as $field => $table) {
            unset($queries['label_party_'.$field]);
            if ($p) {
                if (! Str::isUuid($p[$field])) {
                    throw new DomainException('Нет точной ссылки 1С.');
                }
                $queries['label_party_'.$field] = Read::path('Catalog_'.$table, ['$filter' => "Ref_Key eq guid'".$p[$field]."'", '$top' => 2]);
            }
        }

        return $queries;
    }

    private function contact(array $company, string $kind): string
    {
        $values = collect($company['КонтактнаяИнформация'] ?? [])->whereStrict('Тип', $kind)
            ->pluck('Представление')->map(fn ($v) => trim((string) $v))->filter()->uniqueStrict();
        if ($values->count() !== 1) {
            throw new DomainException('Неоднозначная контактная информация 1С: '.$kind);
        }

        return $values->first();
    }

    /** Drafts have no printable code. Only a fresh, exact unit match can supply it. */
    public function resolved(array $profile, array $line): ?array
    {
        if (empty($profile['await_exact_barcode'])) {
            return $profile;
        }
        $b = $line['barcode'] ?? [];
        $zero = '00000000-0000-0000-0000-000000000000';
        if (($b['origin'] ?? null) !== 'onec_exact' || ($b['type'] ?? null) !== 'EAN13'
            || ($b['item_key'] ?? null) !== $profile['item'] || ($line['item_key'] ?? null) !== $profile['item']
            || ($b['package_key'] ?? null) !== $zero || ($b['characteristic_key'] ?? null) !== $zero
            || ($line['package_key'] ?? null) !== $zero || ($line['characteristic_key'] ?? null) !== $zero) {
            return null;
        }
        try {
            (new LabelBarcode)->layout($b['code'] ?? '', 'EAN13', 300, '40x42');
        } catch (DomainException) {
            return null;
        }
        $profile['code'] = $b['code'];

        return $profile;
    }

    public function supplement(array $p, array $line, array $item, string $organization, callable $rows): array
    {
        if ($line['line_key'] !== $p['line'] || $line['item_key'] !== $p['item']) {
            return $line;
        }
        $zero = '00000000-0000-0000-0000-000000000000';
        $p = $this->resolved($p, $line);
        if (! $p) {
            return $line;
        }
        $f = $line['marking']['fields'];
        if ($line['characteristic_key'] !== $zero || $line['package_key'] !== $zero ||
            $line['article'] !== $p['article'] || $line['name'] !== $p['name'] ||
            ($line['barcode']['code'] ?? null) !== $p['code'] || $organization !== $p['org'] ||
            ($item['Производитель_Key'] ?? null) !== $p['maker'] || empty($f['manufacturer']) ||
            ($item['ПроизводительИмпортерКонтрагент_Key'] ?? null) !== $p['seller'] || empty($f['importer']) ||
            ($item['СтранаПроисхождения_Key'] ?? null) !== $p['country'] || empty($f['country'])) {
            return $line;
        }
        foreach (self::TABLES as $field => $table) {
            $list = $rows('label_party_'.$field);
            if (count($list) !== 1 || ($list[0]['Ref_Key'] ?? null) !== $p[$field] ||
                ($list[0]['DeletionMark'] ?? true) !== false ||
                trim($list[0]['ИНН'] ?? '') !== $p[$field === 'factory' ? 'inn' : 'unp']) {
                throw new DomainException('Изменились реквизиты компании 1С. Сверьте профиль этикетки.');
            }
            $companies[$field] = $list[0];
        }
        if ($f['importer'] !== ($companies['seller']['НаименованиеПолное'] ?? null)) {
            throw new DomainException('Изменился импортёр в 1С.');
        }
        $f['manufacturer'] = trim($companies['factory']['НаименованиеПолное'] ?? '');
        $more = [
            'manufacturer_tax_id' => trim($companies['factory']['ИНН']),
            'manufacturer_address' => $this->contact($companies['factory'], 'Адрес'),
            'importer_tax_id' => trim($companies['seller']['ИНН']),
            'importer_address' => $this->contact($companies['seller'], 'Адрес'),
            'importer_contacts' => $this->contact($companies['org'], 'Телефон'),
            'purpose' => $p['purpose'], 'warranty' => $p['warranty'],
        ];
        foreach ($more as $key => $value) {
            if (filled($f[$key] ?? null) && $f[$key] !== $value) {
                throw new DomainException('Сведения 1С расходятся с источником: '.LabelMarking::FIELDS[$key]);
            }
            $f[$key] = $value;
        }
        $line['marking']['fields'] = $f;
        $line['marking']['confirmed'] = collect(LabelMarking::REQUIRED)->every(fn ($key) => filled($f[$key] ?? null));
        $line['marking']['document'] .= ' · Контрагенты, Организации 1С · '.$p['source'].' · '.substr(hash('sha256', json_encode($p)), 0, 16);

        return $line;
    }
}
