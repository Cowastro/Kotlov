@php
    $task = \App\Models\DotReviewTask::where('thread_id', $getRecord()->id)->orderByDesc('message_id')->first();
    $visible = $task && app(\App\Services\DotReview\DotReview::class)->canAccess($task, auth()->user());
@endphp
@if($visible)
    @php($context = app(\App\Services\DotReview\DotContext::class)->read($task, auth()->user()))
    <div style="display:grid;gap:1rem;min-width:0">
        @if($task->result)
            @include('filament.dot-review.recommendation', ['task' => $task, 'context' => $context])
        @else
            <x-filament::section>
                <x-slot name="heading">Рекомендация ассистента · {{ $task->code() }}</x-slot>
                <p class="text-sm">{{ $task->label() }}. {{ \App\Models\DotReviewTask::SIGNALS[$task->signal_state] }}.</p>
                <p class="text-sm">При выключенном ПК или недоступной CRM задание продолжает ждать. Получение Telegram не помечает его выполненным.</p>
                @if($task->signal_error)<p class="text-sm" role="alert">{{ $task->signal_error }}</p>@endif
            </x-filament::section>
        @endif
        <x-filament::link :href="\App\Filament\Resources\DotReviewTasks\DotReviewTaskResource::getUrl('view', ['record' => $task])">Открыть источники и результат {{ $task->code() }}</x-filament::link>
    </div>
@endif
