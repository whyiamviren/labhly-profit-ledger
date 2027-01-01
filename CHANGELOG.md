# Changelog

All notable changes to this project are documented here. Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versioning: [SemVer](https://semver.org/).

## [1.1.0]: 2027-01-01

### Added
- CSV import of product costs (Profit > Costs > Import and export): match by product ID or SKU; comma, semicolon or tab separated; amounts like `1,299.50`, `1.299,50` or `₹450`; preview of every change before anything is saved; blank cells never clear a cost; up to 2,000 rows (2 MB) per file.
- Optional backfill during import: for products that never had a cost, the imported cost is also used for past orders. Recorded as a separate `estimated` history interval (source `backfill`), audit-logged, and followed by a re-analysis of orders.
- CSV export of all products and variations with their current cost (round-trips into the import).
- Cost column on the WooCommerce Products list (cost and margin at the current price; missing costs and variation coverage) and a Quick Edit cost field. The field only saves after the script has loaded the current value, so a failed script cannot clear a cost.
- Order profitability: "Loss-making orders" and "Margin below N%" filters, red and amber row highlighting, matching CSV export, and a dashboard note with the number of loss-making orders in the period.
- Setting: low-margin level (default 10%).
- WordPress.org Live Preview: `.wordpress-org/blueprints/blueprint.json`, built by `bin/build-blueprint.py` from `dev/playground/demo-data.php`.
- Dev: `labhly-dev.php?do=screens` renders every Labhly screen as admin and reports PHP errors.

### Verified
- 41 engine tests (bcmath and integer backends) and 122 integration tests pass, on WooCommerce 11.3.2 and 11.4.2.
- Quick Edit save checked end to end on the Products list; CSV upload, preview and cancel checked on the Costs screen.
- Plugin Check: "No errors found".
- Live Preview blueprint runs in WordPress Playground and opens on a filled dashboard.

## [1.0.0]: 2026-12-28 (first release on WordPress.org)

### Changed
- Renamed to Labhly Profit Ledger for WooCommerce (slug `labhly-profit-ledger`) after the WordPress.org plugin review.
- Chart.js updated to 4.6.3.
- Report output is passed through `wp_kses()` with an explicit list of allowed tags.

### Added
- Profit dashboard: revenue, net profit, total costs, net margin and orders cards; performance chart (revenue and costs bars, net profit and margin lines; daily, weekly or monthly); cost breakdown donut; profit statement; compare with the previous period or the same period last year.
- Order, product, missing-cost and expense reports with CSV export (formula-injection safe).
- Product and variation cost fields, bulk cost editor, cost history.
- Gateway fee and shipping cost rules with actual per-order overrides.
- Expense manager with double-counting guard.
- Background order analysis on Action Scheduler; HPOS and legacy storage.
- Cost/profit meta stripped from WooCommerce REST responses.

### Changed
- Renamed from the working name WooProfitIQ (WordPress.org trademark rules).
- All database queries use prepared statements with %i identifiers.
- Amount-only refund tax split computed without an intermediate rounded ratio.

### Verified
- 41 engine tests + 79 integration tests pass on legacy storage and on HPOS.
- Identical figures on legacy and HPOS storage (to 6 decimals).
- Real block-checkout order captured automatically.
- Plugin Check: "No errors found" (all categories, errors and warnings).

## [Unreleased]

### Added
- Phase 0 documentation: AGENTS.md, PRD, architecture, database schema, financial calculation specification with acceptance fixtures F1–F12, REST API design, security design, roadmap with implementation checklist, test plan, release checklist, decision register (D-01 … D-18).

### Notes
- No plugin code yet. Product name and slug are provisional pending decision D-01 (trademark conflict with "Woo").
