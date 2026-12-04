<div @if ($checking) wire:poll.2s.visible="refreshOneCDocuments" @endif>
    <div aria-label="Состояние документов 1С"
        style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,240px),1fr));gap:10px;margin-bottom:10px">
        @foreach ($rows as $row)
            @php
                [$statusColor, $statusIcon, $barColor] = match ($row['status']) {
                    'Проведён', 'Связаны с 1С' => ['success', 'heroicon-o-check-circle', '#22c55e'],
                    'Не проведён', 'Требуется привязка', 'Не создан', 'не создан' => ['warning', 'heroicon-o-exclamation-triangle', '#f59e0b'],
                    'Ошибка создания', 'Помечен на удаление' => ['danger', 'heroicon-o-x-circle', '#ef4444'],
                    'Создаётся в 1С', 'отправляется' => ['info', 'heroicon-o-arrow-path', '#38bdf8'],
                    default => ['gray', null, '#6b7280'],
                };
            @endphp
            <div style="min-width:0;border:1px solid rgba(127,127,127,.25);border-radius:8px;overflow:hidden">
                <div aria-hidden="true" style="height:5px;background:{{ $barColor }}"></div>
                <div style="padding:9px 10px;display:grid;gap:6px;overflow-wrap:anywhere">
                    <strong style="font-size:13px">{{ $row['name'] }}</strong>
                    <x-filament::badge :color="$statusColor" :icon="$statusIcon"
                        style="width:fit-content;font-weight:700">
                        {{ $row['status'] }}
                    </x-filament::badge>
                    <span style="font-size:12px">{{ $row['number'] }}</span>
                    @if (filled($row['stage'] ?? null))
                        <div style="font-size:12px;display:grid;gap:4px">
                            <span>Этап в 1С</span>
                            <x-filament::badge :color="$row['stage_color']" style="width:fit-content;font-weight:700">
                                {{ $row['stage'] }}
                            </x-filament::badge>
                        </div>
                    @endif
                    @if ($row['checked'])
                        <span style="font-size:11px;color:#9ca3af">Проверено {{ $row['checked']->timezone('Europe/Minsk')->format('d.m H:i:s') }}</span>
                    @endif
                </div>
            </div>
        @endforeach
    </div>
    @if ($canCheck)
        <x-filament::button type="button" size="sm" color="gray" icon="heroicon-o-arrow-path"
            wire:click="checkOneCDocuments" wire:loading.attr="disabled" :disabled="$checking">
            {{ $checking ? 'Проверяем проведение в 1С…' : 'Проверить проведение в 1С' }}
        </x-filament::button>
    @endif
</div>
