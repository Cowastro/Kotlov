<?php

namespace App\Console\Commands;

use App\Jobs\OfficeAssistant\ProcessAssistantMessage;
use App\Models\CrmMailbox;
use App\Models\CrmMailThread;
use App\Services\OfficeAssistant\AssistantConversationGuard;
use App\Services\OfficeAssistant\AssistantOwnership;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class DispatchOfficeAssistant extends Command
{
    protected $signature = 'crm:assistant-dispatch {--limit=50}';

    protected $description = 'Восстановить очередь открытых разрешённых заявок без изменения владельца самим планировщиком';

    public function handle(): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        if (! $limit) {
            return self::INVALID;
        }
        if (! app(AssistantOwnership::class)->running() || ! config('office_assistant.start_at')) {
            return self::SUCCESS;
        }
        $former = (int) config('office_assistant.former_manager_id');
        $mailboxes = CrmMailbox::whereIn('id', config('office_assistant.mailbox_ids', []))->where('is_enabled', true)->whereDoesntHave('users')->whereNotIn(DB::raw('LOWER(TRIM(email))'), array_keys(CrmMailbox::SERVICE_MAILBOXES))->pluck('id');
        $threads = CrmMailThread::whereIn('status', AssistantOwnership::OPEN)->where(fn ($q) => $q->whereNull('sales_stage')->orWhereNotIn('sales_stage', ['won', 'lost']))
            ->whereIn('mailbox_id', $mailboxes)->whereNull('order_id')->whereNull('supplier_order_request_id')->whereDoesntHave('commercialDocuments')->where(fn ($q) => $q->whereNull('assigned_user_id')->when($former, fn ($q) => $q->orWhere('assigned_user_id', $former)))
            ->orderBy('id')->lazyById(100);
        $dispatched = 0;
        foreach ($threads as $thread) {
            if (app(AssistantConversationGuard::class)->inspect($thread)) {
                continue;
            }
            $message = $thread->messages()->where('direction', 'incoming')->reorder()->latest('id')->first(['id']);
            if ($message) {
                ProcessAssistantMessage::dispatch($message->id)->onQueue('office-assistant')->afterCommit();
                if (++$dispatched >= $limit) {
                    break;
                }
            }
        }
        $this->info('Подготовлено к очереди: '.$dispatched.'. Ответы и владелец повторно проверяются обработчиком CRM.');

        return self::SUCCESS;
    }
}
