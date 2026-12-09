<?php

namespace App\Services\Suppliers;

use App\Console\Commands\SyncChistyBeregCommand;
use App\Models\Supplier;
use App\Models\SupplierSync;
use App\Models\SupplierSyncRun;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * «Файл принят» is not «остатки применены». For file suppliers the card button only stores the file;
 * the scheduled sync applies it later. The file is identified by its SHA-256, which the existing sync
 * journal records for the file a run actually applied (and drops when the file changed during the run).
 * Nothing here changes how or when a file is applied.
 */
final class SupplierPriceFileStatus
{
    /** The journal proves this exact file was applied, without errors, by the latest applying run. */
    public const APPLIED = 'applied';

    /** The latest applying run used this exact file but finished with errors or partially. */
    public const PARTIAL = 'partial';

    /** A run is in progress now. */
    public const APPLYING = 'applying';

    /** Accepted after the last run: the existing schedule will apply it. */
    public const PENDING = 'pending';

    /** No applying run is proven to have this file as the current one (replaced during a run, or superseded). */
    public const NOT_APPLIED = 'not_applied';

    /** The journal has no file identity for the last run: application can be neither claimed nor denied. */
    public const UNKNOWN = 'unknown';

    /** The file carries no price date of its own: the scheduled run does not apply it automatically. */
    public const UNDATED = 'undated';

    /** The price date is older than that of the applied file: the scheduled run does not apply it. */
    public const OLDER = 'older';

    /** The journal cannot prove the price date of the applied stock: the scheduled run waits for an operator. */
    public const UNCONFIRMED = 'unconfirmed';

    /** supplier code => sync key, command and daily apply time (Europe/Minsk) of the existing schedule */
    private const FILE_SUPPLIERS = [
        'chisty_bereg' => ['sync' => 'chisty_bereg_price', 'command' => 'supplier:sync-chisty-bereg', 'apply_at' => '09:00'],
    ];

    /**
     * @return array{state: string, accepted_at: CarbonImmutable, accepted_sha256: string, price_date: ?CarbonImmutable,
     *     applied_price_date: ?CarbonImmutable, applied_at: ?CarbonImmutable, last_run_at: ?CarbonImmutable,
     *     last_run_sha256: ?string, next_apply_at: ?CarbonImmutable}|null
     */
    public function forSupplier(Supplier|int|null $supplier, ?CarbonInterface $now = null): ?array
    {
        $code = $supplier instanceof Supplier ? $supplier->code : ($supplier ? Supplier::query()->whereKey($supplier)->value('code') : null);
        $config = self::FILE_SUPPLIERS[$code] ?? null;
        $path = $code === 'chisty_bereg' ? ChistyBeregPriceList::storedPath() : null;
        if (! $config || ! $path || ! is_file($path)) {
            return null;
        }
        $accepted = CarbonImmutable::createFromTimestamp((int) filemtime($path));
        static $hashes = [];
        // Size, time and the head and tail of the content: a different file never reuses a hash.
        $key = $path.'|'.filesize($path).'|'.filemtime($path).'|'.md5((string) file_get_contents($path, false, null, 0, 65536))
            .md5((string) file_get_contents($path, false, null, max(0, filesize($path) - 65536)));
        $sha = $hashes[$key] ??= (string) hash_file('sha256', $path);
        $priceDate = ChistyBeregPriceList::priceDate($path);
        $appliedPriceDate = SyncChistyBeregCommand::appliedPriceDate();
        $sync = SupplierSync::query()->where('key', $config['sync'])->first(['last_run_at', 'last_status']);
        $lastRunAt = $sync?->last_run_at ? CarbonImmutable::parse($sync->last_run_at) : null;
        // Applying runs only: a dry run reads the file but writes nothing.
        $runs = SupplierSyncRun::query()->where('command', $config['command'])->whereNotIn('status', ['running', 'skipped'])
            ->whereNotNull('finished_at')->orderByDesc('finished_at')->orderByDesc('id')->limit(50)->get()
            ->filter(fn (SupplierSyncRun $run): bool => ! empty(($run->context ?? [])['apply']))->values();
        $last = $runs->first();
        $own = $runs->first(fn (SupplierSyncRun $run): bool => $run->source_file_sha256 === $sha);

        if ($sync?->last_status === 'running') {
            $state = self::APPLYING;
        } elseif ($own && $own->is($last)) {
            $state = $own->status === 'success' && (int) $own->exit_code === 0 && $sync?->last_status === 'updated' ? self::APPLIED : self::PARTIAL;
        } elseif (! $priceDate) {
            $state = self::UNDATED;
        } elseif (! $appliedPriceDate) {
            $state = self::UNCONFIRMED;
        } elseif ($priceDate->lt($appliedPriceDate)) {
            $state = self::OLDER;
        } elseif ($own) {
            $state = self::NOT_APPLIED; // a later run applied another file
        } elseif (! $lastRunAt || $accepted->gt($lastRunAt)) {
            $state = self::PENDING;
        } elseif ($last?->source_file_sha256 || ($last?->context['source_changed_during_run'] ?? false)) {
            $state = self::NOT_APPLIED; // accepted before the last run ended, but that run applied something else
        } else {
            $state = self::UNKNOWN;
        }

        $now = CarbonImmutable::parse($now ?? now())->setTimezone('Europe/Minsk');
        [$hour, $minute] = array_map('intval', explode(':', $config['apply_at']));
        $next = $now->setTime($hour, $minute);
        if ($now->gte($next)) {
            $next = $next->addDay();
        }

        return [
            'state' => $state,
            'accepted_at' => $accepted,
            'accepted_sha256' => $sha,
            'price_date' => $priceDate,
            'applied_price_date' => $appliedPriceDate,
            'applied_at' => in_array($state, [self::APPLIED, self::PARTIAL], true) ? CarbonImmutable::parse($own->finished_at) : null,
            'last_run_at' => $lastRunAt,
            'last_run_sha256' => $last?->source_file_sha256,
            // --if-new applies any file that differs from the last fully successful application.
            'next_apply_at' => in_array($state, [self::PENDING, self::NOT_APPLIED, self::PARTIAL, self::UNKNOWN], true) ? $next : null,
        ];
    }

    /** One line for a manager: what is accepted and whether its application is proven. */
    public function describe(array $status): string
    {
        $at = fn (?CarbonInterface $value) => $value ? Carbon::parse($value)->timezone('Europe/Minsk')->format('d.m.Y H:i') : '—';
        $file = 'Файл принят '.$at($status['accepted_at']).'.';

        return match ($status['state']) {
            self::APPLIED => 'Файл от '.$at($status['accepted_at']).' применён полностью: '.$at($status['applied_at']).'.',
            self::PARTIAL => $file.' Применён с ошибками или частично ('.$at($status['applied_at']).'): часть остатков может быть старой.',
            self::APPLYING => $file.' Сейчас идёт применение; результат ещё не подтверждён.',
            self::PENDING => $file.' Остатки ещё не применены. Применение по расписанию: '.$at($status['next_apply_at']).'.',
            self::NOT_APPLIED => $file.' Применение этого файла журналом не подтверждено (прогон '.$at($status['last_run_at']).' применял другой файл). Следующий прогон по расписанию сравнит отпечаток файла и применит его: '.$at($status['next_apply_at']).'.',
            self::UNDATED => $file.' В файле нет даты прайса (свойства книги), поэтому по расписанию он не применяется. Проверьте файл; применить можно только вручную.',
            self::UNCONFIRMED => $file.' Журнал не подтверждает дату применённых остатков, поэтому по расписанию файл не применяется. Нужно разовое подтверждение оператором по проверенному оригиналу.',
            self::OLDER => $file.' Прайс от '.$at($status['price_date']).' старше применённого (прайс от '.$at($status['applied_price_date']).'), по расписанию он не применяется.',
            default => $file.' Применён ли он, по журналу установить нельзя: у прогона '.$at($status['last_run_at']).' нет отпечатка файла.',
        };
    }

    /** For an order line: the stock shown may not come from the accepted file. */
    public function orderNote(?int $supplierId, mixed $stockAt): ?string
    {
        $status = $supplierId ? $this->forSupplier($supplierId) : null;
        if (! $status || $status['state'] === self::APPLIED) {
            return null;
        }
        // A row's stock date is when a run wrote it, not which file it came from: only «unknown» (an older
        // journal without file identity) is left quiet when the file predates the row's data.
        if ($status['state'] === self::UNKNOWN && $stockAt && ! $status['accepted_at']->gt(Carbon::parse($stockAt))) {
            return null;
        }
        $at = Carbon::parse($status['accepted_at'])->timezone('Europe/Minsk')->format('d.m.Y H:i');

        return match ($status['state']) {
            self::PENDING => 'Принят новый файл поставщика '.$at.', остатки из него ещё не применены · применение '.Carbon::parse($status['next_apply_at'])->format('d.m.Y H:i'),
            self::PARTIAL => 'Последний файл поставщика ('.$at.') применён с ошибками · остаток строки может быть старым',
            self::APPLYING => 'Файл поставщика '.$at.' сейчас применяется · данные могут измениться',
            self::NOT_APPLIED => 'Принят файл поставщика '.$at.', его применение не подтверждено · остатки могут быть из прежнего файла',
            self::UNDATED => 'Принят файл поставщика '.$at.' без даты прайса · автоматически не применяется',
            self::UNCONFIRMED => 'Принят файл поставщика '.$at.' · не применяется до подтверждения оператором',
            self::OLDER => 'Принят более старый прайс поставщика ('.$at.') · не применяется, остатки из более нового',
            default => 'Принят файл поставщика '.$at.', применён ли он — неизвестно · остатки могут быть из прежнего файла',
        };
    }
}
