<x-filament::dropdown
    wire:key="mail-actions-{{ $id }}"
    placement="bottom-end"
    x-init="$watch('isOpen', open => { if (open && $wire.openMailMenu !== {{ $id }}) $wire.set('openMailMenu', {{ $id }}) })"
>
    <x-slot name="trigger">{!! $trigger !!}</x-slot>
    <div class="fi-dropdown-list">
        @if ($actions === null)
            <span class="p-3" role="status">Загрузка…</span>
        @else
            @foreach ($actions as $action)
                @if ($action->isVisible())
                    {{ $action }}
                @endif
            @endforeach
        @endif
    </div>
</x-filament::dropdown>
