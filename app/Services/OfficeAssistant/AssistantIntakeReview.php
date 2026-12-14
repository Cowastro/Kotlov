<?php

namespace App\Services\OfficeAssistant;

use App\Models\CrmMailAssessment;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\OneCItem;
use App\Models\Order;
use App\Models\Product;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Services\Integrations\OneCBridge\OneCInquiryDocuments;
use App\Services\Integrations\OneCBridge\OneCStock;
use App\Services\Orders\OrderItemPublicSources;
use Illuminate\Support\Facades\DB;

/** Local acceptance adapter; uses the existing five-slot pilot, cases and internal drafts. */
final class AssistantIntakeReview
{
    private const EXACT = ['manual', 'manual_admin', 'manual_search', 'manual_user_confirmed', 'manual_price_list', 'manual_onec_catalog', 'onec_bridge', 'sku', 'exact_sku', 'manufacturer_sku', 'supplier_article', 'exact_article', 'created_from_offer'];

    public function enabled(): bool
    {
        return app()->environment(['local', 'testing']) && config('office_assistant.intake_review', false)
            && app(AssistantPilotScope::class)->active();
    }

    /** Must be rechecked under the thread lock before claim and before saving a draft. */
    public function existing(CrmMailThread $thread, ?string $unp): array
    {
        $orders = Order::query()->where('created_at', '>=', now()->subDays(30))
            ->where(function ($q) use ($thread, $unp) {
                $q->whereRaw('1 = 0');
                if ($thread->order_id) {
                    $q->orWhere('id', $thread->order_id);
                }
                if ($thread->crm_counterparty_id) {
                    $q->orWhere('crm_counterparty_id', $thread->crm_counterparty_id);
                }
                if ($unp) {
                    $q->orWhere('company_unp', $unp);
                }
            })->limit(11)->get(['id', 'number', 'status', 'manager_id', 'created_at']);

        return $orders->map(fn ($o) => [
            'id' => $o->id, 'number' => $o->number, 'status' => $o->status,
            'url' => '/admin/orders/'.$o->id, 'manager_id' => $o->manager_id,
            'note' => 'Совпадение по связи/контрагенту/УНП — кандидат. Сверьте строки и количество; автоматической привязки нет.',
        ])->all();
    }

    public function inspect(CrmMailMessage $message, bool $allowPublicSearch = true, ?User $actor = null, ?array $meaning = null): array
    {
        $thread = $message->thread;
        $result = ['message_id' => $message->id, 'checked_at' => now()->toIso8601String(),
            'question' => null, 'draft' => null, 'offers' => [], 'recommended' => null, 'documents' => [],
            'external' => ['status' => 'not_requested', 'results' => []],
            'existing_orders' => [], 'onec' => ['state' => 'identity_required', 'complete' => false],
            'evidence' => [], 'unp' => null, 'blocked' => false];
        $knownUnp = $thread->counterparty?->unp;
        $result['unp'] = preg_match('/^\d{9}$/D', (string) $knownUnp) ? $knownUnp : null;
        $result = $this->checkExisting($result, $thread, $actor);
        if ($result['blocked']) {
            return $result;
        }
        try {
            $sources = app(AssistantInput::class)->sources($message, currentTextOnly: true);
        } catch (\Throwable) {
            $result['question'] = preg_match('/насос|шильдик/iu', (string) $message->text_body)
                ? 'Пришлите читаемое фото шильдика или точную модель и артикул текстом: вложение не удалось прочитать. Наличие не подтверждено.'
                : 'Пришлите товар, точную модель и количество текстом или читаемым документом: вложение не удалось прочитать. Наличие не подтверждено.';

            return $this->clarify($result, $thread);
        }
        $assessment = CrmMailAssessment::where('message_id', $message->id)->first();
        $historyIds = array_slice($meaning['history_message_ids'] ?? $assessment?->payload['history_message_ids'] ?? [], 0, 5);
        foreach (CrmMailMessage::whereIn('id', $historyIds)->get() as $previous) {
            $result['evidence'][] = ['source' => 'Предыдущее письмо №'.$previous->id.' (контекст, не новый заказ)',
                'text' => mb_substr(app(CurrentMailText::class)->extract($previous)['new_text'], 0, 1000)];
        }
        $description = app(AssistantDescriptionRequest::class)->analyse($sources);
        $result['documents'] = $description['documents'];
        $result['evidence'][] = ['source' => 'Новое письмо №'.$message->id, 'text' => mb_substr($sources['body'], 0, 1000)];
        $text = $sources['body'];
        $identity = $thread->counterparty?->unp;
        foreach ($sources['attachments'] as $i => $file) {
            if ($description['documents'][$i]['role'] === 'buyer_details') {
                if (preg_match('/УНП\s*[:№]?\s*(\d{9})\b/iu', $file['text'], $m)) {
                    if ($identity && $identity !== $m[1]) {
                        $result['question'] = 'Какой УНП покупателя верен? Реквизиты вложения противоречат карточке CRM.';

                        return $this->clarify($result, $thread);
                    }
                    $identity = $m[1];
                }

                continue;
            }
            $result['evidence'][] = ['source' => $file['name'], 'text' => mb_substr($file['text'], 0, 1000)];
            $text .= "\n".$file['text'];
        }
        $result['unp'] = preg_match('/^\d{9}$/D', (string) $identity) ? $identity : null;
        $result = $this->checkExisting($result, $thread, $actor);
        if ($result['blocked']) {
            return $result;
        }
        if (preg_match('/(?:шильдик|маркировк).{0,70}(?:не\s*чита|неразбор|не\s*вид)|(?:не\s*чита|неразбор).{0,70}(?:шильдик|маркировк)/isu', $text)) {
            $result['question'] = 'Пришлите чёткое фото шильдика или перепишите производителя, точную модель и параметры насоса. По нечитаемой маркировке совместимость и наличие определить нельзя.';

            return $this->clarify($result, $thread);
        }
        preg_match_all('/^\s*([\pL\pN][\pL\pN._\/-]{2,79})\s*[;\t]\s*(\d+(?:[.,]\d+)?)\s*(?:шт\.?)?\s*$/imu', $text, $matches, PREG_SET_ORDER);
        if (count($matches) !== 1) {
            $specifications = array_filter($description['documents'], fn ($file) => $file['role'] !== 'buyer_details');
            $short = app(ShortProductRequest::class)->inspect($sources['body']);
            $quantityConflict = $short && $specifications
                ? collect($description['issues'])->first(fn ($issue) => str_starts_with($issue, 'Уточните количество: в письме'))
                : null;
            if ($quantityConflict) {
                $result['question'] = $quantityConflict;

                return $this->clarify($result, $thread);
            }
            if ($description['issues'] && ! $specifications && $short) {
                $result['question'] = $short['question'];
                $result['requested_description'] = ['name' => $short['name'], 'quantity' => $short['quantity']];

                return $this->clarify($result, $thread);
            }
            if (! $description['issues']) {
                $result['draft'] = ['kind' => 'supplier_request'] + app(AssistantDescriptionRequest::class)->draft($description['request'], $thread->id, 0, 1);
                $result['draft']['body'] .= "\n\nОтдел закупок KOTLOV.BY";
                $result['question'] = 'Выберите точную модель и поставщика: описание не является подтверждением совместимости или наличия.';

                return $result;
            }
            $result['question'] = $description['issues'][0] ?? 'Укажите точную модель, артикул и количество каждой позиции.';

            return $this->clarify($result, $thread);
        }
        $sku = $matches[0][1];
        $qty = (float) str_replace(',', '.', $matches[0][2]);
        if ($qty <= 0 || $qty > 100000) {
            $result['question'] = 'Какое точное положительное количество товара требуется?';

            return $this->clarify($result, $thread);
        }
        $product = Product::where('sku', $sku)->where('is_active', true)->where('is_archived', false)->first();
        if (! $product) {
            $result['question'] = 'Подтвердите производителя и точную модель для артикула '.$sku.': проверенной карточки в каталоге нет.';

            return $this->clarify($result, $thread);
        }
        if (! in_array($product->unit, ['шт', 'шт.', 'pcs'], true)) {
            $result['question'] = 'В какой единице указано количество для '.$sku.'? Единица каталога требует сверки.';

            return $this->clarify($result, $thread);
        }
        // No other model or name-based substitute is selected. Technical requirements must be present in the card.
        preg_match_all('/\b(?:DN|Ду|PN)\s*\d+|\b(?:PTFE|EPDM|NBR|FKM)\b|\d+\s*(?:°\s*[CС]|кВт|мм)/iu', $text, $tokens);
        $catalog = mb_strtolower(preg_replace('/\s+/u', '', $product->name.' '.json_encode($product->specs, JSON_UNESCAPED_UNICODE)));
        foreach ($tokens[0] as $token) {
            if (! str_contains($catalog, mb_strtolower(preg_replace('/\s+/u', '', $token)))) {
                $result['question'] = 'Подтвердите требование «'.$token.'» для '.$sku.': в карточке нет подтверждения совместимости.';

                return $this->clarify($result, $thread);
            }
        }
        // Contradictory attachment quantities are not silently replaced by the email.
        foreach ($sources['attachments'] as $i => $file) {
            if ($result['documents'][$i]['role'] !== 'buyer_details' && trim($file['text']) !== trim($sources['body']) && ! preg_match('/^\s*'.preg_quote($sku, '/').'\s*[;\t]\s*'.preg_quote($matches[0][2], '/').'\s*(?:шт\.?)?\s*$/iuD', trim($file['text']))) {
                $result['question'] = 'Какие данные действуют: письмо или вложение «'.$file['name'].'»? Содержание различается.';

                return $this->clarify($result, $thread);
            }
        }
        $result['product'] = ['sku' => $product->sku, 'name' => $product->name, 'quantity' => $qty];
        foreach ($product->operationalIntegrationProducts() as $offer) {
            if (! in_array($offer->match_method, self::EXACT, true) || ! filled($offer->external_sku)) {
                continue;
            }
            $own = $offer->source->code === 'onec';
            $at = $offer->stock_confirmed_at;
            $fresh = $offer->hasFreshStock() && $at && ! $at->isFuture();
            $quantity = $fresh ? $offer->stock_quantity : null;
            if ($own) {
                $links = $product->integrationProducts()->where('match_status', 'matched')
                    ->whereHas('source', fn ($q) => $q->where('code', 'onec')->where('is_active', true))->get();
                $one = $links->count() === 1 && ! str_contains($offer->external_id, '#')
                    ? OneCItem::where('ref_key', strtolower($offer->external_id))->where('deletion_mark', false)
                        ->where('is_folder', false)->where(fn ($q) => $q->whereNull('product_id')->orWhere('product_id', $product->id))->first() : null;
                $at = $one?->stock_synced_at;
                $fresh = OneCStock::fresh($one) && $at && ! $at->isFuture();
                $quantity = $fresh ? OneCStock::free($one) : null;
            }
            $result['offers'][] = [
                'supplier_id' => $offer->source->supplier_id, 'supplier' => $own ? 'Наш склад · 1С' : $offer->source->supplier->name,
                'url' => '/admin/integration-sources/'.$offer->integration_source_id.'/edit', 'article' => $offer->external_sku,
                'own' => $own, 'quantity' => $quantity, 'fresh' => (bool) $fresh, 'source' => $own ? 'Свободно в сохранённом срезе 1С' : $offer->source->name,
                'at' => $at?->toIso8601String(), 'sufficient' => $fresh && $quantity !== null && $quantity >= $qty,
            ];
        }
        foreach ($product->operationalSupplierProducts() as $offer) {
            if ($offer->match_status !== 'matched' || ! in_array($offer->match_confidence, self::EXACT, true) || $offer->product_sku !== $sku) {
                continue;
            }
            $at = $offer->last_stock_synced_at;
            $fresh = $at && ! $at->isFuture() && $at->gte(now()->subHours(SupplierProduct::STALE_AFTER_HOURS));
            $result['offers'][] = [
                'supplier_id' => $offer->supplier_id, 'supplier' => $offer->supplier->name,
                'url' => '/admin/suppliers/'.$offer->supplier_id, 'article' => $offer->supplier_article,
                'own' => false, 'quantity' => $fresh ? $offer->stock_quantity : null, 'fresh' => (bool) $fresh,
                'source' => 'Предложение поставщика №'.$offer->id, 'at' => $at?->toIso8601String(),
                'sufficient' => $fresh && $offer->in_stock && $offer->stock_quantity !== null && $offer->stock_quantity >= $qty,
            ];
        }
        $result['recommended'] = collect($result['offers'])->where('sufficient', true)->sortBy(fn ($r) => [$r['own'] ? 0 : 1, -(strtotime($r['at']) ?: 0), $r['supplier_id']])->first();
        if (! $result['recommended']) {
            $result['external'] = $allowPublicSearch ? app(OrderItemPublicSources::class)->search($product) : ['status' => 'disabled_for_preview', 'results' => []];
            $result['question'] = 'Кто подтвердит '.$qty.' шт. именно '.$sku.' и срок поставки? В базе нет подходящего свежего предложения.';
            $result['draft'] = ['kind' => 'supplier_request', 'recipient' => null, 'supplier_id' => null, 'subject' => 'Запрос цены и наличия',
                'body' => "Здравствуйте!\nПросим подтвердить ".$product->name.' ['.$sku.'] — '.$qty." шт.: цену с указанием валюты, наличие и срок поставки.\n\nОтдел закупок KOTLOV.BY"];
        } else {
            $price = (float) $product->price;
            $result['draft'] = ['kind' => 'customer_mail', 'recipient' => $thread->participant_email, 'subject' => 'По вашему запросу',
                'body' => "Здравствуйте!\nПо вашему запросу: ".$product->name.' ['.$sku.'] — '.$qty.' '.rtrim(($product->unit ?: 'шт.'), '.').'.'.($price > 0 && $product->currency === 'BYN' && ! $product->requires_price_confirmation ? ' Предварительная цена — '.number_format($price, 2, ',', ' ').' BYN за единицу.' : ' Цену уточнит менеджер.')."\nНаличие на момент оформления и срок получения подтвердит менеджер.\n\nОтдел продаж KOTLOV.BY"];
            $result['question'] = 'Проверьте срок получения и фактическую доступность у рекомендованного поставщика перед отправкой.';
        }

        return $result;
    }

    private function checkExisting(array $result, CrmMailThread $thread, ?User $actor = null): array
    {
        $result['existing_orders'] = $this->existing($thread, $result['unp']);
        $result['blocked'] = (bool) $result['existing_orders'];
        if ($result['blocked']) {
            $result['question'] = 'Уже есть заказ этого контрагента. Сверьте позиции с менеджером, прежде чем готовить повторное предложение.';

            return $result;
        }
        $actor ??= User::find(DB::table('office_assistant_pilots')->where('id', 1)->value('actor_id'));
        if ($result['unp'] && $actor) {
            $result['onec'] = app(OneCInquiryDocuments::class)->preview($thread->id, [
                'unp' => $result['unp'], 'from' => now()->subDays(30)->format('Y-m-d'), 'to' => now()->format('Y-m-d'),
            ], $actor);
            if ($result['onec']['rows']) {
                $result['blocked'] = true;
                $result['question'] = 'Найден документ в сохранённом срезе 1С. Сверьте строки, количество и актуальность с менеджером.';

                return $result;
            }
        }

        return $result;
    }

    private function clarify(array $result, CrmMailThread $thread): array
    {
        $result['draft'] = ['kind' => 'customer_mail', 'recipient' => $thread->participant_email, 'subject' => 'Уточнение по вашему запросу',
            'body' => "Здравствуйте!\n".$result['question']."\n\nОтдел продаж KOTLOV.BY"];

        return $result;
    }
}
