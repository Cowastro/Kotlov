<?php

namespace App\Services\OfficeAssistant;

use App\Jobs\Suppliers\ApplyBeregMailStock;
use App\Models\CrmMailAssessment;
use App\Models\CrmMailbox;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\OfficeAssistantDraft;
use App\Models\Supplier;
use App\Models\SupplierMailProfile;
use App\Models\User;
use App\Services\Suppliers\BeregMailPrice;
use App\Services\Suppliers\BeregMailStockImport;
use App\Services\Suppliers\SafeMailWorkbook;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Exception;
use RuntimeException;

/** Deterministic, evidence-based routing. Untrusted prose never changes tools, policy or recipients. */
final class MailMeaning
{
    public function inspect(CrmMailMessage $message, array $history = []): array
    {
        $parts = app(CurrentMailText::class)->extract($message);
        $new = $parts['new_text'];
        $historyTruncated = false;
        if (! $history) {
            $threadIds = CrmMailThread::whereRaw('LOWER(TRIM(participant_email)) = ?', [mb_strtolower(trim((string) $message->from_email))])
                ->where('status', '!=', 'spam')->whereHas('mailbox', fn ($q) => $q->where('is_enabled', true)->whereDoesntHave('users')->whereNotIn('email', array_keys(CrmMailbox::SERVICE_MAILBOXES)))->pluck('id');
            $historyQuery = CrmMailMessage::whereIn('thread_id', $threadIds)->where('id', '!=', $message->id ?? 0)->whereIn('direction', ['incoming', 'outgoing'])
                ->when($message->received_at, fn ($q) => $q->where('received_at', '<=', $message->received_at))->reorder()->latest('received_at')->latest('id');
            $limit = (int) config('mail_intent.history_limit', 20);
            $historyTruncated = (clone $historyQuery)->count() > $limit;
            $history = $historyQuery->limit($limit)->get()->map(fn ($m) => ['id' => $m->id, 'direction' => $m->direction, 'text' => app(CurrentMailText::class)->extract($m)['new_text']])->all();
        }
        $historyText = implode("\n", array_column($history, 'text'));
        $facts = [];
        $errors = $historyTruncated ? ['Показаны последние 20 писем. Проверьте условия более ранней переписки перед ответом.'] : [];
        if (count($message->metadata['attachments'] ?? []) > 5) {
            $errors[] = 'В письме больше пяти вложений: остальные нужно проверить вручную.';
        }
        $tables = [];
        foreach (array_slice($message->metadata['attachments'] ?? [], 0, 5) as $file) {
            try {
                $path = $this->attachmentPath($file);
                $type = IOFactory::identify($path, ['Xls', 'Xlsx']);
                $table = app(SafeMailWorkbook::class)->read($path, $this->supplier($message)?->code === 'chisty_bereg' ? 'Список' : null);
                $headers = implode(' ', array_map(fn ($v) => is_scalar($v) ? (string) $v : '', array_merge(...array_slice($table['rows'], 0, 8))));
                $tables[] = ['name' => $file['name'], 'path' => $path, 'headers' => $headers, 'hash' => $table['sha256'], 'format' => $table['format']];
                $facts[] = ['source' => 'attachment', 'file' => $file['name'], 'quote' => mb_substr($headers, 0, 1000), 'format' => $type];
            } catch (Exception) {
                try {
                    $copy = clone $message;
                    $copy->metadata = ['attachments' => [$file]];
                    $source = app(AssistantInput::class)->sources($copy);
                    foreach ($source['attachments'] as $a) {
                        $facts[] = ['source' => 'attachment', 'file' => $a['name'], 'quote' => mb_substr($a['text'], 0, 16000)];
                    }
                } catch (\Throwable) {
                    $errors[] = 'Не удалось прочитать вложение «'.($file['name'] ?? 'без имени').'». Нужна выгрузка текста или значений без макросов.';
                }
            } catch (\Throwable $e) {
                $errors[] = 'Проверьте вложение «'.($file['name'] ?? 'без имени').'»: '.$e->getMessage();
            }
        }
        $attachmentText = implode("\n", array_column($facts, 'quote'));
        $supplier = $this->supplier($message);
        $intents = [];
        $evidence = [];
        $draft = null;
        $question = null;
        $price = null;
        $add = function (string $intent, string $source, string $quote) use (&$intents, &$evidence) {
            $intents[] = $intent;
            $evidence[] = ['source' => $source, 'quote' => mb_substr(trim($quote), 0, 1000)];
        };
        // Priority is the NEW request, not the quoted campaign or its subject.
        $buy = (bool) preg_match('/(?:выстав\pL*|пришл\pL*|сдела\pL*|подготов\pL*|посчита\pL*|рассчита\pL*|нуж(?:н|ен)\pL*|заказыва\pL*|требу\pL*|купить|прошу|просим|SKU[-_ :]|\bDN\s*\d+).*(?:сч[её]т|предложени|\d|кот[её]л|насос|затвор|товар|доставк)/isu', $new);
        $englishRequest = (bool) preg_match('/(?:please\s+)?(?:send|issue|prepare|provide)\s+(?:(?:us|me)\s+)?(?:(?:a|an)\s+)?(?:quote|quotation|invoice)\b|\bwe\s+need\s+\d/iu', $new);
        $buy = $buy || $englishRequest;
        $marketing = (bool) preg_match('/(?:предлагаем|акци[яию]|распродажа|скидк|рассылк|отписаться|специальное предложение|unsubscribe|opt[ -]?out|view this (?:email|message) as (?:a )?webpage)/iu', $new);
        $cooperation = (bool) preg_match('/(?:сотрудничеств|стать\s+(?:дилер|партн[её]р)|дилерск\pL*\s+(?:сеть|услов)|поставляем|производим|производитель|оптов\pL*\s+постав)/iu', $new);
        // Provider speech about transport services is not a request to buy goods.
        // Evaluate NEW text only and preserve explicit buyer requests, including a delivery question.
        $transportOffer = preg_match('/(?<!\pL)(?:предлагаем|оказываем|осуществляем|организуем|предоставляем)(?!\pL)/iu', $new)
            && preg_match('/железнодорожн\pL*|грузоперевоз\pL*|транспортн\pL*\s+услуг\pL*|логистическ\pL*\s+услуг\pL*|экспедирован\pL*/iu', $new);
        $directedRequest = $englishRequest || preg_match('/(?<!\pL)(?:выставьте|пришлите|сделайте|подготовьте|посчитайте|рассчитайте|заказываю|заказываем)(?!\pL)|(?<!\pL)(?:прошу|просим)\h+(?:выстав\pL*|пришл\pL*|сдела\pL*|подготов\pL*|посчита\pL*|рассчита\pL*)/iu', $new);
        $productNeed = preg_match('/(?<!\pL)(?:нуж\pL*|требу\pL*|заказ\pL*|поставк\pL*)[^.!?\r\n]{0,100}(?:кот(?:[её]л|л)\pL*|насос\pL*|затвор\pL*|клапан\pL*|кран\pL*|фильтр\pL*|реле|водонагреват\pL*|термометр\pL*|артикул\pL*|SKU[-_ :]|\bDN\s*\d+)/iu', $new);
        if ($transportOffer && ! $directedRequest && ! $productNeed) {
            $buy = false;
            $marketing = true;
            $cooperation = false;
        }
        // A terse literal product + explicit quantity can be an inquiry without a buying verb.
        // Known supplier traffic and spreadsheets cannot enter this fallback.
        if (! $buy && ! $supplier && ! $tables && ! $marketing && ! $cooperation
            && app(ShortProductRequest::class)->inspect($new)) {
            $buy = true;
        }
        foreach (['cancellation' => '/(?:отмен\pL*\s+(?:заказ|резерв)|снять\s+резерв)/iu', 'complaint' => '/(?<!\pL)(?:рекламаци\pL*|возврат(?:а|у|ом|е)?|брак(?:а|ом|ованный)?|претензи\pL*)(?!\pL)/iu'] as $kind => $regex) {
            if (preg_match($regex, $new)) {
                $add($kind, 'new_text', $new);
            }
        }
        $documentText = $new."\n".$attachmentText;
        if (preg_match('/(?:сч[её]т\s*(?:№|номер)|направляем\s+сч[её]т|высылаем\s+сч[её]т|товарная\s+накладная|акт\s+сверки|изменил\pL*\s+(?:банковск\pL*\s+)?реквизит|используйте.{0,80}нов\pL*\s+реквизит)/iu', $documentText)) {
            $add('document', 'new_text_or_attachment', $documentText);
        }
        if ($buy && ! array_intersect($intents, ['cancellation', 'complaint'])) {
            $add('customer_request', 'new_text', $new);
        }
        $priceTable = collect($tables)->first(fn ($t) => preg_match('/Код/u', $t['headers']) && preg_match('/Номенклатура/u', $t['headers']) && preg_match('/Свободно|Остаток/u', $t['headers']) && preg_match('/ОПТ|закупоч|оптов/iu', $t['headers']));
        if ($supplier && $priceTable) {
            $add('supplier_price', 'verified_profile_and_table', 'Поставщик '.$supplier->name.'; таблица '.$priceTable['name'].': '.$priceTable['headers']);
            if ($supplier->code === 'chisty_bereg') {
                try {
                    $price = app(BeregMailPrice::class)->preview($priceTable['path'], $priceTable['name'], $message->received_at ?? now(), $supplier, $message->id ?: null);
                } catch (\Throwable $e) {
                    $errors[] = $e->getMessage();
                }
            } else {
                $errors[] = 'Для этого поставщика ещё не подтверждён формат импорта и правила обновления.';
            }
            if (preg_match('/\?|(?:подскажите|уточните|просим\s+(?:ответить|сообщить|подтвердить))/iu', $new)) {
                $add('supplier_question', 'new_text', $new);
            }
        }
        $linked = $message->thread_id ? OfficeAssistantDraft::where('mail_thread_id', $message->thread_id)->where('kind', 'supplier_request')->first() : null;
        $parent = $message->in_reply_to ? CrmMailMessage::where('message_id', trim($message->in_reply_to, '<> '))->where('mailbox_id', $message->mailbox_id)->where('direction', 'outgoing')->first() : null;
        if (! $linked && $parent) {
            $linked = OfficeAssistantDraft::where('mail_thread_id', $parent->thread_id)->where('kind', 'supplier_request')->first();
        }
        $expectedSupplier = $linked?->payload['recipient'] ?? $parent?->thread?->participant_email;
        $senderMatches = $expectedSupplier && mb_strtolower(trim((string) $expectedSupplier)) === mb_strtolower(trim((string) $message->from_email));
        $supplierContext = $linked || ($parent && ($parent->thread?->supplier_id || $parent->thread?->supplier_order_request_id));
        if ($supplierContext && $senderMatches && preg_match('/(?:в\s+наличии|подтвержда\pL*|срок|поставка|нет\s+в\s+наличии|цена|BYN|RUB|EUR|сч[её]т)/iu', $new)) {
            $add('supplier_reply', 'linked_request', $new);
        }
        if (! $intents && $cooperation) {
            $add('cooperation', 'new_text', $new);
        }
        if (! $intents && $marketing) {
            $add('marketing', 'new_text', $new);
        }
        if (! $intents && $new !== '' && preg_match('/(?:уведомление|автоматическ|техническ|ошибка\s+доставки|недоставлено|отсутствую|out of office)/iu', $new)) {
            $add('service', 'new_text', $new);
        }
        if (! $intents && ! $new && preg_match('/(?:нужн|заказ|артикул|\bDN\s*\d+|SKU[-_])[^\n]*\d/iu', $attachmentText)) {
            $add('customer_request', 'attachment', $attachmentText);
        }
        if (! $intents) {
            $add('unclear', 'new_text_or_attachment', $new ?: $attachmentText);
            $question = $tables && ! $supplier ? 'Кто поставщик этого прайса и к какому проверенному профилю его привязать?' : 'Уточните, что требуется по этому письму: расчёт товара, условия сотрудничества или только сохранение документа?';
        }
        $intents = array_values(array_unique($intents));
        $category = collect(['cancellation', 'complaint', 'supplier_reply', 'customer_request', 'supplier_price', 'cooperation', 'document', 'marketing', 'service', 'unclear'])->first(fn ($i) => in_array($i, $intents, true));
        if (in_array($category, ['document', 'cancellation', 'complaint', 'supplier_reply'], true) && preg_match('/\?|(?:подскажите|уточните|просим\s+(?:ответить|сообщить|подтвердить))/iu', $new)) {
            $intents[] = 'correspondence_question';
        }
        $reply = in_array($category, ['customer_request', 'cooperation', 'unclear'], true) || in_array('supplier_question', $intents, true) || in_array('correspondence_question', $intents, true);
        $action = ! in_array($category, ['marketing', 'service'], true);
        if ($category === 'service' && preg_match('/ошибка|недоставлен|не\s+доставлен|сбой/iu', $new)) {
            $action = true;
        }
        if ($category === 'supplier_price') {
            $action = (bool) ($errors || ($price['issues'] ?? []) || in_array('supplier_question', $intents, true));
        }
        $knownConditions = [];
        $assortment = null;
        if (preg_match('/(?:поставляем|производим|ассортимент\s*[:—-]?)[^.!?\n]{1,250}/iu', $new, $as)) {
            $assortment = $as[0];
        }
        if ($category === 'cooperation') {
            $known = $new."\n".$historyText."\n".$attachmentText;
            $conditions = ['дилерские цены' => '/дилерск\pL*\s+цен\pL*\s*[:—-]|дилерск\pL*\s+прайс\s+(?:во\s+вложении|прилага)/iu', 'минимальная партия' => '/минимальн\pL*\s+(?:партия|заказ)\s*[:—-]?\s*\d/iu', 'сроки и доставка' => '/(?:доставк|поставк).{0,80}\d+\s*(?:дн|день|час|недел)/iu', 'гарантия' => '/гаранти\pL*\s*[:—-]?\s*\d+\s*(?:мес|год|лет)/iu', 'формат и частота обновления остатков' => '/(?:XLS|CSV|API).{0,100}(?:ежеднев|кажд\pL*\s+день|раз\s+в\s+день)/isu'];
            foreach ($conditions as $label => $pattern) {
                foreach (preg_split('/[.!?]\s+|\R/u', $known) as $sentence) {
                    if (preg_match($pattern, $sentence)) {
                        $knownConditions[$label] = mb_substr(trim($sentence), 0, 400);
                        break;
                    }
                }
            }
            $missing = array_keys(array_filter($conditions, fn ($pattern) => ! preg_match($pattern, $known)));
            $draft = $missing && ! $historyTruncated ? ['recipient' => $message->from_email, 'subject' => 'Условия поставок для KOTLOV.BY', 'body' => "Здравствуйте.\nДля оценки сотрудничества уточните: ".implode('; ', $missing).'.', 'signature' => 'Отдел закупок KOTLOV.BY', 'prepared_by' => 'ai_order_manager', 'approved_by' => null] : null;
            $reply = (bool) $draft;
        }
        $owner = $message->thread?->assigned_user_id;
        if ($message->thread && (! app(AssistantOwnership::class)->isOpen($message->thread) || ($owner && ! User::whereKey($owner)->where('service_key', AssistantOwnership::SERVICE_KEY)->exists() && (int) $owner !== (int) config('office_assistant.former_manager_id')))) {
            $draft = null;
        }
        $labels = ['customer_request' => 'Запрос клиента', 'supplier_price' => 'Ежедневный прайс действующего поставщика', 'cooperation' => 'Предложение сотрудничества', 'supplier_reply' => 'Ответ поставщика по существующему запросу', 'document' => 'Документы', 'cancellation' => 'Отмена заказа или резерва', 'complaint' => 'Возврат или рекламация', 'marketing' => 'Рекламная рассылка', 'service' => 'Служебное письмо', 'unclear' => 'Требуется уточнение смысла письма'];
        $steps = ['customer_request' => 'Продолжить существующую заявку и сценарий КП; действующего ответственного сохранить.', 'supplier_price' => 'Проверить изменения закупочных цен и остатков. В пилоте ничего не применять.', 'cooperation' => 'Передать в закупки и проверить условия; прайс не импортировать.', 'supplier_reply' => 'Привязать к исходному запросу и продолжить то же дело.', 'document' => 'Передать документ в существующий процесс документов; новый лид не создавать.', 'cancellation' => 'Проверить исходный заказ или резерв и передать ответственному.', 'complaint' => 'Передать в процесс возврата или рекламации по исходной продаже.', 'marketing' => 'Сохранить в почте. Заявка и ответ не нужны.', 'service' => 'Сохранить служебное письмо; заявку не создавать.', 'unclear' => $question];
        if ($errors) {
            $action = true;
        }

        return ['category' => $category, 'sender' => trim(($message->from_name ?? '').' '.$message->from_email), 'assortment' => $assortment, 'known_conditions' => $knownConditions, 'intents' => $intents, 'summary' => $labels[$category], 'workstream' => in_array($category, ['supplier_price', 'cooperation', 'supplier_reply'], true) ? 'purchasing' : ($category === 'customer_request' ? 'sales' : ($category === 'unclear' ? 'review' : (in_array($category, ['document', 'cancellation', 'complaint'], true) ? 'documents' : 'mail'))), 'evidence' => $evidence, 'history_message_ids' => array_column($history, 'id'), 'attachment_evidence' => $facts, 'new_text' => $new, 'quoted_text_present' => $parts['quoted_text_present'], 'next_step' => $steps[$category], 'question' => $question, 'reply_required' => $reply, 'action_required' => $action, 'issues' => $errors, 'price_preview' => $price, 'reply_draft' => $draft, 'supplier_id' => $supplier?->id, 'related_thread_id' => $linked?->officeCase?->mail_thread_id ?? $parent?->thread_id, 'reply_thread_id' => $category === 'supplier_reply' ? ($linked?->mail_thread_id ?? $parent?->thread_id) : null, 'workflow_reference' => ['order_id' => $message->thread?->order_id ?? $parent?->thread?->order_id, 'supplier_order_request_id' => $message->thread?->supplier_order_request_id ?? $parent?->thread?->supplier_order_request_id], 'prepared_by' => 'ai_order_manager'];
    }

    public function record(CrmMailMessage $message, ?array $result = null, bool $previewOnly = false): CrmMailAssessment
    {
        $result ??= $this->inspect($message);
        if ($previewOnly) {
            $result['pilot_entry_id'] = app(AssistantPilotScope::class)->entryId();
        }
        $hash = hash('sha256', json_encode([$message->text_body, $message->html_body, $message->metadata], JSON_UNESCAPED_UNICODE));
        $assessment = CrmMailAssessment::firstOrCreate(['message_id' => $message->id], ['thread_id' => $message->thread_id, 'input_hash' => $hash, 'category' => $result['category'], 'workstream' => $result['workstream'], 'action_required' => $result['action_required'], 'reply_required' => $result['reply_required'], 'payload' => $result]);
        if ($previewOnly && ($entry = app(AssistantPilotScope::class)->entryId()) && ($assessment->payload['pilot_entry_id'] ?? null) !== $entry) {
            $assessment->update(['payload' => array_replace($assessment->payload, ['pilot_entry_id' => $entry])]);
        }
        // Exact supplier, mailbox, sender and daily attachment name; the job checks date, schema and version itself.
        if (! $previewOnly && $assessment->wasRecentlyCreated && BeregMailStockImport::enabled()
            && is_array(app(BeregMailStockImport::class)->eligible($message))) {
            // The daily stock file goes to the standard import and journal; the separate mail apply below stays off for it.
            ApplyBeregMailStock::dispatch($message->id)->afterCommit();
        } elseif (! $previewOnly && $assessment->wasRecentlyCreated && config('mail_intent.enabled') && config('mail_intent.automatic_price_updates') && $result['price_preview']) {
            $profile = SupplierMailProfile::where('supplier_id', $result['supplier_id'])->first();
            if ($profile?->automatic_updates && $profile->approved_by && $result['price_preview']['state'] === 'preview') {
                try {
                    $actor = User::findOrFail($profile->approved_by);
                    $batch = app(BeregMailPrice::class)->apply($profile, $result['price_preview'], $actor, true);
                    $result['applied_batch_id'] = $batch->id;
                } catch (\Throwable $e) {
                    $result['issues'][] = 'Прайс не применён: '.$e->getMessage();
                    $result['action_required'] = true;
                }
                $assessment->update(['payload' => $result, 'action_required' => $result['action_required']]);
            }
        }

        return $assessment;
    }

    public function attachmentPath(array $file): string
    {
        $path = (string) ($file['path'] ?? '');
        $disk = Storage::disk('local');
        $root = realpath($disk->path('crm-mail-attachments'));
        $absolute = realpath($disk->path($path));
        if (! $root || ! $absolute || ! str_starts_with($absolute, $root.DIRECTORY_SEPARATOR) || str_contains($path, '..') || ! is_file($absolute) || filesize($absolute) > 10000000) {
            throw new RuntimeException('Вложение недоступно или выходит за каталог почты.');
        }

        return $absolute;
    }

    private function supplier(CrmMailMessage $message): ?Supplier
    {
        $email = mb_strtolower(trim((string) $message->from_email));
        $profiles = SupplierMailProfile::all()->filter(fn ($p) => in_array($email, $p->settings['sender_emails'] ?? [], true));
        if ($profiles->count() > 1) {
            return null;
        }
        if ($profiles->count() === 1) {
            return Supplier::whereKey($profiles->first()->supplier_id)->where('is_active', true)->first();
        }

        // Observed existing supplier, not a new inferred account; this does NOT approve automatic updates.
        return $email === 'ex@bereg.by' ? Supplier::where('code', 'chisty_bereg')->where('is_active', true)->first() : null;
    }
}
