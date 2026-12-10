<?php

namespace App\Console\Commands;

use App\Models\CrmMailThread;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Read-only check of the «Клиенты ждут ответа · сегодня и вчера» preset on real mail.
 * Every thread with an incoming letter in the window gets one line: ids, Minsk times and a
 * reason token only — no addresses, names, subjects or text, as the output goes to the
 * GitHub Actions log. Shown/hidden and the reason come from the same scope pieces as the preset.
 *
 *   audit.clients_awaiting.thread=<id>:<shown|hidden>:<reason>:<last client letter>:<owner id|0>:<deadline>
 *   metric.clients_awaiting.<name>=<count>
 */
class CrmMailClientsAwaitingReplyReportCommand extends Command
{
    protected $signature = 'crm-mail:clients-awaiting-reply-report';

    protected $description = 'Проверить фильтр «Клиенты ждут ответа · сегодня и вчера» на почте без записи в CRM';

    public function handle(): int
    {
        $since = CrmMailThread::clientWaitingRecentSince();
        $time = 'COALESCE(waiting_mail.received_at, waiting_mail.sent_at, waiting_mail.created_at)';

        $candidates = CrmMailThread::query()
            ->select(['id', 'status', 'sales_stage', 'supplier_id', 'supplier_order_request_id', 'participant_email', 'assigned_user_id', 'next_follow_up_at'])
            ->whereExists(CrmMailThread::clientIncoming('incoming', $since))
            ->addSelect(['window_client_letter_at' => CrmMailThread::clientIncoming('not_service_offer', $since, 'MAX('.$time.')')])
            ->withCasts(['window_client_letter_at' => 'datetime'])
            ->orderBy('id')
            ->get();
        $shown = CrmMailThread::query()->whereKey($candidates->modelKeys())
            ->clientAwaitingReply($since)->withClientReplyWaiting()
            ->get()->keyBy('id');

        $counts = ['candidates' => $candidates->count(), 'shown' => 0, 'hidden' => 0, 'unconfirmed' => 0];
        foreach ($candidates as $thread) {
            $row = $shown->get($thread->id);
            if ($row) {
                $reason = match (true) {
                    $row->reply_delivery_failed_at !== null => 'delivery_failed',
                    $row->reply_unconfirmed_at !== null => 'unconfirmed_outgoing_without_recipients',
                    default => 'waiting',
                };
                $counts['unconfirmed'] += $row->reply_unconfirmed_at ? 1 : 0;
                $lastLetter = $row->client_last_incoming_at;
            } else {
                $reason = $thread->clientThreadExclusion() ?? $this->letterExclusion($thread->id, $since);
                $lastLetter = $thread->window_client_letter_at;
            }
            $counts[$row ? 'shown' : 'hidden']++;
            $counts['reason_'.$reason] = ($counts['reason_'.$reason] ?? 0) + 1;

            $this->line(sprintf('audit.clients_awaiting.thread=%d:%s:%s:%s:%d:%s',
                $thread->id, $row ? 'shown' : 'hidden', $reason,
                $this->minsk($lastLetter), (int) $thread->assigned_user_id, $this->minsk($thread->next_follow_up_at)));
        }

        $this->line('metric.clients_awaiting.window_start='.$since->format('YmdHi'));
        $this->line('metric.clients_awaiting.classifier_enabled='.(config('mail_intent.enabled') ? 1 : 0));
        foreach ($counts as $name => $count) {
            $this->line("metric.clients_awaiting.$name=$count");
        }

        return self::SUCCESS;
    }

    /** First filter step that removes the thread's last incoming letter of the window. */
    private function letterExclusion(int $threadId, CarbonInterface $since): string
    {
        foreach (CrmMailThread::CLIENT_INCOMING_STEPS as $step => $reason) {
            if (CrmMailThread::query()->whereKey($threadId)->whereExists(CrmMailThread::clientIncoming($step, $since))->exists()) {
                continue;
            }
            if ($reason !== 'classifier') {
                return $reason;
            }
            $category = DB::table('crm_mail_assessments')->join('crm_mail_messages', 'crm_mail_messages.id', '=', 'crm_mail_assessments.message_id')
                ->where('crm_mail_messages.thread_id', $threadId)->where('crm_mail_messages.direction', 'incoming')
                ->whereIn('crm_mail_assessments.category', CrmMailThread::NOT_CLIENT_REQUEST_CATEGORIES)
                ->orderByDesc('crm_mail_messages.id')->value('crm_mail_assessments.category');

            return 'classifier_'.($category ?? 'unknown');
        }

        return 'unknown';
    }

    private function minsk(?CarbonInterface $at): string
    {
        return $at ? $at->copy()->timezone('Europe/Minsk')->format('Ymd\THi') : '-';
    }
}
