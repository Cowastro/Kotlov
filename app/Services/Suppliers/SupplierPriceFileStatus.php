<?php

namespace App\Services\Suppliers;

use App\Models\Supplier;
use App\Models\SupplierSync;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * «Файл принят» is not «остатки применены». For file suppliers the card button only stores the file;
 * the scheduled sync applies it later. This reads both facts from the existing storage and sync record,
 * without changing how or when the file is applied.
 */
final class SupplierPriceFileStatus
{
    /** supplier code => [stored file, sync key, daily apply time (Europe/Minsk) of the existing schedule] */
    private const FILE_SUPPLIERS = [
        'chisty_bereg' => ['sync' => 'chisty_bereg_price', 'apply_at' => '09:00'],
    ];

    /** @return array{accepted_at: CarbonImmutable, applied_at: ?CarbonImmutable, pending: bool, next_apply_at: ?CarbonImmutable}|null */
    public function forSupplier(Supplier|int|null $supplier, ?CarbonInterface $now = null): ?array
    {
        $code = $supplier instanceof Supplier ? $supplier->code : ($supplier ? Supplier::query()->whereKey($supplier)->value('code') : null);
        $config = self::FILE_SUPPLIERS[$code] ?? null;
        $path = $code === 'chisty_bereg' ? ChistyBeregPriceList::storedPath() : null;
        if (! $config || ! $path || ! is_file($path)) {
            return null;
        }
        $accepted = CarbonImmutable::createFromTimestamp((int) filemtime($path));
        $sync = SupplierSync::query()->where('key', $config['sync'])->first(['last_run_at', 'last_status']);
        $applied = $sync && $sync->last_run_at && $sync->last_status !== 'running' ? CarbonImmutable::parse($sync->last_run_at) : null;
        $pending = ! $applied || $accepted->gt($applied);
        $now = CarbonImmutable::parse($now ?? now())->setTimezone('Europe/Minsk');
        [$hour, $minute] = array_map('intval', explode(':', $config['apply_at']));
        $next = $now->setTime($hour, $minute);
        if ($now->gte($next)) {
            $next = $next->addDay();
        }

        return ['accepted_at' => $accepted, 'applied_at' => $applied, 'pending' => $pending, 'next_apply_at' => $pending ? $next : null];
    }

    /** One line for a manager: what is accepted, what is applied, and when the accepted file will be applied. */
    public function describe(array $status): string
    {
        $at = fn (CarbonInterface $value) => Carbon::parse($value)->timezone('Europe/Minsk')->format('d.m.Y H:i');
        $applied = $status['applied_at'] ? 'применено '.$at($status['applied_at']) : 'ещё не применялось';

        return $status['pending']
            ? 'Файл принят '.$at($status['accepted_at']).', остатки ещё не применены ('.$applied.'). Применение по расписанию: '.$at($status['next_apply_at']).'.'
            : 'Последний принятый файл ('.$at($status['accepted_at']).') применён: '.$at($status['applied_at']).'.';
    }

    /** For an order line: a file accepted after the shown stock date is not applied yet. */
    public function orderNote(?int $supplierId, mixed $stockAt): ?string
    {
        $status = $supplierId ? $this->forSupplier($supplierId) : null;
        if (! $status || ! $status['pending'] || ($stockAt && ! $status['accepted_at']->gt(Carbon::parse($stockAt)))) {
            return null;
        }

        return 'Принят новый файл поставщика '.Carbon::parse($status['accepted_at'])->timezone('Europe/Minsk')->format('d.m.Y H:i')
            .', остатки из него ещё не применены · применение '.Carbon::parse($status['next_apply_at'])->format('d.m.Y H:i');
    }
}
