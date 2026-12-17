<?php

namespace App\Services\Integrations\OneCBridge;

use App\Models\OneCAgentTask;
use App\Models\OneCItem;
use App\Models\OneCOrderProfile;
use App\Models\OneCReference;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class QuickPurchase
{
    public function __construct(private OneCOrderExport $orders, private OneCSupplierOrderExport $supplier, private OneCAgentTasks $tasks) {}

    public function profile($id): OneCOrderProfile
    {
        $p = OneCOrderProfile::where('document', 'supplier')->where('is_active', true)->find($id);
        if (! $p || ($p->header['Валюта_Key'] ?? null) !== OneCPurchaseCosts::BYN || empty($p->header['Организация_Key']) || empty($p->header['Склад_Key'])) {
            throw new DomainException('Выберите схему поставщика в BYN со складом.');
        }

        return $p;
    }

    public function choices($profile, $unp): array
    {
        if (! $profile || ! $unp) {
            return [];
        }

        return $this->orders->contracts($this->orders->counterpartyByTaxId($unp)?->ref_key, $this->profile($profile)->header['Организация_Key']);
    }

    public function recognize(array $input): array
    {
        $form = collect($input)->only(['number', 'date', 'unp', 'currency', 'gross', 'vat'])->map(fn ($v) => is_scalar($v) ? (string) $v : null)->all();
        $form['rows'] = [];
        foreach ($input['rows'] as $r) {
            $r = collect($r)->only(['sku', 'name', 'unit', 'quantity', 'net', 'vat', 'gross', 'rate'])->map(fn ($v) => is_scalar($v) ? (string) $v : null)->all();
            $cards = OneCItem::where('deletion_mark', false)->where('is_folder', false)->where(function ($q) use ($r) {
                $q->where('description', $r['name'] ?? '');
                if (filled($r['sku'] ?? null)) {
                    $q->orWhere('article', $r['sku'])->orWhere('code', $r['sku']);
                }
            })->limit(2)->get();
            $r['key'] = $cards->count() === 1 ? $cards->first()->ref_key : null;
            $form['rows'][] = $r;
        }

        return $form;
    }

    public function repeat(int $profile, string $number, int $year): array
    {
        $org = $this->profile($profile)->header['Организация_Key'];
        if (! preg_match('/^[1-9]\d{0,8}$/D', $number)) {
            throw new DomainException('Введите короткий номер одного поступления.');
        }
        $rows = DB::table('onec_purchase_lines')->whereYear('doc_date', $year)->where('organization_key', $org)->where('doc_number', 'like', '%'.$number)->get()->filter(fn ($r) => preg_match('/(?:^|\D)0*'.$number.'$/D', $r->doc_number));
        if ($rows->pluck('doc_key')->unique()->count() !== 1 || $rows->pluck('partner_key')->unique()->count() !== 1 || ! $rows->first()->partner_key) {
            throw new DomainException('Нужно одно поступление с поставщиком.');
        }
        $refs = OneCReference::where('kind', 'counterparty')->where('owner_key', $rows->first()->partner_key)->where('deletion_mark', false)->get();
        $form = ['unp' => $refs->count() === 1 ? $refs->first()->inn : null, 'rows' => []];
        // The lightweight cost index has no agreement. Reuse it only from this exact cached source.
        $last = OneCAgentTask::where('type', ODataReadTaskHandler::TYPE)->where('status', OneCAgentTask::DONE)->where('payload->purchases', true)->latest('id')->first();
        if ($last && $form['unp']) {
            $options = $this->choices($profile, $form['unp']);
            foreach (array_slice(array_keys($last->payload['queries'] ?? []), 0, 3) as $part) {
                $doc = collect(ODataReadTaskHandler::part($last, $part)['json']['value'] ?? [])->firstWhere('Ref_Key', $rows->first()->doc_key);
                if ($doc && ($doc['Контрагент_Key'] ?? null) === $refs->first()->ref_key && isset($options[$doc['Договор_Key'] ?? ''])) {
                    $form['contract'] = $doc['Договор_Key'];
                    break;
                }
            }
        }
        foreach ($rows as $r) {
            if ($r->currency_key !== OneCPurchaseCosts::BYN || ! in_array($r->characteristic_key, [null, OneCReferences::ZERO], true)) {
                throw new DomainException('Поддерживаются закупки BYN без характеристик.');
            }
            $card = OneCItem::where('ref_key', $r->item_key)->first();
            $form['rows'][] = ['key' => $r->item_key, 'name' => $card?->description, 'quantity' => $r->quantity, 'price' => $r->price_gross, 'unit' => OneCReference::where('kind', 'unit')->where('ref_key', $card?->unit_key)->value('description')];
        }

        return $form;
    }

    private function amount($value, int $scale = 2): int
    {
        $str = str_replace(',', '.', trim((string) $value));
        if (! preg_match('/^\d{1,8}(?:\.\d{1,'.$scale.'}0*)?$/D', $str)) {
            throw new DomainException('Проверьте числа и точность сумм в накладной.');
        }

        return (int) round((float) $str * 10 ** $scale);
    }

    public function prepare(array $data, bool $receipt): array
    {
        $profile = $this->profile($data['profile']);
        $h = $profile->header;
        $org = $h['Организация_Key'];
        $cp = $this->orders->counterpartyByTaxId((string) $data['unp']);
        if (! $cp || ! $cp->owner_key || ! isset($this->choices($profile->id, $data['unp'])[$data['contract']])) {
            throw new DomainException('Проверьте УНП, поставщика и договор 1С.');
        }
        if (empty($data['rows']) || count($data['rows']) > 100) {
            throw new DomainException('Нужно от 1 до 100 строк.');
        }
        $rows = [];
        $grossTotal = $vatTotal = 0;
        $rates = OneCReference::where('kind', 'vat_rate')->where('deletion_mark', false)->get();
        foreach (array_values($data['rows']) as $i => $r) {
            $m = OneCItem::where('ref_key', $r['key'] ?? '')->where('deletion_mark', false)->where('is_folder', false)->first();
            $normalize = fn ($v) => mb_strtolower(rtrim(trim((string) $v), '.'));
            $unit = $normalize(OneCReference::where('kind', 'unit')->where('ref_key', $m?->unit_key)->where('deletion_mark', false)->value('description'));
            $qty = $this->amount($r['quantity'], 3) / 1000;
            if (! $m || $m->characteristic_count || ! $qty || ! $unit || $unit !== $normalize($r['unit'])) {
                throw new DomainException('Строка '.($i + 1).' — проверьте карточку, единицу и количество.');
            }
            if (! $receipt) {
                $price = $this->amount($r['price'], 4) / 10000;
                if (! $price) {
                    throw new DomainException('Укажите цену с НДС.');
                }
                $rows[] = ['key' => $m->ref_key, 'qty' => $qty, 'purchase_price' => $price, 'characteristic' => null, 'item' => new OrderItem];

                continue;
            }
            $rate = $this->amount($r['rate'], 2) / 100;
            $net = $this->amount($r['net']);
            $vat = $this->amount($r['vat']);
            $gross = $this->amount($r['gross']);
            $refs = $rates->filter(fn ($v) => preg_match('/^'.preg_quote((string) $rate, '/').'\s*%$/u', trim($v->description)));
            if (! $net || $refs->count() !== 1 || $net + $vat !== $gross || round($net * $rate / 100) != (float) $vat) {
                throw new DomainException('Строка '.($i + 1).' — проверьте сумму без НДС, ставку, НДС и итог.');
            }
            $price = round($net / 100 / $qty, 4);
            if (round($price * $qty * 100) != $net) {
                throw new DomainException('Не сходится цена в строке '.($i + 1));
            }
            $grossTotal += $gross;
            $vatTotal += $vat;
            $rows[] = ['LineNumber' => (string) ($i + 1), 'КодСтроки' => $i + 1, 'ИдентификаторСтроки' => (string) Str::uuid(), 'Номенклатура_Key' => $m->ref_key, 'Склад_Key' => $h['Склад_Key'], 'Количество' => $qty, 'КоличествоУпаковок' => $qty, 'Цена' => $price, 'Сумма' => $net / 100, 'СтавкаНДС_Key' => $refs->first()->ref_key, 'СуммаНДС' => $vat / 100, 'СуммаСНДС' => $gross / 100, 'СуммаВзаиморасчетов' => $gross / 100, 'СуммаНДСВзаиморасчетов' => $vat / 100];
        }

        $date = now('Europe/Minsk');
        if ($receipt) {
            $number = mb_strtoupper(trim((string) $data['number']));
            if (! preg_match('/^[\pL\d.\/ -]{1,35}$/uD', $number) || ! validator($data, ['date' => 'required|date_format:Y-m-d'])->passes()) {
                throw new DomainException('Уточните серию, номер и дату накладной.');
            }
            if (($data['currency'] ?? null) !== 'BYN' || $grossTotal !== $this->amount($data['gross']) || $vatTotal !== $this->amount($data['vat'])) {
                throw new DomainException('Сверьте валюту BYN, НДС и итог накладной со строками.');
            }
            $incoming = $data['date'].'T00:00:00';
            $body = collect($h)->only(['Организация_Key', 'Склад_Key', 'Валюта_Key', 'Подразделение_Key', 'Менеджер_Key'])->all() + [
                'Date' => $date->format('Y-m-d\TH:i:s'), 'Posted' => false, 'ХозяйственнаяОперация' => 'ЗакупкаУПоставщика', 'НалогообложениеНДС' => 'ПродажаОблагаетсяНДС', 'ПорядокРасчетов' => 'ПоДоговорамКонтрагентов', 'ЦенаВключаетНДС' => false, 'ВалютаВзаиморасчетов_Key' => OneCPurchaseCosts::BYN, 'НомерВходящегоДокумента' => $number, 'ДатаВходящегоДокумента' => $incoming, 'Контрагент_Key' => $cp->ref_key, 'Партнер_Key' => $cp->owner_key, 'Договор_Key' => $data['contract'], 'СуммаДокумента' => $grossTotal / 100, 'СуммаВзаиморасчетов' => $grossTotal / 100, 'Товары' => $rows];
            $find = ODataReadTaskHandler::path(OneCPurchaseCosts::ENTITY, ['$filter' => "Организация_Key eq guid'$org' and Контрагент_Key eq guid'".$cp->ref_key."' and НомерВходящегоДокумента eq '$number' and ДатаВходящегоДокумента eq datetime'$incoming' and DeletionMark eq false", '$select' => 'Ref_Key,Number', '$top' => '1']);
            $identity = [$org, $cp->ref_key, $number, $incoming];
        } else {
            $source = $this->repeat($profile->id, $data['origin'], $data['year']);
            if (! $source['unp'] || $source['unp'] !== $cp->inn || array_diff(array_column($rows, 'key'), array_column($source['rows'], 'key'))) {
                throw new DomainException('Поставщик или товары отличаются от поступления.');
            }
            $identity = [$org, $cp->ref_key, $data['year'], $data['origin'], $date->toDateString()];
            $marker = 'REP-'.substr(hash('sha256', json_encode($identity)), 0, 20);
            $vatRef = $rates->firstWhere('ref_key', $profile->row_defaults['СтавкаНДС_Key'] ?? null);
            if (! $vatRef || ! preg_match('/^\d+(?:[.,]\d+)?\s*%$/u', $vatRef->description)) {
                throw new DomainException('Уточните ставку НДС в схеме поставщика.');
            }
            $body = $this->supplier->body(new Order(['number' => $marker]), ['lines' => $rows], $profile, $cp->ref_key, $data['contract'], true);
            $body['Posted'] = false;
            unset($body['Статус'],$body['Согласован'],$body['Соглашение_Key']);
            $body['Комментарий'] = 'Повторная закупка по поступлению №'.$data['origin'].' · '.$marker;
            $find = OneCSupplierOrderExport::findPath($cp->ref_key, $marker, $body['Комментарий']);
        }
        $fingerprint = hash('sha256', json_encode($identity));

        return compact('body', 'find', 'fingerprint');
    }

    public function queue(array $data, bool $receipt, User $user): OneCAgentTask
    {
        abort_unless($user->isAdmin(), 403);

        return DB::transaction(function () use ($data, $receipt, $user) {
            OneCOrderProfile::lockForUpdate()->findOrFail($data['profile']);
            $payload = $this->prepare($data, $receipt);
            $type = $receipt ? PurchaseDraftHandler::TYPE : SupplierOrderTaskHandler::TYPE;
            OneCReference::where('kind', 'counterparty')->where('ref_key', $payload['body']['Контрагент_Key'])->lockForUpdate()->firstOrFail();
            $old = OneCAgentTask::lockForUpdate()->where('type', $type)->where('payload->fingerprint', $payload['fingerprint'])->where('status', '!=', OneCAgentTask::CANCELLED)->first();
            if ($old) {
                throw new DomainException('Уже есть задача №'.$old->id.'. Проверьте её в мосте 1С.');
            }

            return $this->tasks->enqueue($type, null, ($receipt ? 'Накладная №'.$data['number'] : 'Заказ по поступлению №'.$data['origin']).' · '.$data['unp'].' · '.$payload['body']['СуммаДокумента'].' BYN', $user, $payload);
        });
    }
}
