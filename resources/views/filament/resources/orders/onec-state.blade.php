<div @if ($checking) wire:poll.2s.visible="refreshOneCDocuments" @endif>
    <table style="width:100%;table-layout:fixed;font-size:13px;text-align:left;overflow-wrap:anywhere">
        <thead>
            <tr style="color:#9ca3af">
                <th scope="col" style="padding:6px 8px;width:40%">Документ</th>
                <th scope="col" style="padding:6px 8px;width:25%">Номер</th>
                <th scope="col" style="padding:6px 8px">Состояние</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $row)
                <tr style="border-top:1px solid rgba(127,127,127,.2)">
                    <th scope="row" style="padding:8px;font-weight:500">{{ $row['name'] }}</th>
                    <td style="padding:8px">{{ $row['number'] }}</td>
                    <td style="padding:8px">
                        @php
                            [$statusColor, $statusIcon] = match ($row['status']) {
                                'Проведён', 'Связаны с 1С' => ['success', 'heroicon-o-check-circle'],
                                'Не проведён', 'Требуется привязка' => ['warning', 'heroicon-o-exclamation-triangle'],
                                'Ошибка создания', 'Помечен на удаление' => ['danger', 'heroicon-o-x-circle'],
                                'Создаётся в 1С', 'отправляется' => ['info', 'heroicon-o-arrow-path'],
                                default => ['gray', null],
                            };
                        @endphp
                        <x-filament::badge :color="$statusColor" :icon="$statusIcon"
                            style="width:fit-content;font-weight:700">
                            {{ $row['status'] }}
                        </x-filament::badge>
                        @if ($row['checked'])
                            <span style="display:block;font-size:11px;color:#9ca3af">Проверено {{ $row['checked']->timezone('Europe/Minsk')->format('d.m H:i:s') }}</span>
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
    @if ($canCheck)
        <x-filament::button type="button" size="sm" color="gray" icon="heroicon-o-arrow-path"
            wire:click="checkOneCDocuments" wire:loading.attr="disabled" :disabled="$checking">
            {{ $checking ? 'Проверяем проведение в 1С…' : 'Проверить проведение в 1С' }}
        </x-filament::button>
    @endif
</div>
