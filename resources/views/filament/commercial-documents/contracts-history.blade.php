<div style="display:grid;gap:.75rem">
    @foreach($contracts as $contract)
        <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:.75rem;padding:.8rem 1rem;border:1px solid rgba(148,163,184,.25);border-radius:.75rem">
            <div>
                <div style="font-weight:700">@if($contract->crm_counterparty_id)Рамочный договор · @endif{{ $contract->number }}</div>
                <div style="font-size:.8rem;color:#94a3b8">
                    {{ $contract->contract_date?->format('d.m.Y') }} · {{ $contract->template_mode === 'client' ? 'форма клиента' : ($contract->template_mode === 'framework' ? 'договор клиента' : 'наша форма') }} · {{ \App\Models\CommercialContract::STATUSES[$contract->status] ?? $contract->status }}
                    @if($contract->creator) · {{ $contract->creator->name }} @endif
                    @if($contract->generated_at) · создан {{ $contract->generated_at->format('d.m.Y H:i') }} @endif
                </div>
                @if($contract->template_mode === 'client' && count((array) data_get($contract->terms_snapshot, 'replacement_report.unresolved_tokens', [])))
                    <div style="margin-top:.25rem;font-size:.78rem;color:#f59e0b">Проверьте незаполненные метки: {{ implode(', ', (array) data_get($contract->terms_snapshot, 'replacement_report.unresolved_tokens', [])) }}</div>
                @endif
            </div>
            <div style="display:flex;flex-wrap:wrap;gap:.5rem">
                @if($contract->generated_pdf_path)
                    <x-filament::button tag="a" :href="route('admin.commercial-contracts.pdf', $contract)"
                        target="_blank" rel="noopener" icon="heroicon-o-eye" color="primary">
                        Открыть PDF
                    </x-filament::button>
                @endif
                @if($contract->generated_docx_path)
                    <x-filament::button tag="a" :href="route('admin.commercial-contracts.docx', $contract)"
                        icon="heroicon-o-arrow-down-tray" color="info">
                        Скачать DOCX
                    </x-filament::button>
                @endif
                @if($contract->source_template_path)
                    <x-filament::button tag="a" :href="route('admin.commercial-contracts.source', $contract)"
                        icon="heroicon-o-document-text" color="gray" outlined>
                        Исходник клиента
                    </x-filament::button>
                @endif
            </div>
        </div>
        @if(isset($specifications[$contract->id]))
            @php($spec = $specifications[$contract->id])
            <div style="display:flex;flex-wrap:wrap;align-items:center;gap:.75rem;padding:0 1rem .75rem">
                <strong style="margin-right:auto">Спецификация №{{ $spec->number }} от {{ $spec->issued_at->format('d.m.Y') }} · {{ $spec->snapshot['total'] }} BYN</strong>
                <x-filament::button tag="a" :href="route('admin.invoice-specifications.file', [$spec,'pdf'])" target="_blank" rel="noopener">Открыть PDF</x-filament::button>
                <x-filament::button tag="a" :href="route('admin.invoice-specifications.file', [$spec,'docx'])" color="info">Скачать Word</x-filament::button>
            </div>
        @endif
    @endforeach
</div>
