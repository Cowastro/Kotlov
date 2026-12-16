# Native nomenclature write diagnostics

A rejected native label PATCH previously became only `HTTP 500`; reporting reused `last-answer.txt` and lost the raw 1C response. Agent v23 saves the first response as `done/label-write-error-<task>.json` before any reporting. New site tasks additionally authorize a `label_write_error` diagnostic part. The agent uploads that file, without another PATCH, and keeps the original error if diagnostic upload fails. Old site tasks remain compatible: local retention and the extracted message work even if upload is refused.

This change does **not** disable 1C validation, use DataLoadMode, expand permissions, replace nonempty references, create extra properties, or fix an as-yet unidentified native validation rejection. Readback is still required for success. Diagnostic capture is not confirmation of a write.

## Production observation, 16 December 2026

- Exact realization 00УТ-002186, 3 lines, quantities 100/20/50. Country/importer-only native write tasks 1845 and 1848 were rejected (HTTP 500). After the first attempt read 1846 confirmed unchanged native values/DataVersion; current inventory read 1849 shows the three items still have manufacturer РФ and empty country/importer.
- Short-lived EXCP tracing captured the second rejection at 20:52:17 Minsk in `rphost_3424/26121620`: “Не удалось записать [the tee]” followed by “Messages list is not empty!”. This is a validation rejection, not evidence that the earlier additional-language constant access error recurred. The original log configuration was restored; no roles/constant were changed.
- Read 1849 returned all 796 active nonfolder `TS.*` records, HTTP 200, no nextLink. Manufacturer references: 770 РФ, 22 empty, 3 another existing manufacturer (ZIN Italy seal descriptions), 1 ПК "ТиС" (control D150).
- Do not mass-assign by `TS.*`: the set includes bath tanks, ladles, bath accessories and ZIN Italy seals. The user's scope is Teplov & Sukhov **chimneys and chimney components**. Bath products, other manufacturers and ambiguous items must be excluded from a reviewed exact-key plan. No bulk write has been issued.

## Checks

PowerShell fixture verifies the native failure message, unchanged item, no automatic retry/readback after rejection, raw response retention, and protection from later response overwrites. PHP verifies diagnostic storage cannot turn a failed task into a confirmed result or start a successful refresh. All checks use isolated data; no real orders, reservations or messages.

## Remaining acceptance

Install v23 on the existing worker using the standard reversible upgrader. Reread the exact item, submit one authorized native update and inspect `label_write_error` / the local saved response if rejected. Resolve the specific returned validation message before any bulk task. The manufacturer replacement plan and completed shipment labels remain unfinished; this PR must not be presented as having filled the cards or repaired the underlying 1C validation rule.