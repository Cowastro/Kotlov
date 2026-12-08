<?php

namespace App\Console\Commands;

use App\Jobs\OfficeAssistant\ProcessAssistantMessage;
use App\Models\CrmMailThread;
use App\Services\OfficeAssistant\AssistantOwnership;
use Illuminate\Console\Command;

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
        $threads = CrmMailThread::whereIn('status', AssistantOwnership::OPEN)->where(fn ($q) => $q->whereNull('sales_stage')->orWhereNotIn('sales_stage', ['won', 'lost']))
            ->whereIn('mailbox_id', config('office_assistant.mailbox_ids', []))->where(fn ($q) => $q->whereNull('assigned_user_id')->when($former, fn ($q) => $q->orWhere('assigned_user_id', $former)))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('office_assistant_cases')->whereColumn('office_assistant_cases.mail_thread_id', 'crm_mail_threads.id'))->orderBy('id')->limit($limit)->get(['id']);
        foreach ($threads as $thread) {
            $message = $thread->messages()->where('direction', 'incoming')->reorder()->latest('id')->first(['id']);
            if ($message) {
                ProcessAssistantMessage::dispatch($message->id)->onQueue('office-assistant')->afterCommit();
            }
        }
        $this->info('Проверено кандидатов: '.$threads->count().'. Владелец повторно проверяется обработчиком CRM.');

        return self::SUCCESS;
    }
}
