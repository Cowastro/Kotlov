<x-filament::section>
    <x-slot name="heading">Рекомендация ассистента · {{ $task->code() }}</x-slot>
    <div class="text-sm" style="display:grid;gap:1rem;min-width:0;overflow-wrap:anywhere;max-width:80rem">
        @if($context['stale'] || $task->result_context_hash !== $context['version'])
            <p role="alert">Источники обновились после этого разбора. Сохранённая рекомендация — история, её нужно сверить с новым письмом.</p>
        @endif
        @foreach(['request' => 'Что хочет клиент', 'already_done' => 'Что уже сделали', 'confirmed' => 'Что подтвердили и чем', 'recommendation' => 'Что рекомендую', 'next_message' => 'Что написать дальше'] as $key => $label)
            <div><p style="font-weight:600;margin-bottom:.35rem">{{ $label }}</p><p style="white-space:pre-line">{{ $task->result[$key] ?? '' }}</p></div>
        @endforeach
        <p class="font-semibold">Источники</p>
        @foreach($task->result['references'] ?? [] as $key)
            @if(isset($context['references'][$key]))
                <p><x-filament::link :href="$context['references'][$key]['url']">{{ $context['references'][$key]['label'] }}</x-filament::link></p>
            @else
                <p>Источник больше недоступен в этом контексте — проверьте историю задания.</p>
            @endif
        @endforeach
        <p>Сохранено в CRM {{ $task->ready_at?->copy()->timezone('Europe/Minsk')->format('d.m.Y H:i') }} (Минск), сотрудник №{{ $task->prepared_by }}. Сохранение не означает внешнюю отправку или подтверждение наличия.</p>
    </div>
</x-filament::section>
