# Whole-catalogue pump graph import · 2026-12-14

The public catalogue audit found 3,779 active, non-archived pump cards with graph images. All are covered by `database/data/pump-catalog-graphs-2026-12-14.jsonl`: 2,369 unique source-image SHA256 values and 4,071 solid curves. No graph was rejected in this snapshot. Source images remain on the existing product cards; no additional partner API, catalogue or assets were fetched.

## Inventory

| Brand | Cards |
| --- | ---: |
| UNIPUMP | 509 |
| WELLMIX | 1173 |
| IMP PUMPS | 1330 |
| PURITY | 748 |
| KOSHIN | 19 |

| Selector type | Cards |
| --- | ---: |
| circulation | 1137 |
| surface | 255 |
| stations | 107 |
| borehole | 185 |
| drainage | 279 |
| multistage | 929 |
| monoblock | 844 |
| sewage | 43 |

## Source meaning and validation

These images do not state a verified electrical frequency. No 50 Hz default was inferred from rotational speed, model name or the selector input. A catalogue-image result is visibly preliminary: `По графику есть запас · исполнение сверить`. Its H/margin describe the image; source frequency/speed/execution still require the passport. The three previously reviewed manufacturer/PURITY exact-article curves remain preferred and retain their attested frequency, source and uncertainty.

Catalogue pictures can differ from manufacturer sheets. For TG32, the image reads approximately H(8)=17.179 m, while its reviewed manufacturer sheet gives 18 m. TG65's image reads H(18)=63.727 m versus approximately 62.7 m in its manufacturer sheet. The preferred manufacturer records were preserved. Independent maximum Q/H values never generate a curve.

Each import checks the exact product ID, SKU, brand, full name/identity hash, graph URL already attached to that card and current file SHA256. A changed identity/file blocks the atomic import. Runtime checks the same binding and imported file size/mtime; a replaced source stops participating until re-imported. Known frequency mismatches never receive a numeric curve. Byte-identical image geometry can share memory only after each independent SKU/image binding passes, and only when its exact stored line payload hash also matches.

## Reading the graph

The offline tool recognizes at least three consistent numeric ticks on each axis and the Q/H units. Numeric ticks must fit the axis within 0.15% of their span; axis direction and coverage are checked. Only long, continuous saturated-colour components are read. Dashed extensions stay disconnected and are excluded. Five pixels are trimmed from each solid endpoint. Multiple long components of one colour are rejected as ambiguous.

Curve-centre samples are reduced from at most 81 to 41 paired points. The additional interpolation residual is conservatively added to the reading uncertainty, alongside pixel thickness, axis fitting and rounding. That uncertainty is a reading precision, never a manufacturer tolerance. There is no percentage match, +8% allowance, artificial parabola or extrapolation. Speed labels are taken from the image legend only when recognized; otherwise the curve is identified by its original colour.

## Catalogue performance and links

The entire selected section participates in ranking. Products are read in chunks of 150; only 60 result cards are rendered per page. Heavy photo/document/attribute/stock relations are hydrated for the visible page. Sorting by confirmed stock uses the existing public resolver over the whole selected section. Public retail prices are read fresh, without a new price cache or partner/purchase-price exposure.

Existing product URLs, selector query parameters, circulation calculator and B2B saves remain intact. Old `selected=PRODUCT-none` links continue selecting that product after its curve is imported. Source images, article documents, red duty point, axis guides, curve colour and PDF change together with selection. The knowledge-base guide now explains full-catalogue coverage and the two source levels. Existing news publication dates are unchanged.

## Reproduction and release

Run workflow `Server Artisan`, task `audit-pump-graphs`. Its downloadable report contains only public card identities, graph URLs/SHA, technical facts and document URLs; no prices, customers or credentials. Install the offline tool dependencies from `tools/pumps/requirements.txt` in an isolated environment, then:

```
python tools/pumps/download_catalog_graphs.py public-graph-catalog.json images
python tools/pumps/digitize_catalog_graphs.py public-graph-catalog.json images readings --workers 2
python tools/pumps/label_catalog_graphs.py readings images labels
python tools/pumps/build_graph_manifest.py public-graph-catalog.json readings labels reviewed.jsonl
```

After deployment/migration:

```
php artisan pumps:import-catalog-graphs database/data/pump-catalog-graphs-2026-12-14.jsonl
php artisan pumps:import-catalog-graphs database/data/pump-catalog-graphs-2026-12-14.jsonl --apply
```

JSONL is read twice in bounded memory; writes are one transaction. Repeating the import updates the same graph rows. It changes only `pump_catalog_graphs`; prices, stocks, products, existing manufacturer curves, orders and messages are untouched.

## Automatic updates

`pump-graph-sync.yml` runs on main every 15 minutes (GitHub scheduling can delay a run) and can also be dispatched manually. It scans own public files and product identities on the server, exports at most 50 changed bindings, and runs the existing offline parser in an isolated Python runner. No Python installation is needed on the shop server. No customer data, prices, partner endpoints or private documents are exported. Unchanged images do not invoke OCR; exact-SHA geometry can be reused, but another SKU's frequency, speed or installation facts cannot.

`pumps:sync-catalog-graphs --export` publishes the bounded public batch to `storage/app/pumps/auto-pending.json`. The worker writes `auto-results.jsonl`; `--apply` locks each current product and rechecks identity, type, primary graph URL and SHA token before invoking the checked importer. A changed product is skipped independently. Network failures are retried next run. Unsupported charts are persisted as review once per source revision; old curves are not used. No extrapolation or heating-formula fallback is introduced. Source changes detected outside Eloquent (SQL imports or replaced files) are covered by the full scan. Identical bytes with a changed mtime are rebound without OCR.

The final Q–H graph in the card is primary. A dimension drawing never supersedes it. The admin has a compact status, existing drawing links and upload for PNG/JPEG/WebP up to 20 MB. The currently supported chart reader still requires readable standard layout, Q in m³/h, H in metres and consistent ticks. Other layouts need review. Deleting the graph invalidates the source immediately. An explicit replacement also suppresses fallback to the old manufacturer attestation, without deleting its record; re-attestation is a separate reviewed action.

Operational check: `pumps:sync-catalog-graphs --status`. Only aggregate counters are emitted in Actions logs. Worker concurrency is serialized; product changes during recognition cannot overwrite a newer graph. To pause the automation, disable only the `Automatic pump graph refresh` workflow; no other schedules are affected.

## Compact selector and speed families

One product occupies one result card. The best matching speed is selected initially; the other exact, frequency-matched variants remain available through buttons above the chart, including a speed that does not supply enough head. All curves stay within their own solid domains, the selected line is emphasized, and the same requested Q/H point is retained. A saved variant URL and its exact PDF remain valid. Pagination counts products rather than duplicate speed cards.

Duty sorting now compares reasonable mathematical passes before oversized passes, independently of whether a catalogue image or reviewed manufacturer source supplied the points. Source certainty is still explicitly shown and breaks a hydraulic tie, but cannot promote a +60 m oversized pump above a nearby +0.3 m image curve for a 3 m requirement. Unknown frequency is never certified. Price and confirmed-stock sorts remain explicit options.

Visible filters use only stated product specs, relevant structured attribute values or the exact variant's installation data: purpose, execution, mounting length (mm), DN, connection, casing material, control, power range, brand and supply. Conflicting/unknown technical values do not satisfy a filter. Additional controls select mathematical passes or reviewed passports, limit nonnegative head reserve in metres, or require confirmed stock. Arbitrary percentage matching and allowance bands are not introduced. Existing orientation/inlet/outlet/units URLs remain supported.

An explicit “Показывать IMP PUMPS” toggle is available. It defaults off for circulation and on for other pump types. Choosing the IMP brand or opening an old exact IMP variant URL keeps that model visible; a saved link to another brand does not enable IMP. All retail prices and public availability continue to come from the same product resolvers.

The hydraulic default is `passes`: only products with at least one adequate curve at the requested Q/H are counted, sorted and paginated. Catalogue-image mathematical passes retain their frequency/execution caveat; uncertain readings, insufficient head, outside-domain points and missing curves are excluded. “Показать все” explicitly sets `hydraulic=all`, preserving other filters, sorting and units; toggling it refreshes the GET results immediately. Explicit old `hydraulic=all`, `passes` and `verified` links remain supported. Without Q/H, the default prompts for inputs instead of implying a match; the all mode can still browse the catalogue. Speed comparison remains available for an eligible product.

## Validation

- Synthetic image tests exclude both dashed extensions and reject wrong units, inconsistent OCR ticks and wrong SHA.
- PHP tests cover every pump type, exact image identity, known frequency mismatch, replaced files, outside/insufficient head, matching documents/PDF, JSONL rollback/idempotence, the entire 3,779-card manifest and original article goldens.
- Regression checks retain the circulation calculation, catalogue filters and B2B selection behavior.
- Browser: 1440 px desktop and 390 px mobile, UNIPUMP circulation/speed variants, borehole selection, full-section pagination preserving inputs, matching source/documents and zero horizontal mobile overflow. Old three manufacturer records still win over their catalogue-image counterparts.
- Isolated full-catalogue SQLite preview uses public identities/images and omits retail prices. Local ranking measured approximately 1.3 seconds / 38 SQL queries; this is a development measurement, not a production latency promise.
