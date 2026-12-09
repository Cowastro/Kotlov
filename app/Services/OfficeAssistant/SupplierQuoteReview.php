<?php

namespace App\Services\OfficeAssistant;

use App\Models\CommercialDocument;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\OfficeAssistantCase;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/** Projects the existing selected supplier branches; no second RFQ or mail store. */
final class SupplierQuoteReview
{
    public function required(OfficeAssistantCase $case): bool
    {
        $lines = $case->payload['lines'] ?? [];

        if (count($lines) > 1 || collect($lines)->contains(fn ($line) => ! empty($line['required_characteristics']) || $this->tokens($line['name'] ?? '') !== [])) {
            return true;
        }
        $input = $case->thread?->messages()->where('direction', 'incoming')->reorder()->latest('received_at')->latest('id')->first();
        $newText = $input ? app(CurrentMailText::class)->extract($input)['new_text'] : '';

        return collect($lines)->contains(fn ($line) => $this->tokens(implode("\n", $this->rowsFor($newText, $line['requested_sku']))) !== []);
    }

    private function access(OfficeAssistantCase $case, User $actor): CrmMailThread
    {
        $thread = $case->thread()->firstOrFail();
        $currentActor = $actor->fresh();
        if (! $currentActor?->is_active || ! $currentActor->isManager() || ! $thread->mailbox?->isVisibleTo($actor)
            || ! app(AssistantOwnership::class)->owned($case, $thread) || app(AssistantConversationGuard::class)->inspect($thread)) {
            throw new RuntimeException('Проверка недоступна: изменился владелец, доступ или переписка.');
        }

        return $thread;
    }

    public function canReview(OfficeAssistantCase $case, User $actor): bool
    {
        try {
            $this->access($case, $actor);

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    public function inspect(OfficeAssistantCase $case, User $actor): array
    {
        $this->access($case, $actor);

        return $this->analyse($case, $actor);
    }

    private function analyse(OfficeAssistantCase $case, User $actor): array
    {
        $thread = $case->thread()->firstOrFail();
        $payload = $case->payload;
        // Catalogue sale-price warnings are reviewed below, not evidence against purchase facts.
        foreach ($payload['supplier_replies'] ?? [] as $id => $reply) {
            $payload['supplier_replies'][$id]['decisions'] = array_values(array_filter($reply['decisions'] ?? [],
                fn ($d) => ! in_array($d['reason'] ?? '', ['sale_price_requires_review', 'margin_requires_review'], true)));
        }
        $plan = app(SupplierOfferCoverage::class)->evaluate($case, $payload);
        $issues = $plan['ready'] ? [] : [$plan['reason']];
        $customer = $thread->messages()->where('direction', 'incoming')->reorder()->latest('received_at')->latest('id')->first();
        $inputId = $payload['input_message_id'] ?? $case->processed_message_id;
        if ($inputId && (int) $inputId !== (int) $customer?->id) {
            $issues[] = 'Есть новое входящее клиента после исходного запроса. Сначала сверьте состав заявки.';
        }
        $sourceCustomer = $inputId ? $thread->messages()->whereKey($inputId)->where('direction', 'incoming')->first() : $customer;

        try {
            $customerSources = $sourceCustomer ? app(AssistantInput::class)->sources($sourceCustomer, currentTextOnly: true) : ['body' => '', 'attachments' => []];
            $customerText = implode("\n", [$customerSources['body'], ...array_column($customerSources['attachments'], 'text')]);
        } catch (\Throwable) {
            $customerText = '';
            $issues[] = 'Не удалось прочитать исходный запрос и вложения. Проверьте требования клиента.';
        }
        $sources = [];
        foreach ($plan['draft_ids'] as $id) {
            $replyId = $payload['supplier_replies'][(string) $id]['message_id'] ?? null;
            $draft = $case->drafts()->whereKey($id)->first();
            $message = $replyId ? CrmMailMessage::visibleTo($actor)->whereKey($replyId)->where('thread_id', $draft?->mail_thread_id)->first() : null;
            if (! $message) {
                $issues[] = 'Нет доступа к подтверждению выбранного поставщика или письмо отсутствует.';

                continue;
            }
            if ($message) {
                try {
                    $read = app(AssistantInput::class)->sources($message, currentTextOnly: true);
                } catch (\Throwable) {
                    $issues[] = 'Не удалось прочитать ответ или счёт поставщика №'.$message->id.'.';

                    continue;
                }
                $sources[$id] = ['message_id' => $message->id, 'parts' => [
                    ['name' => 'Письмо №'.$message->id, 'text' => $read['body']],
                    ...array_map(fn ($a) => ['name' => $a['name'], 'text' => $a['text']], $read['attachments']),
                ]];
            }
        }
        $rows = [];
        foreach ($payload['lines'] ?? [] as $line) {
            $sku = $line['requested_sku'];
            $requestRows = $this->rowsFor($customerText, $sku);
            $required = $this->tokens(implode(' ', (array) ($line['required_characteristics'] ?? [])).' '.($line['name'] ?? '')."\n".implode("\n", $requestRows));
            $literal = array_values(array_filter((array) ($line['required_characteristics'] ?? []), fn ($text) => trim((string) $text) !== '' && ! $this->tokens($text)));
            $required = array_values(array_unique([...$required, ...$literal]));
            $found = null;
            $observed = [];
            $evidence = [];
            $purchase = [];
            foreach ($plan['draft_ids'] as $id) {
                $quote = $payload['supplier_replies'][(string) $id]['confirmations'][(string) $line['product_id']] ?? null;
                if (! $quote || ! isset($sources[$id])) {
                    continue;
                }
                $purchase[] = $quote;
                $branchFound = [];
                foreach ($sources[$id]['parts'] as $part) {
                    $rowsForSku = $this->rowsFor($part['text'], $sku);
                    if ($rowsForSku) {
                        if (preg_match('/(?<!\pL)(?:не|нет|уточн\pL*|провер\pL*|возможно)(?!\pL)|\?/iu', implode("\n", $rowsForSku))) {
                            $issues[] = $sku.': в подтверждении есть вопрос или отрицание — сверьте характеристики по '.$part['name'].'.';

                            continue;
                        }
                        $branchFound = array_merge($branchFound, $this->tokens(implode("\n", $rowsForSku)));
                        foreach ($literal as $text) {
                            if (str_contains(mb_strtoupper(preg_replace('/\s+/u', ' ', implode("\n", $rowsForSku))), mb_strtoupper(preg_replace('/\s+/u', ' ', trim($text))))) {
                                $branchFound[] = $text;
                            }
                        }
                        $evidence[] = ['message_id' => $sources[$id]['message_id'], 'source' => $part['name']];
                    }
                }
                $observed = array_merge($observed, $branchFound);
                $found = $found === null ? $branchFound : array_intersect($found, $branchFound);
            }
            $found = array_values(array_unique($found ?? []));
            $missing = array_values(array_diff($required, $found));
            foreach ($required as $requirement) {
                if (preg_match('/^(\d+(?:[.,]\d+)?)(V|A|W|KW|MM|BAR)$/D', $requirement, $m)) {
                    foreach (array_unique($observed) as $value) {
                        if (preg_match('/^\d+(?:[.,]\d+)?'.preg_quote($m[2], '/').'$/D', $value) && $value !== $requirement) {
                            $issues[] = $sku.': противоречие характеристики '.$requirement.' / '.$value.'.';
                        }
                    }
                }
            }
            if ($missing) {
                $issues[] = $sku.': не подтверждено '.implode(', ', $missing).' в ответе/счёте поставщика.';
            }
            $confirmedQuantity = array_sum(array_column($purchase, 'quantity'));
            $cost = $confirmedQuantity > 0 && ! collect($purchase)->contains(fn ($q) => ! app(SupplierQuoteMoney::class)->confirmed($q))
                ? array_sum(array_map(fn ($q) => $q['quantity'] * $q['cost_byn_gross'], $purchase)) / $confirmedQuantity : null;
            $rows[] = ['product_id' => $line['product_id'], 'sku' => $sku, 'name' => $line['name'],
                'quantity' => $line['quantity'], 'unit' => $line['unit'] ?? 'шт.', 'required' => $required,
                'confirmed' => array_values(array_intersect($required, $found)), 'missing' => $missing,
                'purchase_quantity' => $confirmedQuantity, 'purchase_cost_byn' => $cost,
                'dates' => array_values(array_unique(array_column($purchase, 'date'))), 'evidence' => $evidence,
                'unit_price' => collect($payload['supplier_quote_review']['prices'] ?? [])->firstWhere('product_id', $line['product_id'])['unit_price'] ?? $line['unit_price'] ?? null];
        }
        $issues = array_values(array_unique($issues));
        $evidencePayload = $payload;
        unset($evidencePayload['supplier_quote_document_id'], $evidencePayload['supplier_quote_identity'], $evidencePayload['supplier_quote_review']);
        $fingerprint = hash('sha256', json_encode([$case->version, $evidencePayload, $sources, $customer?->id, $customerText]));

        return ['rows' => $rows, 'issues' => $issues, 'ready' => $issues === [], 'fingerprint' => $fingerprint,
            'document_id' => $payload['supplier_quote_document_id'] ?? null];
    }

    /** Native outbox keeps its own checks; this adds only source freshness for documents created here. */
    public function documentIssues(CommercialDocument $document): array
    {
        $case = $document->crm_mail_thread_id ? OfficeAssistantCase::where('mail_thread_id', $document->crm_mail_thread_id)->first() : null;
        if (! $case || (int) ($case->payload['supplier_quote_document_id'] ?? 0) !== (int) $document->id) {
            return [];
        }
        $issue = ['подтверждения поставщика или исходная заявка изменились — повторно сверьте КП по сделке'];
        $actor = User::find($case->payload['supplier_quote_review']['approved_by'] ?? 0);
        if (! $actor?->is_active || ! $actor->isManager()) {
            return $issue;
        }
        try {
            // Human takeover does not invalidate unchanged evidence or block their native workflow.
            $review = $this->analyse($case, $actor);

            return $review['ready'] && hash_equals($case->payload['supplier_quote_review']['source_fingerprint'] ?? '', $review['fingerprint']) ? [] : $issue;
        } catch (\Throwable) {
            return $issue;
        }
    }

    private function rowsFor(string $text, string $sku): array
    {
        return array_values(array_filter(preg_split('/\R/u', $text), fn ($row) => preg_match('/(?<![\pL\pN._\/-])'.preg_quote($sku, '/').'(?![\pL\pN._\/-])/iu', $row)));
    }

    private function tokens(string $text): array
    {
        preg_match_all('/(?<![\pL\pN])(?:DN\s*\d+|PN\s*\d+|PTFE|[A-Z]{1,6}\/\d{1,5}|\d+(?:[.,]\d+)?\s*(?:кВт|kW|Вт|W|В|V|А|A|мм|mm|бар|bar))(?![\pL\pN])/iu', $text, $m);

        return array_values(array_unique(array_map(fn ($v) => str_replace(['КВТ', 'ВТ', 'В', 'А', 'ММ', 'БАР', ','], ['KW', 'W', 'V', 'A', 'MM', 'BAR', '.'], preg_replace('/\s+/u', '', mb_strtoupper($v))), $m[0])));
    }

    public function prepare(int $caseId, int $version, string $fingerprint, array $prices, bool $approved, User $actor): CommercialDocument
    {
        Validator::make(['approved' => $approved, 'prices' => $prices], ['approved' => 'accepted',
            'prices' => 'required|array|min:1', 'prices.*.product_id' => 'required|integer',
            'prices.*.unit_price' => 'required|numeric|min:0.01|max:100000000|decimal:0,2'])->validate();

        return DB::transaction(function () use ($caseId, $version, $fingerprint, $prices, $actor) {
            $case = OfficeAssistantCase::findOrFail($caseId);
            CrmMailThread::withTrashed()->lockForUpdate()->findOrFail($case->mail_thread_id);
            $case = OfficeAssistantCase::lockForUpdate()->findOrFail($caseId);
            $thread = $this->access($case, $actor);
            $review = $this->inspect($case, $actor);
            if ($case->version !== $version || ! hash_equals($review['fingerprint'], $fingerprint) || ! $review['ready']) {
                throw new RuntimeException(implode(' ', $review['issues']) ?: 'Переписка или предложения изменились. Обновите проверку.');
            }
            $indexed = collect($prices)->keyBy('product_id');
            if ($indexed->count() !== count($review['rows']) || count($prices) !== $indexed->count()) {
                throw new RuntimeException('Нужна согласованная цена для каждой позиции, без повторяющихся строк.');
            }
            $public = [];
            foreach ($review['rows'] as $row) {
                $price = (float) ($indexed->get($row['product_id'])['unit_price'] ?? 0);
                if ($price <= 0 || $row['purchase_cost_byn'] === null
                    || ($price - $row['purchase_cost_byn']) / $price * 100 < (float) config('shop.order_management.minimum_margin_percent', 10)) {
                    throw new RuntimeException($row['sku'].': проверьте утверждённую розничную цену и минимальную маржу.');
                }
                $publicLine = array_intersect_key($row, array_flip(['product_id', 'name', 'sku', 'unit', 'quantity'])) + ['unit_price' => $price];
                $extraCharacteristics = array_values(array_diff($row['required'], $this->tokens($row['name'])));
                if ($extraCharacteristics) {
                    $publicLine['name'] .= ' · '.implode(', ', $extraCharacteristics);
                }
                $public[] = $publicLine;
            }
            $identity = hash('sha256', json_encode([$fingerprint, $public]));
            $payload = $case->payload;
            if ($documentId = $payload['supplier_quote_document_id'] ?? null) {
                if (($payload['supplier_quote_identity'] ?? '') !== $identity) {
                    throw new RuntimeException('Черновик КП уже создан. Изменения оформите штатной редакцией документа.');
                }

                return CommercialDocument::where('crm_mail_thread_id', $thread->id)->findOrFail($documentId);
            }
            if ($case->drafts()->where('kind', 'customer_mail')->where(fn ($q) => $q->whereNotNull('mail_thread_id')->orWhereNotNull('approved_at')->orWhere('state', 'sent'))->exists()
                || $thread->commercialDocuments()->exists()) {
                throw new RuntimeException('По сделке уже есть документ или согласованное письмо. Проверьте существующий результат.');
            }
            $terms = implode("\n", array_map(fn ($row) => $row['sku'].': '.implode(', ', array_map(
                fn ($date) => CarbonImmutable::parse($date)->format('d.m.Y'), $row['dates'])), $review['rows']));
            $deliveryTerms = "Подтверждённые сроки комплектации:\n".$terms."\nСпособ и дата доставки или самовывоза согласовываются отдельно.";
            $document = CommercialDocument::create(['type' => 'quote', 'status' => 'draft', 'created_by' => $actor->id,
                'manager_id' => $actor->id, 'ai_assisted' => true, 'crm_mail_thread_id' => $thread->id, 'currency' => 'BYN',
                'crm_counterparty_id' => $thread->crm_counterparty_id, 'crm_contact_id' => $thread->crm_contact_id,
                'client_name' => $thread->participant_name, 'client_email' => $thread->participant_email,
                'delivery_terms' => $deliveryTerms,
                'notes' => null]);
            foreach ($public as $i => $line) {
                $document->items()->create($line + ['sort_order' => $i]);
            }
            $case->drafts()->where('version', $version)->whereIn('kind', ['invoice', 'customer_mail'])->whereNull('mail_thread_id')->update(['state' => 'superseded']);
            $case->drafts()->create(['version' => $version, 'key' => 'supplier-quote:'.$identity, 'kind' => 'invoice', 'state' => 'review',
                'payload' => ['title' => 'Черновик КП — на проверку', 'document_type' => 'quote', 'commercial_document_id' => $document->id,
                    'lines' => $public, 'currency' => 'BYN', 'total' => (float) $document->fresh()->total, 'delivery_terms' => $deliveryTerms, 'issued' => false]]);
            $payload['supplier_quote_document_id'] = $document->id;
            $payload['supplier_quote_identity'] = $identity;
            // Do not change supplier reply evidence, ownership, imports, outbox or native document readiness.
            $payload['supplier_quote_review'] = ['approved_by' => $actor->id, 'approved_at' => now()->toIso8601String(), 'prices' => $public, 'source_fingerprint' => $fingerprint];
            $case->update(['payload' => $payload, 'state' => 'customer_review', 'last_error' => null]);
            DB::table('office_assistant_events')->insertOrIgnore(['case_id' => $case->id, 'event_key' => 'supplier-quote:'.$identity,
                'type' => 'supplier_quote_prepared', 'actor_id' => $actor->id,
                'evidence' => json_encode(['document_id' => $document->id, 'version' => $version]), 'created_at' => now(), 'updated_at' => now()]);

            return $document->fresh();
        }, 3);
    }
}
