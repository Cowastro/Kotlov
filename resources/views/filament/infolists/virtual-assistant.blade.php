@php
    $case = \App\Models\OfficeAssistantCase::where('mail_thread_id', $getRecord()->id)->first();
    $conversationBlock = app(\App\Services\OfficeAssistant\AssistantConversationGuard::class)->inspect($getRecord());
    $intakeReview = $case?->payload['intake_review'] ?? \App\Models\CrmMailAssessment::where('thread_id', $getRecord()->id)->latest('message_id')->first()?->payload['intake_review'] ?? null;
    $manualPending = $case?->state === 'new' && \Illuminate\Support\Facades\DB::table('office_assistant_events')->where('case_id', $case->id)->where('type', 'manual_assigned')->exists();
    $states = ['new'=>'В работе','in_progress'=>'Разбор заявки','supplier_review'=>'Запрос поставщику — на проверке','waiting_supplier'=>'Ждём поставщика','manager_decision'=>'Нужно решение менеджера','customer_review'=>'Счёт и письмо клиенту — на проверке','waiting_customer'=>'Ждём клиента','error'=>'Ошибка обработки — нужна проверка'];
@endphp
@if($case || $conversationBlock || $intakeReview)
<x-filament::section compact class="crm-assistant-panel">
    <x-slot name="heading">Виртуальный ассистент</x-slot>
    <x-slot name="description">{{ $conversationBlock ? 'Пропуск: переписку уже ведёт менеджер' : ($manualPending ? 'Назначено — разбор не запускался' : ($intakeReview && $intakeReview['recommended'] ? 'Ответ подготовлен — на проверке' : ($states[$case?->state] ?? 'Требуется проверка'))) }}</x-slot>
    <div class="crm-assistant-panel__content">
    @if($case && (int)$getRecord()->assigned_user_id !== (int)$case->assistant_id)
        <p>Заявку ведёт сотрудник. Подготовка ассистентом остановлена.</p>
    @endif
    @if($conversationBlock)
        <p>{{ $conversationBlock['reason'] }}. Подготовка ассистентом заблокирована. Назначение и журнал не изменены.</p>
        <p>Входящее №{{ $conversationBlock['incoming_message_id'] }}, ответ №{{ $conversationBlock['reply_message_id'] }} · {{ $conversationBlock['reply_at'] }}.</p>
    @elseif($case?->last_error)
        <p>{{ $case->reviewReason() }}</p>
    @endif
    @if($intakeReview && ! $conversationBlock)
        @include('filament.infolists.assistant-intake-review', ['review' => $intakeReview])
    @endif
    @if($case && ! $conversationBlock)
    @foreach(($intakeReview ? [] : ($case->payload['review_questions'] ?? [])) as $question)
        <p>{{ $question }}</p>
    @endforeach
    @foreach(($case->payload['documents'] ?? []) as $document)
        @if($document['role'] === 'buyer_details')
            <p>{{ $document['name'] }} — реквизиты покупателя. Остаются в CRM, поставщику не передаются.</p>
        @endif
    @endforeach
    @foreach(($case->payload['supplier_replies'] ?? []) as $reply)
        @foreach(($reply['decisions'] ?? []) as $decision)
            <p>{{ $decision['sku'] }}: требуется решение по товару, количеству, цене, сроку или марже.</p>
        @endforeach
    @endforeach
    <p>Черновики требуют проверки. Отправка и выпуск счёта — отдельно.</p>
    @foreach($case->drafts()->where('version',$case->version)->whereIn('state',['review','mail_draft','sent'])->get() as $draft)
        <details class="crm-assistant-draft" wire:key="assistant-draft-preview-{{ $draft->id }}-{{ $draft->version }}">
            <summary>
                <span>{{ match ($draft->kind) { 'invoice' => 'Черновик счёта', 'supplier_request' => 'Запрос поставщику', default => 'Письмо клиенту' } }} №{{ $draft->id }}</span>
                <span>{{ $draft->state === 'sent' ? 'Отправлено' : ($draft->state === 'mail_draft' ? 'Почтовый черновик' : 'На проверке') }} · Показать текст</span>
            </summary>
            <div class="crm-assistant-draft__content">
                @include('filament.infolists.virtual-assistant-draft', ['draft'=>$draft])
            </div>
        </details>
        @if($draft->mail_thread_id)
            <a class="font-medium underline" href="{{ url('/admin/crm-mail-threads/'.$draft->mail_thread_id) }}">Открыть почтовый черновик №{{ $draft->id }}</a>
        @endif
    @endforeach
    @endif
    </div>
</x-filament::section>
@endif
