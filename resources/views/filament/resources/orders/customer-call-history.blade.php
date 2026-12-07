@php
    $answered = $calls->where('status', 'answered')->count();
    $totalConversationSeconds = (int) $calls->sum('conversation_duration');
@endphp

<div style="display:grid;gap:12px">
    @if ($calls->isNotEmpty())
        <div style="display:flex;flex-wrap:wrap;gap:8px;font-size:12px;color:#6b7280">
            <span>{{ $calls->count() }} {{ trans_choice('звонок|звонка|звонков', $calls->count()) }}</span>
            <span>· отвечено {{ $answered }}</span>
            @if ($totalConversationSeconds > 0)
                <span>· разговоров {{ gmdate($totalConversationSeconds >= 3600 ? 'H:i:s' : 'i:s', $totalConversationSeconds) }}</span>
            @endif
        </div>
    @endif

    @forelse ($calls as $call)
        @php
            $statusColor = match ($call->status) {
                'answered' => '#16a34a',
                'missed', 'busy', 'denied', 'failed' => '#dc2626',
                'ringing' => '#2563eb',
                default => '#6b7280',
            };
            $direction = match ($call->direction) {
                'outbound' => 'Исходящий',
                'internal' => 'Внутренний',
                default => 'Входящий',
            };
            $duration = $call->conversation_duration ?? $call->duration;
        @endphp

        <div style="border:1px solid rgba(156,163,175,.28);border-radius:12px;padding:12px 14px;display:grid;gap:9px">
            <div style="display:flex;flex-wrap:wrap;align-items:flex-start;justify-content:space-between;gap:8px">
                <div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;font-size:13px">
                    <a href="{{ \App\Filament\Resources\TelephonyCalls\TelephonyCallResource::getUrl('view', ['record' => $call]) }}" style="font-weight:700;text-decoration:none">
                        {{ $direction }} звонок
                    </a>
                    <span style="border:1px solid {{ $statusColor }}55;border-radius:999px;padding:2px 8px;color:{{ $statusColor }};font-size:11px;font-weight:700">
                        {{ \App\Models\TelephonyCall::STATUSES[$call->status] ?? $call->status }}
                    </span>
                    @if ($duration !== null)
                        <span style="color:#6b7280">{{ gmdate($duration >= 3600 ? 'H:i:s' : 'i:s', (int) $duration) }}</span>
                    @endif
                </div>
                <span style="color:#6b7280;font-size:12px">
                    {{ $call->started_at?->timezone('Europe/Minsk')->format('d.m.Y H:i') ?? 'Время не указано' }}
                </span>
            </div>

            <div style="display:flex;flex-wrap:wrap;gap:6px 16px;font-size:12px;color:#6b7280">
                @if ($call->assignedUser)
                    <span>Сотрудник: {{ $call->assignedUser->name }}</span>
                @endif
                @if ($call->order)
                    <span>Связан с заказом {{ $call->order->number }}</span>
                @endif
                @if ($call->handledByUser)
                    <span>Разобрал: {{ $call->handledByUser->name }}</span>
                @endif
            </div>

            @if (filled($call->manager_note))
                <div style="font-size:13px;line-height:1.45">{{ $call->manager_note }}</div>
            @endif

            @if (filled($call->record_name))
                <audio controls preload="none" style="width:min(100%,680px);height:34px" src="{{ route('telephony.a1.recording', $call) }}"></audio>
            @endif
        </div>
    @empty
        <div style="font-size:13px;color:#6b7280">По номеру этого клиента звонков в ВАТС пока не найдено.</div>
    @endforelse
</div>
