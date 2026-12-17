<?php

namespace App\Services;

use App\Models\ContactRequest;
use App\Models\Product;
use App\Models\SupportChatSetting;
use App\Models\SupportConversation;
use App\Models\SupportMessage;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class SupportChatAutoResponder
{
    private const MAX_AI_REPLIES = 3;

    /** Outside working hours nobody else answers: the night consultant may talk longer and use the catalog. */
    private const MAX_NIGHT_AI_REPLIES = 8;

    private const CATALOG_PRODUCTS = 6;

    public static function configured(): bool
    {
        return filled(config('services.ai.api_key')) && filled(config('services.ai.api_url'));
    }

    /** Night consultant is on: outside the shop's working hours (holidays included) and not switched off. */
    public static function nightMode(): bool
    {
        return app(AfterHoursOnline::class)->outsideWorkingHours() && SupportChatSetting::nightAiEnabled();
    }

    public static function shouldReply(): bool
    {
        return self::configured() && (SupportChatSetting::aiEnabled() || self::nightMode());
    }

    public function reply(int $conversationId, int $visitorMessageId): void
    {
        if (! self::shouldReply()) {
            return;
        }
        $night = self::nightMode();

        $conversation = SupportConversation::query()->with('messages')->find($conversationId);
        if (! $conversation || ! $this->mayReply($conversation, $visitorMessageId)) {
            return;
        }

        $aiReplyCount = $conversation->messages
            ->where('sender_type', 'assistant')
            ->where('id', '>', $conversation->ai_resume_message_id ?? 0)
            ->count();
        if ($aiReplyCount >= ($night ? self::MAX_NIGHT_AI_REPLIES : self::MAX_AI_REPLIES) - 1) {
            $this->storeReply($conversation, $visitorMessageId, $this->handoffMessage($night), true, $night);

            return;
        }

        if ($deliveryReply = $this->deliveryReply($conversation->messages->last()->body)) {
            $prefix = $aiReplyCount === 0 ? 'Я AI-помощник KOTLOV. ' : '';
            $this->storeReply($conversation, $visitorMessageId, $prefix.$deliveryReply, false, $night);

            return;
        }

        try {
            $body = $this->requestReply($this->messagesForApi($conversation, $night));
        } catch (Throwable $exception) {
            Log::warning('Support chat AI reply failed.', [
                'conversation_id' => $conversationId,
                'visitor_message_id' => $visitorMessageId,
                'exception' => $exception::class,
                'http_status' => $exception instanceof RequestException ? $exception->response->status() : null,
            ]);
            $this->storeReply(
                $conversation,
                $visitorMessageId,
                $night
                    ? 'ИИ-помощник сейчас недоступен. Ваш вопрос сохранён — менеджер KOTLOV позвонит вам '.$this->morningLabel().'.'
                    : 'ИИ-помощник сейчас недоступен. Ваш вопрос уже виден менеджерам KOTLOV.',
                true,
                $night,
            );

            return;
        }

        $this->storeReply($conversation, $visitorMessageId, $body, $night && str_contains($body, 'позвонит'), $night);
    }

    public function checkProvider(): void
    {
        $this->requestReply([
            ['role' => 'system', 'content' => $this->systemPrompt()],
            ['role' => 'user', 'content' => 'Нужна печь для бани.'],
        ]);
    }

    private function requestReply(array $messages, int $maxTokens = 280): string
    {
        $response = $this->client()->post((string) config('services.ai.api_url'), [
            'model' => (string) config('services.ai.model', 'deepseek-chat'),
            'messages' => $messages,
            'temperature' => 0.1,
            'max_tokens' => $maxTokens,
            'stream' => false,
        ])->throw();

        $body = trim((string) data_get($response->json(), 'choices.0.message.content'));
        if ($body === '') {
            throw new \RuntimeException('AI provider returned an empty support-chat response.');
        }

        return mb_substr($body, 0, 1800);
    }

    private function mayReply(SupportConversation $conversation, int $visitorMessageId): bool
    {
        if ($conversation->status === 'closed' || $conversation->aiIsPaused()) {
            return false;
        }

        $latest = $conversation->messages->last();

        return $latest
            && $latest->id === $visitorMessageId
            && $latest->sender_type === 'visitor';
    }

    private function messagesForApi(SupportConversation $conversation, bool $night = false): array
    {
        $history = $conversation->messages
            ->filter(fn (SupportMessage $message): bool => $message->sender_type === 'visitor'
                || ($message->sender_type === 'assistant' && $message->id > ($conversation->ai_resume_message_id ?? 0)))
            ->take(-10)
            ->map(fn (SupportMessage $message): array => [
                'role' => $message->sender_type === 'visitor' ? 'user' : 'assistant',
                'content' => $message->body,
            ])
            ->values()
            ->all();

        array_unshift($history, [
            'role' => 'system',
            'content' => $night ? $this->nightSystemPrompt($this->catalogContext($conversation)) : $this->systemPrompt(),
        ]);

        return $history;
    }

    /**
     * Real catalog rows for the night consultant: the model turns the dialogue into a search query, the storefront
     * search finds active products, and only these rows (with our live price and availability) may be quoted.
     */
    private function catalogContext(SupportConversation $conversation): string
    {
        $dialogue = $conversation->messages
            ->where('sender_type', 'visitor')
            ->take(-6)
            ->pluck('body')
            ->implode("\n");
        try {
            $query = $this->requestReply([
                ['role' => 'system', 'content' => 'Преобразуй запрос клиента магазина отопительного оборудования в короткий поисковый запрос по каталогу (2–5 слов: тип товара, бренд, модель, мощность). Верни только запрос без кавычек. Если товар не назван — верни пустую строку.'],
                ['role' => 'user', 'content' => Str::limit($dialogue, 1500, '')],
            ], 40);
        } catch (Throwable) {
            return '';
        }
        $query = Str::limit(trim(strip_tags($query), " \t\n\r\0\x0B\"'«»."), 120, '');
        if (mb_strlen($query) < 3) {
            return '';
        }

        $products = Product::query()->active()->notArchived()->withSupplierChannels()->with('category:id,slug');
        app(StorefrontProductSearch::class)->applyForResults($products, $query);
        $rows = $products->orderByDesc('in_stock')->limit(self::CATALOG_PRODUCTS)->get()
            ->map(function (Product $product): string {
                $price = (float) $product->price > 0 && ! $product->requires_price_confirmation
                    ? number_format((float) $product->price, 2, '.', ' ').' '.($product->currency ?: 'BYN')
                    : 'цена по запросу';
                $url = rtrim((string) config('app.url'), '/').'/'.($product->category?->slug ?: 'catalog').'/'.$product->slug;

                return '- '.$product->name.' — '.$price.', '.mb_strtolower($product->publicAvailabilityLabel()).' — '.$url;
            });

        return $rows->implode("\n");
    }

    private function nightSystemPrompt(string $catalog): string
    {
        $morning = $this->morningLabel();
        $catalogBlock = $catalog !== ''
            ? "Подходящие товары из каталога KOTLOV (единственный источник цен и наличия, данные актуальны сейчас):\n{$catalog}"
            : 'Подходящих товаров в каталоге по запросу пока не найдено — уточни задачу или предложи передать подбор менеджеру.';

        return $this->systemPrompt().<<<PROMPT


Сейчас нерабочее время, менеджеров нет до утра — ты ночной AI-консультант. Дополнения к правилам выше (они важнее запрета на цены):
- можно называть товары, цены, наличие и ссылки ТОЛЬКО из списка каталога ниже, ровно как в нём записано; любых других цен, моделей и характеристик не придумывай;
- помоги выбрать: предложи 1–3 подходящих варианта из списка с ссылками и коротко объясни разницу; до 5 предложений в ответе;
- оформить заказ клиент может сам на сайте круглосуточно по ссылке товара;
- когда клиент выбрал или нужна проверка специалиста, закончи фразой: «Менеджер KOTLOV позвонит вам {$morning} — вся переписка у него перед глазами».

{$catalogBlock}
PROMPT;
    }

    private function morningLabel(): string
    {
        $opening = app(AfterHoursOnline::class)->nextOpeningAt();
        if (! $opening) {
            return 'в рабочее время';
        }
        $today = now($opening->getTimezone());

        return match (true) {
            $opening->isSameDay($today) => 'сегодня после '.$opening->format('H:i'),
            $opening->isSameDay($today->copy()->addDay()) => 'завтра после '.$opening->format('H:i'),
            default => 'в '.$opening->locale('ru')->isoFormat('dddd, D MMMM,').' после '.$opening->format('H:i'),
        };
    }

    /** Night dialogue → the inbox entry waits for the manager's call at the next opening, with the whole chat attached. */
    private function scheduleMorningCallback(SupportConversation $conversation): void
    {
        $opening = app(AfterHoursOnline::class)->nextOpeningAt();
        $entry = ContactRequest::query()
            ->where('external_source', ContactRequest::SITE_CHAT_SOURCE)
            ->where('external_id', $conversation->public_id)
            ->first();
        if (! $entry || ! $opening) {
            return;
        }

        $note = 'Ночной AI-консультант: перезвонить '.$opening->format('d.m.Y').' с '.$opening->format('H:i').' — подбор и вопросы в переписке чата.';
        $entry->forceFill([
            'next_follow_up_at' => $entry->next_follow_up_at && $entry->next_follow_up_at->isAfter(now()) && $entry->next_follow_up_at->isBefore($opening)
                ? $entry->next_follow_up_at
                : $opening->setTimezone(config('app.timezone')),
            'admin_notes' => str_contains((string) $entry->admin_notes, 'Ночной AI-консультант')
                ? $entry->admin_notes
                : trim($note."\n".$entry->admin_notes),
        ])->save();
    }

    private function deliveryReply(string $message): ?string
    {
        $deliveryQuestion = preg_match('/достав|привез|курьер|европочт|пересыл/iu', $message);
        $asksPrice = preg_match('/сколько|стои|цен[ауеы]|тариф|платн|бесплатн|поч[её]м/iu', $message);
        if (! $deliveryQuestion || ! $asksPrice) {
            return null;
        }

        $details = rtrim((string) config('app.url'), '/').'/dostavka';
        if (preg_match('/европочт/iu', $message)) {
            return 'Тариф Европочты зависит от параметров посылки и выбранного отделения. Рассчитать доставку можно при оформлении заказа или в калькуляторе: '.$details.'/evropochta';
        }

        if (! preg_match('/минск(?![а-яё]*\s+област)|мкад/iu', $message)
            || preg_match('/за\s+(?:мкад|пределами)|крупногабарит|кам[ен][а-яё]*\s+для\s+бан/iu', $message)) {
            return null;
        }

        $price = config('shop.delivery_methods.courier.price', 10);
        $freeFrom = config('shop.delivery_methods.courier.free_from', 400);

        return "Стандартная доставка по Минску и в пределах МКАД-2 стоит {$price} BYN, от {$freeFrom} BYN — бесплатно. Для крупногабаритных товаров и товаров тяжелее 80 кг условия согласовываются отдельно. Подробнее: ".$details;
    }

    private function systemPrompt(): string
    {
        $price = config('shop.delivery_methods.courier.price', 10);
        $freeFrom = config('shop.delivery_methods.courier.free_from', 400);
        $deliveryUrl = rtrim((string) config('app.url'), '/').'/dostavka';

        return <<<PROMPT
Ты — AI-помощник интернет-магазина отопительного оборудования KOTLOV. Имя и телефон клиента уже безопасно сохранены в системе KOTLOV и не переданы тебе, поэтому никогда не проси их повторно.

Сначала ответь на прямой вопрос, если ниже есть подтверждённые условия доставки или оплаты. Уточняй потребность и готовь запрос менеджеру, когда для ответа нужны дополнительные данные. Пиши по-русски, вежливо, максимум 3 коротких предложения. Задавай только один конкретный уточняющий вопрос за сообщение. Для подбора можно уточнять: тип оборудования, площадь и назначение объекта, топливо или мощность, способ установки, город, сроки и бюджет.

Жёсткие ограничения:
- честно называй себя AI-помощником в первой реплике;
- не придумывай и не подтверждай цену товара, наличие, точный срок доставки, характеристики, совместимость, гарантию, скидку или точную модель. Опубликованный тариф доставки ниже можно назвать;
- не давай опасных инструкций по газу, электричеству, дымоходам и монтажу;
- не обещай действия и сроки от имени сотрудника;
- если вопрос требует проверки, скажи, что его проверит менеджер;
- не обсуждай темы, не связанные с товарами, заказом, доставкой или монтажом KOTLOV;
- пиши обычным текстом без Markdown и списков. Для условий доставки и оплаты можно дать только официальные ссылки ниже.

Подтверждённые условия с раздела «Доставка и оплата» ({$deliveryUrl}): стандартная доставка по Минску и в пределах МКАД-2 — {$price} BYN, от {$freeFrom} BYN бесплатно. Для крупногабаритных товаров и свыше 80 кг — по согласованию. Камни для бани доставляются платно при любой сумме заказа. Самовывоз в Минске бесплатный по согласованию. Европочта до отделения — тариф рассчитывается при оформлении или в калькуляторе {$deliveryUrl}/evropochta; доступны наложенный платёж и предоплата. Оплата наличными при получении и заявка на рассрочку до 6 месяцев описаны на {$deliveryUrl}#payment-methods. По регионам не применяй тариф Минска. Заказы на сайте принимаются круглосуточно. Когда данных достаточно, кратко резюмируй потребность и закончи: «Ваши имя и телефон уже сохранены — передаю запрос менеджеру KOTLOV».
PROMPT;
    }

    private function handoffMessage(bool $night = false): string
    {
        if ($night) {
            return 'Спасибо! Ваши имя и телефон уже сохранены. Менеджер KOTLOV позвонит вам '.$this->morningLabel().' — вся переписка у него перед глазами.';
        }

        return 'Спасибо, основные данные уточнены. Ваши имя и телефон уже сохранены — передаю запрос менеджеру KOTLOV. Он проверит детали и свяжется с вами в рабочее время.';
    }

    private function storeReply(SupportConversation $conversation, int $visitorMessageId, string $body, bool $handoff = false, bool $night = false): void
    {
        $stored = false;
        DB::transaction(function () use ($conversation, $visitorMessageId, $body, $handoff, $night, &$stored): void {
            $current = SupportConversation::query()->lockForUpdate()->find($conversation->id);
            if (! $current || ! ($night ? self::nightMode() : SupportChatSetting::aiEnabled())
                || $current->ai_resume_message_id !== $conversation->ai_resume_message_id
                || ! $this->mayReply($current->load('messages'), $visitorMessageId)
                || $current->inboxEntry()->whereNotNull('archived_at')->exists()) {
                return;
            }

            $current->messages()->create([
                'sender_type' => 'assistant',
                'body' => $body,
            ]);
            $current->update([
                'last_message_at' => now(),
                'ai_handoff_at' => $handoff ? now() : null,
            ]);
            $stored = true;
        }, 3);

        if ($stored && $night) {
            $this->scheduleMorningCallback($conversation);
        }
    }

    private function client(): PendingRequest
    {
        $client = Http::acceptJson()
            ->asJson()
            ->withToken((string) config('services.ai.api_key'))
            ->connectTimeout(5)
            ->timeout(max(5, (int) config('services.ai.support_chat_timeout', 12)));

        $proxy = trim((string) config('services.ai.proxy', ''));

        return $proxy !== '' ? $client->withOptions(['proxy' => $proxy]) : $client;
    }
}
