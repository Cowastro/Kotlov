# Standalone label requisites and barcode source

The main barcode register is read by exact nomenclature ID. No XLS or base-variant fallback. Existing order printing remains separate.

## Production observation, 16 December 2026

The owner published the register after the original 404 diagnosis. Tasks 1785, 1786 and 1800 returned HTTP 200. D150 article TS.FRT.TRB.0150.83374 has barcode 4680205441370 with zero characteristic and packaging IDs. The register has no encoding field. EAN13 is corroborated by the supplied original print sample and checksum, not inferred as a default for other products. Agent v21 reported a fresh heartbeat; D150 has not yet been written.

The native manufacturer link currently points to the country-like record RF. Country/importer references and item extra values are empty. The old v21 writer deliberately cannot replace nonempty references or create absent property definitions. Do not invent an order to bypass that guard.

## Contract 2 / agent v22

An administrator opens Sales / Labels from 1C / Requisites of one card (without an order). Read six exact existing references: item, manufacturer catalogue entry, legal manufacturer counterparty, importer counterparty, country and the item's kind property set. Review the real response and roles. Confirm values and evidence per field; legal name, tax IDs and addresses must match the selected source records.

The task has a real authenticated approver, source read, approval time and one-use source task. Duplicate submission returns the same task. Agents below v22 cannot claim it. Revoked/expired approval fails closed.

The agent checks exact article/item/DataVersion, current references, kind/set membership and the current exact barcode before any writes. It reuses matching string properties; otherwise creates only the nine explicitly named KOTLOVLabel_* definitions. It preserves unrelated set/item rows and uses If-Match for each PATCH. Only the manufacturer's explicitly expected old reference may be replaced; filled different country/importer or string values are protected. Standard 1C handlers stay enabled. Partial metadata setup is possible if 1C rejects a later operation: it is not success, no rollback erases other users' edits, and reread/review is required. Lost replies reconcile against existing exact IDs rather than recreate them.

Success requires an exact reverse GET. Then the administrator requests an independent new read of item, linked records, definitions and barcode. PDF is available only for two minutes after this read, one label 70 by 100 mm, 203 dpi, no persistent/fabricated order or label document. Only the unambiguous no-characteristics/no-packages piece-unit case is supported here; other variants use the original order workflow.

## Sources for D150 preparation

- Manufacturer legal INN 5905042006: https://teplov.ru/about/contacts/ (matches the existing 1C counterparty).
- Ferrit AISI430 0.5 warranty: https://teplov.ru/bayers/guaranty/ (one year; not a blanket corrosion promise).
- Importer role SanBusinessGroup confirmed by owner; legal data/address read from its 1C counterparty. Public contacts: https://kotlov.by/contacts (UNP 191355768).
- No EAC, made-up standard, lifetime or unspecified manufacturer text is added.

## Verification

Local PHP 8.3 and 8.4: 50 tests / 251 assertions each. New actual-agent fixture tests cover replacement, schema append, preservation, duplicate/lost replies, CAS, changed barcode, wrong set, denial, and nonempty-value protection. Original missing-only agent contract and updater regressions remain enabled in Windows CI.

Browser on isolated SQLite copy: source requested through the form, explicit confirmation queued one task, actual agent functions executed over a fixture transport, reverse answer accepted, separate read requested, PDF link opened. This is a fixture test, not evidence that production 1C accepted v22. Physical printer/scanner checks remain outstanding. Production writes must wait for deployed checked code and confirmed installed v22.

No tokens, original XLS or production response files are committed. Orders, reservations, prices, operational statuses, email and SMS are outside the write allowlist.
