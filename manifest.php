<?php
return [
    'pluginVersion' => 'v1.1.6',
    'pluginName' => 'zenX Inventory Updater',
    'pluginDescription' => 'One combined inventory module for Zen Cart: bulk stock, price and status editing (filter by search, manufacturer, category and stock level; POSM variant stock with parent resync; bulk adjust on checked rows); a Maintenance tab for barcode assignment (with duplicate check), In Store vs Ships from Vendor, shipping tag and stock location, missing-barcode / in-store-zero / drop-ship filters and quick count; scan-to-count by barcode/model/variant model; CSV export and import with a dry-run preview before anything is written; full audit trail of every change with one-tap undo. Encapsulated, no core edits. Replaces the separate zenX Inventory Maintenance plugin — disable/uninstall that one after installing this.',
    'pluginAuthor' => 'zenX',
    'pluginId' => 0,
    'zcVersions' => ['v200', 'v201', 'v210', 'v221', 'v222', 'v223'],
    'changelog' => 'v1.1.6 2026-12-23: Zen Cart 2.0.0-2.2.3 compatibility: installer configuration key/group writes wrapped for 2.0.0 (no ScriptedInstallHelpers) and 2.0.1 (string-title addConfigurationGroup signature). Maintenance tab no longer assumes a products.vendor column (not core on any 2.x); it is used only when present, like the other optional columns. No settings or data changes. v1.1.5 2026-12-21: admin layout cleanup — How It Works help, unsaved-changes warning, sticky Maintenance save bar; v1.1.4 2026-12-20: stray D arc above Find products really fixed — core admin stylesheet sets form{display:inline}, so the Find panel form border drew only a rounded arc; panel forms are now display:block. v1.1.4 2026-12-20: Maintenance stray D outline above Find products fixed (hidden form inputs force-hidden) and dark-mode field labels (Search/Category/etc.) now near-white via CSS — the label text spans were missed before. v1.1.2 2026-12-20: Maintenance save bar no longer sticky — it was overlapping panels while scrolling, leaving stray rounded-corner shapes peeking out. v1.1.1 2026-12-20: Maintenance tab dark-aware: labels near-white on dark panels in admin dark mode (was forced #111111), light mode unchanged. v1.1.0 2026-12-20: combined with zenX Inventory Maintenance as a Maintenance tab (barcode, In Store/drop-ship, shipping tag, stock location, quick count, legacy cmd=inventory redirect); one Catalog menu entry. v1.0.0 2026-12-20: initial release.',
    'github_repo' => '',
    'pluginGroups' => [],
    'removesOldVersions' => true,
];
