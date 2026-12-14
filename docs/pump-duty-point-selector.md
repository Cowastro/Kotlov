# Pump duty-point selector — first version

## Scope and review

Standalone `/tools/pump-selector?tip=monoblock` (also `multistage`, `circulation`, `borehole`, `drainage`, `stations`, `surface`). Existing category URLs, independent-maximum filters, circulation formulas and selection saves remain intact. Entry links are added to the existing pump picker and circulation calculator. No external partner code, catalogue, images or private endpoints were copied. The partner selection page redirects to authentication; layout was interpreted from the supplied screenshot.

Desktop: inputs / selected curve / exact-variant documents, then compact candidate cards with catalogue thumbnails and minimal specs. Mobile ≤700 px: input → results → curve → documents; selecting a card scrolls to its graph. Candidate identity is product + curve record; graph, document links and PDF all switch together. Sorting: duty-point status and smallest positive margin (large excess penalized), public retail price, confirmed availability. No percentage match score.

Only multistage and monoblock/inline have Q–H confirmation in this version. Other types show catalogue facts and link back to their existing filters. Circulation calculation remains at `/tools/circulation-pump-calculator`; industrial “Рассчитать” explains the required system data instead of misusing heating formulas. It does not purport to calculate an industrial system from area or thermal power.

## Hydraulic rules

Internal units: m³/h, metres of water. 300 l/min = 18 m³/h. Water conversion: 1 bar = 100000/(1000×9.80665) metres. Other liquids require a separate calculation.

Curve data must be paired, finite, nonnegative, strictly increasing in Q, 2–500 points. Piecewise linear interpolation only between verified points, including endpoints. No extrapolation. Independent maxima do not confirm a duty point. Statuses: passes at Q, insufficient H, outside curve range, no reliable curve. A point within 5% of a curve endpoint is flagged; surplus > max(10 m, 25% of required H) is flagged for regulation review. These thresholds are review hints, not manufacturer operating limits or an efficiency / BEP assessment.

Attestation binds product ID, brand ID, exact SKU and product name (hash), version, frequency, speed and optional impeller. A changed SKU/name/brand invalidates the association. Multiple versions appear as separate candidates; no neighbouring model or 60 Hz curve is substituted for 50 Hz. Installation filters use attested variant facts (or unambiguous catalogue voltage); missing facts cannot pass a requested filter. Hydraulic passage does not confirm mounting, PN, motor, temperature, liquid suitability, NPSH or continuous operating range.

## Source import

Additive migration: `2026_12_14_120000_create_pump_performance_curves_table.php`. No catalogue prices, stocks or customer data are changed. There is deliberately no automatically populated manufacturer curve dataset. Existing TSK exports are not treated as a curve source.

Prepare a reviewed JSON array using a permitted public manufacturer passport / agreed import. A human must establish source authenticity, exact variant and permission; the CLI validates structure and identity, not the truth of a PDF. Do not feed scraped partner selection output into it.

```json
[
  {
    "product_id": 123,
    "brand": "EXACT EXISTING BRAND",
    "sku": "EXACT EXISTING SKU",
    "version": "Exact execution / impeller revision",
    "frequency_hz": 50,
    "speed_rpm": 2900,
    "impeller_mm": 250,
    "points": [[10, 75], [20, 60]],
    "source_url": "https://manufacturer.example/passport.pdf",
    "source_revision": "passport revision and issue date",
    "source_page": "page 12, curve label",
    "source_kind": "manufacturer",
    "installation": {
      "voltage": "380", "power_kw": 5.5,
      "orientation": "horizontal", "inlet": "DN50", "outlet": "DN32",
      "connection": "flanged"
    },
    "documents": [
      {"title": "Exact SKU passport", "url": "https://manufacturer.example/passport.pdf", "redistributable": true, "rights": "Permission or public redistribution basis"}
    ]
  }
]
```

The example is a schema illustration, not real manufacturer data. Q points in m³/h and H in m; already normalize the permitted source before import. Keep exact source revision/page. Omit installation values and documents that are not established. Source links must be HTTPS. Document links require explicit rights; no remote files are downloaded or bundled by this implementation. Runtime also rejects missing document rights and unsafe URLs.

```sh
php artisan pumps:import-curves /path/reviewed-curves.json
php artisan pumps:import-curves /path/reviewed-curves.json --apply
```

Default is dry run. All rows validate before an atomic write. Reimport of the same product/version/frequency/speed/impeller updates its record. Record `verified_at` denotes import/reviewer attestation time. The PDF report includes exact SKU/version, paired points, source/revision, units and assumptions; remote resource fetching is disabled. Outside-range reports stay unconfirmed.

## Local demonstration

Use only a separate local SQLite DB named `storage/app/pump-selector-demo.sqlite`, `APP_ENV=local`, array cache/mail and a local URL. Never copy production credentials. Run migrations against that DB, then:

```sh
php artisan db:seed --class=PumpSelectorDemoSeeder
php artisan serve --host=127.0.0.1 --port=8137
```

Seeder allows only the exact local SQLite demo file, SQLite :memory: tests, or isolated testing-environment MySQL databases whose names end in _test. It refuses production and other database paths. Demo curves are never trusted in production. Every synthetic candidate is labelled. No real manufacturer images are invented: thumbnails use the catalogue accessor, with the existing placeholder when no image is assigned.

In this Windows worktree shared read-only vendor dependencies need a worktree-first App/Tests/Database autoloader (local ignored bootstrap in `storage/app/pump-bootstrap.php`), used by `pump-artisan.php`, `pump-router.php`, `pump-run-tests.php`. The separate preview is `http://127.0.0.1:8137/tools/pump-selector?tip=monoblock&q=18&h=62&run=1`. All demo data and environment/bootstrap files are ignored, not committed.

## Validation and limits

Acceptance fixtures: H(18)=63 → +1 m, H(18)=76 → +14 m, high independent Qmax/Hmax with actual H(18)=55 → insufficient; missing curve / outside points → unconfirmed. Exact identity/frequency, malformed pairs, units, document rights, PDF, sort ordering and private-price exclusion are tested. Existing circulation/save and catalogue tests are retained.

Browser verified: desktop 1440 px and mobile 390×844, no horizontal overflow; monoblock card selection changes H and exact-variant document identity; outside-range state; multistage form submits 300 l/min and shows 18 m³/h. No JS errors observed in these interactions. Final thumbnail pass verified six catalogue image elements, loaded 56×56 images, compact specs and no overflow at 390 px. Demo products use the existing placeholder; real products use their own catalogue image. Full stock freshness/availability is resolved using the existing public resolver with eager-loaded supplier channels, not a bare imported stock flag. At most 600 products are evaluated per type/brand with an explicit truncation notice; partition/search further before deploying to a larger category.

## Second stage

1. Reviewed permitted manufacturer curve dataset for actual saleable SKUs, operating range/BEP/NPSH/PN and source audit UI. Until imported, actual products correctly remain unconfirmed.
2. Explicit save of this Q–H snapshot (including source/variant revision) into existing B2B selection with ownership/revision checks, and explicit creation of a draft quote. No send/order side effects. Existing circulation saves remain working.
3. Permission-checked ZIP assembly for exact-SKU documents; no ZIP claim in v1. Industrial system calculation only once required hydraulic inputs and validated methods are agreed.

No deployment or merge is part of this task.

## Release publications

The companion migration prepares an unpublished, undated announcement `novyy-podbor-nasosov-qh-kotlov` in the existing “Новости KOTLOV” category. It does not publish on migration, overwrite an existing article or delete editorial history on rollback. At release, open “Контент → Новости и статьи”, review the draft, enable “Опубликовано” and set the actual publication date after the selector is available.

The knowledge guide `/baza-znaniy/podbor-nasosa-po-rabochey-tochke` follows the existing static knowledge-base architecture. Its card is included in knowledge-base search and tags, and it ships together with the selector code. Both materials link to the new tool and existing heating calculator and explicitly explain missing curves and mounting checks. No announcements are sent and no production posts are changed by this branch.

Authorized release: merge only after checks, run the standard deploy-safe workflow, verify the live selector and guide, then run `php artisan pumps:selector-release --publish-news` to publish only the prepared announcement. Without the flag this command is read-only and reports deployed Git revision/readiness. Repeating publication preserves the existing publication date.

## Existing product graphs and drawings

The selector also reads the selected product’s already-public `drawings` and `documents`. A labelled graph image is displayed in the main panel when no verified numerical curve is available; dimensions and document links appear alongside it. The status then says “График есть · расчёт не подключён”, never that the image is missing. Raw images do not generate Q/H points, margins, a point overlay or a calculation PDF. Their execution/frequency must be checked separately. Numerical curves remain exact-SKU/variant/frequency bound. Images use existing local/public catalogue assets, without copying additional partner assets or calling partner curve endpoints. Unsafe image/document URLs are excluded, and a dimension drawing is not labelled a hydraulic graph.

Verified locally with the public WELLMIX TG 32-18/2T card: the existing graph and four drawings load, full-size graph link is present, and the 390px mobile layout has no horizontal overflow. Focused selector/hydraulics/publication suite: 13 tests / 101 assertions.


## Reviewed numerical curves · 2026-12-14

The checked-in manifest `database/data/pump-reviewed-curves-2026-12-14.json` contains three exact articles, not a bulk conversion of catalogue pictures:

| SKU | Manufacturer article / execution | Source | Digitized Q range | Head reading uncertainty |
| --- | --- | --- | --- | --- |
| KOTLOV-004011 | WELLMIX 12019998 · TG32-18/2T BQQE, 50 Hz, 2900 rpm | wellmix-pump.ru exact datasheet, p. 1 | 0–12.4 m³/h | ±0.3 m |
| KOTLOV-024598 | WELLMIX 12019959 · TG65-61/2T BQQE, 50 Hz, 2900 rpm | wellmix-pump.ru exact datasheet, p. 1 | 0–69.5 m³/h | ±0.6 m |
| KOTLOV-026712 | PURITY 100590581 · PTD65-51G/2 (N), 400/690 V, 50 Hz; datasheet heading 3000 rpm | cnPurity.ru public exact-article leaflet, p. 3 | 0–99.5 m³/h | ±0.7 m |

`docs/pump-curve-digitization-2026-12-14.json` records pixel calibration, sampled centres and pairs. Each manifest entry pins the PDF SHA256, exact catalogue name, own SKU and manufacturer article already present in its graph filename. Review used extracted original images for TG32 and PURITY, and a 2200 px Poppler render for TG65; axes were calibrated independently, curve centres sampled and the overlay visually checked. Sample endpoints stop inside the plotted domain. Uncertainty conservatively includes line thickness, pixel calibration, rounding and interpolation; it is **not** an ISO/manufacturer pump tolerance. A positive or negative margin within that reading uncertainty is unconfirmed. No +8% allowance, curve extension, adjacent article or old-family substitution is applied.

PURITY's older general 50 Hz catalogue has a different PTD65-51G/2 curve and is **not** the source for article 100590581 (N). Its exact leaflet also gives an optimal flow band 30–62.5 m³/h. That is noted in the selector and PDF; the Q18/H62 example is preliminary and falls outside that optimal band. The source sheet's nominal table and plotted curve are not interchangeable. The manufacturer WELLMIX sheet gives approximately H62.7 at Q18 for TG65; the selector must not replace it with a partner screenshot's H63.7.

No source PDFs or partner graphical assets were copied into the repository. Links refer to public manufacturer/distributor documents; existing shop drawings and article documents remain available. No guest receives purchase/partner prices. Source notes and checksums are retained in the calculation PDF.

After deploying the migration, validate then explicitly apply:

```
php artisan pumps:import-curves database/data/pump-reviewed-curves-2026-12-14.json
php artisan pumps:import-curves database/data/pump-reviewed-curves-2026-12-14.json --apply
```

Import is atomic and repeatable and changes only `pump_performance_curves`. An exact name/SKU/brand or matched graph article change blocks import for review. Reviewed `pump_type` allows the PURITY In-Line card to participate despite its legacy circulation category; product URLs/categories stay unchanged. Reviewed candidates are loaded before the 600-product cap.

Regression: the selector previously eagerly loaded `supplier.latestChannelTransition`, but `Product::supplier()` returns a legacy `User`. With a non-null supplier account (e.g. WILO circulation cards), this raised `RelationNotFoundException`. Load the account itself; supplier channel transitions remain on the actual Supplier models loaded through `withSupplierChannels()`.

Browser checks: 1440 px desktop and 390 px mobile, red duty point/dashed guides, exact source/documents changing with card selection, no horizontal overflow on mobile, TG32 outside range, PURITY's uncertain +0.6 m result. Synthetic demos remain separate. The remaining catalogue pictures require individual exact-article review/import; they do not automatically become numeric curves.
