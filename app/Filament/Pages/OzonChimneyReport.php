<?php

namespace App\Filament\Pages;

use App\Services\Marketplaces\Ozon\ChimneyParcel;
use App\Services\Marketplaces\Ozon\OzonChimneyReport as Report;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** «Теплов и Сухов» chimney parts in stock, counted for Ozon. A report only: nothing is sent to Ozon. */
class OzonChimneyReport extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalculator;

    protected static ?string $navigationLabel = 'Дымоходы для Ozon';

    protected static ?string $title = 'Дымоходы «Теплов и Сухов» для Ozon';

    protected static ?string $slug = 'ozon-chimneys';

    protected static ?int $navigationSort = 6;

    protected string $view = 'filament.pages.ozon-chimney-report';

    private const PER_PAGE = 50;

    private const SORTS = [
        'times' => 'Ближе к цене сайта', 'profit' => 'Больше прибыль с штуки', 'stock' => 'Больше остаток 1С', 'gaps' => 'Меньше пробелов', 'name' => 'По названию',
    ];

    /** Wanted markup over the purchase, percent; empty or wrong input falls back to the house one. */
    #[Url]
    public int|string|null $markup = null;

    #[Url]
    public string $gap = '';

    #[Url]
    public string $category = '';

    #[Url]
    public string $sort = 'times';

    #[Url]
    public string $search = '';

    public int $page = 1;

    /** @var array{rows: Collection<int, array<string, mixed>>, rate: float, built_at: string}|null */
    private ?array $report = null;

    public static function canAccess(): bool
    {
        return auth()->user()?->isManager() === true;
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Аналитика';
    }

    public function mount(): void
    {
        $this->markup ??= (int) config('ozon.chimney_report.markup');
    }

    public function updated(string $property): void
    {
        if ($property !== 'page') {
            $this->page = 1;
        }
    }

    public function markupValue(): float
    {
        return is_numeric($this->markup) && $this->markup >= 0 && $this->markup <= 500
            ? (float) $this->markup : (float) config('ozon.chimney_report.markup');
    }

    /** @return array{rows: Collection<int, array<string, mixed>>, rate: float, built_at: string} */
    public function report(): array
    {
        return $this->report ??= app(Report::class)->build($this->markupValue());
    }

    /** @return array<string, string> */
    public function sortOptions(): array
    {
        return self::SORTS;
    }

    /** @return Collection<int, string> */
    public function categories(): Collection
    {
        return $this->report()['rows']->pluck('category')->filter()->unique()->sort()->values();
    }

    /** @return array<string, int> how many rows have each gap */
    public function gapCounts(): array
    {
        $counts = $this->report()['rows']->pluck('gaps')->flatten()->countBy();

        return collect(Report::gapLabels())->map(fn (string $label, string $gap): int => (int) $counts->get($gap, 0))->filter()->all();
    }

    /** @return array<string, int|float> */
    public function totals(): array
    {
        $rows = $this->report()['rows'];

        return [
            'rows' => $rows->count(),
            'ready' => $rows->where('ready', true)->count(),
            'counted' => $rows->whereNotNull('ozon_price')->count(),
            'loss_at_site_price' => $rows->filter(fn (array $row): bool => $row['profit_at_site_price'] !== null && $row['profit_at_site_price'] < 0)->count(),
            'times' => (float) $rows->whereNotNull('times_site')->median('times_site'),
        ];
    }

    /** @return Collection<int, array<string, mixed>> */
    public function rows(): Collection
    {
        $search = mb_strtolower(trim($this->search));
        $rows = $this->report()['rows']
            ->when($this->gap === 'ready', fn (Collection $rows) => $rows->where('ready', true))
            ->when(array_key_exists($this->gap, Report::gapLabels()), fn (Collection $rows) => $rows->filter(fn (array $row): bool => in_array($this->gap, $row['gaps'], true)))
            ->when($this->category !== '', fn (Collection $rows) => $rows->where('category', $this->category))
            ->when($search !== '', fn (Collection $rows) => $rows->filter(fn (array $row): bool => str_contains(mb_strtolower($row['name'].' '.$row['sku']), $search)));

        return (match ($this->sort) {
            'profit' => $rows->sortByDesc(fn (array $row): float => $row['profit'] ?? -INF),
            'stock' => $rows->sortByDesc('onec_stock'),
            'gaps' => $rows->sortBy(fn (array $row): int => count($row['gaps'])),
            'name' => $rows->sortBy('name', SORT_NATURAL),
            default => $rows->sortBy(fn (array $row): float => $row['times_site'] ?? INF),
        })->values();
    }

    /** @return Collection<int, array<string, mixed>> */
    public function pageRows(): Collection
    {
        $this->page = max(1, min($this->page, $this->pages()));

        return $this->rows()->forPage($this->page, self::PER_PAGE);
    }

    public function pages(): int
    {
        return max(1, (int) ceil($this->rows()->count() / self::PER_PAGE));
    }

    public function volumeNote(?string $source): string
    {
        return match ($source) {
            ChimneyParcel::PACKED => 'по упаковке',
            ChimneyParcel::SPECS => 'по размерам товара',
            ChimneyParcel::ESTIMATE => 'оценка по названию',
            default => 'неизвестен',
        };
    }

    public function refreshReport(): void
    {
        app(Report::class)->forget();
        $this->report = null;
    }

    /** The rows as filtered and sorted on the page. */
    public function download(): StreamedResponse
    {
        abort_unless(static::canAccess(), 403);
        $labels = Report::gapLabels();
        $data = $this->rows()->map(fn (array $row): array => [
            $row['id'], $row['sku'], $row['name'], $row['category'], $row['type'], $row['cost'], $row['cost_label'], $row['site_price'],
            $row['ozon_rub'], $row['ozon_price'], $row['times_site'], $row['fees'], $row['profit'], $row['break_even'], $row['profit_at_site_price'],
            $row['onec_stock'], $row['stock'], $row['weight'], $row['litres'], $this->volumeNote($row['litres_source']), $row['photos'],
            $row['ready'] ? 'да' : 'нет', implode('; ', array_map(fn (string $gap): string => $labels[$gap], $row['gaps'])),
        ]);
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle('Дымоходы для Ozon');
        $sheet->fromArray(['ID', 'Артикул', 'Товар', 'Раздел', 'Тип Ozon', 'Закупка, BYN', 'Откуда закупка', 'Цена сайта, BYN', 'Цена Ozon, RUB', 'Цена Ozon, BYN',
            'Во сколько раз дороже сайта', 'Удержит Ozon, BYN', 'Прибыль, BYN', 'Цена без прибыли, BYN', 'Прибыль по цене сайта, BYN', 'Свободно в 1С', 'Остаток на сайте',
            'Вес, кг', 'Объём, л', 'Объём посчитан', 'Фото', 'Готов к выгрузке', 'Чего не хватает']);
        $sheet->fromArray($data->all(), null, 'A2', true);
        foreach ($data as $index => $row) {
            // Texts stay texts, whatever they start with.
            foreach (['B' => 1, 'C' => 2, 'D' => 3] as $column => $key) {
                $sheet->setCellValueExplicit($column.($index + 2), (string) $row[$key], DataType::TYPE_STRING);
            }
        }
        $sheet->freezePane('D2')->setAutoFilter($sheet->calculateWorksheetDimension());
        $sheet->getStyle('A1:W1')->getFont()->setBold(true);
        foreach (['B' => 16, 'C' => 70, 'D' => 24, 'E' => 20, 'G' => 36, 'W' => 70] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }

        return response()->streamDownload(function () use ($book): void {
            (new Xlsx($book))->save('php://output');
            $book->disconnectWorksheets();
        }, 'ozon-dymohody-'.now()->format('Y-m-d').'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }
}
