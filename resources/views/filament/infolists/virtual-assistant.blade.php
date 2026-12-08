@php
    $case = \App\Models\OfficeAssistantCase::where('mail_thread_id', $getRecord()->id)->first();
    $states = ['new'=>'В работе','in_progress'=>'Разбор заявки','supplier_review'=>'Запрос поставщику — на проверке','waiting_supplier'=>'Ждём поставщика','manager_decision'=>'Нужно решение менеджера','customer_review'=>'Счёт и письмо клиенту — на проверке','waiting_customer'=>'Ждём клиента','error'=>'Ошибка обработки — нужна проверка'];
@endphp
@if($case)
<div class="space-y-3 rounded-xl border border-gray-200 p-4 dark:border-gray-700">
    <strong>Виртуальный ассистент · {{ $states[$case->state] ?? 'Требуется проверка' }}</strong>
    @if((int)$getRecord()->assigned_user_id !== (int)$case->assistant_id)
        <p>Заявку ведёт сотрудник. Подготовка ассистентом остановлена.</p>
    @endif
    @if($case->last_error)
        <p>{{ $case->reviewReason() }}</p>
    @endif
    @foreach(($case->payload['review_questions'] ?? []) as $question)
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
    <p>Письма и счёт сначала проходят проверку. Предложение счёта не выпущено и не резервирует номер документа.</p>
    @foreach($case->drafts()->where('version',$case->version)->whereIn('state',['review','mail_draft','sent'])->get() as $draft)
        @include('filament.infolists.virtual-assistant-draft', ['draft'=>$draft])
        @if($draft->mail_thread_id)
            <a class="font-medium underline" href="{{ url('/admin/crm-mail-threads/'.$draft->mail_thread_id) }}">Открыть почтовый черновик №{{ $draft->id }}</a>
        @endif
    @endforeach
</div>
@endif
