<div class="space-y-3" x-data="{ copied: false }">
    <label class="text-sm font-medium" for="customer-return-link">Ссылка на форму возврата</label>
    <x-filament::input.wrapper>
        <x-filament::input id="customer-return-link" type="text" x-ref="link" readonly value="{{ $url }}" />
    </x-filament::input.wrapper>
    <x-filament::button type="button" x-on:click="$refs.link.select(); navigator.clipboard.writeText($refs.link.value).then(() => copied = true)">
        Скопировать
    </x-filament::button>
    <span x-show="copied" role="status" class="text-sm">Ссылка скопирована</span>
</div>
