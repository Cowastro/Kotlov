<?php

namespace App\Services\Integrations\OneCBridge;

use App\Models\CrmMailThread;
use App\Models\OneCAgentTask;
use App\Models\OneCReference;
use App\Models\Product;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Existing saved 1C orders only. No enqueue, refresh, import, matching writes or link. */
final class OneCInquiryDocuments
{
    public function allowed(?User $actor, CrmMailThread $thread): bool
    {
        return $actor?->is_active && $actor->isManager() && CrmMailThread::visibleTo($actor)->whereKey($thread->id)->exists();
    }

    public function preview(int $threadId, array $input, User $actor): array
    {
        $actor = $actor->fresh();
        if (! $actor?->is_active || ! $actor->isManager()) {
            throw new AuthorizationException;
        }
        CrmMailThread::visibleTo($actor)->findOrFail($threadId);
        $criteria = Validator::make($input, [
            'unp' => ['nullable', 'regex:/^\d{9}$/'], 'counterparty_key' => ['nullable', 'uuid'], 'document_key' => ['nullable', 'uuid'],
            'number' => ['nullable', 'string', 'max:40'], 'name' => ['nullable', 'string', 'min:3', 'max:100'],
            'from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'items' => ['nullable', 'array', 'max:20'], 'items.*.sku' => ['required', 'string', 'max:80', 'distinct'], 'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:1000000'],
        ])->validate();
        $from = CarbonImmutable::parse($criteria['from'], 'Europe/Minsk');
        $to = CarbonImmutable::parse($criteria['to'], 'Europe/Minsk')->addDay();
        if ($from->diffInDays($to) > 90 || ! collect($criteria)->only(['unp', 'counterparty_key', 'document_key', 'number', 'name'])->contains(fn ($v) => filled($v))) {
            throw ValidationException::withMessages(['search' => 'Укажите точный УНП/ID, номер или название и диапазон не более 90 дней.']);
        }
        $identity = collect();
        $identityTruncated = false;
        if (filled($criteria['unp'] ?? null)) {
            $identity = OneCReference::where('kind', 'counterparty')->where('deletion_mark', false)->where('inn', $criteria['unp'])->get(['ref_key', 'synced_at']);
        } elseif (filled($criteria['counterparty_key'] ?? null)) {
            $identity = OneCReference::where('kind', 'counterparty')->where('deletion_mark', false)->where('ref_key', strtolower($criteria['counterparty_key']))->get(['ref_key', 'synced_at']);
        } elseif (filled($criteria['name'] ?? null) && ! filled($criteria['document_key'] ?? null) && ! filled($criteria['number'] ?? null)) {
            $name = mb_strtolower($criteria['name']);
            $variants = array_unique([$criteria['name'], $name, mb_strtoupper($criteria['name']), mb_convert_case($criteria['name'], MB_CASE_TITLE)]);
            $identity = OneCReference::whereIn('kind', ['counterparty', 'partner'])->where('deletion_mark', false)
                ->where(function ($q) use ($variants) {
                    foreach ($variants as $variant) {
                        $q->orWhere('description', 'like', '%'.$variant.'%');
                    }
                })->limit(501)->get(['ref_key', 'description', 'synced_at']);
            $identityTruncated = $identity->count() > 500;
            $identity = $identity->take(500)->filter(fn ($ref) => str_contains(mb_strtolower($ref->description), $name));
        }
        $query = OneCReference::where('kind', 'order')->where('deletion_mark', false)
            ->where('code', '>=', $from->format('Y-m-d\TH:i:s'))->where('code', '<', $to->format('Y-m-d\TH:i:s'));
        $byName = ! filled($criteria['unp'] ?? null) && ! filled($criteria['counterparty_key'] ?? null) && ! filled($criteria['document_key'] ?? null) && ! filled($criteria['number'] ?? null);
        if (filled($criteria['unp'] ?? null)) {
            $query->whereIn('data->counterparty', $identity->pluck('ref_key'));
        }
        if (filled($criteria['counterparty_key'] ?? null)) {
            $query->where('data->counterparty', strtolower($criteria['counterparty_key']));
        }
        if ($byName) {
            $keys = $identity->pluck('ref_key');
            $query->where(fn ($q) => $q->whereIn('data->counterparty', $keys)->orWhereIn('owner_key', $keys));
        }
        if (filled($criteria['number'] ?? null)) {
            $query->where('description', mb_strtoupper(trim($criteria['number'])));
        }
        if (filled($criteria['document_key'] ?? null)) {
            $query->where('ref_key', strtolower($criteria['document_key']));
        }
        $refs = $query->orderByDesc('code')->limit(51)->get();
        $source = $this->source();
        $rows = [];
        foreach ($refs->take(50) as $ref) {
            $data = $ref->data ?? [];
            $fresh = $ref->synced_at && ! $ref->synced_at->isFuture() && $ref->synced_at->gte(now()->subMinutes(15));
            if ($identity->contains(fn ($id) => ! $id->synced_at || $id->synced_at->isFuture() || $id->synced_at->lt(now()->subMinutes(15)))) {
                $fresh = false;
            }
            $rows[] = ['key' => $ref->ref_key, 'number' => $ref->description, 'date' => $ref->code, 'match' => $byName ? 'name_candidate' : 'exact_search', 'fresh' => (bool) $fresh,
                'status' => is_string($data['status'] ?? null) ? (OneCOrderProfiles::STATUSES[$data['status']] ?? null) : null, 'posted' => is_bool($data['posted'] ?? null) ? $data['posted'] : null,
                'manager' => null, 'reserve' => null, 'checked_at' => $ref->synced_at?->toIso8601String(), 'source' => 'Сохранённый срез Document_ЗаказКлиента · onec_references/order',
                'lines' => $this->compare($data['items'] ?? [], $criteria['items'] ?? []),
            ];
        }
        $state = $rows ? ($byName ? 'candidates' : (collect($rows)->contains(fn ($r) => ! $r['fresh']) ? 'stale' : 'found')) : $source['state'];
        if ($source['state'] === 'source_denied') {
            $state = 'source_denied';
        }

        return ['state' => $state, 'rows' => $rows, 'truncated' => $refs->count() > 50 || $identityTruncated, 'source' => $source, 'complete' => false,
            'warning' => 'Срез не доказывает отсутствие документа в 1С. Отдельные счета, менеджер, резерв и полнота выборки этим контрактом не подтверждены.',
            'next_step' => $rows ? 'Сверьте документ, строки и количество с менеджером. Автоматической привязки и создания заказа нет.' : 'Сверьте документы в самой 1С или получите актуальный полный ответ моста; не создавайте дубль на основании пустого среза.',
        ];
    }

    private function source(): array
    {
        $at = OneCReference::where('kind', 'order')->max('synced_at');
        $task = OneCAgentTask::where('type', ODataReadTaskHandler::TYPE)->where('payload->sync', true)->latest('id')->first(['id', 'status', 'finished_at', 'payload']);
        $denied = collect($task?->payload['parts'] ?? [])->contains(fn ($part, $name) => str_starts_with($name, 'orders_') && in_array((int) ($part['code'] ?? 0), [401, 403], true));
        $hasRead = collect($task?->payload['parts'] ?? [])->contains(fn ($part, $name) => str_starts_with($name, 'orders_') && (int) ($part['code'] ?? 0) === 200);
        $state = $denied ? 'source_denied' : ($at ? (Carbon::parse($at)->lt(now()->subMinutes(15)) ? 'stale' : 'incomplete') : ($hasRead ? 'incomplete' : 'unavailable'));

        return ['state' => $state, 'task_id' => $task?->id, 'checked_at' => $at ? Carbon::parse($at)->toIso8601String() : null, 'coverage' => 'unknown', 'invoice_search' => 'not_supported', 'complete' => false];
    }

    private function compare(array $items, array $expected): array
    {
        if (! $expected) {
            return ['state' => 'not_requested', 'rows' => [], 'note' => 'Укажите точные артикулы и количество для сверки.'];
        }
        if (! $items) {
            return ['state' => 'unknown', 'rows' => [], 'note' => 'Строки документа в срезе отсутствуют; количество не подтверждено.'];
        }
        $totals = [];
        foreach ($items as $item) {
            if (! is_array($item) || ! isset($item[0]) || ! is_numeric($item[1] ?? null) || (float) $item[1] < 0) {
                return ['state' => 'unknown', 'rows' => [], 'note' => 'Строки документа в срезе неполны.'];
            }
            $key = strtolower($item[0]);
            $totals[$key] = ($totals[$key] ?? 0) + (float) $item[1];
        }
        $rows = [];
        $keys = [];
        foreach ($expected as $line) {
            $products = Product::where('sku', $line['sku'])->where('is_active', true)->where('is_archived', false)->limit(2)->get();
            $product = $products->count() === 1 ? $products->first() : null;
            $links = $product?->integrationProducts()->where('match_status', 'matched')->whereIn('match_method', ['manual', 'manual_onec_catalog', 'onec_bridge'])
                ->whereHas('source', fn ($q) => $q->where('code', 'onec')->where('is_active', true))->pluck('external_id') ?? collect();
            if ($links->count() !== 1 || ! preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i', $links->first())) {
                return ['state' => 'unknown', 'rows' => [], 'note' => 'Нет однозначной проверенной привязки артикула '.$line['sku'].' к номенклатуре 1С.'];
            }
            $key = strtolower($links->first());
            if (in_array($key, $keys, true)) {
                return ['state' => 'unknown', 'rows' => [], 'note' => 'Несколько артикулов указывают на одну номенклатуру 1С. Сверьте строки вручную.'];
            }
            $keys[] = $key;
            $rows[] = ['sku' => $line['sku'], 'requested' => (float) $line['quantity'], 'document_quantity' => $totals[$key] ?? null, 'matches' => isset($totals[$key]) && abs($totals[$key] - (float) $line['quantity']) < 0.00001];
        }

        return ['state' => collect($rows)->every('matches') && ! array_diff(array_keys($totals), $keys) ? 'keys_quantities_match' : 'quantity_mismatch', 'rows' => $rows,
            'note' => 'Сверены только ключи номенклатуры и количество. Характеристики, единицы и резерв в текущем срезе не сохранены; полная совместимость не доказана.'];
    }
}
