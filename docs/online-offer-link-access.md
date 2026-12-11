# Explicit shared access to an online quote

The existing CRM action **Онлайн-КП → Онлайн-ссылка** now asks **Кто может открыть**. Its default remains **Подтверждённое устройство**. Choosing **У кого есть ссылка** explicitly creates a separate random link for that quote. The quote/document itself is reused; repeated publication of the same active mode reuses its link. Only an active human manager can publish shared mode. Existing links migrate to `device`, never to shared mode.

## Access boundaries

Shared mode goes straight to the quote without activation, login, email code or device binding. The same URL works in independent guest sessions. Expiry and revocation still apply. The selected quote is the only resource authorized by the unguessable public ID. All other protected links retain their old device/OTP path.

The shared page and its PDF use one allowlisted projection: document number/date/expiry, positions, quantities, units, retail prices, discount/delivery amounts, currency/total and canonical public catalogue URLs. Recipient fields, manager contacts, seller bank details, free-form payment/delivery conditions, notes, descriptions, attributes and source documents are excluded. Known recipient values and contact patterns in labels are additionally redacted. Responses are no-store, no-referrer and noindex/nofollow/noarchive. The shared PDF has a generic filename and its own template; it never uses the CRM attachment template.

The CRM attachment still uses the original PDF renderer/template and original document. Its QR selector explicitly keeps device-protected links, so issuing an additional shared URL cannot silently replace an existing protected QR. No prices or document rows are copied or recalculated by publication or guest viewing.

Shared URLs cannot accept/reject/revise the quote or create an order, even after the right owner saves it. Saving is the existing explicit CSRF-protected flow: login/registration, verified email exactly matching this quote's recipient, then one unique account/document reference. Viewing a forwarded link alone cannot claim it or open other CRM documents. Manager preview also requires an active manager and uses the same restricted view for shared mode.

**Отозвать онлайн-доступ** selects the specific link/mode from the current quote. Revoking a shared link does not revoke a separate protected link, and vice versa. Device revocation remains scoped to the link actually containing the selected device. Shared views do not add device or view-tracking records; the CRM does not display legacy device/view counters as measurements of shared access.

## Local acceptance

Dedicated worktree and synthetic SQLite copy on localhost:8799, unique session cookie, Telegram/SMS credentials disabled. No production data was copied.

- Real CRM form: open synthetic ДЕМО-1555, Онлайн-КП → Онлайн-ссылка, select shared mode, Получить ссылку. The displayed URL points at the same document.
- Log out of the local manager; open that URL in Edge. Copy the exact URL into a fresh in-app browser with no local-site session. Both immediately show the same two positions and 205.50 BYN, without OTP/interstitial or recipient/contact details.
- At 390×844, public page has no horizontal overflow (client/scroll width 375); the existing mobile summary jump and Save control remain usable.
- Download the public PDF by its actual unauthenticated route, extract UTF-8 text with Poppler and render to PNG: one readable page, correct Cyrillic and total, no recipient data, no bank/address fields. The visually inspected PDF is a synthetic acceptance artifact, not a customer document.
- Automated tests cover two clean sessions, no messages/devices/orders, expiry/revocation/cancelled quote, verified/unverified/foreign save, unchanged old device link and its second-device OTP, blocked mutations and other CRM documents, public label redaction, original CRM PDF data/QR, and native Filament action.

Requires the additive `2026_12_11_010000_add_access_mode_to_commercial_document_portal_links` migration. It only adds the default-device mode; no existing quote is published in shared mode. Roll back application code only after disabling/revoking newly issued shared links; old code must not accidentally expose a full protected template for those rows. This PR does not deploy or alter any production link, especially quote #74; no email/SMS or pilot/DOT-8 changes.
## Фото и наличие в режиме «У кого есть ссылка»

Публичный экран дополняет прежнюю проекцию КП актуальными публичными данными каталога. Ссылка не перевыпускается: ранее созданные общие ссылки получают те же детали при следующем открытии. Состав, количество и цены берутся из КП, а не из текущей цены карточки.

- Основное фото — `Product::imageUrl()` при наличии источника; пустой источник не создаёт `<img>`, ошибка загрузки скрывает фото без битой картинки. Запрос фото идёт без Referer.
- «В наличии» — штатный публичный статус и числовой свежий остаток не меньше всего заказанного количества этого товара в одинаковой единице, включая повторные строки. Используются только действующие операционные каналы. Разные единицы и сложная единица файла без подтверждённого пересчёта требуют уточнения.
- «Под заказ» — явное свежее `preorder` действующего канала. Срок и условия подтверждает менеджер.
- «Нет в наличии» — явное отсутствие либо неактивная/архивная карточка. Неизвестный или старый ноль не превращается в подтверждённое отсутствие.
- «Наличие уточняется» — ручная строка без товара, недостаточное/неизвестное количество, старые данные, отсутствие действующего канала или другая неоднозначность.

Это текущая справочная информация каталога, не резерв и не подтверждение поставки. В экранную проекцию не входят числовые остатки, поставщики и закупочные цены. Печатный PDF сохраняет прежнюю проекцию/шаблон без новых сведений. Публикация, срок, отзыв и право сохранения в «Мои КП» прежние. Миграция не нужна.

Локальная приёмка: открыть гостем заранее созданную синтетическую общую ссылку; увидеть фото, статусы и прежний итог без перевыпуска; проверить 390 px, ошибку фото 404, товар без фото, четыре статуса и переход «Сохранить предложение» на штатный вход. Реальные КП и внешние отправки для проверки не нужны.
