<div class="ai-selector"
     id="ai-product-selector"
     data-start-url="{{ route('ai-selection.start') }}"
     data-categories-url="{{ route('ai-selection.categories') }}"
     data-recommend-url="{{ route('ai-selection.recommend') }}"
     data-event-url="{{ route('ai-selection.event') }}"
     data-contact-url="{{ route('ai-selection.contact') }}"
     data-working-hours="{{ json_encode((object) config('shop.after_hours_online.working_hours', [])) }}"
     data-night-ai="{{ \App\Services\SupportChatAutoResponder::configured() && \App\Models\SupportChatSetting::nightAiEnabled() ? '1' : '0' }}"
     data-photo-url="{{ route('ai-selection.photo') }}"
     data-page-context="@yield('ai-selector-context')">
    <button class="ai-selector__launcher" type="button" data-ai-selector-launcher data-assistance-toggle
        aria-haspopup="menu" aria-controls="assistanceMenu" aria-expanded="false" aria-label="Открыть помощь" hidden>
        <span class="ai-selector__help-icon" aria-hidden="true">
            <i class="icon icon-Headset"></i>
        </span>
        <span class="ai-selector__launcher-label">Помощь</span>
    </button>

    <div class="ai-selector__teaser" data-ai-selector-teaser hidden role="status" aria-live="polite">
        <button type="button" class="ai-selector__teaser-close" data-ai-selector-dismiss aria-label="Закрыть">×</button>
        <strong>Нужна помощь с выбором?</strong>
        <span>Используйте умный подбор или напишите консультанту.</span>
        <button type="button" class="ai-selector__teaser-action" data-assistance-toggle>Выбрать способ помощи</button>
    </div>

    <div class="ai-selector__assistance-menu" id="assistanceMenu" data-assistance-menu role="menu" hidden>
        <div class="ai-selector__assistance-title">Как вам помочь?</div>
        @unless($cityContact['online_only'] ?? false)
        <button type="button" class="ai-selector__assistance-option ai-selector__assistance-option--callback" data-consultant-open data-bs-toggle="modal" data-bs-target="#quickCallback" role="menuitem">
            <span class="ai-selector__assistance-icon" aria-hidden="true">
                <svg data-quick-callback-icon viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6A19.79 19.79 0 0 1 2.12 4.18 2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.13.96.36 1.9.68 2.8a2 2 0 0 1-.45 2.11L8.07 9.9a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.9.32 1.84.55 2.8.68A2 2 0 0 1 22 16.92z" />
                </svg>
            </span>
            <span>
                <strong data-quick-callback-label>Перезвоним за 5 минут</strong>
                <small class="ai-selector__consultant-status is-online" data-consultant-status>
                    <span class="ai-selector__consultant-dot" aria-hidden="true"></span>
                    <span data-consultant-status-text>Консультант онлайн до 18:00</span>
                </small>
            </span>
            <i class="icon icon-CaretRightThin" aria-hidden="true"></i>
        </button>
        @endunless
        <button type="button" class="ai-selector__assistance-option" data-support-chat-open role="menuitem" aria-haspopup="dialog" aria-controls="supportChat" aria-expanded="false">
            <span class="ai-selector__assistance-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M21 15a4 4 0 0 1-4 4H8l-5 3V7a4 4 0 0 1 4-4h10a4 4 0 0 1 4 4z" />
                    <path d="M8 9h8M8 13h5" />
                </svg>
            </span>
            <span><strong>Онлайн-чат</strong><small>Напишите вопрос — ответим здесь</small></span>
            <i class="icon icon-CaretRightThin" aria-hidden="true"></i>
        </button>
        <button type="button" class="ai-selector__assistance-option" data-ai-selector-open role="menuitem">
            <span class="ai-selector__assistance-icon" aria-hidden="true"><i class="icon icon-Question"></i></span>
            <span><strong>Умный подбор</strong><small>Подберём 3 товара под вашу задачу</small></span>
            <i class="icon icon-CaretRightThin" aria-hidden="true"></i>
        </button>
        <a class="ai-selector__assistance-option" href="{{ route('boiler-room-kit') }}" role="menuitem">
            <span class="ai-selector__assistance-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 21h18M5 21V8l7-5 7 5v13" /><path d="M9 21v-6h6v6" /></svg></span>
            <span><strong>Котельная под ключ</strong><small>Котёл, бак, насосы и дымоход одним комплектом</small></span>
            <i class="icon icon-CaretRightThin" aria-hidden="true"></i>
        </a>
        <button type="button" class="ai-selector__assistance-option" data-ai-photo-open role="menuitem">
            <span class="ai-selector__assistance-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z" /><circle cx="12" cy="13" r="4" /></svg></span>
            <span><strong>Подбор по фото</strong><small>Сфотографируйте табличку котла или насоса</small></span>
            <i class="icon icon-CaretRightThin" aria-hidden="true"></i>
        </button>
        <button type="button" class="ai-selector__assistance-option" data-consultant-open data-bs-toggle="modal" data-bs-target="#ask" role="menuitem">
            <span class="ai-selector__assistance-icon" aria-hidden="true"><i class="icon icon-Headset"></i></span>
            <span><strong>Написать консультанту</strong><small>Отправьте вопрос прямо в KOTLOV</small></span>
            <i class="icon icon-CaretRightThin" aria-hidden="true"></i>
        </button>
    </div>
</div>

<div class="modal fade ai-selector-modal" id="aiSelectorModal" tabindex="-1" aria-labelledby="aiSelectorTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <div class="ai-selector-modal__eyebrow">AI-помощник KOTLOV</div>
                    <h2 class="modal-title" id="aiSelectorTitle">Подберём оборудование под вашу задачу</h2>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Закрыть"></button>
            </div>
            <div class="modal-body">
                <div data-ai-selector-step="intent">
                    <div class="ai-selector__page-context" data-ai-page-context hidden>
                        <div><small>Сейчас вы смотрите</small><strong data-ai-page-context-name></strong></div>
                        <button type="button" class="tf-btn btn-outline-dark" data-ai-page-context-use>Подобрать похожие</button>
                    </div>
                    <p class="ai-selector-modal__lead">Выберите раздел большого каталога или опишите задачу своими словами. Помощник уточнит важные параметры и будет искать только в выбранной категории.</p>
                    <label class="ai-selector__photo">
                        <input type="file" accept="image/*" data-ai-photo-input hidden>
                        <span class="ai-selector__photo-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z" /><circle cx="12" cy="13" r="4" /></svg></span>
                        <span><strong>Подбор по фото таблички</strong><small>Сфотографируйте табличку старого котла, насоса или счётчика газа — найдём замену</small></span>
                        <i class="icon icon-CaretRightThin" aria-hidden="true"></i>
                    </label>
                    <div class="ai-selector__error" data-ai-photo-error role="alert" hidden></div>
                    <div class="ai-selector__divider"><span>или выберите раздел</span></div>
                    <div class="ai-selector__catalog-picker">
                        <label class="ai-selector__label" for="aiSelectorCategorySearch">Категория каталога</label>
                        <div class="ai-selector__category-search-wrap">
                            <input id="aiSelectorCategorySearch" class="ai-selector__input" type="search" autocomplete="off" placeholder="Например: радиаторы, дымоходы, стабилизаторы" data-ai-category-search>
                            <button type="button" class="ai-selector__category-clear" data-ai-category-clear hidden aria-label="Сбросить категорию">×</button>
                        </div>
                        <div class="ai-selector__category-results" data-ai-category-results hidden></div>
                        <div class="ai-selector__category-selected" data-ai-category-selected hidden></div>
                        <small class="ai-selector__hint">Показываем только разделы, где есть активные товары.</small>
                    </div>
                    <div class="ai-selector__quick-title">Популярные задачи</div>
                    <div class="ai-selector__chips" aria-label="Быстрый выбор задачи">
                        <button type="button" data-ai-category="gas_boiler">Газовый котёл</button>
                        <button type="button" data-ai-category="boiler">Котёл</button>
                        <button type="button" data-ai-category="heat_pump">Тепловой насос</button>
                        <button type="button" data-ai-category="pump">Насос</button>
                        <button type="button" data-ai-category="gas_meter">Счётчик газа</button>
                    </div>
                    <label class="ai-selector__label" for="aiSelectorIntent">Что нужно подобрать?</label>
                    <textarea id="aiSelectorIntent" class="ai-selector__textarea" rows="4" maxlength="1000" placeholder="Например: нужен газовый котёл для дома 140 м², чтобы готовил горячую воду"></textarea>
                    <div class="ai-selector__error" data-ai-selector-error role="alert" hidden></div>
                    <button type="button" class="tf-btn btn-primary animate-btn ai-selector__primary" data-ai-selector-start>Продолжить</button>
                </div>

                <form data-ai-selector-step="questions" hidden>
                    <button type="button" class="ai-selector__back" data-ai-selector-back>← Изменить задачу</button>
                    <h3 data-ai-selector-category></h3>
                    <p class="ai-selector-modal__lead" data-ai-selector-summary></p>
                    <div class="ai-selector__photo-result" data-ai-photo-result hidden></div>
                    <div data-ai-selector-questions></div>
                    <div class="ai-selector__lost-help">
                        <div><strong>Не знаете параметры?</strong><span>Оставьте номер — менеджер увидит весь запрос и поможет с выбором.</span></div>
                        <button type="button" class="tf-btn btn-outline-dark" data-ai-lead-open data-ai-lead-source="questions">Нужна помощь</button>
                    </div>
                    <div class="ai-selector__error" data-ai-selector-error role="alert" hidden></div>
                    <button type="submit" class="tf-btn btn-primary animate-btn ai-selector__primary">Показать варианты</button>
                </form>

                <div data-ai-selector-step="results" hidden>
                    <button type="button" class="ai-selector__back" data-ai-selector-restart>← Новый подбор</button>
                    <h3>Подходящие варианты</h3>
                    <p class="ai-selector-modal__lead" data-ai-selector-result-summary></p>
                    <div class="ai-selector__results" data-ai-selector-results></div>
                    <div class="ai-selector__human-help">
                        <strong>Нужна проверка специалиста?</strong>
                        <span>Оставьте номер — менеджер получит запрос, ответы и найденные варианты.</span>
                        <button type="button" class="tf-btn btn-outline-dark" data-ai-lead-open data-ai-lead-source="results">Перезвоните мне</button>
                    </div>
                </div>

                <form data-ai-selector-step="lead" hidden>
                    <button type="button" class="ai-selector__back" data-ai-lead-back>← Вернуться к подбору</button>
                    <div class="ai-selector__lead-icon" aria-hidden="true">☎</div>
                    <h3 data-ai-lead-title>Поможем разобраться</h3>
                    <p class="ai-selector-modal__lead">Менеджер увидит, что вы искали и какие параметры указали. Не придётся объяснять всё заново.</p>
                    <div class="ai-selector__field">
                        <label class="ai-selector__label" for="aiLeadName">Как к вам обращаться?</label>
                        <input id="aiLeadName" name="name" class="ai-selector__input" maxlength="255" autocomplete="name" required placeholder="Ваше имя">
                    </div>
                    <div class="ai-selector__field">
                        <label class="ai-selector__label" for="aiLeadPhone">Телефон для звонка</label>
                        <input id="aiLeadPhone" name="phone" class="ai-selector__input" maxlength="50" autocomplete="tel" inputmode="tel" required placeholder="+375 (__) ___-__-__">
                    </div>
                    <div class="ai-selector__error" data-ai-selector-error role="alert" hidden></div>
                    <div class="ai-selector__lead-success" data-ai-lead-success hidden></div>
                    <button type="submit" class="tf-btn btn-primary animate-btn ai-selector__primary" data-ai-lead-submit>Заказать обратный звонок</button>
                    <small class="ai-selector__privacy">Нажимая кнопку, вы соглашаетесь на обработку данных для обратной связи.</small>
                </form>

                <div class="ai-selector__loading" data-ai-selector-loading hidden aria-live="polite">
                    <span class="spinner-border spinner-border-sm" aria-hidden="true"></span>
                    <span data-ai-selector-loading-text>Анализируем задачу и каталог…</span>
                </div>
            </div>
            <div class="modal-footer ai-selector-modal__notice">
                AI-подбор носит рекомендательный характер. Монтажные и инженерные параметры проверяет специалист.
            </div>
        </div>
    </div>
</div>
