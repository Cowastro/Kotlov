{{--
    «Монтаж под ключ» on a product card: installers configured in the admin (Каталог → Монтажники на карточках)
    for the product's category and the city the visitor chose. No price is promised: the installer quotes it.
--}}
@php
    /** @var \Illuminate\Support\Collection<int, \App\Models\InstallerPlacement> $installerPlacements */
    $installerCityIn = $installerCity?->name_in ?: 'в городе '.$installerCity?->name;
    $installerSubmissionId = (string) \Illuminate\Support\Str::uuid();
@endphp
<aside class="product-installer-block mb-16" aria-labelledby="product-installer-title" data-product-installer-block>
    <h2 id="product-installer-title" class="product-installer-block__title">Монтаж под ключ {{ $installerCityIn }}</h2>
    <p class="product-installer-block__text">
        Подберите монтажника для этого котла и запросите стоимость.
        Стоимость и состав работ уточнит исполнитель.
    </p>
    @error('installer_placement_id')
        <p class="product-installer-block__error" role="alert">{{ $message }}</p>
    @enderror
    <button type="button" class="tf-btn btn-outline animate-btn w-100" data-bs-toggle="modal" data-bs-target="#installerChoice"
        data-installer-choice-open data-analytics-event="product_installer_choice_open">
        Выбрать монтажника
    </button>
</aside>

@push('scripts')
<style>
    .product-installer-block { padding: 16px 18px; border-left: 3px solid #DC4646; border-radius: 12px; background: #f7f7f7; }
    .product-installer-block__title { margin: 0 0 6px; color: #101010; font-size: 17px; font-weight: 700; line-height: 1.3; }
    .product-installer-block__text { margin: 0 0 12px; color: #696E73; font-size: 14px; line-height: 1.45; }
    .product-installer-block__error { margin: 0 0 12px; color: #DC4646; font-size: 14px; font-weight: 600; }
    .installer-choice-card { display: grid; grid-template-columns: 64px minmax(0, 1fr); gap: 14px; padding: 16px; border: 1px solid #ebebeb; border-radius: 14px; background: #fff; }
    .installer-choice-card + .installer-choice-card { margin-top: 12px; }
    .installer-choice-card__photo { width: 64px; height: 64px; border-radius: 12px; object-fit: cover; background: #f7f7f7; }
    .installer-choice-card__name { margin: 0; color: #101010; font-size: 16px; font-weight: 700; line-height: 1.3; }
    .installer-choice-card__meta { margin: 2px 0 6px; color: #696E73; font-size: 13px; }
    .installer-choice-card__text { margin: 0 0 12px; color: #101010; font-size: 14px; line-height: 1.45; }
    .installer-choice-card__ad { display: inline-block; margin-left: 6px; padding: 1px 6px; border: 1px solid #ebebeb; border-radius: 6px; color: #696E73; font-size: 11px; font-weight: 600; vertical-align: middle; }
    .installer-choice-card__actions { display: flex; flex-wrap: wrap; gap: 8px; }
    .installer-choice-card__actions .tf-btn { flex: 1 1 160px; justify-content: center; height: auto; min-height: 44px; padding-block: 10px; white-space: normal; text-align: center; }
    #installerChoice .modal-heading, #installerRequest .modal-heading { padding-right: 44px; }
    .installer-choice-card__actions .installer-choice-card__profile { border: 1px solid #101010; background: #fff; color: #101010; }
    .installer-choice-card__actions .installer-choice-card__profile:hover { background: #101010; color: #fff; }
    .installer-choice-note { margin: 14px 0 0; color: #696E73; font-size: 13px; line-height: 1.45; }
    .installer-request-target { margin-bottom: 16px; padding: 12px 14px; border-left: 3px solid #DC4646; border-radius: 10px; background: #f7f7f7; font-size: 14px; line-height: 1.45; }
</style>

<div class="modal modalCentered fade modal-log" id="installerChoice" tabindex="-1" aria-labelledby="installer-choice-title">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <button type="button" class="icon-close-popup" data-bs-dismiss="modal" aria-label="Закрыть окно"><i class="icon-X2"></i></button>
            <div class="modal-heading">
                <h3 class="title-pop mb-8" id="installer-choice-title">Монтажники {{ $installerCityIn }}</h3>
                <p class="desc-pop cl-text-2 mb-16">Для товара «{{ $product->name }}»</p>
            </div>
            <div class="modal-main" data-installer-choice-list data-placements="{{ $installerPlacements->pluck('id')->implode(',') }}" data-product-id="{{ $product->id }}">
                @foreach ($installerPlacements as $placement)
                    @php($installer = $placement->installerProfile)
                    <article class="installer-choice-card">
                        <img class="installer-choice-card__photo" loading="lazy" alt=""
                            src="{{ asset($installer->logo ?: ($installer->photo ?: 'img/products/product-placeholder.jpg')) }}">
                        <div>
                            <h4 class="installer-choice-card__name">
                                {{ $installer->company_name ?: $installer->contact_name }}
                                @if ($placement->is_advertisement)
                                    <span class="installer-choice-card__ad">Реклама</span>
                                @endif
                            </h4>
                            <p class="installer-choice-card__meta">{{ $installer->city ?: $installerCity->name }}</p>
                            @if ($installer->short_description)
                                <p class="installer-choice-card__text">{{ $installer->short_description }}</p>
                            @endif
                            <div class="installer-choice-card__actions">
                                <a class="tf-btn installer-choice-card__profile" href="{{ route('installer-placements.profile', ['placement' => $placement->id, 'product' => $product->id]) }}"
                                    target="_blank" rel="noopener">Профиль</a>
                                <button type="button" class="tf-btn animate-btn" data-bs-toggle="modal" data-bs-target="#installerRequest"
                                    data-installer-request-open data-placement-id="{{ $placement->id }}"
                                    data-installer-name="{{ $installer->company_name ?: $installer->contact_name }}">
                                    Запросить стоимость монтажа
                                </button>
                            </div>
                        </div>
                    </article>
                @endforeach
                <p class="installer-choice-note">Стоимость и состав работ уточнит исполнитель после разговора с вами.</p>
            </div>
        </div>
    </div>
</div>

<div class="modal modalCentered fade modal-log" id="installerRequest" tabindex="-1" aria-labelledby="installer-request-title">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <button type="button" class="icon-close-popup" data-bs-dismiss="modal" aria-label="Закрыть окно"><i class="icon-X2"></i></button>
            <div class="modal-heading">
                <h3 class="title-pop mb-8" id="installer-request-title">Запросить стоимость монтажа</h3>
            </div>
            <div class="modal-main">
                <div class="installer-request-target">
                    Исполнитель: <strong data-installer-request-name>{{ $installerPlacements->first()?->installerProfile?->company_name ?: $installerPlacements->first()?->installerProfile?->contact_name }}</strong><br>
                    Товар: {{ $product->name }}@if ($product->sku) · {{ $product->sku }}@endif<br>
                    Город: {{ $installerCity->name }}
                </div>
                <form class="form-log" action="{{ route('install-requests.store') }}" method="POST" data-installer-request-form>
                    @csrf
                    <x-form-protection />
                    <input type="hidden" name="source" value="{{ \App\Http\Controllers\InstallRequestController::PRODUCT_CARD_SOURCE }}">
                    <input type="hidden" name="product_id" value="{{ $product->id }}">
                    <input type="hidden" name="installer_placement_id" value="{{ old('installer_placement_id', $installerPlacements->first()?->id) }}" data-installer-request-placement>
                    <input type="hidden" name="submission_id" value="{{ $installerSubmissionId }}">
                    <div class="form-content">
                        <fieldset class="tf-field">
                            <label for="installer-request-name" class="tf-lable fw-medium">Ваше имя <span class="text-primary">*</span></label>
                            <input type="text" name="customer_name" id="installer-request-name" value="{{ old('customer_name') }}" maxlength="100" required>
                        </fieldset>
                        <fieldset class="tf-field">
                            <label for="installer-request-phone" class="tf-lable fw-medium">Телефон <span class="text-primary">*</span></label>
                            <input type="tel" name="customer_phone" id="installer-request-phone" value="{{ old('customer_phone') }}" placeholder="+375 (XX) XXX-XX-XX" maxlength="30" required>
                        </fieldset>
                        <fieldset class="tf-field">
                            <label for="installer-request-comment" class="tf-lable fw-medium">Комментарий</label>
                            <textarea name="description" id="installer-request-comment" maxlength="1000" placeholder="Например: частный дом, котёл меняем на новый">{{ old('description') }}</textarea>
                        </fieldset>
                    </div>
                    <div class="group-action">
                        <button type="submit" class="tf-btn animate-btn w-100" data-installer-request-submit>Отправить запрос</button>
                    </div>
                    <p class="installer-choice-note">Заявку получит выбранный исполнитель. Стоимость и состав работ он уточнит у вас.</p>
                </form>
            </div>
        </div>
    </div>
</div>

<script>
(() => {
    const list = document.querySelector('[data-installer-choice-list]');
    const choice = document.getElementById('installerChoice');
    if (!list || !choice) return;
    let counted = false;
    choice.addEventListener('shown.bs.modal', () => {
        if (counted) return;
        counted = true;
        const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
        fetch(@json(route('installer-placements.impressions')), {
            method: 'POST',
            headers: {'Content-Type': 'application/json', 'X-CSRF-TOKEN': token, 'Accept': 'application/json'},
            body: JSON.stringify({placements: list.dataset.placements.split(',').map(Number), product_id: Number(list.dataset.productId)}),
            keepalive: true,
        }).catch(() => {});
    });
    document.querySelectorAll('[data-installer-request-open]').forEach((button) => button.addEventListener('click', () => {
        document.querySelector('[data-installer-request-placement]').value = button.dataset.placementId;
        document.querySelector('[data-installer-request-name]').textContent = button.dataset.installerName;
        bootstrap.Modal.getInstance(choice)?.hide();
    }));
    const form = document.querySelector('[data-installer-request-form]');
    form?.addEventListener('submit', () => {
        const submit = form.querySelector('[data-installer-request-submit]');
        submit.disabled = true;
        submit.textContent = 'Отправляем…';
    });
    @if (session('installer_choice_reopen'))
        window.addEventListener('load', () => bootstrap.Modal.getOrCreateInstance(choice).show());
    @endif
})();
</script>
@endpush
