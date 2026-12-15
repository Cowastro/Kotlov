# RN-Profi: stale stock audit (2026-12-15)

Read-only audit of all 35 offers not refreshed by the morning sync. No production imports, orders, reservations or prices were changed during the audit.

| Group | Count | Cause | Correct behavior |
| --- | ---: | --- | --- |
| Nova Florida | 6 | Generic brand resolver selects `Nova` before `Nova Florida` | Verified single-brand tab selects Nova Florida; exact generated supplier article matches |
| Thermex EuroElite | 11 | Model name selects catalog brand `EuroElite` instead of tab brand Thermex | Verified Thermex tab wins; exact supplier article matches |
| Thermex EuroElite FH32 | 1 | Historic generated code contains `МОДЕЛЬ` | Unique exact legacy alias, only when no canonical offer already exists |
| Thermex Hydra HM24 | 1 | Historic `МОДЕЛЬ` link points to a different card; canonical offer is already current | Keep canonical link; mark old unconfirmed stock unknown, without merging cards |
| Varmega radiator valves | 15 | Old exact articles absent from current tab | Already unknown, preserve that status and old confirmation date; never treat packaging as warehouse stock |
| VM35101 | 1 | Present in surface-heating tab, but offer has no product link | Leave unlinked/unknown; do not guess a card or create one |

Of 17 old positive stock flags, 16 are still confirmed by the supplier's current CSV. The remaining one is the superseded Hydra link. Two other Thermex rows correctly remain `expected`.

## Scheduled behavior

`routes/console.php` keeps the existing 07:20 Europe/Minsk job and adds `--reconcile-stale-stock` to the existing chunk command. Each successfully parsed complete tab can invalidate confirmations older than 24h only for RN-Profi offers that were not updated and whose recorded source tab matches it (including verified historic XLSX aliases). This writes `unknown`, null quantity and no promised delivery, not zero or out-of-stock. Prices, links and original confirmation timestamps are preserved; raw metadata records the reason and review time. A second run does not repeat the correction. Other suppliers, source tabs and recent confirmations are protected.

A failed download/parser, empty/unusable file or partial filter must not invalidate unseen stock. Reconciliation is rejected with row/brand/availability filters; a sheet with application errors skips reconciliation. Dry-run performs no database writes. The missing-row behavior is explicit and does not enable `--mark-missing-out-of-stock`.

## Acceptance on a copy

Run the existing scheduled command with `--dry-run` first, then `--apply` only on an isolated database. Fixtures in `RnProfiStaleStockTest` reproduce the real comma-separated multirow Nova header, Thermex model-only rows, Cyrillic H in FH32, competing short brand names and historic aliases. Check exact-card update, preservation of a canonical Hydra link, stale unknown instead of zero, failed/partial/dry-run safety, another supplier/tab/recent confirmation and idempotence. Mutation tracing verifies no order or reservation writes. The 35-row production classification was also checked by invoking only the candidate parser/index/classifier against the existing CSV caches; no candidate command handle/apply was called there.

The supplier's hidden towel-rail tab separately contains `Ошибка` in both price columns. This change deliberately leaves that source failure visible and does not manufacture prices or availability.