<?php

namespace App\Services\OfficeAudit;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;

final class OfficeAuditReport
{
    private array $findings = [];

    private array $datasets = [];

    public function __construct(public readonly OfficeAuditOptions $options) {}

    /** @param  array{0: string, 1: string}|null  $dateBounds  half-open [from, to) local dates for a DATE column */
    public function read(string $name, Builder $query, array $columns, ?string $timeColumn = 'updated_at', ?array $dateBounds = null): Collection
    {
        if ($timeColumn !== null && $dateBounds !== null) {
            $query->where($timeColumn, '>=', $dateBounds[0])->where($timeColumn, '<', $dateBounds[1]);
        } elseif ($timeColumn !== null) {
            $query->whereBetween($timeColumn, [$this->options->since, $this->options->until]);
        }
        $rows = $query->limit($this->options->limit + 1)->get($columns);
        $this->datasets[$name] = ['rows' => min($rows->count(), $this->options->limit), 'truncated' => $rows->count() > $this->options->limit, 'period_column' => $timeColumn];

        return $rows->take($this->options->limit);
    }

    public function skip(string $dataset, string $reason): void
    {
        $this->datasets[$dataset] = ['rows' => 0, 'truncated' => false, 'skipped' => $reason];
    }

    public function add(string $entity, int $id, string $code, array $evidence, ?int $owner, ?string $due, string $action, string $severity = 'warning'): void
    {
        $paths = ['mail' => 'crm-mail-threads', 'order' => 'orders', 'b2b_order' => 'b2b-orders', 'supplier' => 'suppliers', 'deal_by_inbox' => 'deal-by-orders'];
        $path = $paths[$entity];
        $edit = in_array($entity, ['b2b_order', 'supplier'], true) ? '/edit' : '';
        $suffix = $entity === 'deal_by_inbox' ? '' : '/'.$id.$edit;
        $this->findings[$entity.':'.$id.':'.$code.':'.hash('sha256', json_encode($evidence))] = ['entity' => $entity, 'id' => $id, 'url' => rtrim(config('app.url'), '/').'/admin/'.$path.$suffix, 'code' => $code, 'severity' => $severity, 'evidence' => $evidence, 'owner_id' => $owner, 'due_at' => $due, 'recommended_action' => $action];
    }

    public function result(): array
    {
        ksort($this->datasets);
        $findings = array_values($this->findings);
        usort($findings, fn ($a, $b) => [$a['entity'], $a['id'], $a['code'], json_encode($a['evidence'])] <=> [$b['entity'], $b['id'], $b['code'], json_encode($b['evidence'])]);
        $counts = array_count_values(array_column($findings, 'code'));
        ksort($counts);

        return ['schema_version' => 1, 'read_only' => true, 'snapshot_mode' => 'current_rows_filtered_by_period_not_historical_reconstruction', 'period' => ['since' => $this->options->since->toIso8601String(), 'until' => $this->options->until->toIso8601String()], 'scopes' => $this->options->scopes, 'limit_per_dataset_and_output' => $this->options->limit, 'coverage' => $this->datasets, 'findings_detected_in_sample' => count($findings), 'findings_returned' => min(count($findings), $this->options->limit), 'findings_truncated' => count($findings) > $this->options->limit, 'counts_in_sample' => $counts, 'findings' => array_slice($findings, 0, $this->options->limit)];
    }
}
