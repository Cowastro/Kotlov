<?php

namespace App\Filament\Pages;

use App\Http\Controllers\InstallRequestController;
use App\Models\ContactRequest;
use App\Support\LeadChannel;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Requests, install requests and orders over a period, split by where the visitor came from, by form and by city. */
class LeadSourcesReport extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPresentationChartLine;

    protected static ?string $navigationLabel = 'Заявки по источникам';

    protected static ?string $title = 'Заявки по источникам';

    protected static ?string $slug = 'lead-sources';

    protected static ?int $navigationSort = 3;

    protected string $view = 'filament.pages.lead-sources-report';

    /** Day the sources started being recorded; leads before it have none. */
    public const TRACKED_SINCE = '2026-12-15';

    private const INSTALL_SOURCES = [
        InstallRequestController::PRODUCT_CARD_SOURCE => 'Монтаж с карточки товара',
        'heat_pump_installation' => 'Монтаж теплового насоса',
        'heat_pump_catalog' => 'Тепловые насосы (каталог)',
        'fireplace_installation' => 'Монтаж камина',
        'product_engineering_calculation' => 'Инженерный расчёт',
        'pellet_burner_promo' => 'Пеллетные горелки (промо)',
        'pellet_burner_evo_promo' => 'Пеллетные горелки EVO (промо)',
        'pellet_burner_hotta_promo' => 'Пеллетные горелки HOTTA (промо)',
    ];

    public int $period = 30;

    public static function canAccess(): bool
    {
        return auth()->user()?->isManager() === true;
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Аналитика';
    }

    /** @return array<int, string> */
    public function periodOptions(): array
    {
        return [7 => '7 дней', 30 => '30 дней', 90 => '90 дней', 365 => 'год'];
    }

    public function updatedPeriod(): void
    {
        if (! array_key_exists($this->period, $this->periodOptions())) {
            $this->period = 30;
        }
    }

    public function since(): Carbon
    {
        return now()->subDays($this->period)->startOfDay();
    }

    /**
     * @return array{rows: Collection<int, array{label: string, requests: int, installs: int, orders: int, revenue: float, total: int}>, totals: array<string, int|float>}
     */
    public function channels(): array
    {
        $rows = [];
        $add = function (string $kind, iterable $groups) use (&$rows): void {
            foreach ($groups as $group) {
                $label = LeadChannel::of($group->utm_source, $group->utm_medium, $group->referrer_host);
                $rows[$label] ??= ['label' => $label, 'requests' => 0, 'installs' => 0, 'orders' => 0, 'revenue' => 0.0];
                $rows[$label][$kind] += (int) $group->n;
                if ($kind === 'orders') {
                    $rows[$label]['revenue'] += (float) $group->revenue;
                }
            }
        };

        $add('requests', $this->grouped('contact_requests'));
        $add('installs', $this->grouped('install_requests'));
        $add('orders', $this->grouped('orders', true));

        $rows = collect($rows)
            ->map(fn (array $row): array => $row + ['total' => $row['requests'] + $row['installs'] + $row['orders']])
            ->sortBy([fn ($a, $b) => ($a['label'] === LeadChannel::NONE) <=> ($b['label'] === LeadChannel::NONE), ['total', 'desc']])
            ->values();

        $totals = ['requests' => $rows->sum('requests'), 'installs' => $rows->sum('installs'), 'orders' => $rows->sum('orders'), 'revenue' => $rows->sum('revenue')];
        $totals['total'] = $totals['requests'] + $totals['installs'] + $totals['orders'];

        return ['rows' => $rows, 'totals' => $totals];
    }

    /** @return Collection<int, array{source: string, campaign: string, total: int}> */
    public function campaigns(): Collection
    {
        $rows = collect();
        foreach (['contact_requests', 'install_requests', 'orders'] as $table) {
            $rows = $rows->concat($this->live($table)
                ->whereNotNull('utm_campaign')
                ->selectRaw('utm_source, utm_medium, utm_campaign, count(*) as n')
                ->groupBy('utm_source', 'utm_medium', 'utm_campaign')
                ->get());
        }

        return $rows
            ->groupBy(fn ($r) => LeadChannel::of($r->utm_source, $r->utm_medium, null).'|'.$r->utm_campaign)
            ->map(function (Collection $group, string $key): array {
                [$source, $campaign] = explode('|', $key, 2);

                return ['source' => $source, 'campaign' => $campaign, 'total' => (int) $group->sum('n')];
            })
            ->sortByDesc('total')
            ->values();
    }

    /** @return Collection<int, array{label: string, kind: string, total: int}> */
    public function forms(): Collection
    {
        $requests = $this->live('contact_requests')
            ->selectRaw("coalesce(nullif(source, ''), external_source) as form, count(*) as n")
            ->groupBy('form')->get()
            ->map(fn ($r): array => ['label' => ContactRequest::$sources[$r->form] ?? ($r->form ?: 'Не указана'), 'kind' => 'Заявка', 'total' => (int) $r->n]);

        $installs = $this->live('install_requests')
            ->selectRaw('source as form, count(*) as n')
            ->groupBy('source')->get()
            ->map(fn ($r): array => ['label' => self::INSTALL_SOURCES[$r->form] ?? ($r->form ? 'Монтаж: '.$r->form : 'Монтаж: общая форма'), 'kind' => 'Монтаж', 'total' => (int) $r->n]);

        $orders = $this->live('orders')->where('status', '!=', 'cancelled')->count();

        return $requests->concat($installs)
            ->push(['label' => 'Оформление заказа в корзине', 'kind' => 'Заказ', 'total' => $orders])
            ->filter(fn (array $row): bool => $row['total'] > 0)
            ->sortByDesc('total')->values();
    }

    /** @return Collection<int, array{city: string, total: int}> */
    public function cities(): Collection
    {
        $rows = collect()
            ->concat($this->live('contact_requests')->selectRaw('city, count(*) as n')->groupBy('city')->get())
            ->concat($this->live('install_requests')->selectRaw('city, count(*) as n')->groupBy('city')->get())
            ->concat($this->live('orders')->where('status', '!=', 'cancelled')->selectRaw('delivery_city as city, count(*) as n')->groupBy('delivery_city')->get());

        return $rows
            ->groupBy(fn ($r): string => mb_convert_case(trim((string) $r->city), MB_CASE_TITLE) ?: 'Не указан')
            ->map(fn (Collection $group, string $city): array => ['city' => $city, 'total' => (int) $group->sum('n')])
            ->sortByDesc('total')->take(20)->values();
    }

    public function trackedSinceLabel(): string
    {
        return Carbon::parse(self::TRACKED_SINCE)->format('d.m.Y');
    }

    public function periodStartsBeforeTracking(): bool
    {
        return $this->since()->lt(Carbon::parse(self::TRACKED_SINCE));
    }

    private function grouped(string $table, bool $withRevenue = false): Collection
    {
        $query = $this->live($table);
        if ($withRevenue) {
            $query->where('status', '!=', 'cancelled');
        }

        return $query
            ->selectRaw('utm_source, utm_medium, referrer_host, count(*) as n'.($withRevenue ? ', sum(total) as revenue' : ''))
            ->groupBy('utm_source', 'utm_medium', 'referrer_host')
            ->get();
    }

    private function live(string $table): Builder
    {
        return DB::table($table)->where('created_at', '>=', $this->since());
    }
}
