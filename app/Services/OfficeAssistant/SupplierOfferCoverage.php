<?php

namespace App\Services\OfficeAssistant;

use App\Models\CrmMailMessage;
use App\Models\OfficeAssistantCase;

/** Evaluates only explicitly selected offers, never sums alternative quotations by accident. */
final class SupplierOfferCoverage
{
    public function fingerprint(OfficeAssistantCase $case): string
    {
        return hash('sha256', json_encode([$case->version, $case->payload['supplier_replies'] ?? [], $case->payload['selected_supplier_draft_ids'] ?? null]));
    }

    public function evaluate(OfficeAssistantCase $case, array $payload): array
    {
        $required = collect($payload['lines'] ?? [])->where('stock_confirmed', false)->values();
        if ($required->pluck('product_id')->unique()->count() !== $required->count()) {
            return ['ready' => false, 'draft_ids' => [], 'reason' => 'Повторяющиеся строки одной модели требуют сверки состава менеджером.'];
        }
        $drafts = $case->drafts()->where('version', $case->version)->where('kind', 'supplier_request')->where('state', '!=', 'superseded')->get()->keyBy('id');
        $selected = $payload['selected_supplier_draft_ids'] ?? null;
        if ($selected === null) {
            $selected = [];
            foreach ($required as $line) {
                $matches = $drafts->filter(fn ($d) => (int) ($d->payload['supplier_id'] ?? 0) === (int) ($line['supplier_id'] ?? -1)
                    && collect($d->payload['requested_lines'] ?? [])->contains(fn ($r) => (int) $r['product_id'] === (int) $line['product_id']));
                if ($matches->count() !== 1) {
                    return ['ready' => false, 'draft_ids' => [], 'reason' => 'Выберите предложения поставщиков для всего запрошенного количества.'];
                }
                $selected[] = $matches->first()->id;
            }
        }
        $selected = array_values(array_unique(array_map('intval', $selected)));
        $totals = [];
        foreach ($selected as $id) {
            $draft = $drafts->get($id);
            $reply = $payload['supplier_replies'][(string) $id] ?? [];
            if (! $draft || $draft->state !== 'sent' || ! ($reply['message_id'] ?? null) || collect($reply['decisions'] ?? [])->contains(fn ($d) => ($d['reason'] ?? '') !== 'partial_supply')) {
                return ['ready' => false, 'draft_ids' => $selected, 'reason' => 'Выбранное предложение ещё не подтверждено или требует ручной сверки.'];
            }
            $latest = CrmMailMessage::where('thread_id', $draft->mail_thread_id)->where('direction', 'incoming')->reorder()->latest('received_at')->latest('id')->value('id');
            if ((int) $latest !== (int) $reply['message_id']) {
                return ['ready' => false, 'draft_ids' => $selected, 'reason' => 'Есть новое входящее от выбранного поставщика. Сначала проверьте его.'];
            }
            foreach ($reply['confirmations'] ?? [] as $product => $confirmation) {
                $request = collect($draft->payload['requested_lines'] ?? [])->firstWhere('product_id', (int) $product);
                $line = $required->firstWhere('product_id', (int) $product);
                if (! $request || ! $line || $request['requested_sku'] !== $line['requested_sku'] || ! is_numeric($confirmation['quantity'] ?? null) || $confirmation['quantity'] <= 0 || $confirmation['quantity'] > (float) $request['quantity'] || ! app(SupplierQuoteMoney::class)->confirmed($confirmation) || (isset($confirmation['money_schema']) && (int) ($confirmation['source_message_id'] ?? 0) !== (int) $reply['message_id']) || ($confirmation['date'] ?? '') < now()->toDateString() || (int) ($confirmation['message_id'] ?? 0) !== (int) $reply['message_id']) {
                    return ['ready' => false, 'draft_ids' => $selected, 'reason' => 'В выбранном комплекте есть неподтверждённая модель или количество.'];
                }
                $totals[$product] = ($totals[$product] ?? 0) + (float) $confirmation['quantity'];
            }
        }
        foreach ($required as $line) {
            $need = (float) ($line['needed_quantity'] ?? $line['quantity']);
            if ($need <= 0 || abs(($totals[$line['product_id']] ?? 0) - $need) > 0.00001) {
                return ['ready' => false, 'draft_ids' => $selected, 'reason' => 'Выбранный комплект не покрывает точно '.$need.' '.($line['unit'] ?? 'шт.').' '.$line['requested_sku'].'. Альтернативные предложения не суммируются автоматически.'];
            }
        }

        return ['ready' => true, 'draft_ids' => $selected, 'reason' => 'Выбранные предложения покрывают весь комплект.'];
    }
}
