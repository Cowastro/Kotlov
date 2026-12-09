<div class="space-y-2 rounded-xl bg-gray-50 p-4 text-sm ring-1 ring-gray-200 dark:bg-gray-950/30 dark:ring-gray-700">
    <p class="font-semibold">{{ $document->sent_mail_message_id ? 'Отправленное письмо связано с КП' : 'Проверка уже отправленного КП' }}</p>
    @forelse($messages as $message)
        <p>
            <a class="font-medium text-primary-600 dark:text-primary-400" href="{{ route('filament.admin.resources.crm-mail-threads.view', ['record' => $message->thread_id]) }}">Письмо №{{ $message->id }}</a>
            · {{ $message->sent_at->timezone('Europe/Minsk')->format('d.m.Y H:i') }}
            · {{ $message->sentBy?->name ?: $message->from_name ?: $message->from_email }}
            · PDF этого КП приложен
        </p>
    @empty
        <p class="text-gray-500">Исходящее письмо с PDF этого КП в доступной CRM-почте не найдено. Отправка из другой программы появится здесь только после загрузки в CRM.</p>
    @endforelse
    @if(!$document->sent_mail_message_id && $messages->isNotEmpty())
        <p>Проверьте письмо и нажмите «Уже отправлено — связать письмо». Повторная отправка не нужна.</p>
    @endif
</div>
