@php($telegram = $this->telegramLinkState())
<div @if($telegram['pending']) wire:poll.5s="$refresh" @endif class="space-y-3">
    @if($telegram['connected'])
        <p>Подключён: {{ $telegram['username'] ? '@'.$telegram['username'] : 'личный аккаунт Telegram' }}.</p>
        <p class="text-sm text-gray-500">Колокольчик и сообщения в группу заказов сохраняются.</p>
        <x-filament::button type="button" color="gray" wire:click="disconnectTelegram" wire:confirm="Отключить личные уведомления Telegram?" wire:loading.attr="disabled">Отключить личный Telegram</x-filament::button>
    @endif
    @if(!$telegram['configured'])
        <p>Подключение Telegram временно недоступно. Обратитесь к администратору.</p>
    @elseif($telegram['candidate'])
        <p>Найден аккаунт: <strong>{{ $telegram['candidate_username'] ? '@'.$telegram['candidate_username'] : 'Telegram без имени пользователя' }}</strong>. Подтвердите, что это ваш личный аккаунт.</p>
        <x-filament::button type="button" wire:click="confirmTelegramLink" wire:loading.attr="disabled">Подтвердить привязку</x-filament::button>
    @else
        <p class="text-sm">Создайте одноразовую ссылку, откройте бота и нажмите «Начать». Затем вернитесь сюда и подтвердите свой Telegram. Ссылка действует 10 минут.</p>
        @if($telegram['pending'] && $this->telegramStartUrl)
            <x-filament::button tag="a" :href="$this->telegramStartUrl" target="_blank" rel="noopener noreferrer">Открыть Telegram</x-filament::button>
            <p class="text-sm text-gray-500">Ожидаем подтверждение от Telegram…</p>
        @endif
        <x-filament::button type="button" color="gray" wire:click="startTelegramLink" wire:loading.attr="disabled">{{ $telegram['pending'] ? 'Создать новую ссылку' : ($telegram['connected'] ? 'Привязать другой Telegram' : 'Подключить личный Telegram') }}</x-filament::button>
    @endif
    @error('telegram') <p class="text-danger-600">{{ $message }}</p> @enderror
</div>
