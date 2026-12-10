<?php

namespace App\Services\Suppliers;

use App\Console\Commands\SyncChistyBeregCommand;
use App\Models\CrmMailAssessment;
use App\Models\CrmMailMessage;
use App\Models\Supplier;
use App\Models\SupplierMailProfile;
use App\Models\SupplierSyncRun;
use App\Services\OfficeAssistant\AssistantOwnership;
use App\Services\OfficeAssistant\MailMeaning;
use App\Jobs\Suppliers\ApplyBeregMailStock;
use App\Services\SupplierSyncJournalRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * The virtual assistant takes the daily «Остатки и цены Чистого берега на ДДММГГГГ.xls» from the mail and
 * hands the ORIGINAL attachment to the standard import (supplier:sync-chisty-bereg --apply --if-new) inside
 * the standard sync journal — the same rules as the 09:00 run: one import per file version (SHA-256), no
 * older or undated price, no file over an unproven journal, one applying run at a time.
 * No manager confirmation for a valid daily file; a person gets only the exceptions.
 * Its own switch (mail_intent.bereg_stock_import), apart from the assistant: the mail ingest queues the letter
 * on «supplier-mail» whether or not the mail-intent classifier is on and whether or not the assistant is paused.
 * The global pause (office_assistant_controls.paused) holds customer work only; it does not hold this import.
 */
final class BeregMailStockImport
{
    /** The skip reason of the standard import when another applying run holds the lock: retried later, not an exception. */
    public const BUSY = 'Идёт другой прогон применения';

    public const FILE_NAME = '/^Остатки и цены Чистого берега на (\d{2})(\d{2})(\d{4})\.xlsx?$/u';

    public static function enabled(): bool
    {
        return (bool) config('mail_intent.bereg_stock_import');
    }

    /** The import is on and the letter is the daily file of the allowed sender in an allowed shared mailbox. */
    public function accepts(CrmMailMessage $message): bool
    {
        return self::enabled() && $message->mailbox && ! $message->mailbox->isPersonal() && ! $message->mailbox->isServiceMailbox()
            && is_array($this->eligible($message));
    }

    /** Hands a newly received letter to the «supplier-mail» queue; the job checks date, schema and version itself. */
    public function queue(CrmMailMessage $message): bool
    {
        if (! $this->accepts($message)) {
            return false;
        }
        ApplyBeregMailStock::dispatch($message->id)->afterCommit();

        return true;
    }

    /**
     * The exact allowed supplier, mailbox and sender, and the one original daily attachment; null with a reason otherwise.
     *
     * @return array{supplier: Supplier, file: array, date: CarbonImmutable}|string
     */
    public function eligible(CrmMailMessage $message): array|string
    {
        if ($message->direction !== 'incoming') {
            return 'Не входящее письмо.';
        }
        $supplier = Supplier::query()->where('code', SyncChistyBeregCommand::SUPPLIER_CODE)->where('is_active', true)->first();
        $profile = $supplier ? SupplierMailProfile::query()->where('supplier_id', $supplier->id)->first() : null;
        $sender = mb_strtolower(trim((string) $message->from_email));
        if (! $profile || ! in_array($sender, array_map('mb_strtolower', (array) ($profile->settings['sender_emails'] ?? [])), true)) {
            return 'Отправитель '.$sender.' не указан в почтовом профиле «Чистого берега».';
        }
        $mailbox = mb_strtolower((string) $message->mailbox?->email);
        if ($mailbox === '' || ! in_array($mailbox, array_map('mb_strtolower', (array) config('mail_intent.bereg_stock_mailboxes', [])), true)) {
            return 'Ящик '.($mailbox ?: '—').' не разрешён для приёма остатков «Чистого берега».';
        }
        $files = collect($message->metadata['attachments'] ?? [])->filter(fn ($file): bool => preg_match(self::FILE_NAME, (string) ($file['name'] ?? '')) === 1)->values();
        if ($files->count() !== 1) {
            return $files->isEmpty() ? 'Во вложениях нет файла «Остатки и цены Чистого берега на ДДММГГГГ.xls».' : 'Во вложениях несколько файлов остатков — нужен один.';
        }
        $file = $files->first();
        if (empty($file['stored']) || empty($file['path'])) {
            return 'Вложение не сохранено почтовым приёмом ('.($file['error'] ?? 'нет файла').').';
        }
        preg_match(self::FILE_NAME, $file['name'], $d);
        try {
            $date = CarbonImmutable::createSafe((int) $d[3], (int) $d[2], (int) $d[1], 0, 0, 0, 'Europe/Minsk');
        } catch (\Throwable) {
            return 'Дата в имени файла некорректна.';
        }

        return ['supplier' => $supplier, 'file' => $file, 'date' => $date];
    }

    /**
     * Run once for the message. Returns what the assistant sees: processed, stock and purchase price changes,
     * errors, and whether a person must look (exception).
     *
     * @return array<string, mixed>
     */
    public function run(CrmMailMessage $message): array
    {
        if (! self::enabled()) {
            return ['state' => 'disabled'];
        }
        // One import per message: a retried job does not run the import again.
        $previous = $this->runForMessage($message->id);
        if ($previous) {
            return $this->record($message, $this->result($previous, null) + ['repeat_of_run_id' => $previous->id]);
        }
        $eligible = $this->eligible($message);
        if (is_string($eligible)) {
            return $this->record($message, ['state' => 'exception', 'reason' => $eligible, 'exception' => true]);
        }
        try {
            $path = app(MailMeaning::class)->attachmentPath($eligible['file']);
        } catch (\Throwable $e) {
            return $this->record($message, ['state' => 'exception', 'reason' => $e->getMessage(), 'exception' => true]);
        }
        $sha = (string) hash_file('sha256', $path);
        $priceDate = ChistyBeregPriceList::priceDate($path);
        $facts = ['file' => $eligible['file']['name'], 'sha256' => $sha, 'name_date' => $eligible['date']->toDateString(),
            'price_date' => $priceDate?->toIso8601String(), 'received_at' => $message->received_at?->toIso8601String()];
        // Date: the date in the name, the workbook's own price date and the receipt must agree.
        if (! $priceDate) {
            return $this->record($message, $facts + ['state' => 'exception', 'exception' => true, 'reason' => 'В файле нет даты выгрузки (свойства книги) — автоматически не применяется.']);
        }
        if ($priceDate->setTimezone('Europe/Minsk')->toDateString() !== $eligible['date']->toDateString()) {
            return $this->record($message, $facts + ['state' => 'exception', 'exception' => true, 'reason' => 'Дата в имени файла ('.$eligible['date']->format('d.m.Y').') не совпадает с датой выгрузки в файле ('.$priceDate->setTimezone('Europe/Minsk')->format('d.m.Y H:i').').']);
        }
        if ($message->received_at && $message->received_at->lt($priceDate)) {
            return $this->record($message, $facts + ['state' => 'exception', 'exception' => true, 'reason' => 'Письмо получено раньше, чем выгружен файл: проверьте вложение.']);
        }
        // Schema: every column the import relies on is present.
        if ($missing = ChistyBeregPriceList::missingColumns($path)) {
            return $this->record($message, $facts + ['state' => 'exception', 'exception' => true, 'reason' => 'Нет колонок: '.implode(', ', $missing).'.']);
        }

        // The standard import inside the standard journal, as `php artisan` runs it.
        // The standard import: stock, purchase prices and the site retail price from the РРЦ, as at 09:00.
        // Stricter only in that an empty required number rejects the file instead of becoming 0.
        $options = ['--apply' => true, '--if-new' => true, '--strict-numbers' => true, '--file' => $path];
        $journal = app(SupplierSyncJournalRecorder::class);
        $journal->start(SyncChistyBeregCommand::COMMAND, new ArrayInput($options, new InputDefinition([
            new InputOption('file', null, InputOption::VALUE_REQUIRED), new InputOption('apply'), new InputOption('if-new'),
            new InputOption('strict-numbers')])));
        $runId = $journal->activeRunId(SyncChistyBeregCommand::COMMAND);
        $journal->annotate(SyncChistyBeregCommand::COMMAND, ['mail_message_id' => $message->id, 'mail_attachment' => $eligible['file']['name'],
            'actor' => AssistantOwnership::SERVICE_KEY]);
        $code = 1;
        $output = '';
        try {
            // Own buffer: Artisan::output() is shared and could hold another call's output.
            $buffer = new BufferedOutput;
            $code = Artisan::call(SyncChistyBeregCommand::COMMAND, $options, $buffer);
            $output = $buffer->fetch();
        } catch (\Throwable $e) {
            $output = 'Ошибка импорта: '.$e->getMessage();
        } finally {
            $journal->finish(SyncChistyBeregCommand::COMMAND, $code);
        }
        $run = SupplierSyncRun::query()->find($runId ?? 0) ?? $this->runForMessage($message->id);
        $result = $facts + ($run ? $this->result($run, $output) : ['state' => 'exception', 'exception' => true, 'reason' => 'Журнал не записал прогон.']);
        if (($result['state'] ?? null) === 'applied') {
            // The card shows the applied file as accepted and applied; the 09:00 run sees «already applied».
            // A newer file uploaded to the card meanwhile stays: the next run applies it.
            $result['card_file'] = ChistyBeregPriceList::storeUnlessNewer($path) ? 'stored' : 'newer_kept';
        }

        return $this->record($message, $result);
    }

    private function runForMessage(int $messageId): ?SupplierSyncRun
    {
        return SupplierSyncRun::query()->where('command', SyncChistyBeregCommand::COMMAND)->orderByDesc('id')->limit(500)->get()
            ->first(fn (SupplierSyncRun $run): bool => (int) (($run->context ?? [])['mail_message_id'] ?? 0) === $messageId
                && (($run->context ?? [])['skip_reason'] ?? null) !== self::BUSY);
    }

    /** What the journal says about the run: processed, stock and purchase price changes, errors. */
    private function result(SupplierSyncRun $run, ?string $output): array
    {
        preg_match_all('/metric\.chisty_bereg\.([a-z_]+)=(\S+)/', (string) $output, $m);
        $metrics = array_combine($m[1], $m[2]);
        $purchase = DB::table('supplier_sync_changes')->where('supplier_sync_run_id', $run->id)->where('change_flags', 'like', '%supplier_price%')->count();
        $skip = ($run->context ?? [])['skip_reason'] ?? null;
        $state = match (true) {
            $run->status === 'skipped' && $skip === 'Этот файл уже применён' => 'already_applied',
            $run->status === 'skipped' && $skip === self::BUSY => 'busy',
            $run->status === 'skipped' && ! empty(($run->context ?? [])['incomplete']) => 'incomplete',
            $run->status === 'skipped' && ! empty(($run->context ?? [])['rejected']) => 'invalid',
            $run->status === 'skipped' => 'skipped',
            $run->status === 'success' && (int) $run->exit_code === 0 => 'applied',
            default => 'failed',
        };

        return [
            'state' => $state,
            'run_id' => $run->id,
            'journal_status' => $run->status,
            'reason' => $skip ?? ($state === 'failed' ? 'Импорт завершился с ошибками (exit '.$run->exit_code.').' : null),
            'processed' => isset($metrics['offers']) ? (int) $metrics['offers'] : null,
            'stock_changes' => (int) $run->stock_changes_count,
            'purchase_price_changes' => $purchase,
            'errors' => isset($metrics['errors']) ? (int) $metrics['errors'] : ($state === 'failed' ? null : 0),
            // A person looks only at exceptions: a skipped older/undated/unconfirmed file or a failure.
            'exception' => in_array($state, ['incomplete', 'invalid', 'skipped', 'failed'], true),
        ];
    }

    /** The job gave up (crash or too long busy): a person looks at it. */
    public function giveUp(CrmMailMessage $message, string $reason): array
    {
        return $this->record($message, ['state' => 'exception', 'exception' => true, 'reason' => $reason]);
    }

    /**
     * The result on the letter itself and, where the classifier assessed it, on the mail assessment;
     * a person is asked only for exceptions.
     */
    private function record(CrmMailMessage $message, array $result): array
    {
        $stored = CrmMailMessage::query()->find($message->id);
        if ($stored) {
            $stored->forceFill(['metadata' => array_replace((array) $stored->metadata, ['stock_import' => $result])])->saveQuietly();
        }
        if (! empty($result['exception'])) {
            Log::warning('Чистый берег: файл из письма не применён автоматически.', ['crm_mail_message_id' => $message->id,
                'state' => $result['state'] ?? null, 'reason' => $result['reason'] ?? null]);
        }
        $assessment = CrmMailAssessment::query()->where('message_id', $message->id)->first();
        if ($assessment) {
            $payload = $assessment->payload ?? [];
            $payload['stock_import'] = $result;
            $assessment->update(['payload' => $payload, 'action_required' => ! empty($result['exception'])]);
        }

        return $result;
    }
}
