<?php
if (!defined('IS_ADMIN_FLAG') && !is_file('includes/application_top.php')) { die('Illegal Access'); }
/**
 * zenX Inventory Updater — admin.
 * Bulk stock/price/status, scan-to-count, CSV import/export with
 * preview, audit trail with undo. Original code.
 */
require 'includes/application_top.php';
require_once __DIR__ . '/includes/classes/ZenxInventoryUpdaterManager.php';

function ziu_e($v) { return ZenxInventoryUpdaterManager::e($v); }
function ziu_url($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8', false); }
$adminId = isset($_SESSION['admin_id']) ? (int)$_SESSION['admin_id'] : 0;
$adminName = trim((string)($_SESSION['admin_name'] ?? ''));
if ($adminName === '' && $adminId > 0) {
    $ar = $db->Execute("SELECT admin_name FROM " . DB_PREFIX . "admin WHERE admin_id = " . $adminId);
    if (!$ar->EOF) $adminName = trim((string)$ar->fields['admin_name']);
}
if ($adminName === '') $adminName = 'Admin #' . $adminId;
$tab = (string)($_GET['tab'] ?? 'bulk');
if (!in_array($tab, ['bulk', 'scan', 'csv', 'audit', 'settings'], true)) $tab = 'bulk';
$action = (string)($_GET['action'] ?? '');
$requireReason = ZenxInventoryUpdaterManager::setting('ZENX_INVENTORY_UPDATER_REQUIRE_REASON', 'false') === 'true';
$allowPrice = ZenxInventoryUpdaterManager::setting('ZENX_INVENTORY_UPDATER_ALLOW_PRICE', 'true') === 'true';
$allowCsv = ZenxInventoryUpdaterManager::setting('ZENX_INVENTORY_UPDATER_ALLOW_CSV', 'true') === 'true';
$lowStock = max(0, (int)ZenxInventoryUpdaterManager::setting('ZENX_INVENTORY_UPDATER_LOW_STOCK', '5'));
$showLegend = ZenxInventoryUpdaterManager::setting('ZENX_INVENTORY_UPDATER_SHOW_LEGEND', 'true') === 'true';
$pageSize = min(200, max(10, (int)ZenxInventoryUpdaterManager::setting('ZENX_INVENTORY_UPDATER_PAGE_SIZE', '50')));

$filters = [
    'q' => (string)($_GET['q'] ?? ''),
    'manufacturer_id' => (int)($_GET['manufacturer_id'] ?? 0),
    'category_id' => (int)($_GET['category_id'] ?? 0),
    'status' => (string)($_GET['status'] ?? '1'),
    'stock' => (string)($_GET['stock'] ?? 'all'),
    'sort' => (string)($_GET['sort'] ?? 'name'),
    'call_only' => !empty($_GET['call_only']),
];
$filterQuery = http_build_query(array_filter($filters, fn($v) => $v !== '' && $v !== 0 && $v !== false));

function ziu_redirect(string $params): void
{
    zen_redirect(zen_href_link(FILENAME_ZENX_INVENTORY_UPDATER, $params));
}

// CSV export (GET, read-only).
if ($action === 'export') {
    $rows = ZenxInventoryUpdaterManager::exportRows($filters, 10000);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="zenx-inventory-' . date('Ymd-His') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['model', 'barcode', 'name', 'manufacturer', 'quantity', 'price', 'cost', 'status']);
    foreach ($rows as $r) {
        fputcsv($out, [$r['products_model'], $r['products_barcode'] ?? '', $r['products_name'],
            $r['manufacturers_name'] ?? '', $r['products_quantity'],
            number_format((float)$r['products_price'], 2, '.', ''),
            isset($r['products_cost']) ? number_format((float)$r['products_cost'], 2, '.', '') : '',
            (int)$r['products_status']]);
    }
    fclose($out);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['securityToken']) || !isset($_SESSION['securityToken'])
        || $_POST['securityToken'] !== $_SESSION['securityToken']) {
        $messageStack->add_session('Security token mismatch', 'error');
        ziu_redirect('tab=' . $tab);
    }
    $reason = trim((string)($_POST['reason'] ?? ''));
    $reasonMissing = $requireReason && $reason === ''
        && in_array($action, ['bulk_save', 'bulk_adjust', 'scan_save', 'csv_apply'], true);
    if ($reasonMissing) {
        $messageStack->add_session('A reason is required (Settings: Require Change Reason). Nothing was changed.', 'error');
        ziu_redirect('tab=' . $tab . ($filterQuery ? '&' . $filterQuery : ''));
    }
    if (!ZenxInventoryUpdaterManager::enabled() && $action !== 'settings') {
        $messageStack->add_session('zenX Inventory Updater is turned off in Settings.', 'error');
        ziu_redirect('tab=settings');
    }

    if ($action === 'settings') {
        $boolKeys = ['ZENX_INVENTORY_UPDATER_ENABLED', 'ZENX_INVENTORY_UPDATER_ALLOW_PRICE',
            'ZENX_INVENTORY_UPDATER_ALLOW_CSV', 'ZENX_INVENTORY_UPDATER_REQUIRE_REASON',
            'ZENX_INVENTORY_UPDATER_SHOW_LEGEND'];
        foreach ($boolKeys as $key) {
            if (!isset($_POST[$key])) continue;
            $val = trim((string)$_POST[$key]) === 'true' ? 'true' : 'false';
            $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value = '$val',"
                . " last_modified = NOW() WHERE configuration_key = '$key'");
        }
        foreach (['ZENX_INVENTORY_UPDATER_LOW_STOCK', 'ZENX_INVENTORY_UPDATER_PAGE_SIZE'] as $key) {
            if (!isset($_POST[$key])) continue;
            $val = (string)max(0, (int)$_POST[$key]);
            $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value = '$val',"
                . " last_modified = NOW() WHERE configuration_key = '$key'");
        }
        $messageStack->add_session('zenX Inventory Updater settings saved', 'success');
        ziu_redirect('tab=settings');
    }

    if ($action === 'bulk_save') {
        $batch = ZenxInventoryUpdaterManager::newBatch();
        $changed = 0; $products = 0;
        $qtys = is_array($_POST['qty'] ?? null) ? $_POST['qty'] : [];
        $prices = is_array($_POST['price'] ?? null) ? $_POST['price'] : [];
        $statuses = is_array($_POST['status'] ?? null) ? $_POST['status'] : [];
        $calls = is_array($_POST['call'] ?? null) ? $_POST['call'] : [];
        foreach ($qtys as $pid => $qty) {
            $pid = (int)$pid;
            if ($pid <= 0) continue;
            $n = ZenxInventoryUpdaterManager::applyChanges($pid, [
                'quantity' => $qty,
                'price' => $prices[$pid] ?? null,
                'status' => $statuses[$pid] ?? null,
                'call' => $calls[$pid] ?? null,
            ], 'bulk', $reason, $adminId, $adminName, $batch);
            if ($n) { $changed += $n; $products++; }
        }
        $variantQtys = is_array($_POST['variant_qty'] ?? null) ? $_POST['variant_qty'] : [];
        foreach ($variantQtys as $posId => $qty) {
            if (!is_numeric($qty)) continue;
            $n = ZenxInventoryUpdaterManager::applyVariantQty((int)$posId, (float)$qty,
                'bulk', $reason, $adminId, $adminName, $batch);
            if ($n) $changed += $n;
        }
        if ($changed) ZenxInventoryUpdaterManager::finishBatch();
        $messageStack->add_session($changed
            ? "Saved: $changed change(s) across $products product(s). Batch $batch — see Audit tab to undo."
            : 'No changes to save.', $changed ? 'success' : 'caution');
        ziu_redirect('tab=bulk' . ($filterQuery ? '&' . $filterQuery : '')
            . '&page=' . max(1, (int)($_POST['page'] ?? 1)));
    }

    if ($action === 'bulk_adjust') {
        $ids = array_map('intval', is_array($_POST['checked'] ?? null) ? $_POST['checked'] : []);
        $mode = (string)($_POST['adjust_mode'] ?? '');
        $value = (float)($_POST['adjust_value'] ?? 0);
        if (!$ids || !in_array($mode, ['qty_set', 'qty_delta', 'price_pct', 'price_set', 'status_on', 'status_off'], true)) {
            $messageStack->add_session('Check at least one product and pick an adjustment.', 'error');
            ziu_redirect('tab=bulk' . ($filterQuery ? '&' . $filterQuery : ''));
        }
        $batch = ZenxInventoryUpdaterManager::newBatch();
        $changed = 0;
        foreach ($ids as $pid) {
            if ($pid <= 0) continue;
            $cur = $db->Execute("SELECT products_quantity, products_price FROM " . DB_PREFIX
                . "products WHERE products_id = $pid");
            if ($cur->EOF) continue;
            $changes = [];
            if ($mode === 'qty_set') $changes['quantity'] = $value;
            elseif ($mode === 'qty_delta') $changes['quantity'] = (float)$cur->fields['products_quantity'] + $value;
            elseif ($mode === 'price_pct') $changes['price'] = round((float)$cur->fields['products_price'] * (1 + $value / 100), 2);
            elseif ($mode === 'price_set') $changes['price'] = $value;
            elseif ($mode === 'status_on') $changes['status'] = 1;
            elseif ($mode === 'status_off') $changes['status'] = 0;
            $changed += ZenxInventoryUpdaterManager::applyChanges($pid, $changes,
                'bulk_adjust', $reason, $adminId, $adminName, $batch);
        }
        if ($changed) ZenxInventoryUpdaterManager::finishBatch();
        $messageStack->add_session("Bulk adjust done: $changed change(s). Batch $batch — see Audit tab to undo.",
            $changed ? 'success' : 'caution');
        ziu_redirect('tab=bulk' . ($filterQuery ? '&' . $filterQuery : '')
            . '&page=' . max(1, (int)($_POST['page'] ?? 1)));
    }

    if ($action === 'scan_save') {
        $pid = (int)($_POST['products_id'] ?? 0);
        $posId = (int)($_POST['pos_id'] ?? 0);
        $mode = (string)($_POST['scan_mode'] ?? 'set');
        $value = (float)($_POST['scan_value'] ?? 0);
        $batch = ZenxInventoryUpdaterManager::newBatch();
        $changed = 0; $label = '';
        if ($posId > 0) {
            $cur = $db->Execute("SELECT products_quantity, pos_model FROM " . DB_PREFIX
                . "products_options_stock WHERE pos_id = $posId");
            if (!$cur->EOF) {
                $newQty = $mode === 'add' ? (float)$cur->fields['products_quantity'] + $value : $value;
                $changed = ZenxInventoryUpdaterManager::applyVariantQty($posId, $newQty,
                    'scan', $reason, $adminId, $adminName, $batch);
                $label = (string)$cur->fields['pos_model'] . ' now ' . $newQty;
            }
        } elseif ($pid > 0) {
            $cur = $db->Execute("SELECT products_quantity, products_model FROM " . DB_PREFIX
                . "products WHERE products_id = $pid");
            if (!$cur->EOF) {
                $newQty = $mode === 'add' ? (float)$cur->fields['products_quantity'] + $value : $value;
                $changed = ZenxInventoryUpdaterManager::applyChanges($pid, ['quantity' => $newQty],
                    'scan', $reason, $adminId, $adminName, $batch);
                $label = (string)$cur->fields['products_model'] . ' now ' . $newQty;
            }
        }
        if ($changed) ZenxInventoryUpdaterManager::finishBatch();
        $_SESSION['ziu_scan_log'] = array_slice(array_merge(
            [date('H:i:s') . ' — ' . ($label !== '' ? $label : 'nothing changed')],
            is_array($_SESSION['ziu_scan_log'] ?? null) ? $_SESSION['ziu_scan_log'] : []), 0, 20);
        $messageStack->add_session($changed ? "Count saved: $label" : 'No change (already that quantity).',
            $changed ? 'success' : 'caution');
        ziu_redirect('tab=scan');
    }

    if ($action === 'csv_preview') {
        if (!$allowCsv) {
            $messageStack->add_session('CSV import is turned off in Settings.', 'error');
            ziu_redirect('tab=csv');
        }
        if (empty($_FILES['csv_file']['tmp_name']) || !is_uploaded_file($_FILES['csv_file']['tmp_name'])) {
            $messageStack->add_session('Choose a CSV file first.', 'error');
            ziu_redirect('tab=csv');
        }
        $parsed = ZenxInventoryUpdaterManager::parseCsv($_FILES['csv_file']['tmp_name']);
        if ($parsed['error'] !== '') {
            $messageStack->add_session($parsed['error'], 'error');
            ziu_redirect('tab=csv');
        }
        $_SESSION['ziu_csv_rows'] = $parsed['rows'];
        $_SESSION['ziu_csv_name'] = (string)($_FILES['csv_file']['name'] ?? 'import.csv');
        ziu_redirect('tab=csv&preview=1');
    }

    if ($action === 'csv_apply') {
        $rows = is_array($_SESSION['ziu_csv_rows'] ?? null) ? $_SESSION['ziu_csv_rows'] : [];
        if (!$rows) {
            $messageStack->add_session('No previewed CSV to apply — upload it again.', 'error');
            ziu_redirect('tab=csv');
        }
        $preview = ZenxInventoryUpdaterManager::previewCsv($rows);
        $batch = ZenxInventoryUpdaterManager::newBatch();
        $changed = 0; $products = 0;
        foreach ($preview as $entry) {
            if (!$entry['match'] || !$entry['changes']) continue;
            $changes = [];
            foreach ($entry['changes'] as $field => [, $new]) $changes[$field] = $new;
            $n = ZenxInventoryUpdaterManager::applyChanges((int)$entry['match']['products_id'], $changes,
                'csv', $reason !== '' ? $reason : ('CSV ' . (string)($_SESSION['ziu_csv_name'] ?? '')),
                $adminId, $adminName, $batch);
            if ($n) { $changed += $n; $products++; }
        }
        if ($changed) ZenxInventoryUpdaterManager::finishBatch();
        unset($_SESSION['ziu_csv_rows'], $_SESSION['ziu_csv_name']);
        $messageStack->add_session("CSV applied: $changed change(s) across $products product(s). Batch $batch — see Audit tab to undo.",
            $changed ? 'success' : 'caution');
        ziu_redirect('tab=audit&q=' . urlencode($batch));
    }

    if ($action === 'csv_clear') {
        unset($_SESSION['ziu_csv_rows'], $_SESSION['ziu_csv_name']);
        ziu_redirect('tab=csv');
    }

    if ($action === 'undo') {
        [$ok, $msg] = ZenxInventoryUpdaterManager::undo((int)($_POST['audit_id'] ?? 0), $adminId, $adminName);
        $messageStack->add_session($msg, $ok ? 'success' : 'error');
        ziu_redirect('tab=audit&q=' . urlencode((string)($_POST['q'] ?? '')));
    }
}

$token = ziu_e($_SESSION['securityToken'] ?? '');
?>
<!DOCTYPE html>
<html <?php echo HTML_PARAMS; ?>>
<head>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
<style>
/* v1.1.4: core admin form{display:inline} — keep module forms block so
   card borders/padding render as panels, not stray arcs. */
.ziu form{display:block}
.ziu form.ziu-filters{display:flex}
.ziu-tabs{display:flex;gap:8px;flex-wrap:wrap;margin:14px 0}
.ziu-tabs a{padding:12px 20px;border:2px solid #2b6cb0;border-radius:10px;text-decoration:none;font-size:17px;font-weight:700;color:#2b6cb0;background:#fff}
.ziu-tabs a.on{background:#2b6cb0;color:#fff}
.ziu-card{border:1px solid #ccc;border-radius:12px;padding:16px;margin:14px 0;background:#fff}
.ziu-filters{display:flex;gap:10px;flex-wrap:wrap;align-items:end}
.ziu-filters label{display:block;font-weight:700;margin-bottom:4px}
.ziu input,.ziu select{font-size:17px;padding:10px;border:1px solid #999;border-radius:8px}
.ziu table{width:100%;border-collapse:collapse}
.ziu th,.ziu td{padding:9px;border-bottom:1px solid #e2e2e2;text-align:left;vertical-align:top}
.ziu .num{width:110px;text-align:right}
.ziu .big{padding:13px 24px;font-size:18px;font-weight:700;border:0;border-radius:10px;cursor:pointer;color:#fff}
.ziu .green{background:#1e7d32}.ziu .blue{background:#2b6cb0}.ziu .gray{background:#666}.ziu .red{background:#b3261e}
.ziu .small{color:#555;font-size:13px}
.ziu .low{background:#fff3cd}.ziu .out{background:#fde8e8}.ziu .neg{background:#f8d7da;font-weight:700}
.ziu .variant{background:#e8f0fe}
.ziu table tr.low>td{background:#fff3cd}.ziu table tr.out>td{background:#fde8e8}
.ziu table tr.neg>td{background:#f8d7da;font-weight:700}.ziu table tr.variant>td{background:#e8f0fe}
.ziu-legend{display:flex;gap:8px 18px;flex-wrap:wrap;align-items:center;margin:10px 0;font-size:14px}
.ziu-legend .ziu-legend-title{font-weight:700}
.ziu-legend .ziu-legend-item{display:inline-flex;gap:7px;align-items:center}
.ziu-swatch{display:inline-block;width:22px;height:16px;border:1px solid #8a8a8a;border-radius:4px;flex:none}
body.zenx-admin-skin.zenx-dark .ziu .low,body.zenx-admin-skin.zenx-dark .ziu table tr.low>td{background:#57451a!important;color:#f8ecd0}
body.zenx-admin-skin.zenx-dark .ziu .out,body.zenx-admin-skin.zenx-dark .ziu table tr.out>td{background:#5c2329!important;color:#fbe9ea}
body.zenx-admin-skin.zenx-dark .ziu .neg,body.zenx-admin-skin.zenx-dark .ziu table tr.neg>td{background:#7a1f28!important;color:#fff;font-weight:700}
body.zenx-admin-skin.zenx-dark .ziu .variant,body.zenx-admin-skin.zenx-dark .ziu table tr.variant>td{background:#24344d!important;color:#e3edfb}
body.zenx-admin-skin.zenx-dark .ziu-swatch{border-color:#9aa7b4}
.ziu .pager{display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin:12px 0}
.ziu .pager a{padding:9px 16px;border:1px solid #2b6cb0;border-radius:8px;text-decoration:none;font-weight:700}
.ziu input[type=hidden]{display:none!important;width:0!important;height:0!important;min-height:0!important;padding:0!important;margin:0!important;border:0!important;background:transparent!important}
.zxmg-help{border:1px solid #dbe3ec;border-radius:12px;background:#fff;color:#1c2733;padding:12px 16px;margin:14px 0}
.zxmg-help>summary{cursor:pointer;font-weight:700;font-size:16px;list-style:none}
.zxmg-help>summary::-webkit-details-marker{display:none}
.zxmg-help>summary:before{content:"\25B8 ";color:#2b6cb0}
.zxmg-help[open]>summary:before{content:"\25BE "}
.zxmg-help div{margin-top:8px}
.zxmg-badge{display:inline-block;padding:3px 10px;border-radius:999px;background:#e8eef5;color:#1b3a5c;font-size:12px;font-weight:700;white-space:nowrap}
.zxmg-badge.good{background:#dff2e2;color:#14532d}
.zxmg-badge.warn{background:#fdf0d3;color:#713f12}
.zxmg-badge.bad{background:#fbe0e0;color:#7f1d1d}
.zxmg-badge.muted{background:#e5e7eb;color:#374151}
.zxmg-savebar{position:sticky;bottom:0;z-index:25;display:flex;gap:14px;align-items:center;flex-wrap:wrap;background:#fff;border:1px solid #dbe3ec;border-radius:12px;padding:13px 16px;margin-top:16px;box-shadow:0 -2px 10px rgba(0,0,0,.08);color:#1c2733}
.zxmg-unsaved{display:none;font-weight:700;color:#92400e;background:#fef3c7;border-radius:999px;padding:5px 13px}
.zxmg-unsaved.on{display:inline-block}
body.zenx-admin-skin.zenx-dark .zxmg-help{background:#1e242e;border-color:#39434f;color:#e2e8f0}
body.zenx-admin-skin.zenx-dark .zxmg-badge{background:#31435a;color:#d6e7f8}
body.zenx-admin-skin.zenx-dark .zxmg-badge.good{background:#1d4028;color:#b7e4c7}
body.zenx-admin-skin.zenx-dark .zxmg-badge.warn{background:#4a3a17;color:#f5dfae}
body.zenx-admin-skin.zenx-dark .zxmg-badge.bad{background:#4a2222;color:#f3c2c2}
body.zenx-admin-skin.zenx-dark .zxmg-badge.muted{background:#374151;color:#e5e7eb}
body.zenx-admin-skin.zenx-dark .zxmg-savebar{background:#232b36;border-color:#39434f;color:#e2e8f0}
body.zenx-admin-skin.zenx-dark .zxmg-unsaved{color:#fde68a;background:#4a3a17}
</style>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<div class="ziu" style="padding:0 18px 30px">
<h1>zenX Inventory Updater</h1>
<p class="small">One inventory module: bulk stock<?= $allowPrice ? ' / price' : '' ?> / status, Maintenance (barcode, In Store / drop-ship, shipping tag, stock location), scan-to-count, CSV import with preview.
Every change is written to the audit trail and can be undone.
<?php if (!ZenxInventoryUpdaterManager::enabled()): ?><strong style="color:#b3261e">Currently turned OFF in Settings.</strong><?php endif; ?></p>
<details class="zxmg-help"><summary>How It Works</summary><div>
<p><strong>Bulk edit:</strong> filter, edit quantity/price/status inline, Save changes &mdash; only changed rows write. Variant stock saves per variant and resyncs the parent. <strong>Maintenance:</strong> barcode, In Store vs Ships from Vendor, shipping tag, stock location (prices display-only there). <strong>Scan count:</strong> scan a barcode/model, set or add. <strong>CSV:</strong> export the current filter; import always dry-run previews first, nothing writes until Apply.</p>
<p><strong>Row colors:</strong> red = out of stock (quantity 0), yellow = low stock (above 0, at or below the Low stock threshold in Settings), stronger red = negative quantity, blue = variant row. The legend above the table can be turned off in Settings.</p>
<p>Every change is audit-logged (old &rarr; new, source, admin, reason, batch) with one-tap undo on the Audit tab. Unsaved edits warn you before you leave the page.</p>
</div></details>
<div class="ziu-tabs">
<?php foreach (['bulk' => 'Bulk edit', 'scan' => 'Scan count', 'csv' => 'CSV import / export',
                'audit' => 'Audit', 'settings' => 'Settings'] as $key => $label): ?>
  <a class="<?= $tab === $key ? 'on' : '' ?>"
     href="<?= ziu_url(zen_href_link(FILENAME_ZENX_INVENTORY_UPDATER, 'tab=' . $key)) ?>"><?= ziu_e($label) ?></a>
  <?php if ($key === 'bulk'): ?><a href="<?= ziu_url(zen_href_link(FILENAME_ZENX_INVENTORY_MAINTENANCE)) ?>">Maintenance</a><?php endif; ?>
<?php endforeach; ?>
</div>

<?php if ($tab === 'bulk'):
    $page = max(1, (int)($_GET['page'] ?? 1));
    $result = ZenxInventoryUpdaterManager::search($filters, $page, $pageSize);
    $pages = max(1, (int)ceil($result['total'] / $pageSize));
    $expandId = (int)($_GET['expand'] ?? 0);
?>
  <form method="get" action="<?= ziu_url(zen_href_link(FILENAME_ZENX_INVENTORY_UPDATER)) ?>">
    <input type="hidden" name="cmd" value="zenx_inventory_updater">
    <input type="hidden" name="tab" value="bulk">
    <div class="ziu-card ziu-filters">
      <div style="flex:2;min-width:240px"><label>Search model, name or barcode</label>
        <input type="search" name="q" value="<?= ziu_e($filters['q']) ?>" style="width:100%" placeholder="Type, then Filter"></div>
      <div><label>Manufacturer</label><select name="manufacturer_id">
        <option value="0">All</option>
        <?php foreach (ZenxInventoryUpdaterManager::manufacturers() as $m): ?>
        <option value="<?= (int)$m['manufacturers_id'] ?>" <?= $filters['manufacturer_id'] === (int)$m['manufacturers_id'] ? 'selected' : '' ?>><?= ziu_e($m['manufacturers_name']) ?></option>
        <?php endforeach; ?></select></div>
      <div><label>Category</label><select name="category_id" style="max-width:320px">
        <option value="0">All</option>
        <?php foreach (ZenxInventoryUpdaterManager::categories() as $c): ?>
        <option value="<?= (int)$c['categories_id'] ?>" <?= $filters['category_id'] === (int)$c['categories_id'] ? 'selected' : '' ?>><?= ziu_e($c['path']) ?></option>
        <?php endforeach; ?></select></div>
      <div><label>Status</label><select name="status">
        <option value="1" <?= $filters['status'] === '1' ? 'selected' : '' ?>>Active</option>
        <option value="0" <?= $filters['status'] === '0' ? 'selected' : '' ?>>Inactive</option>
        <option value="all" <?= $filters['status'] === 'all' ? 'selected' : '' ?>>All</option></select></div>
      <div><label>Stock</label><select name="stock">
        <?php foreach (['all' => 'All', 'in' => 'In stock', 'out' => 'Out (0)',
                        'low' => 'Low (≤' . $lowStock . ')', 'neg' => 'Negative'] as $k => $label): ?>
        <option value="<?= $k ?>" <?= $filters['stock'] === $k ? 'selected' : '' ?>><?= ziu_e($label) ?></option>
        <?php endforeach; ?></select></div>
      <div><label>Sort</label><select name="sort">
        <?php foreach (['name' => 'Name', 'model' => 'Model', 'qty_asc' => 'Qty low→high',
                        'qty_desc' => 'Qty high→low', 'price_asc' => 'Price low→high',
                        'price_desc' => 'Price high→low', 'modified' => 'Recently changed'] as $k => $label): ?>
        <option value="<?= $k ?>" <?= $filters['sort'] === $k ? 'selected' : '' ?>><?= ziu_e($label) ?></option>
        <?php endforeach; ?></select></div>
      <button class="big blue" type="submit">Filter</button>
      <a href="<?= ziu_url(zen_href_link(FILENAME_ZENX_INVENTORY_UPDATER, 'tab=bulk')) ?>">Clear</a>
    </div>
  </form>

  <p><strong><?= number_format($result['total']) ?></strong> product(s) match — page <?= $page ?> of <?= $pages ?>.
  Edit quantities<?= $allowPrice ? ', prices' : '' ?> or status, then Save changes. Only changed rows are written.</p>

  <?php if ($showLegend): ?>
  <div class="ziu-legend" aria-label="Row color legend">
    <span class="ziu-legend-title">Row colors:</span>
    <span class="ziu-legend-item"><span class="ziu-swatch out" aria-hidden="true"></span>Out of stock (0)</span>
    <?php if ($lowStock > 0): ?><span class="ziu-legend-item"><span class="ziu-swatch low" aria-hidden="true"></span>Low stock (&le;<?= $lowStock ?>)</span><?php endif; ?>
    <span class="ziu-legend-item"><span class="ziu-swatch neg" aria-hidden="true"></span>Negative</span>
    <span class="ziu-legend-item"><span class="ziu-swatch variant" aria-hidden="true"></span>Variant</span>
  </div>
  <?php endif; ?>

  <form method="post" data-zxmg-dirty action="<?= ziu_url(zen_href_link(FILENAME_ZENX_INVENTORY_UPDATER,
        'tab=bulk&action=bulk_save' . ($filterQuery ? '&' . $filterQuery : ''))) ?>">
    <input type="hidden" name="securityToken" value="<?= $token ?>">
    <input type="hidden" name="page" value="<?= $page ?>">
    <div style="overflow-x:auto">
    <table>
      <tr><th><input type="checkbox" id="ziu-check-all" title="Check all on this page"></th>
          <th>Product</th><th>Model / barcode</th><th>Stock</th>
          <?php if ($allowPrice): ?><th>Price</th><?php endif; ?>
          <th>Status</th><?php if (ZenxInventoryUpdaterManager::hasColumn('product_is_call')): ?><th>Call for price</th><?php endif; ?></tr>
      <?php foreach ($result['rows'] as $r):
          $pid = (int)$r['products_id'];
          $qty = (float)$r['products_quantity'];
          $rowClass = $qty < 0 ? 'neg' : ($qty == 0 ? 'out' : ($qty <= $lowStock ? 'low' : ''));
          $rowTitle = $rowClass === 'neg' ? 'Negative stock — quantity below 0'
              : ($rowClass === 'out' ? 'Out of stock — quantity 0'
              : ($rowClass === 'low' ? 'Low stock — quantity at or below ' . $lowStock : ''));
          $hasVariants = (int)($r['variant_count'] ?? 0) > 0;
      ?>
      <tr class="<?= $rowClass ?>"<?= $rowTitle !== '' ? ' title="' . ziu_e($rowTitle) . '"' : '' ?>>
        <td><input type="checkbox" class="ziu-check" name="checked[]" value="<?= $pid ?>" form="ziu-adjust-form"></td>
        <td><strong><?= ziu_e($r['products_name']) ?></strong><br>
          <span class="small"><?= ziu_e($r['manufacturers_name'] ?? '') ?>
          <?php if ($hasVariants): ?> · <?= (int)$r['variant_count'] ?> variants, total <?= ziu_e($r['variant_qty']) ?>
            <?php if (abs((float)$r['variant_qty'] - $qty) > 0.0001): ?>
              <strong style="color:#b3261e">(parent qty differs!)</strong><?php endif; ?>
            <a href="<?= ziu_url(zen_href_link(FILENAME_ZENX_INVENTORY_UPDATER,
                'tab=bulk&expand=' . ($expandId === $pid ? 0 : $pid)
                . ($filterQuery ? '&' . $filterQuery : '') . '&page=' . $page)) ?>">
              <?= $expandId === $pid ? 'Hide variants' : 'Edit variants' ?></a>
          <?php endif; ?></span></td>
        <td><?= ziu_e($r['products_model']) ?><?php if (!empty($r['products_barcode'])): ?>
          <br><span class="small"><?= ziu_e($r['products_barcode']) ?></span><?php endif; ?></td>
        <td><?php if ($hasVariants): ?>
              <span title="Variant stock — edit variants to change"><?= ziu_e($qty) ?> (variants)</span>
              <input type="hidden" name="qty[<?= $pid ?>]" value="<?= ziu_e($qty) ?>">
            <?php else: ?>
              <input class="num" type="number" step="any" name="qty[<?= $pid ?>]" value="<?= ziu_e($qty) ?>">
            <?php endif; ?></td>
        <?php if ($allowPrice): ?>
        <td><input class="num" type="number" step="0.01" min="0" name="price[<?= $pid ?>]"
                   value="<?= number_format((float)$r['products_price'], 2, '.', '') ?>">
            <?php if (isset($r['products_cost'])): ?><br><span class="small">cost $<?= number_format((float)$r['products_cost'], 2) ?></span><?php endif; ?></td>
        <?php endif; ?>
        <td><select name="status[<?= $pid ?>]">
          <option value="1" <?= (int)$r['products_status'] === 1 ? 'selected' : '' ?>>Active</option>
          <option value="0" <?= (int)$r['products_status'] === 0 ? 'selected' : '' ?>>Inactive</option></select></td>
        <?php if (ZenxInventoryUpdaterManager::hasColumn('product_is_call')): ?>
        <td><select name="call[<?= $pid ?>]">
          <option value="0" <?= empty($r['product_is_call']) ? 'selected' : '' ?>>No</option>
          <option value="1" <?= !empty($r['product_is_call']) ? 'selected' : '' ?>>Call</option></select></td>
        <?php endif; ?>
      </tr>
      <?php if ($hasVariants && $expandId === $pid):
          foreach (ZenxInventoryUpdaterManager::variants($pid) as $v): ?>
      <tr class="variant" title="Variant stock row — saving resyncs the parent quantity"><td></td>
        <td><?= ziu_e($v['label'] !== '' && $v['label'] !== null ? $v['label'] : '(variant)') ?></td>
        <td><?= ziu_e($v['pos_model']) ?></td>
        <td><input class="num" type="number" step="any" name="variant_qty[<?= (int)$v['pos_id'] ?>]"
                   value="<?= ziu_e($v['products_quantity']) ?>"></td>
        <td colspan="3" class="small">Saving a variant resyncs the parent quantity from the variant total.</td></tr>
      <?php endforeach; endif; ?>
      <?php endforeach; ?>
    </table>
    </div>
    <div class="ziu-card" style="display:flex;gap:12px;flex-wrap:wrap;align-items:end">
      <div style="flex:1;min-width:240px"><label><strong>Reason<?= $requireReason ? ' (required)' : ' (optional)' ?></strong></label><br>
        <input type="text" name="reason" style="width:100%" placeholder="e.g. shelf count, new price sheet"></div>
      <button class="big green" type="submit">Save changes</button> <span class="zxmg-unsaved">Unsaved changes</span>
    </div>
  </form>

  <form id="ziu-adjust-form" method="post" action="<?= ziu_url(zen_href_link(FILENAME_ZENX_INVENTORY_UPDATER,
        'tab=bulk&action=bulk_adjust' . ($filterQuery ? '&' . $filterQuery : ''))) ?>"
        onsubmit="return confirm('Apply this adjustment to every checked product on this page?')">
    <input type="hidden" name="securityToken" value="<?= $token ?>">
    <input type="hidden" name="page" value="<?= $page ?>">
    <div class="ziu-card">
      <strong>Bulk adjust checked products:</strong>
      <select name="adjust_mode">
        <option value="qty_delta">Quantity +/− by</option>
        <option value="qty_set">Set quantity to</option>
        <?php if ($allowPrice): ?>
        <option value="price_pct">Price change % (+/−)</option>
        <option value="price_set">Set price to $</option>
        <?php endif; ?>
        <option value="status_on">Set Active</option>
        <option value="status_off">Set Inactive</option>
      </select>
      <input class="num" type="number" step="any" name="adjust_value" value="0">
      <input type="text" name="reason" placeholder="Reason<?= $requireReason ? ' (required)' : '' ?>">
      <button class="big blue" type="submit">Apply to checked</button>
      <span class="small">Tip: filter first (e.g. one manufacturer), check the page, adjust. Every product is audited individually.</span>
    </div>
  </form>

  <div class="pager">
    <?php if ($page > 1): ?><a href="<?= ziu_url(zen_href_link(FILENAME_ZENX_INVENTORY_UPDATER,
        'tab=bulk&page=' . ($page - 1) . ($filterQuery ? '&' . $filterQuery : ''))) ?>">← Prev</a><?php endif; ?>
    <span>Page <?= $page ?> / <?= $pages ?></span>
    <?php if ($page < $pages): ?><a href="<?= ziu_url(zen_href_link(FILENAME_ZENX_INVENTORY_UPDATER,
        'tab=bulk&page=' . ($page + 1) . ($filterQuery ? '&' . $filterQuery : ''))) ?>">Next →</a><?php endif; ?>
  </div>
  <script>
  document.getElementById('ziu-check-all').addEventListener('change', function () {
    document.querySelectorAll('.ziu-check').forEach(function (c) { c.checked = this.checked; }.bind(this));
  });
  </script>

<?php elseif ($tab === 'scan'):
    $code = trim((string)($_GET['code'] ?? ''));
    $found = $code !== '' ? ZenxInventoryUpdaterManager::findByScan($code) : null;
?>
  <div class="ziu-card">
    <form method="get" action="<?= ziu_url(zen_href_link(FILENAME_ZENX_INVENTORY_UPDATER)) ?>">
      <input type="hidden" name="cmd" value="zenx_inventory_updater">
      <input type="hidden" name="tab" value="scan">
      <label><strong>Scan barcode, or type model / variant model, then Enter</strong></label>
      <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:8px">
        <input type="text" name="code" value="" autofocus autocomplete="off"
               style="flex:1;min-width:260px;font-size:22px" placeholder="Scan here">
        <button class="big blue" type="submit">Find</button>
      </div>
    </form>
    <?php if ($code !== '' && !$found): ?>
      <p style="color:#b3261e"><strong>No product matches “<?= ziu_e($code) ?>”.</strong> Check the barcode/model and scan again.</p>
    <?php endif; ?>
    <?php if ($found):
        $variant = $found['variant'] ?? null;
        $currentQty = $variant ? (float)$variant['variant_quantity'] : (float)$found['products_quantity'];
    ?>
      <h2><?= ziu_e($found['products_name']) ?></h2>
      <p>Model <strong><?= ziu_e($found['products_model']) ?></strong>
      <?php if ($variant): ?> · variant <strong><?= ziu_e($variant['pos_model']) ?></strong><?php endif; ?>
      <?php if (!empty($found['products_barcode'])): ?> · barcode <?= ziu_e($found['products_barcode']) ?><?php endif; ?>
      · price $<?= number_format((float)$found['products_price'], 2) ?>
      · <strong>current stock <?= ziu_e($currentQty) ?></strong></p>
      <form method="post" action="<?= ziu_url(zen_href_link(FILENAME_ZENX_INVENTORY_UPDATER, 'tab=scan&action=scan_save')) ?>">
        <input type="hidden" name="securityToken" value="<?= $token ?>">
        <input type="hidden" name="products_id" value="<?= (int)$found['products_id'] ?>">
        <input type="hidden" name="pos_id" value="<?= $variant ? (int)$variant['pos_id'] : 0 ?>">
        <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:end">
          <div><label><strong>Counted quantity</strong></label><br>
            <input class="num" type="number" step="any" name="scan_value" value="<?= ziu_e($currentQty) ?>"
                   style="font-size:24px;width:150px" autofocus onfocus="this.select()"></div>
          <div><label><strong>Mode</strong></label><br><select name="scan_mode">
            <option value="set">Set stock to counted</option>
            <option value="add">Add to stock (+/−)</option></select></div>
          <div style="flex:1;min-width:200px"><label><strong>Reason<?= $requireReason ? ' (required)' : '' ?></strong></label><br>
            <input type="text" name="reason" style="width:100%" placeholder="e.g. shelf count"></div>
          <button class="big green" type="submit">Save count</button>
        </div>
      </form>
    <?php endif; ?>
  </div>
  <?php if (!empty($_SESSION['ziu_scan_log'])): ?>
  <div class="ziu-card"><strong>This session's counts</strong>
    <ul><?php foreach ($_SESSION['ziu_scan_log'] as $line): ?><li><?= ziu_e($line) ?></li><?php endforeach; ?></ul>
  </div>
  <?php endif; ?>

<?php elseif ($tab === 'csv'):
    $preview = null;
    if (!empty($_GET['preview']) && !empty($_SESSION['ziu_csv_rows'])) {
        $preview = ZenxInventoryUpdaterManager::previewCsv($_SESSION['ziu_csv_rows']);
    }
?>
  <div class="ziu-card">
    <h2>Export</h2>
    <p>Download the current filter as CSV (model, barcode, name, manufacturer, quantity, price, cost, status).
    Edit it in a spreadsheet and import it back below.</p>
    <form method="get" action="<?= ziu_url(zen_href_link(FILENAME_ZENX_INVENTORY_UPDATER)) ?>" class="ziu-filters">
      <input type="hidden" name="cmd" value="zenx_inventory_updater">
      <input type="hidden" name="tab" value="csv">
      <input type="hidden" name="action" value="export">
      <div><label>Search</label><input type="search" name="q" value="<?= ziu_e($filters['q']) ?>"></div>
      <div><label>Manufacturer</label><select name="manufacturer_id"><option value="0">All</option>
        <?php foreach (ZenxInventoryUpdaterManager::manufacturers() as $m): ?>
        <option value="<?= (int)$m['manufacturers_id'] ?>" <?= $filters['manufacturer_id'] === (int)$m['manufacturers_id'] ? 'selected' : '' ?>><?= ziu_e($m['manufacturers_name']) ?></option>
        <?php endforeach; ?></select></div>
      <div><label>Status</label><select name="status">
        <option value="1">Active</option><option value="0">Inactive</option><option value="all">All</option></select></div>
      <button class="big blue" type="submit">Download CSV</button>
    </form>
  </div>
  <div class="ziu-card">
    <h2>Import</h2>
    <?php if (!$allowCsv): ?><p><strong>CSV import is turned off in Settings.</strong></p><?php endif; ?>
    <p>Columns: <code>model</code> (or <code>barcode</code>) plus any of <code>quantity</code>, <code>price</code>, <code>status</code>.
    Nothing is written until you review the preview and click Apply. Rows that don't match exactly one product are skipped and listed.</p>
    <form method="post" enctype="multipart/form-data"
          action="<?= ziu_url(zen_href_link(FILENAME_ZENX_INVENTORY_UPDATER, 'tab=csv&action=csv_preview')) ?>">
      <input type="hidden" name="securityToken" value="<?= $token ?>">
      <input type="file" name="csv_file" accept=".csv,text/csv" required>
      <button class="big blue" type="submit" <?= $allowCsv ? '' : 'disabled' ?>>Upload &amp; preview</button>
    </form>
    <?php if ($preview !== null):
        $changeCount = 0; $problemCount = 0;
        foreach ($preview as $e) { $changeCount += count($e['changes']); if ($e['problem']) $problemCount++; }
    ?>
      <h3>Preview — <?= ziu_e($_SESSION['ziu_csv_name'] ?? 'import.csv') ?>:
        <?= count($preview) ?> row(s), <?= $changeCount ?> change(s), <?= $problemCount ?> problem row(s)</h3>
      <div style="overflow-x:auto;max-height:520px;overflow-y:auto">
      <table><tr><th>Line</th><th>Model</th><th>Product</th><th>Changes</th><th>Problem</th></tr>
      <?php foreach ($preview as $e): ?>
        <tr><td><?= (int)$e['line'] ?></td><td><?= ziu_e($e['model'] ?? ($e['barcode'] ?? '')) ?></td>
        <td><?= $e['match'] ? ziu_e($e['match']['products_name']) : '' ?></td>
        <td><?php foreach ($e['changes'] as $field => [$old, $new]): ?>
              <?= ziu_e($field) ?>: <?= ziu_e($old) ?> → <strong><?= ziu_e($new) ?></strong><br>
            <?php endforeach; if (!$e['changes'] && !$e['problem']) echo '<span class="small">no change</span>'; ?></td>
        <td style="color:#b3261e"><?= ziu_e($e['problem']) ?></td></tr>
      <?php endforeach; ?>
      </table></div>
      <form method="post" action="<?= ziu_url(zen_href_link(FILENAME_ZENX_INVENTORY_UPDATER, 'tab=csv&action=csv_apply')) ?>"
            onsubmit="return confirm('Apply <?= $changeCount ?> change(s) from this CSV?')"
            style="display:inline-block;margin-top:14px">
        <input type="hidden" name="securityToken" value="<?= $token ?>">
        <input type="text" name="reason" placeholder="Reason<?= $requireReason ? ' (required)' : ' (optional)' ?>">
        <button class="big green" type="submit" <?= $changeCount ? '' : 'disabled' ?>>Apply <?= $changeCount ?> change(s)</button>
      </form>
      <form method="post" action="<?= ziu_url(zen_href_link(FILENAME_ZENX_INVENTORY_UPDATER, 'tab=csv&action=csv_clear')) ?>"
            style="display:inline-block">
        <input type="hidden" name="securityToken" value="<?= $token ?>">
        <button class="big gray" type="submit">Discard preview</button>
      </form>
    <?php endif; ?>
  </div>

<?php elseif ($tab === 'audit'):
    $q = (string)($_GET['q'] ?? '');
    $rows = ZenxInventoryUpdaterManager::auditRows($q, 200);
?>
  <form method="get" action="<?= ziu_url(zen_href_link(FILENAME_ZENX_INVENTORY_UPDATER)) ?>">
    <input type="hidden" name="cmd" value="zenx_inventory_updater">
    <input type="hidden" name="tab" value="audit">
    <div class="ziu-card ziu-filters">
      <div style="flex:1;min-width:240px"><label>Search model, admin, source, reason or batch</label>
        <input type="search" name="q" value="<?= ziu_e($q) ?>" style="width:100%"></div>
      <button class="big blue" type="submit">Search</button>
    </div>
  </form>
  <p>Latest <?= count($rows) ?> change(s). Undo only works while the current value is still the value that change set —
  it will never overwrite a newer change.</p>
  <div style="overflow-x:auto">
  <table><tr><th>When</th><th>Model</th><th>Field</th><th>Was → Now</th><th>Source</th>
             <th>Who</th><th>Reason / batch</th><th></th></tr>
  <?php foreach ($rows as $r): ?>
    <tr><td><?= ziu_e($r['date_added']) ?></td><td><?= ziu_e($r['products_model']) ?></td>
    <td><?= ziu_e($r['field_name']) ?></td>
    <td><?= ziu_e($r['old_value']) ?> → <strong><?= ziu_e($r['new_value']) ?></strong></td>
    <td><?= ziu_e($r['source']) ?></td><td><?= ziu_e($r['admin_name']) ?></td>
    <td><?= ziu_e($r['reason']) ?><br><span class="small"><?= ziu_e($r['batch_id']) ?></span></td>
    <td><form method="post" action="<?= ziu_url(zen_href_link(FILENAME_ZENX_INVENTORY_UPDATER, 'tab=audit&action=undo')) ?>"
          onsubmit="return confirm('Undo this change?')">
      <input type="hidden" name="securityToken" value="<?= $token ?>">
      <input type="hidden" name="audit_id" value="<?= (int)$r['audit_id'] ?>">
      <input type="hidden" name="q" value="<?= ziu_e($q) ?>">
      <button class="big gray" type="submit" style="padding:8px 16px;font-size:15px">Undo</button></form></td></tr>
  <?php endforeach; ?>
  </table></div>

<?php else: // settings ?>
  <form method="post" data-zxmg-dirty action="<?= ziu_url(zen_href_link(FILENAME_ZENX_INVENTORY_UPDATER, 'tab=settings&action=settings')) ?>">
    <input type="hidden" name="securityToken" value="<?= $token ?>">
    <?php
    $boolRows = [
        'ZENX_INVENTORY_UPDATER_ENABLED' => ['Inventory Updater enabled', 'true'],
        'ZENX_INVENTORY_UPDATER_ALLOW_PRICE' => ['Allow price edits (off = stock-only tool)', 'true'],
        'ZENX_INVENTORY_UPDATER_ALLOW_CSV' => ['Allow CSV import (preview always required)', 'true'],
        'ZENX_INVENTORY_UPDATER_REQUIRE_REASON' => ['Require a reason on every change', 'false'],
        'ZENX_INVENTORY_UPDATER_SHOW_LEGEND' => ['Show row-color legend above the bulk-edit table', 'true'],
    ];
    foreach ($boolRows as $key => [$label, $default]):
        $val = ZenxInventoryUpdaterManager::setting($key, $default); ?>
      <div class="ziu-card"><label><strong><?= ziu_e($label) ?></strong></label>
        <select name="<?= ziu_e($key) ?>">
          <option value="true" <?= $val === 'true' ? 'selected' : '' ?>>On</option>
          <option value="false" <?= $val !== 'true' ? 'selected' : '' ?>>Off</option>
        </select> <span class="small">Default: <?= $default === 'true' ? 'On' : 'Off' ?></span></div>
    <?php endforeach; ?>
    <div class="ziu-card"><label><strong>Low stock threshold</strong></label>
      <input class="num" type="number" min="0" name="ZENX_INVENTORY_UPDATER_LOW_STOCK" value="<?= $lowStock ?>">
      <span class="small">Default: 5</span></div>
    <div class="ziu-card"><label><strong>Rows per page (10–200)</strong></label>
      <input class="num" type="number" min="10" max="200" name="ZENX_INVENTORY_UPDATER_PAGE_SIZE" value="<?= $pageSize ?>">
      <span class="small">Default: 50</span></div>
    <div class="zxmg-savebar"><button class="big green" type="submit">Save settings</button><span class="zxmg-unsaved">Unsaved changes</span></div>
  </form>
<?php endif; ?>
</div>
<script>
(function(){var dirty=false;
document.querySelectorAll('form[data-zxmg-dirty]').forEach(function(f){
  function mark(){dirty=true;var u=f.querySelector('.zxmg-unsaved');if(u)u.classList.add('on');}
  f.addEventListener('input',mark);f.addEventListener('change',mark);
  f.addEventListener('submit',function(){dirty=false;});
});
window.addEventListener('beforeunload',function(e){if(dirty){e.preventDefault();e.returnValue='';}});
})();
</script>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body>
</html>
