<?php

namespace App\Services\OfficeAudit;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

final readonly class OfficeAuditOptions
{
    public function __construct(
        public array $scopes,
        public CarbonImmutable $since,
        public CarbonImmutable $until,
        public int $limit,
        public array $mailboxes = [],
        public ?string $orderKind = null,
        public ?int $orderId = null,
        public ?int $supplierId = null,
    ) {}

    public static function from(array $options): self
    {
        $scope = $options['scope'] ?? 'all';
        if (! in_array($scope, ['mail', 'orders', 'suppliers', 'all'], true)) {
            throw new InvalidArgumentException('scope: mail, orders, suppliers или all.');
        }
        $limit = filter_var($options['limit'] ?? 100, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 500]]);
        if ($limit === false) {
            throw new InvalidArgumentException('limit должен быть от 1 до 500.');
        }
        $until = self::date($options['until'] ?? null) ?? CarbonImmutable::now('UTC')->startOfSecond();
        $since = self::date($options['since'] ?? null) ?? $until->subDays(7);
        if ($until->gt(CarbonImmutable::now('UTC')->addMinute()) || $since->gt($until) || $since->lt($until->subDays(90))) {
            throw new InvalidArgumentException('Период должен быть в прошлом, от 0 до 90 дней; по умолчанию 7 дней.');
        }
        $mailboxes = [];
        foreach ((array) ($options['mailbox'] ?? []) as $id) {
            $mailboxes[] = self::id($id);
        }
        $mailboxes = array_values(array_unique($mailboxes));
        sort($mailboxes);
        if (count($mailboxes) > 10) {
            throw new InvalidArgumentException('За один запуск можно выбрать не больше 10 ящиков.');
        }
        $kind = $orderId = null;
        if (filled($options['order'] ?? null)) {
            if (! preg_match('/^(?:(retail|b2b):)?([1-9][0-9]{0,9})$/D', $options['order'], $m)) {
                throw new InvalidArgumentException('order: числовой ID, retail:ID или b2b:ID.');
            }
            $kind = $m[1] ?: 'retail';
            $orderId = self::id($m[2]);
        }
        $supplier = filled($options['supplier'] ?? null) ? self::id($options['supplier']) : null;
        $selected = array_keys(array_filter(['mail' => $mailboxes !== [], 'orders' => $orderId !== null, 'suppliers' => $supplier !== null]));
        if ($scope !== 'all' && array_diff($selected, [$scope])) {
            throw new InvalidArgumentException('Фильтр не соответствует выбранному scope.');
        }
        $scopes = $scope === 'all' ? ($selected ?: ['mail', 'orders', 'suppliers']) : [$scope];

        return new self($scopes, $since, $until, $limit, $mailboxes, $kind, $orderId, $supplier);
    }

    private static function id(mixed $value): int
    {
        if (! preg_match('/^[1-9][0-9]{0,9}$/D', (string) $value)) {
            throw new InvalidArgumentException('Фильтры принимают только положительные числовые ID.');
        }

        return (int) $value;
    }

    private static function date(?string $value): ?CarbonImmutable
    {
        if (blank($value)) {
            return null;
        }
        $format = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) ? '!Y-m-d' : '!Y-m-d\TH:i:sP';
        $date = \DateTimeImmutable::createFromFormat($format, $value, new \DateTimeZone('UTC'));
        $errors = \DateTimeImmutable::getLastErrors();
        if (! $date || ($errors && ($errors['warning_count'] || $errors['error_count']))) {
            throw new InvalidArgumentException('Дата: YYYY-MM-DD либо ISO 8601 с секундами и часовым поясом.');
        }

        return CarbonImmutable::instance($date)->utc();
    }
}
