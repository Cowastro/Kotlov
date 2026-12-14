<x-filament-panels::page>
    @php($settings = \App\Models\DotReviewConnection::settings())
    <x-filament::section>
        <x-slot name="heading">Текущий Dot · «Задания из Telegram Kotlov.by»</x-slot>
        <div class="text-sm" style="display:grid;gap:.75rem">
            <x-filament::badge :color="$settings->enabled ? 'success' : 'gray'">{{ $settings->enabled ? 'Передача включена' : 'Передача выключена' }}</x-filament::badge>
            <p>Бот: {{ $settings->telegram_username ? '@'.$settings->telegram_username : 'Не подтверждён' }} · группа: {{ $settings->telegram_chat_title ?: 'Не подтверждена' }}</p>
            <p>Windows-мониторинг существующего Dot читает готовый inbox.json на PC_Plonsk раз в 15 минут. Здесь нет нового получателя обновлений Telegram или отдельной модели.</p>
            <p>Начало новых событий: {{ $settings->enabled_at?->copy()->timezone('Europe/Minsk')->format('d.m.Y H:i:s') ?? 'Не задано' }} (Минск), после письма №{{ $settings->after_message_id }}.</p>
            <p>Последняя подтверждённая доставка Telegram: {{ $settings->last_signal_at?->copy()->timezone('Europe/Minsk')->format('d.m.Y H:i:s') ?? 'Нет' }}.</p>
            <p>Последнее открытие задания в CRM: {{ $settings->last_opened_at?->copy()->timezone('Europe/Minsk')->format('d.m.Y H:i:s') ?? 'Нет' }}. Открытие сотрудником не доказывает получение именно Dot.</p>
            <p>Последний сохранённый результат: {{ $settings->last_result_at?->copy()->timezone('Europe/Minsk')->format('d.m.Y H:i:s') ?? 'Нет' }}.</p>
            @if($settings->last_error)<p role="alert">Последняя ошибка: {{ $settings->last_error }}. Задания остаются в CRM.</p>@endif
            <p>Счета, договоры, резервы, цены, владельцы и внешняя отправка не меняются. Общая пауза старого автопилота независима.</p>
            <x-filament::link :href="\App\Filament\Resources\DotReviewTasks\DotReviewTaskResource::getUrl('index')">Открыть задания и результаты</x-filament::link>
        </div>
    </x-filament::section>
</x-filament-panels::page>
