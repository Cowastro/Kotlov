<?php

namespace App\Services\CommercialDocuments;

use App\Models\CommercialDocument;
use App\Models\IntegrationProduct;
use App\Models\OneCItem;
use App\Models\OneCOrderProfile;
use App\Models\OneCReference;
use App\Services\Integrations\OneCBridge\OneCInvoiceExport;
use App\Services\Integrations\OneCBridge\OneCReferences;
use App\Services\Integrations\OneCBridge\OneCStock;
use DomainException;
use Illuminate\Support\Facades\DB;

class InvoiceReceipts
{
    public function __construct(private OneCInvoiceExport $export, private InvoiceAccounting $accounting) {}

    public function peers(CommercialDocument $d)
    {
        return CommercialDocument::where('type', 'invoice')->where('client_unp', $d->client_unp)->where('currency', $d->currency)->whereYear('issued_at', $d->issued_at->year)->whereNotIn('status', ['cancelled', 'rejected'])->where('seller_snapshot->unp', $d->seller_snapshot['unp'] ?? '')->whereKeyNot($d->id)->when(blank($d->client_unp), fn ($q) => $q->whereRaw('1=0'));
    }

    public function organization(CommercialDocument $d): string
    {
        $org = data_get($d->onec_invoice_state, 'expected.Организация_Key');
        if (! $org && filled($d->seller_snapshot['unp'] ?? null)) {
            $keys = OneCOrderProfile::where('document', 'invoice')->where('is_active', true)->get()->filter(fn ($p) => ($p->meta['invoice_seller_unp'] ?? null) === $d->seller_snapshot['unp'])->pluck('header.Организация_Key')->filter()->unique();
            if ($keys->count() === 1) {
                $org = $keys->first();
            }
        }
        if (! $org || $org === OneCReferences::ZERO) {
            throw new DomainException('Уточните организацию в схеме счёта 1С.');
        }

        return $org;
    }

    public function lines(CommercialDocument $d, string $numbers, int $year)
    {
        $tokens = array_unique(preg_split('/[,;\s]+/u', trim($numbers), -1, PREG_SPLIT_NO_EMPTY));
        if (! $tokens || count($tokens) > 30) {
            throw new DomainException('Введите от 1 до 30 номеров поступлений.');
        }
        $base = DB::table('onec_purchase_lines')->whereYear('doc_date', $year)->where('organization_key', $this->organization($d));
        $docs = (clone $base)->distinct()->get(['doc_key', 'doc_number']);
        $keys = [];
        foreach ($tokens as $n) {
            $matches = $docs->filter(fn ($doc) => ctype_digit($n) ? preg_match('/(?:^|\D)0*'.preg_quote(ltrim($n, '0'), '/').'$/D', $doc->doc_number) : $doc->doc_number === $n);
            if ($matches->count() !== 1) {
                throw new DomainException("Приход $n за $year год отсутствует или найдено несколько. Проверьте полный номер и синхронизацию.");
            }
            $keys[] = $matches->first()->doc_key;
        }

        return $base->whereIn('doc_key', $keys)->orderBy('id')->get();
    }

    public function editable(CommercialDocument $d): bool
    {
        return $d->type === 'invoice' && ! $d->onec_invoice_guid && ! $this->accounting->hasExport($d) && ! in_array($d->status, ['cancelled', 'rejected'], true);
    }

    private function key($id, $char = null): string
    {
        return strtolower($id.($char && $char !== OneCReferences::ZERO ? '#'.$char : ''));
    }

    public function report(CommercialDocument $d, string $numbers, int $year, array $others = [], array $choices = []): array
    {
        $lines = $this->lines($d, $numbers, $year);
        $docs = $others ? $this->peers($d)->whereKey($others)->get() : collect();
        if (count($others) !== $docs->count()) {
            throw new DomainException('Проверьте покупателя, год и организацию выбранных счетов.');
        }
        $rows = $issues = $options = $suggestions = $labels = [];
        foreach ($lines as $l) {
            $k = $this->key($l->item_key, $l->characteristic_key);
            $rows[$k]['in'] = ($rows[$k]['in'] ?? 0) + (int) round($l->quantity * 1000);
            $rows[$k]['from'][$l->doc_number] = $l->doc_number;
        }
        $cards = IntegrationProduct::whereHas('source', fn ($q) => $q->where('code', 'onec'))->whereIn('external_id', array_keys($rows))->where(fn ($q) => $q->whereNull('match_status')->orWhere('match_status', '!=', 'ignored'))->get();
        $seen = [];
        $units = [];
        $editable = $this->editable($d);
        $organization = $this->organization($d);
        foreach ($docs->prepend($d) as $doc) {
            if ($this->organization($doc) !== $organization) {
                throw new DomainException('Разные организации.');
            }
            $expected = data_get($doc->onec_invoice_state, 'expected.Товары', []);
            if ($doc->onec_invoice_guid) {
                if (! $expected || isset($seen[$doc->onec_invoice_guid])) {
                    throw new DomainException('Нет строк 1С или заказ выбран дважды. Обновите сверку.');
                }
                $seen[$doc->onec_invoice_guid] = true;
                foreach ($expected as $r) {
                    $k = $this->key($r['Номенклатура_Key'], $r['Характеристика_Key'] ?? null);
                    $rows[$k]['out'] = ($rows[$k]['out'] ?? 0) + (int) round($r['Количество'] * 1000);
                    $rows[$k]['to'][$doc->number] = $doc->number;
                }

                continue;
            }
            $known = $this->export->mappings($doc);
            foreach ($doc->items as $item) {
                $id = $item->id;
                $card = $known[$id] ?? null;
                $unit = rtrim(mb_strtolower(trim($item->accounting_unit ?: $item->unit)), '.');

                $valid = function ($c) use ($unit, &$units) {
                    if ($unit === '') {
                        return false;
                    }
                    if (array_key_exists($c->external_id, $units)) {
                        return $units[$c->external_id] === $unit;
                    }
                    $m = OneCItem::fromExchangeKey($c->external_id);

                    if (! $m || $m->deletion_mark || $m->is_folder) {
                        return false;
                    }

                    return $unit === ($units[$c->external_id] = rtrim(mb_strtolower(trim((string) OneCReference::where('kind', 'unit')->where('ref_key', $m->unit_key)->value('description'))), '.'));
                };
                if (! $card && $doc->is($d) && ! $item->onec_integration_product_id && $editable) {
                    $labels[$id] = $item->name.' · '.($item->accounting_quantity ?: $item->quantity).' '.$unit;
                    $eligible = $cards->filter(fn ($c) => (! $c->product_id || $c->product_id === $item->product_id) && $valid($c));
                    $options[$id] = $eligible->mapWithKeys(fn ($c) => [$c->id => $c->name.' · приход '.($rows[$c->external_id]['in'] / 1000).' '.$unit])->all();
                    $matches = $eligible->filter(fn ($c) => mb_strtolower(trim($c->name)) === mb_strtolower(trim($item->name)) ||
                    (filled($item->sku) && $item->sku === $c->external_sku) ||
                    (preg_match('/^(?:BEREG|TDK)-(\d{6,})$/iD', (string) $item->sku, $m) && ($c->external_sku === $m[1] || preg_match('/(?<![\pL\d])'.$m[1].'(?![\pL\d])/u', $c->name))));
                    if ($matches->count() === 1) {
                        $suggestions[$id] = $matches->first()->id;
                    }
                    if (! empty($choices[$id])) {
                        $card = $eligible->firstWhere('id', $choices[$id]);
                    }
                }
                if (! $card || ! $valid($card)) {
                    $issues[] = $doc->number.' · '.$item->name.' — уточните карточку и единицу '.$unit;

                    continue;
                }
                $k = $card->external_id;
                $rows[$k]['out'] = ($rows[$k]['out'] ?? 0) + (int) round(($item->accounting_quantity ?: $item->quantity) * 1000);
                $rows[$k]['to'][$doc->number] = $doc->number;
            }
        }
        $items = OneCItem::whereIn('ref_key', array_map(fn ($k) => explode('#', $k)[0], array_keys($rows)))->get()->keyBy('ref_key');
        foreach ($rows as $k => &$row) {
            $m = $items->get(explode('#', $k)[0]);
            $row['name'] = $m ? $m->code.' '.$m->description : $k;
            if (str_contains($k, '#')) {
                $row['name'] .= ' · '.explode('#', $k)[1];
            }
            $row['free'] = $m && ! str_contains($k, '#') && OneCStock::fresh($m) ? OneCStock::free($m) : '—';
            $row['balance'] = ($row['in'] ?? 0) - ($row['out'] ?? 0);
        }
        $sync = $lines->min('synced_at');
        $stamp = hash('sha256', serialize([$d->id, $d->items->map(fn ($i) => [$i->id, $i->sku, $i->product_id, $i->onec_integration_product_id])->values()->all(), $lines->toArray(), $options, $labels]));

        return compact('rows', 'issues', 'options', 'suggestions', 'labels', 'stamp', 'sync');
    }

    public function confirm(CommercialDocument $d, array $data): void
    {
        DB::transaction(function () use ($d, $data) {
            $doc = CommercialDocument::lockForUpdate()->findOrFail($d->id);
            if (! $this->editable($doc)) {
                throw new DomainException('Связанный счёт доступен только для сверки.');
            }
            $doc->setRelation('items', $doc->items()->lockForUpdate()->get());
            $r = $this->report($doc, $data['numbers'], $data['year'], $data['others'] ?? []);
            if ($r['stamp'] !== ($data['stamp'] ?? '')) {
                throw new DomainException('Данные изменились. Повторите подбор.');
            }
            $choices = array_filter($data['choices'] ?? []);
            if (! $choices) {
                throw new DomainException('Выберите хотя бы одну карточку.');
            }
            foreach ($choices as $id => $card) {
                if (! isset($r['options'][$id][$card])) {
                    throw new DomainException('Карточка недоступна для этой строки.');
                }
                $doc->items->find($id)->forceFill(['onec_integration_product_id' => $card])->saveQuietly();
            }
        });
    }
}
