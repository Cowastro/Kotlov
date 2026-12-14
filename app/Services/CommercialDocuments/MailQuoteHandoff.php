<?php

namespace App\Services\CommercialDocuments;

use App\Filament\Resources\CommercialDocuments\CommercialDocumentResource;
use App\Filament\Resources\CrmMailThreads\CrmMailThreadResource;
use App\Models\CommercialDocument;
use App\Models\CrmMailThread;
use App\Services\OfficeAssistant\CurrentMailText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;

/** Review-only handoff to the existing document form; never creates or sends a document. */
final class MailQuoteHandoff
{
    public function authorize(CrmMailThread $thread): void
    {
        abort_unless(auth()->user()?->is_active && auth()->user()->isManager()
            && CrmMailThreadResource::canView($thread)
            && CrmMailThread::visibleTo(auth()->user())->whereKey($thread->id)->exists(), 403);
    }

    public function linkedQuote(CrmMailThread $thread): ?CommercialDocument
    {
        return $this->linkedDocument($thread, 'quote');
    }

    public function documentQuery(CrmMailThread $thread, string $type): Builder
    {
        $this->authorize($thread);
        abort_unless(in_array($type, ['quote', 'invoice'], true), 422);

        return CommercialDocument::query()->where('type', $type)->where('status', '!=', 'cancelled')
            ->where(function ($query) use ($thread, $type): void {
                $query->where('crm_mail_thread_id', $thread->id);
                if ($type === 'invoice') {
                    $query->orWhereHas('sourceDocument', fn ($source) => $source->where('crm_mail_thread_id', $thread->id));
                }
            });
    }

    public function linkedDocument(CrmMailThread $thread, string $type = 'quote'): ?CommercialDocument
    {
        return $this->documentQuery($thread, $type)->orderByDesc('id')->get()
            ->first(fn ($doc) => CommercialDocumentResource::canView($doc));
    }

    public function linkedDocuments(CrmMailThread $thread): Collection
    {
        $this->authorize($thread);

        return CommercialDocument::query()->where(function ($query) use ($thread): void {
            $query->where('crm_mail_thread_id', $thread->id)
                ->orWhereHas('sourceDocument', fn ($source) => $source->where('crm_mail_thread_id', $thread->id));
        })->orderByDesc('id')->get()->filter(fn ($doc) => CommercialDocumentResource::canView($doc))->values();
    }

    public function prepare(CrmMailThread $thread): array
    {
        $this->authorize($thread);
        abort_unless(CommercialDocumentResource::canCreate(), 403);
        $snapshot = $thread->commercialDocuments()->where('type', 'invoice')->whereIn('status', ['sent', 'accepted', 'paid'])
            ->orderByDesc('id')->get()->first(fn ($doc) => CommercialDocumentResource::canView($doc));
        if ($snapshot && ((float) $snapshot->discount_total !== 0.0 || (float) $snapshot->delivery_price !== 0.0)) {
            return ['currency' => $snapshot->currency, 'items' => [],
                'source' => 'В сохранённом счёте есть отдельная скидка или стоимость доставки. Автоматический перенос неполного итога заблокирован: проверьте весь расчёт и заполните форму документа вручную.'];
        }
        if ($snapshot) {
            return ['currency' => $snapshot->currency, 'source' => 'Строки сохранённого счёта '.$snapshot->reference(true).'. Проверьте перенос.',
                'items' => $snapshot->items->map(fn ($item) => $item->only(['product_id', 'name', 'sku', 'unit', 'quantity', 'unit_price', 'discount_percent', 'vat_rate']))->all()];
        }
        $message = $thread->messages()->where('direction', 'outgoing')->whereNotNull('message_id')
            ->reorder()->orderByDesc('received_at')->orderByDesc('id')->first();
        $rows = [];
        $currencies = [];
        if ($message) {
            $text = app(CurrentMailText::class)->extract($message)['new_text'];
            // Deliberately strict: only explicit name, quantity, unit, price and currency. No SKU inference.
            foreach (preg_split('/\R/u', $text) as $line) {
                if (preg_match('/^\s*(?:\d+[.)]\s+)?(?<name>[^\r\n]{2,200}?)\s*[,—–×|]\s*(?<quantity>\d+)\s*(?<unit>шт\.?)\s*(?:[—–|]|по|за|×)\s*(?<price>\d+(?:[.,]\d{2})?)\s*(?<currency>BYN|RUB|EUR|USD|PLN)\s*[.;]?\s*$/iuD', $line, $match)) {
                    $rows[] = ['product_id' => null, 'sku' => null, 'name' => trim($match['name']), 'quantity' => (int) $match['quantity'],
                        'unit' => $match['unit'], 'unit_price' => str_replace(',', '.', $match['price']), 'discount_percent' => 0, 'vat_rate' => null];
                    $currencies[] = strtoupper($match['currency']);
                }
            }
        }
        $currency = count(array_unique($currencies)) === 1 ? $currencies[0] : null;
        if (! $currency) {
            $rows = []; // Never combine amounts in different or unstated currencies.
        }

        return ['currency' => $currency, 'items' => $rows,
            'source' => $message ? 'Предложение к переносу из исходящего письма №'.$message->id.'. Это текст, не подтверждённые реквизиты. Сверьте все позиции, итог, валюту и НДС; добавьте пропущенное.' : 'Согласованных структурированных строк не найдено. Заполните позиции и проверьте цены по переписке.'];
    }

    public function stage(CrmMailThread $thread, array $data, string $type = 'quote'): void
    {
        $this->authorize($thread);
        abort_unless(CommercialDocumentResource::canCreate(), 403);
        abort_unless(in_array($type, ['quote', 'invoice'], true), 422);
        $data = Validator::make($data, [
            'reviewed' => ['accepted'], 'currency' => ['required', 'in:BYN,RUB,EUR,USD,PLN'], 'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.name' => ['required', 'string', 'max:255'], 'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.unit' => ['required', 'string', 'max:40'], 'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.sku' => ['nullable', 'string', 'max:100'], 'items.*.product_id' => ['nullable', 'integer', 'exists:products,id'],
            'items.*.discount_percent' => ['nullable', 'numeric', 'between:0,100'], 'items.*.vat_rate' => ['nullable', 'numeric', 'min:0'],
        ])->validate();
        session()->forget(['commercial_document_product_ids', 'commercial_document_product_quantities']);
        session()->put('commercial_document_prefill', array_replace(app(QuickCommercialOfferService::class)->mailDocumentPrefill($thread), ['currency' => $data['currency'], 'type' => $type]));
        session()->put('commercial_document_items', array_map(fn ($item) => $item + ['line_total' => round((float) $item['quantity'] * (float) $item['unit_price'] * (1 - (float) ($item['discount_percent'] ?? 0) / 100), 2)], $data['items']));
        session()->put('commercial_document_create_mail_draft', false);
        session()->put('commercial_document_mail_handoff_thread_id', $thread->id);
        session()->put('commercial_document_mail_handoff_type', $type);
    }
}
