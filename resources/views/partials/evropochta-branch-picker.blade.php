@php($evropochtaMapKey = app(\App\Services\Maps\YandexMapsKey::class)->enabled() ? app(\App\Services\Maps\YandexMapsKey::class)->get() : '')
<div data-evropochta-picker
    data-branches="{{ json_encode(array_map(fn (array $branch) => $branch['label'], $branches), JSON_UNESCAPED_UNICODE) }}"
    @if ($evropochtaMapKey !== '') data-map-key="{{ $evropochtaMapKey }}" data-map-points="{{ route('evropochta.branch-map') }}" @endif>
    <div class="evropochta-picker__head">
        <label class="tf-lable fw-medium" for="evropochta-search">{{ $searchLabel ?? 'Отделение получения' }}</label>
        @if ($evropochtaMapKey !== '')
            <button type="button" class="evropochta-map-open" data-evropochta-map-open @disabled($pickerDisabled ?? false)>
                <x-heroicon-o-map aria-hidden="true"/> Выбрать на карте
            </button>
        @endif
    </div>
    <input type="search" id="evropochta-search" placeholder="Город, улица или номер отделения"
        autocomplete="off" aria-controls="evropochta-results" aria-describedby="evropochta-search-status" @disabled($pickerDisabled ?? false)>
    <input type="hidden" id="evropochta-branch" name="evropochta_branch" value="{{ is_scalar($branchId) ? $branchId : '' }}" @disabled($pickerDisabled ?? false)>
    <p id="evropochta-search-status" class="text-caption-01 cl-text-2" role="status"></p>
    <div id="evropochta-results" hidden></div>
</div>

@once
    @push('styles')
        <style>
            #evropochta-results:not([hidden]) { max-height: 16rem; overflow-y: auto; border: 1px solid #e7e2dc; border-radius: 8px; }
            #evropochta-results button { display: block; width: 100%; padding: 10px 12px; text-align: left; }
            #evropochta-results button + button { border-top: 1px solid #e7e2dc; }
            #evropochta-results button:hover, #evropochta-results button:focus-visible { background: #f5f3f2; }
            .evropochta-picker__head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 6px 12px; margin-bottom: 6px; }
            .evropochta-picker__head label { margin: 0 !important; }
            .evropochta-map-open { display: inline-flex; align-items: center; gap: 6px; min-height: 36px; padding: 6px 14px; border: 1px solid #101010; border-radius: 60px; background: #fff; color: #101010; font-size: 14px; font-weight: 650; transition: background-color .25s ease, color .25s ease, transform .25s ease; }
            .evropochta-map-open:hover:not(:disabled) { background: #101010; color: #fff; transform: translateY(-1px); }
            .evropochta-map-open:disabled { opacity: .5; cursor: not-allowed; }
            .evropochta-map-open svg { width: 17px; height: 17px; }
            .evropochta-map-dialog { position: fixed; inset: 0; margin: auto; width: min(1100px, calc(100vw - 24px)); max-width: none; height: fit-content; max-height: calc(100vh - 24px); overflow: hidden; padding: 0; border: 0; border-radius: 16px; box-shadow: 0 24px 70px rgba(16, 16, 16, .3); }
            .evropochta-map-dialog::backdrop { background: rgba(16, 16, 16, .55); }
            .evropochta-map-dialog__bar { display: flex; align-items: center; gap: 10px; padding: 12px 14px; border-bottom: 1px solid #ebebeb; }
            .evropochta-map-dialog__bar strong { flex: 1; font-size: 17px; }
            .evropochta-map-dialog__bar input { flex: 2; min-width: 0; min-height: 40px; padding: 6px 12px; border: 1px solid #ebebeb; border-radius: 10px; font-size: 15px; }
            .evropochta-map-dialog__close { display: grid; place-items: center; width: 40px; height: 40px; border: 0; border-radius: 50%; background: #f7f7f7; color: #101010; }
            .evropochta-map-dialog__close:hover { background: #101010; color: #fff; }
            .evropochta-map-dialog__map { height: min(70vh, 640px); background: #f7f7f7; }
            .evropochta-map-dialog__status { margin: 0; padding: 10px 14px; color: #696E73; font-size: 13px; }
            .evropochta-balloon { max-width: 270px; font-size: 14px; line-height: 1.45; color: #101010; }
            .evropochta-balloon b { display: block; margin-bottom: 4px; font-size: 15px; }
            .evropochta-balloon p { margin: 0 0 4px; color: #696E73; }
            .evropochta-balloon .is-today { color: #101010; font-weight: 650; }
            .evropochta-balloon ul { margin: 4px 0 8px; padding: 0; list-style: none; font-size: 12px; color: #696E73; }
            .evropochta-balloon li.is-today { color: #101010; font-weight: 650; }
            .evropochta-balloon button { display: inline-flex; align-items: center; justify-content: center; width: 100%; min-height: 40px; margin-top: 6px; border: 0; border-radius: 60px; background: #101010; color: #fff; font-weight: 650; }
            .evropochta-balloon button:hover { background: #DC4646; }
            @media (max-width: 600px) { .evropochta-map-dialog__bar { flex-wrap: wrap; } .evropochta-map-dialog__bar input { flex-basis: 100%; order: 3; } .evropochta-map-dialog__map { height: 65vh; } }
        </style>
    @endpush

    @push('scripts')
        <script src="{{ asset('assets/js/evropochta-branch-map.js') }}?v={{ filemtime(public_path('assets/js/evropochta-branch-map.js')) }}"></script>
        <script src="{{ asset('assets/js/evropochta-branch-picker.js') }}?v={{ filemtime(public_path('assets/js/evropochta-branch-picker.js')) }}"></script>
    @endpush
@endonce
