# Save an online quote to the customer account

The existing protected online quote has a **Сохранить предложение** button. Guest viewing remains unchanged. Saving requires an authenticated user with a verified email exactly matching the CRM quote recipient. A forwarded access link or matching company/name is not ownership evidence.

## Stored data and security

`commercial_document_account_saves` references the existing user, CRM document and portal link. Its unique user/document key prevents duplicates. Quote number, deal, rows, prices and currency remain on the original CRM document. No quote, order, acceptance, B2B client, invoice or contract is created by saving.

Existing device activation and email-code protection still apply on every portal entry. The account does not activate a new device. Listing/opening rechecks the verified recipient. Revoked or expired links cannot be saved/opened and have no active price/action in My Quotes. A manager changing the recipient removes account visibility.

A CSRF-protected save POST stores a session-bound return intent for 30 minutes. Existing login uses its normal intended redirect; registration uses the normal signed email verification route and returns to the exact quote. The authorized return GET completes only that explicit, unexpired intent. Ordinary viewing never saves a quote. A pending intent for one quote cannot claim a different quote.

## Local verification performed

- PHP 8.3: 35 tests / 238 assertions passed across CommercialOfferAccountTest, CommercialDocumentPortalTest and AccountRegistrationTest before final narrow guard/assertion additions; final targeted result is recorded in the PR.
- Browser, dedicated SQLite synthetic case 1555: guest opens the existing protected link; sees two catalogue items and 205.50 BYN; clicks Save; registers as a retail customer; receives the actual verification email in a localhost SMTP capture; follows the captured signed link; returns to the same quote with the saved confirmation; opens My Quotes and reopens the same document.
- Mobile viewport 390x844: quote and My Quotes checked visually; account page client/scroll width both 387px, no horizontal overflow.
- Automated existing login, repeated save/return, different request for same recipient, foreign verified account, missing device, unverified recipient, expiry, revocation and changed recipient checks.
- No production CRM access or real customer token used. No external SMTP delivery tested: email was intercepted on localhost. No production migration/deployment performed.

## Reproduce the isolated demo

Use a separate local testing checkout/database, never a production copy containing credentials. Set APP_ENV=testing, APP_URL=http://127.0.0.1:8797, SQLite database path ending `online-offer-demo.sqlite`, file sessions with a unique cookie, sync queue, no Telegram credentials and SMS disabled. Migrate the dedicated SQLite file, then run `php tools/prepare-online-offer-demo.php` and `php artisan serve --host=127.0.0.1 --port=8797`.

The helper refuses other environments/URLs/databases and creates only synthetic data. Use its generated local access URL. Recipient: demo-client@example.test. First register this ordinary retail recipient through the UI. To exercise the real verification notification, use a local-only SMTP test inbox on 127.0.0.1:2525; the application sends verification using its existing transactional mailer. Follow the actual message link in the same browser. Do not configure production mailbox credentials.

Expected: one existing ДЕМО-1555 document, one account save, zero orders, zero B2B clients, document status remains sent. Repeat saves/opening preserve these counts. On a new browser/device the existing portal email-code check still applies.

## Release note

Requires the additive `2026_12_10_190000_create_commercial_document_account_saves` migration. It creates only the reference table. Deploy separately after review; no backfill or pilot configuration change. Rolling back application code can leave this table in place; do not drop saved customer links as a routine rollback.
The guest Save explanation explicitly invites login/registration for My Quotes. A separate optional B2B link uses the existing /partners#company-connect route with no quote token or identifiers. Browser navigation reached the existing partnership form; no application was submitted. New-device guest access was also checked through its genuine locally captured email code. The revised guest CTA test passed (12 assertions).

## Prominent save action and manager preview

The existing save POST is now immediately below the total in a highlighted block. Guest copy: «Создайте кабинет, чтобы сохранить предложение в разделе «Мои КП»». PDF is below the block. The independent B2B link remains optional. Saved recipients still open My Quotes. Existing access checks and account linking are unchanged.

The manager uses the same standard /admin/commercial-documents/{id}/online-preview page. It shows the same save block and guest explanation with a disabled button and an explicit preview note; it contains no save form. It cannot bind an account or activate a customer device. Local targeted verification: 35 tests / 250 assertions, including guest viewing, preview non-mutation and the existing login/register/save protection paths. No migration needed for this UI follow-up.

For long offers (synthetic 23-row case), a mobile-only «К итогу и сохранению» link in the title card targets the single #offer-summary block. It introduces no second save form. The same link is present in manager preview. Browser check at 390x844: jump visible on the first screen (top 464px including preview banner); click brings the total and disabled save block into view. Guest copy describes My Quotes rather than promising indefinite access. Final local regression: 36 tests / 261 assertions.
