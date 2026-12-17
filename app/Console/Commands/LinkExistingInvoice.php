<?php

namespace App\Console\Commands;

use App\Models\CommercialDocument;
use App\Models\OneCAgentTask;
use App\Models\User;
use App\Services\Integrations\OneCBridge\ExistingInvoice;
use App\Services\Integrations\OneCBridge\ODataReadTaskHandler as Read;
use App\Services\Integrations\OneCBridge\OneCAgentTasks;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

final class LinkExistingInvoice extends Command
{
    protected $signature = 'invoice:link-existing {invoice} {number} {--actor=} {--items=} {--confirm=}';

    protected $description = 'Сверить черновик с проведённым заказом 1С и привязать только в CRM';

    public function handle(ExistingInvoice $service): int
    {
        $actor = User::findOrFail($this->option('actor'));
        $invoice = CommercialDocument::where('number', $this->argument('invoice'))->sole();
        $number = $this->argument('number');
        try {
            if (! $actor->is_active || ! $actor->isAdmin() || ! preg_match('/^[\pL\d-]{1,32}$/u', $number)
                || ! $invoice->issued_at || $invoice->type !== 'invoice' || $invoice->onec_invoice_guid) {
                throw new DomainException('Проверьте администратора, черновик и полный номер 1С. Повторная связь запрещена.');
            }
            $start = $invoice->issued_at->format('Y-m-d');
            $end = $invoice->issued_at->copy()->addDay()->format('Y-m-d');
            $data = $this->read($invoice, $actor, ['orders' => Read::path('Document_ЗаказКлиента', [
                '$filter' => "Number eq '$number' and Date ge datetime'{$start}T00:00:00' and Date lt datetime'{$end}T00:00:00'",
                '$top' => '2',
            ])]);
            $order = $data['orders'][0] ?? [];
            if (count($data['orders']) !== 1 || empty($order['Товары']) || count($order['Товары']) > 50) {
                throw new DomainException('Нужен один заказ от даты счёта с 1–50 строками.');
            }
            $queries = [];
            foreach (['buyer' => ['Контрагенты', 'Контрагент_Key'], 'seller' => ['Организации', 'Организация_Key'],
                'currency' => ['Валюты', 'Валюта_Key'], 'goods' => ['Номенклатура', 'Номенклатура_Key'], 'vat' => ['СтавкиНДС', 'СтавкаНДС_Key']] as $name => [$catalog, $key]) {
                $keys = in_array($name, ['goods', 'vat'], true) ? array_column($order['Товары'], $key) : [$order[$key]];
                $filters = [];
                foreach (array_unique($keys) as $guid) {
                    if (! Str::isUuid($guid)) {
                        throw new DomainException('Ошибка ссылки 1С.');
                    }
                    $filters[] = "Ref_Key eq guid'$guid'";
                }
                $queries[$name] = Read::path('Catalog_'.$catalog, ['$filter' => implode(' or ', $filters)] +
                    ($name === 'goods' ? ['$expand' => 'ЕдиницаИзмерения'] : ['$select' => 'Ref_Key,DeletionMark,Description'.(in_array($name, ['seller', 'buyer'], true) ? ',ИНН' : '')]));
            }
            $data += $this->read($invoice, $actor, $queries);
            if (! preg_match('/^[1-9][0-9]*(,[1-9][0-9]*)*$/D', (string) $this->option('items'))) {
                $this->table(['ID CRM', 'Сейчас'], $invoice->items->map(fn ($item) => [$item->id, $item->name])->all());
                $goods = collect($data['goods'])->keyBy('Ref_Key');
                $this->table(['Строка 1С', 'Товар', 'С НДС'], collect($order['Товары'])->map(fn ($line, $i) => [
                    $i + 1, $goods[$line['Номенклатура_Key']]['Description'] ?? '—', $line['СуммаСНДС'],
                ])->all());
                $this->info('Задайте --items=... в порядке 1С. Счёт не изменён.');

                return self::SUCCESS;
            }
            $data['item_ids'] = array_map('intval', explode(',', (string) $this->option('items')));
            $plan = $service->prepare($invoice, $number, $data);
            $this->table(['ID', 'Было', 'Из 1С', 'Количество', 'Цена без НДС', 'НДС', 'Итого'], collect($plan['lines'])->map(fn ($l) => [
                $l['id'], $invoice->items->find($l['id'])->name, $l['name'], $l['quantity'].' '.$l['accounting_unit'], $l['net_unit_price'], $l['vat_amount'], $l['line_total'],
            ])->all());
            $this->info($invoice->number.' → '.$number.' · '.$invoice->total.' → '.$plan['totals']['total'].' BYN');
            if (! $this->option('confirm')) {
                $this->line('--confirm='.$plan['token']);

                return self::SUCCESS;
            }
            $linked = $service->link($invoice, $number, $data, $this->option('confirm'), $actor);
            $this->info('Связано в CRM: '.$linked->onec_invoice_number);

            return self::SUCCESS;
        } catch (DomainException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function read(CommercialDocument $invoice, User $actor, array $queries): array
    {
        $task = app(OneCAgentTasks::class)->enqueue(Read::TYPE, $invoice, 'Сверка '.$invoice->number, $actor, ['queries' => $queries]);
        $deadline = time() + 60;
        while (in_array($task->status, OneCAgentTask::ACTIVE, true) && time() < $deadline) {
            sleep(1);
            $task->refresh();
        }
        $data = [];
        foreach (array_keys($queries) as $name) {
            $part = Read::part($task, $name);
            if ($task->status !== OneCAgentTask::DONE || $part['code'] !== 200 || ! is_array($part['json']['value'] ?? null)
                || isset($part['json']['odata.nextLink']) || isset($part['json']['@odata.nextLink'])) {
                throw new DomainException('Нет полного ответа 1С, задача №'.$task->id);
            }
            $data[$name] = $part['json']['value'];
        }

        return $data;
    }
}
