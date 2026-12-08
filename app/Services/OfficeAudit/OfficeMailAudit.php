<?php

namespace App\Services\OfficeAudit;

use App\Models\CrmMailbox;
use Illuminate\Support\Facades\DB;

final class OfficeMailAudit
{
    public function run(OfficeAuditReport $report): void
    {
        $o = $report->options;
        if ($o->mailboxes === []) {
            $report->skip('mail', 'explicit_mailbox_ids_required');

            return;
        }
        $boxes = DB::table('crm_mailboxes')->whereIn('id', $o->mailboxes)->where('is_enabled', true)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('crm_mailbox_user')->whereColumn('crm_mailbox_user.mailbox_id', 'crm_mailboxes.id'))
            ->whereNotIn(DB::raw('LOWER(TRIM(email))'), array_keys(CrmMailbox::SERVICE_MAILBOXES))->pluck('id')->all();
        foreach (array_diff($o->mailboxes, $boxes) as $id) {
            $report->skip('mailbox:'.$id, 'missing_disabled_personal_or_service_mailbox');
        }
        if (! $boxes) {
            return;
        }
        $latest = DB::table('crm_mail_messages as lm')->select('direction')->whereColumn('lm.thread_id', 'crm_mail_threads.id')
            ->whereIn('direction', ['incoming', 'outgoing'])->whereRaw('COALESCE(lm.received_at,lm.sent_at,lm.created_at) <= ?', [$o->until->toDateTimeString()])
            ->orderByRaw('COALESCE(lm.received_at,lm.sent_at,lm.created_at) DESC')->orderByDesc('id')->limit(1);
        $query = DB::table('crm_mail_threads')->whereIn('mailbox_id', $boxes)->whereNull('deleted_at')
            ->select(['id', 'mailbox_id', 'assigned_user_id', 'status', 'sales_stage', 'next_follow_up_at'])->selectSub($latest, 'latest_direction')->orderBy('id');
        $threads = $report->read('mail_threads', $query, ['*']);
        foreach ($threads as $t) {
            if (in_array($t->status, ['closed', 'spam'], true)) {
                continue;
            }
            $open = ! in_array($t->sales_stage, ['won', 'lost'], true);
            $e = ['mailbox_id' => $t->mailbox_id];
            $add = fn ($code, $proof, $action, $severity = 'warning') => $report->add('mail', $t->id, $code, $e + $proof, $t->assigned_user_id, $t->next_follow_up_at, $action, $severity);
            if ($open && $t->latest_direction === 'incoming' && $t->status !== 'draft') {
                $add('mail.requires_reaction', ['latest_direction' => 'incoming'], 'Проверить входящее и подготовить ответ без отправки.');
            }
            if ($t->status === 'new') {
                $add('mail.untriaged', ['status' => 'new'], 'Определить тип письма и связь с существующим делом.');
            }
            if (! $t->assigned_user_id) {
                $add('mail.owner_missing', [], 'Назначить ответственного по разрешённому правилу.');
            }
            if ($open && ! $t->next_follow_up_at) {
                $add('mail.control_missing', [], 'Уточнить следующий шаг и назначить срок контроля.');
            }
            if ($t->status !== 'draft' && $t->next_follow_up_at && $t->next_follow_up_at <= $o->until->toDateTimeString()) {
                $add('mail.control_overdue', ['waiting_for_reply' => $t->status === 'waiting_customer'], 'Проверить ожидаемый ответ и согласовать следующий контроль.');
            }
            if ($t->status === 'draft') {
                $add('mail.draft_not_sent', ['status' => 'draft'], 'Проверить адресатов, текст и вложения; отправку подтверждать отдельно.', 'info');
            }
        }
        $messages = $report->read('mail_message_identifiers', DB::table('crm_mail_messages')->whereIn('thread_id', $threads->pluck('id'))->whereNotNull('message_id')->orderBy('id'), ['id', 'thread_id', 'mailbox_id', 'message_id'], 'created_at');
        $seen = [];
        foreach ($messages as $m) {
            $identifier = trim($m->message_id, " <>\t\n\r");
            if ($identifier === '') {
                continue;
            }
            $key = $m->mailbox_id.':'.$identifier;
            if (isset($seen[$key])) {
                $t = $threads->firstWhere('id', $m->thread_id);
                $report->add('mail', $m->thread_id, 'mail.duplicate_message_id', ['message_ids' => [$seen[$key], $m->id], 'mailbox_id' => $m->mailbox_id], $t?->assigned_user_id, $t?->next_follow_up_at, 'Проверить повтор доставки по ID писем; не объединять и не удалять автоматически.');
            } else {
                $seen[$key] = $m->id;
            }
        }
    }
}
