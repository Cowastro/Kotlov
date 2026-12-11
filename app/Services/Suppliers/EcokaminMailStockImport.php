<?php

namespace App\Services\Suppliers;

use App\Jobs\Suppliers\ApplyEcokaminMailStock;
use App\Models\CrmMailMessage;
use App\Models\ProductWarehouseStock;
use App\Models\Supplier;
use App\Models\SupplierMailBatch;
use App\Models\SupplierMailProfile;
use App\Models\User;
use App\Services\EcokaminWarehouseStockImporter;
use App\Services\OfficeAssistant\MailMeaning;
use App\Support\Suppliers\EcokaminChannel;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Separate switch, same supplier-mail queue. Never prices, own stock, outgoing mail or assistant assignments. */
final class EcokaminMailStockImport
{
    public const FILE_NAME = '/^остатки на (\d{1,2})[.](\d{1,2})(?:[.](\d{4}))?[.]xlsx$/iu';

    public function candidate(CrmMailMessage $message): bool
    {
        return $message->direction === 'incoming'
            && in_array(mb_strtolower(trim((string) $message->from_email)), config('mail_intent.ecokamin_stock_senders', []), true)
            && collect($message->metadata['attachments'] ?? [])->contains(fn ($f) => preg_match(self::FILE_NAME, (string) ($f['name'] ?? '')) === 1);
    }

    public function accepts(CrmMailMessage $message): bool
    {
        return (bool) config('mail_intent.ecokamin_stock_import') && $this->candidate($message)
            && $message->mailbox && ! $message->mailbox->isPersonal() && ! $message->mailbox->isServiceMailbox()
            && in_array(mb_strtolower($message->mailbox->email), config('mail_intent.ecokamin_stock_mailboxes', []), true)
            && $this->profile() !== null;
    }

    public function queue(CrmMailMessage $message): bool
    {
        if (! $this->accepts($message)) {
            return false;
        }
        ApplyEcokaminMailStock::dispatch($message->id)->afterCommit();

        return true;
    }

    /** Read-only manager entry point; preview remains available while automatic processing is off. */
    public function inspect(CrmMailMessage $message): array
    {
        if (! $this->candidate($message) || ! $message->mailbox || $message->mailbox->isPersonal() || $message->mailbox->isServiceMailbox()) {
            throw new RuntimeException('Нужны входящее письмо подтверждённого отправителя и общий ящик.');
        }
        $files = collect($message->metadata['attachments'] ?? [])->filter(fn ($f) => preg_match(self::FILE_NAME, (string) ($f['name'] ?? '')) === 1)->values();
        if ($files->count() !== 1 || ! ($files[0]['stored'] ?? false)) {
            throw new RuntimeException('Нужно ровно одно сохранённое оригинальное вложение остатков.');
        }
        $file = $files[0];
        preg_match(self::FILE_NAME, $file['name'], $m);
        $received = $message->received_at?->toImmutable()->timezone('Europe/Minsk');
        if (! $received) {
            throw new RuntimeException('Нет времени получения письма.');
        }
        try {
            $date = CarbonImmutable::createSafe((int) ($m[3] ?? $received->year), (int) $m[2], (int) $m[1], 0, 0, 0, 'Europe/Minsk');
        } catch (\Throwable) {
            throw new RuntimeException('Некорректная дата ведомости.');
        }
        // Missing year may refer to last December, but never silently to a future week.
        if (! isset($m[3]) && $received->month === 1 && (int) $m[2] === 12) {
            $date = $date->subYear();
        }
        if ($date->dayOfWeekIso !== 5 || $date->gt($received->endOfDay()) || $date->lt($received->startOfDay()->subDays(7)) || $date->gt(now()->endOfDay())) {
            throw new RuntimeException('Нужна пятничная ведомость не из будущего и не старше недели относительно письма.');
        }
        $path = app(MailMeaning::class)->attachmentPath($file);
        $rules = SupplierMailProfile::where('supplier_id', EcokaminChannel::supplierId())->first()?->settings['ecokamin_stock'] ?? [];
        $payload = app(EcokaminStockFile::class)->read($path, $date->toDateString(), $file['name'], false, (bool) ($rules['blank_is_zero'] ?? false));
        $partial = ! ($rules['full_snapshot'] ?? false);
        $plan = app(EcokaminWarehouseStockImporter::class)->plan($payload, $partial);

        return ['payload' => $payload, 'plan' => $plan, 'partial' => $partial, 'last_result' => $message->metadata['ecokamin_stock_import'] ?? null, 'automatic_allowed' => $this->accepts($message)];
    }

    public function run(CrmMailMessage $message): array
    {
        if (! config('mail_intent.ecokamin_stock_import')) {
            return ['state' => 'disabled'];
        }
        if (! $this->accepts($message)) {
            return $this->record($message, ['state' => 'blocked', 'reason' => 'Не подтверждены отправитель, ящик или отдельный профиль остатков ЭкоКамина.']);
        }
        try {
            $result = DB::transaction(function () use ($message): array {
                $confirmed = $this->profile();
                if (! $confirmed) {
                    throw new RuntimeException('Подтверждение профиля отозвано.');
                }
                $profile = SupplierMailProfile::whereKey($confirmed->id)->lockForUpdate()->firstOrFail();
                if ($this->profile()?->id !== $profile->id) {
                    throw new RuntimeException('Подтверждение профиля отозвано.');
                }
                Supplier::whereKey($profile->supplier_id)->lockForUpdate()->firstOrFail();
                $settings = $profile->settings['ecokamin_stock'];
                // Profile policies may have changed while waiting for the lock.
                if (! $this->accepts($message)) {
                    throw new RuntimeException('Разрешение импорта отозвано.');
                }
                $payload = $this->inspect($message)['payload'];
                $hash = $payload['source_sha256'];
                $batch = SupplierMailBatch::where('profile_id', $profile->id)->where('source_hash', $hash)->first();
                if ($batch && in_array($batch->state, ['applied', 'reverted'], true)) {
                    return ['state' => 'already_applied', 'batch_id' => $batch->id, 'sha256' => $hash];
                }
                $latest = max((string) ($settings['watermark_date'] ?? ''), (string) ProductWarehouseStock::where('supplier_id', $profile->supplier_id)->where('warehouse_code', 'ecokamin-moscow')->max('as_of_date'));
                if ($payload['as_of_date'] <= substr($latest, 0, 10)) {
                    throw new RuntimeException('Дата ведомости не новее применённой версии; остатки и свежесть не изменены.');
                }
                if (count($payload['items']) < (int) $settings['min_rows']) {
                    throw new RuntimeException('Недостаточно строк для подтверждённого профиля.');
                }
                $importer = app(EcokaminWarehouseStockImporter::class);
                $partial = ! ($settings['full_snapshot'] ?? false);
                $plan = $importer->plan($payload, $partial);
                if ($plan['eligible'] === 0) {
                    throw new RuntimeException('Нет однозначных числовых строк для применения.');
                }
                $ids = collect($plan['rows'])->whereNull('reason')->pluck('product_id')->merge($partial ? [] : $plan['zero_product_ids']);
                $before = ProductWarehouseStock::where('supplier_id', $profile->supplier_id)->where('warehouse_code', 'ecokamin-moscow')->whereIn('product_id', $ids)->get()->keyBy('product_id');
                foreach (collect($plan['rows'])->whereNull('reason') as $row) {
                    if (abs($row['available'] - (float) ($before->get($row['product_id'])?->available_quantity ?? 0)) > (float) $settings['max_quantity_delta']) {
                        throw new RuntimeException('Изменение остатка выходит за подтверждённый предел.');
                    }
                }
                if (! $partial && $before->whereIn('product_id', $plan['zero_product_ids'])->contains(fn ($stock) => (float) $stock->available_quantity > (float) $settings['max_quantity_delta'])) {
                    throw new RuntimeException('Обнуление отсутствующего товара выходит за подтверждённый предел.');
                }
                $applied = $importer->importPayload($payload, $partial);
                $batch = SupplierMailBatch::updateOrCreate(['profile_id' => $profile->id, 'source_hash' => $hash],
                    ['message_id' => $message->id, 'source_date' => $payload['as_of_date'], 'state' => 'applied',
                        'approved_by' => $settings['approved_by'], 'applied_at' => now(),
                        'payload' => ['driver' => 'ecokamin_stock', 'mode' => $partial ? 'partial' : 'complete', 'plan' => $plan,
                            'before' => $before->map->getRawOriginal()->all(), 'result' => $applied]]);
                $all = $profile->settings;
                $all['ecokamin_stock']['watermark_date'] = $payload['as_of_date'];
                $profile->update(['settings' => $all]);

                return ['state' => 'applied', 'batch_id' => $batch->id, 'sha256' => $hash,
                    'date' => $payload['as_of_date'], 'matched' => $applied['matched'], 'skipped' => $applied['unmatched'], 'zeroed_missing' => $applied['zeroed']];
            });
        } catch (\Throwable $e) {
            $result = ['state' => 'blocked', 'reason' => get_class($e) === RuntimeException::class ? $e->getMessage() : 'Ошибка импорта; применение отменено.'];
        }

        return $this->record($message, $result);
    }

    private function profile(): ?SupplierMailProfile
    {
        $supplierId = EcokaminChannel::supplierId();
        if (! Supplier::whereKey($supplierId)->where('is_active', true)->exists()) {
            return null;
        }
        $profile = SupplierMailProfile::where('supplier_id', $supplierId)->first();
        $p = $profile?->settings['ecokamin_stock'] ?? [];
        $actor = User::find($p['approved_by'] ?? null);

        return ($p['automatic'] ?? false) && ! empty($p['approved_at']) && (int) ($p['min_rows'] ?? 0) > 0
            && (float) ($p['max_quantity_delta'] ?? 0) > 0 && $actor?->is_active && $actor->isAdmin() ? $profile : null;
    }

    private function record(CrmMailMessage $message, array $result): array
    {
        $message->refresh();
        $message->forceFill(['metadata' => array_replace($message->metadata ?? [], ['ecokamin_stock_import' => $result])])->saveQuietly();

        return $result;
    }
}
