<x-filament-panels::page>
    @php
        $channels = $this->channels();
        $campaigns = $this->campaigns();
        $forms = $this->forms();
        $cities = $this->cities();
        $money = fn (float $value): string => number_format($value, 0, ',', ' ');
    @endphp

    <style>
        .lead-report { display: grid; gap: 18px; }
        .lead-report-bar { display: flex; flex-wrap: wrap; gap: 12px; align-items: center; justify-content: space-between; }
        .lead-report-select { min-height: 38px; border: 1px solid rgba(148, 163, 184, .35); border-radius: 10px; background: transparent; color: inherit; padding: 6px 10px; font-size: 14px; }
        .lead-report-select option { background: rgb(31, 31, 35); color: rgb(248, 250, 252); }
        .lead-report-note { font-size: 13px; line-height: 1.45; color: rgb(148, 163, 184); max-width: 760px; }
        .lead-report-grid { display: grid; gap: 18px; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); }
        .lead-report-card { border: 1px solid rgba(148, 163, 184, .22); border-radius: 12px; overflow: hidden; }
        .lead-report-card h3 { margin: 0; padding: 12px 14px; font-size: 15px; font-weight: 700; border-bottom: 1px solid rgba(148, 163, 184, .18); }
        .lead-report-table { width: 100%; border-collapse: collapse; font-size: 13px; }
        .lead-report-table th { text-align: left; padding: 8px 12px; font-size: 11px; text-transform: uppercase; letter-spacing: .02em; color: rgb(148, 163, 184); border-bottom: 1px solid rgba(148, 163, 184, .18); }
        .lead-report-table td { padding: 8px 12px; border-bottom: 1px solid rgba(148, 163, 184, .12); }
        .lead-report-table .num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
        .lead-report-table tfoot td { font-weight: 700; border-bottom: 0; }
        .lead-report-empty { padding: 14px; font-size: 13px; color: rgb(148, 163, 184); }
    </style>

    <div class="lead-report">
        <div class="lead-report-bar">
            <label>
                <span class="sr-only">Период</span>
                <select class="lead-report-select" wire:model.live="period" aria-label="Период">
                    @foreach ($this->periodOptions() as $days => $label)
                        <option value="{{ $days }}">За {{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <div class="lead-report-note">
                Источник — откуда посетитель пришёл на сайт в первый раз за последние 30 дней: метки рекламы (utm, gclid, yclid) или сайт, с которого перешёл.
                @if ($this->periodStartsBeforeTracking())
                    Источники записываются с {{ $this->trackedSinceLabel() }}, поэтому более ранние заявки попадают в «{{ \App\Support\LeadChannel::NONE }}».
                @endif
            </div>
        </div>

        <section class="lead-report-card">
            <h3>По источникам</h3>
            @if ($channels['rows']->isEmpty())
                <div class="lead-report-empty">За выбранный период заявок нет.</div>
            @else
                <table class="lead-report-table">
                    <thead>
                        <tr><th>Источник</th><th class="num">Заявки</th><th class="num">Монтаж</th><th class="num">Заказы</th><th class="num">Сумма заказов, BYN</th><th class="num">Всего</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($channels['rows'] as $row)
                            <tr>
                                <td>{{ $row['label'] }}</td>
                                <td class="num">{{ $row['requests'] }}</td>
                                <td class="num">{{ $row['installs'] }}</td>
                                <td class="num">{{ $row['orders'] }}</td>
                                <td class="num">{{ $money($row['revenue']) }}</td>
                                <td class="num">{{ $row['total'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr>
                            <td>Итого</td>
                            <td class="num">{{ $channels['totals']['requests'] }}</td>
                            <td class="num">{{ $channels['totals']['installs'] }}</td>
                            <td class="num">{{ $channels['totals']['orders'] }}</td>
                            <td class="num">{{ $money($channels['totals']['revenue']) }}</td>
                            <td class="num">{{ $channels['totals']['total'] }}</td>
                        </tr>
                    </tfoot>
                </table>
            @endif
        </section>

        <div class="lead-report-grid">
            <section class="lead-report-card">
                <h3>По формам на сайте</h3>
                @if ($forms->isEmpty())
                    <div class="lead-report-empty">Нет данных.</div>
                @else
                    <table class="lead-report-table">
                        <thead><tr><th>Форма</th><th>Тип</th><th class="num">Штук</th></tr></thead>
                        <tbody>
                            @foreach ($forms as $row)
                                <tr><td>{{ $row['label'] }}</td><td>{{ $row['kind'] }}</td><td class="num">{{ $row['total'] }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </section>

            <section class="lead-report-card">
                <h3>По городам (топ-20)</h3>
                @if ($cities->isEmpty())
                    <div class="lead-report-empty">Нет данных.</div>
                @else
                    <table class="lead-report-table">
                        <thead><tr><th>Город</th><th class="num">Заявки, монтаж и заказы</th></tr></thead>
                        <tbody>
                            @foreach ($cities as $row)
                                <tr><td>{{ $row['city'] }}</td><td class="num">{{ $row['total'] }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </section>

            <section class="lead-report-card">
                <h3>Рекламные кампании</h3>
                @if ($campaigns->isEmpty())
                    <div class="lead-report-empty">Заявок с меткой кампании (utm_campaign) пока нет.</div>
                @else
                    <table class="lead-report-table">
                        <thead><tr><th>Источник</th><th>Кампания</th><th class="num">Всего</th></tr></thead>
                        <tbody>
                            @foreach ($campaigns as $row)
                                <tr><td>{{ $row['source'] }}</td><td>{{ $row['campaign'] }}</td><td class="num">{{ $row['total'] }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </section>
        </div>
    </div>
</x-filament-panels::page>
