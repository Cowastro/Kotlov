{{--
    «Монтаж под ключ» on a product card: installers configured in the admin (Партнёры → Монтажники на карточках)
    for the product's category and the visitor's city. No price is promised: the installer quotes it.
--}}
@php
    /** @var \Illuminate\Support\Collection<int, \App\Models\InstallerPlacement> $installerPlacements */
    $installerCityIn = $installerCity?->name_in ?: 'в городе '.$installerCity?->name;
    $installerSubmissionId = (string) \Illuminate\Support\Str::uuid();
@endphp
<aside class="product-installer-block mb-16" aria-labelledby="product-installer-title" data-product-installer-block
    data-placements="{{ $installerPlacements->pluck('id')->implode(',') }}" data-product-id="{{ $product->id }}">
    <header class="product-installer-block__heading">
        @if ($installerServiceStrip ?? false)
            <div class="product-service-strip__heading">
                @include('partials.product-service-icon', ['serviceIcon' => 'installation'])
                <div>
                    <h2 id="product-installer-title" class="product-installer-block__title">Установка</h2>
                    <p class="product-installer-block__eyebrow">Монтаж под ключ {{ $installerCityIn }}</p>
                </div>
            </div>
        @else
            <p class="product-installer-block__eyebrow">Монтаж под ключ {{ $installerCityIn }}</p>
            <h2 id="product-installer-title" class="product-installer-block__title">Кто установит</h2>
        @endif
    </header>
    @error('installer_placement_id')
        <p class="product-installer-block__error" role="alert">{{ $message }}</p>
    @enderror
    @foreach ($installerPlacements as $placement)
        @php
            $installer = $placement->installerProfile;
            $installerName = $installer->company_name ?: $installer->contact_name;
        @endphp
        <article class="installer-choice-card {{ ($installer->logo || $installer->photo) ? 'installer-choice-card--with-photo' : '' }}">
            @if ($installer->logo || $installer->photo)
                <img class="installer-choice-card__photo" loading="lazy" alt=""
                    src="{{ asset($installer->logo ?: $installer->photo) }}">
            @else
                <span class="installer-choice-card__placeholder" aria-hidden="true">
                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="m3 10 9-7 9 7M5 9v12h14V9M9 21v-7h6v7"/></svg>
                </span>
            @endif
            <div>
                <h3 class="installer-choice-card__name">
                    {{ $installerName }}
                    @if ($placement->is_advertisement)
                        <span class="installer-choice-card__ad">Реклама</span>
                    @endif
                </h3>
                <p class="installer-choice-card__meta">{{ $installer->nationwide ? 'Выезд по Беларуси' : ($installer->city ?: $installerCity->name) }}</p>
                @if ($installer->slug && $installer->is_published && $installer->status === 'active')
                    <a class="installer-choice-card__profile" href="{{ route('installer-placements.profile', ['placement' => $placement->id, 'product' => $product->id]) }}">Профиль и работы <span aria-hidden="true">→</span></a>
                @endif
            </div>
            <div class="installer-choice-card__actions">
                <button type="button" class="installer-choice-button" data-bs-toggle="modal" data-bs-target="#installerRequest"
                    data-installer-request-open data-placement-id="{{ $placement->id }}" data-installer-name="{{ $installerName }}">
                    {{ ($installerServiceStrip ?? false) ? 'Связаться' : 'Заказать обратный звонок' }}
                </button>
            </div>
        </article>
    @endforeach
    <p class="installer-choice-note">Монтажник перезвонит и уточнит стоимость и состав работ.</p>
</aside>

@push('scripts')
<style>
    .product-installer-block { padding: 20px; border: 1px solid #e6e6e6; border-radius: 16px; background: #fff; }
    .product-installer-block__heading { margin-bottom: 14px; }
    .product-installer-block__eyebrow { margin: 0 0 5px; color: #777; font-size: 12px; line-height: 1.4; }
    .product-installer-block__title { margin: 0; color: #101010; font-size: 21px; font-weight: 650; line-height: 1.25; }
    .product-installer-block__error { margin: 0 0 12px; color: #DC4646; font-size: 14px; font-weight: 600; }
    .installer-choice-card { display: grid; grid-template-columns: 48px minmax(0, 1fr) auto; gap: 14px; align-items: center; padding: 16px 0; border-top: 1px solid #eee; }
    .installer-choice-card__photo, .installer-choice-card__placeholder { width: 48px; height: 48px; border-radius: 12px; object-fit: cover; background: #f5f5f3; }
    .installer-choice-card__placeholder { display: grid; place-items: center; color: #777; }
    .installer-choice-card__name { margin: 0; color: #101010; font-size: 15px; font-weight: 650; line-height: 1.35; overflow-wrap: anywhere; }
    .installer-choice-card__meta { margin: 4px 0 0; color: #777; font-size: 13px; }
    .installer-choice-card__ad { display: inline-block; margin-left: 6px; padding: 1px 6px; border: 1px solid #ebebeb; border-radius: 6px; color: #777; font-size: 11px; font-weight: 500; vertical-align: middle; }
    .installer-choice-card__profile { display:inline-flex;align-items:center;gap:5px;margin-top:5px;color:var(--primary,#DC4646);font-size:12px;font-weight:600; }
    .installer-choice-card__profile:hover { text-decoration:underline; }
    .installer-choice-card__profile:focus-visible { outline:2px solid #DC4646;outline-offset:3px; }
    .installer-choice-card__actions { min-width: 0; }
    .installer-choice-button { display: inline-flex; align-items: center; justify-content: center; min-height: 44px; max-width: 200px; padding: 10px 16px; border: 1px solid #d5d5d5; border-radius: 999px; background: #fff; color: #202020; font-size: 13px; font-weight: 600; line-height: 1.35; text-align: center; transition: border-color .2s, background .2s; }
    .installer-choice-button:hover { border-color: #DC4646; background: #fff8f8; }
    .installer-choice-button:focus-visible { outline: 2px solid #DC4646; outline-offset: 3px; }
    @media (max-width: 575px) {
        .product-installer-block { padding: 18px; }
        .installer-choice-card { grid-template-columns: 44px minmax(0, 1fr); gap: 10px 12px; }
        .installer-choice-card__photo, .installer-choice-card__placeholder { width: 44px; height: 44px; }
        .installer-choice-card__actions { grid-column: 2; }
        .installer-choice-button { width: 100%; max-width: none; }
    }
    #installerRequest .modal-heading { padding-right: 44px; }
    .installer-choice-note { margin: 10px 0 0; color: #696E73; font-size: 13px; line-height: 1.45; }
    .installer-request-target { margin-bottom: 16px; padding: 12px 14px; border-left: 3px solid #DC4646; border-radius: 10px; background: #f7f7f7; font-size: 14px; line-height: 1.45; }
</style>

<div class="modal modalCentered fade modal-log" id="installerRequest" tabindex="-1" aria-labelledby="installer-request-title">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <button type="button" class="icon-close-popup" data-bs-dismiss="modal" aria-label="Закрыть окно"><i class="icon-X2"></i></button>
            <div class="modal-heading">
                <h3 class="title-pop mb-8" id="installer-request-title">Обратный звонок монтажника</h3>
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
                        <button type="submit" class="tf-btn animate-btn w-100" data-installer-request-submit>Жду звонка</button>
                    </div>
                    <p class="installer-choice-note">Заявку получит выбранный монтажник: он перезвонит и уточнит стоимость и состав работ.</p>
                </form>
            </div>
        </div>
    </div>
</div>

<script>
(() => {
    const block = document.querySelector('[data-product-installer-block]');
    if (!block) return;
    const productId = Number(block.dataset.productId);
    const send = (placements) => fetch(@json(route('installer-placements.impressions')), {
        method: 'POST',
        headers: {'Content-Type': 'application/json', 'Accept': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || ''},
        body: JSON.stringify({placements, product_id: productId}),
        keepalive: true,
    }).catch(() => {});
    // An impression is the block seen on the screen, once per page.
    if ('IntersectionObserver' in window) {
        const observer = new IntersectionObserver((entries) => {
            if (!entries.some((entry) => entry.isIntersecting)) return;
            observer.disconnect();
            send(block.dataset.placements.split(',').map(Number));
        }, {threshold: 0.5});
        observer.observe(block);
    }
    block.querySelectorAll('[data-installer-request-open]').forEach((button) => button.addEventListener('click', () => {
        document.querySelector('[data-installer-request-placement]').value = button.dataset.placementId;
        document.querySelector('[data-installer-request-name]').textContent = button.dataset.installerName;
    }));
    const form = document.querySelector('[data-installer-request-form]');
    form?.addEventListener('submit', () => {
        const submit = form.querySelector('[data-installer-request-submit]');
        submit.disabled = true;
        submit.textContent = 'Отправляем…';
    });
})();
</script>
@endpush
