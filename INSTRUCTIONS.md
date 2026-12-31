# zenX Inventory Updater v1.1.8
One combined inventory module: bulk stock, price and status editing,
a Maintenance tab (barcode, In Store / drop-ship, shipping tag, stock
location), scan-to-count, CSV import/export and a full audit trail.
Encapsulated plugin, no core edits. This replaces the separate
zenX Inventory Maintenance plugin — disable/uninstall that one after
installing this; the Maintenance tab keeps its page, filters and audit.
Requires Zen Cart 2.0.0 through 2.2.3.

## Features
- **Bulk edit**: filter by search (model/name/barcode), manufacturer,
  category, status and stock level (in / out / low / negative); edit
  quantity, price, status and call-for-price inline; only changed rows write.
- **Variant stock**: products with POSM attribute stock show per-variant
  quantities; saving a variant resyncs the parent quantity from the
  variant total, and parent/variant mismatches are flagged.
- **Bulk adjust**: quantity set/delta, price percent/set, activate/deactivate
  on checked rows.
- **Maintenance tab**: search by name/model/MPN/barcode with category,
  manufacturer, low-stock, In Store-but-qty-0, drop-ship and
  missing-barcode filters; product cards with image and barcode graphic;
  edit quantity, barcode (duplicate barcodes refused), In Store vs
  Ships from Vendor, shipping tag (dropdown of existing tags, or type a
  new one), stock location and active status; bulk-fill location/qty/tag
  on selected rows; quick count (set/add/subtract) when a scan matches
  one product. Prices display-only on this tab. Old `cmd=inventory`
  links redirect here.
- **Scan count**: scan a barcode, model or variant model; set or add to
  stock; session count log; scanner-friendly autofocus.
- **CSV**: export the current filter; import model/barcode + quantity/price/
  status with a dry-run preview — nothing writes until you click Apply.
  Rows matching zero or multiple products are skipped and listed.
- **Audit**: every change records old → new, source, admin, reason and batch.
  One-tap undo, refused if the value changed again since.
- **Settings**: enable/disable, allow price edits, allow CSV import,
  require a reason, show/hide the row-color legend, low-stock
  threshold, rows per page. Row colors: red = out of stock (0),
  yellow = low (above 0, at or below the threshold), stronger red =
  negative, blue = variant row; a legend sits above the table and
  colored rows carry a hover tooltip.

## Install
Admin > Modules > Plugin Manager > zenX Inventory Updater > Install.
Then Catalog > zenX Inventory Updater.

## Uninstall
Plugin Manager uninstall removes the admin pages and settings. The audit
tables `zenx_inventory_audit` and `zenx_inventory_maintenance_audit` are
retained on purpose; to purge them manually:
`DROP TABLE zenx_inventory_audit, zenx_inventory_maintenance_audit;`
(add your DB prefix if you use one).

## v1.1.5 (2026-12-21)

admin layout cleanup — How It Works help, unsaved-changes warning, sticky Maintenance save bar. Layout only — no settings, data or behavior changes.

## v1.1.6 (2026-12-23)

Zen Cart 2.0.0-2.2.3 compatibility: installer configuration key/group writes wrapped for 2.0.0 (no ScriptedInstallHelpers) and 2.0.1 (string-title addConfigurationGroup signature). Maintenance tab no longer assumes a products.vendor column (not core on any 2.x); it is used only when present, like the other optional columns.


## v1.1.7 (2026-12-30)

- Direct-access guards: opening a plugin PHP file by its web address now shows "Illegal Access" instead of a server error.

## v1.1.8 (2026-12-30)

- Row-color legend above the bulk-edit table: Out of stock (0), Low
  stock (at or below the Low stock threshold), Negative, Variant —
  with swatches matching the row colors in light and dark mode.
- Hover tooltips on colored rows say what the color means.
- Dark-mode row colors are now defined by the module: out of stock
  reads red instead of the brownish tone the admin skin produced.
- New setting: Show Row-Color Legend (default On), in Settings with
  the default shown beside every field.
