<?php
if (!defined('IS_ADMIN_FLAG') && !is_file('includes/application_top.php')) { die('Illegal Access'); }
/**
 * Catalog > zenX Inventory Updater > Maintenance tab (combined v1.1.0;
 * formerly the separate zenX Inventory Maintenance plugin).
 * Search by name/model/SKU/barcode + filters + bulk edit
 * qty/barcode/location/tag/stock location/status. Prices display-only.
  */
require 'includes/application_top.php';
global $db, $messageStack;

function zim_e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function zim_qty($v): string {
    $f = (float)$v;
    return (abs($f - round($f)) < 0.00001) ? (string)(int)round($f) : rtrim(rtrim(number_format($f, 2, '.', ''), '0'), '.');
}
function zim_barcode_svg(string $code): string {
    $code = trim($code);
    if ($code === '') return '';
    static $patterns = null;
    if ($patterns === null) {
        $patterns = explode(' ', '212222 222122 222221 121223 121322 131222 122213 122312 132212 221213 221312 231212 112232 122132 122231 113222 123122 123221 223211 221132 221231 213212 223112 312131 311222 321122 321221 312212 322112 322211 212123 212321 232121 111323 131123 131321 112313 132113 132311 211313 231113 231311 112133 112331 132131 113123 113321 133121 313121 211331 231131 213113 213311 213131 311123 311321 331121 312113 312311 332111 314111 221411 431111 111224 111422 121124 121421 141122 141221 112214 112412 122114 122411 142112 142211 241211 221114 413111 241112 134111 111242 121142 121241 114212 124112 124211 411212 421112 421211 212141 214121 412121 111143 111341 131141 114113 114311 411113 411311 113141 114131 311141 411131 211412 211214 211232 2331112');
    }
    if (ctype_digit($code) && strlen($code) % 2 === 0 && strlen($code) >= 6) {
        $values = [105];
        for ($i = 0; $i < strlen($code); $i += 2) $values[] = (int)substr($code, $i, 2);
    } else {
        $values = [104];
        foreach (str_split($code) as $ch) {
            $o = ord($ch);
            $values[] = ($o >= 32 && $o <= 126) ? $o - 32 : 0;
        }
    }
    $sum = $values[0];
    foreach (array_slice($values, 1) as $i => $v) $sum += $v * ($i + 1);
    $values[] = $sum % 103;
    $values[] = 106;
    $x = 10; $rects = '';
    foreach ($values as $v) {
        $bar = true;
        foreach (str_split($patterns[$v]) as $w) {
            $w = (int)$w;
            if ($bar) $rects .= '<rect x="' . $x . '" y="0" width="' . $w . '" height="100"/>';
            $x += $w; $bar = !$bar;
        }
    }
    return '<svg viewBox="0 0 ' . ($x + 10) . ' 100" preserveAspectRatio="none" style="width:150px;max-width:100%;height:34px;display:block" role="img" aria-label="Barcode ' . zim_e($code) . '"><rect x="0" y="0" width="' . ($x + 10) . '" height="100" fill="#fff"/><g fill="#000">' . $rects . '</g></svg>';
}

$db->Execute("CREATE TABLE IF NOT EXISTS " . DB_PREFIX . "zenx_inventory_maintenance_audit (
    audit_id INT(11) NOT NULL AUTO_INCREMENT, products_id INT(11) NOT NULL,
    admin_id INT(11) NOT NULL DEFAULT 0, action VARCHAR(32) NOT NULL DEFAULT 'save',
    old_values TEXT NULL, new_values TEXT NULL, date_added DATETIME NOT NULL,
    PRIMARY KEY (audit_id), KEY idx_products (products_id), KEY idx_date (date_added)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");

$hasBarcode = $hasMpn = $hasShipping = $hasShipsVendor = $hasStockLoc = $hasVendor = false;
$cols = $db->Execute("SHOW COLUMNS FROM " . TABLE_PRODUCTS);
while (!$cols->EOF) {
    switch ($cols->fields['Field']) {
        case 'products_barcode': $hasBarcode = true; break;
        case 'products_mpn': $hasMpn = true; break;
        case 'Shipping': $hasShipping = true; break;
        case 'ships_from_vendor': $hasShipsVendor = true; break;
        case 'products_stock_location': $hasStockLoc = true; break;
        case 'vendor': $hasVendor = true; break;
    }
    $cols->MoveNext();
}

function zim_audit($db, int $pid, string $action, array $old, array $new): void {
    $db->Execute("INSERT INTO " . DB_PREFIX . "zenx_inventory_maintenance_audit (products_id, admin_id, action, old_values, new_values, date_added) VALUES ("
        . $pid . ", " . (int)($_SESSION['admin_id'] ?? 0) . ", '" . zen_db_input($action) . "', '"
        . zen_db_input(json_encode($old)) . "', '" . zen_db_input(json_encode($new)) . "', NOW())");
}
function zim_fetch($db, int $pid) {
    $rs = $db->Execute("SELECT * FROM " . TABLE_PRODUCTS . " WHERE products_id = " . $pid . " LIMIT 1");
    return $rs->EOF ? null : $rs->fields;
}

// ---- filters (GET) ----
$q = trim((string)($_GET['q'] ?? ''));
$catRaw = trim((string)($_GET['cat'] ?? ''));
$catId = preg_match('/^(\d+)/', $catRaw, $m) ? (int)$m[1] : 0;
$mfrId = (int)($_GET['mfr'] ?? 0);
$stock = in_array(($_GET['stock'] ?? ''), ['all','instock','instore_zero','low','dropship','missing_barcode'], true) ? $_GET['stock'] : 'all';
$low = max(0, min(9999, (float)($_GET['low'] ?? 5)));
$sort = in_array(($_GET['sort'] ?? ''), ['exact','name','model','qty_asc','qty_desc','recent'], true) ? $_GET['sort'] : 'exact';
$includeInactive = !empty($_GET['inactive']);
$perPage = in_array((int)($_GET['per'] ?? 50), [25,50,100], true) ? (int)($_GET['per'] ?? 50) : 50;
$zimPage = max(1, (int)($_GET['page'] ?? 1));

$filterParams = ['q'=>$q,'cat'=>$catId ?: '','mfr'=>$mfrId ?: '','stock'=>$stock,'low'=>zim_qty($low),'sort'=>$sort,'per'=>$perPage];
if ($includeInactive) $filterParams['inactive'] = 1;
$filterQs = http_build_query(array_filter($filterParams, fn($v) => $v !== '' && $v !== null));

// ---- POST: quick count (scan loop) and bulk save ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals((string)($_SESSION['securityToken'] ?? ''), (string)($_POST['securityToken'] ?? ''))) {
        $messageStack->add_session('Security token mismatch. Please try again.', 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_INVENTORY_MAINTENANCE, $filterQs));
    }
    $postFilterQs = (string)($_POST['filter_qs'] ?? $filterQs);

    if (($_POST['action'] ?? '') === 'quick') {
        $pid = (int)($_POST['pid'] ?? 0);
        $mode = in_array(($_POST['mode'] ?? ''), ['set','add','sub'], true) ? $_POST['mode'] : 'set';
        $amount = (float)($_POST['amount'] ?? 0);
        $cur = $pid > 0 ? zim_fetch($db, $pid) : null;
        if ($cur) {
            $oldQty = (float)$cur['products_quantity'];
            $newQty = $mode === 'set' ? $amount : ($mode === 'add' ? $oldQty + $amount : $oldQty - $amount);
            if ($newQty < 0) $newQty = 0;
            $sets = ["products_quantity = " . $newQty, "products_last_modified = NOW()"];
            $new = ['qty' => zim_qty($newQty)];
            if (!empty($_POST['quick_instore'])) {
                if ($hasShipping) $sets[] = "Shipping = 'Stock'";
                if ($hasShipsVendor) $sets[] = "ships_from_vendor = 0";
                $new['location'] = 'instore';
            } else {
                // Unticked = Ships from Vendor, matching the checkbox label.
                if ($hasShipsVendor) $sets[] = "ships_from_vendor = 1";
                if ($hasShipping && ($cur['Shipping'] ?? '') === 'Stock') {
                    $sets[] = "Shipping = ''";
                    $messageStack->add_session('Set to Ships from Vendor with no vendor shipping tag — pick its vendor tag in the row below so shipping can rate it.', 'warning');
                }
                $new['location'] = 'vendor';
            }
            $db->Execute("UPDATE " . TABLE_PRODUCTS . " SET " . implode(', ', $sets) . " WHERE products_id = " . $pid . " LIMIT 1");
            zim_audit($db, $pid, 'quick_' . $mode, ['qty' => zim_qty($oldQty)], $new);
            $messageStack->add_session('Saved qty ' . zim_qty($newQty) . '.', 'success');
        } else {
            $messageStack->add_session('Product not found for quick count.', 'error');
        }
        zen_redirect(zen_href_link(FILENAME_ZENX_INVENTORY_MAINTENANCE, $postFilterQs));
    }

    if (($_POST['action'] ?? '') === 'save' && is_array($_POST['rows'] ?? null)) {
        $saved = 0; $warnings = [];
        foreach ($_POST['rows'] as $pidRaw => $row) {
            $pid = (int)$pidRaw;
            if ($pid <= 0 || !is_array($row)) continue;
            $cur = zim_fetch($db, $pid);
            if (!$cur) continue;
            $old = []; $new = []; $sets = [];

            $newQty = max(0, (float)($row['qty'] ?? $cur['products_quantity']));
            if (abs($newQty - (float)$cur['products_quantity']) > 0.00001) {
                $sets[] = "products_quantity = " . $newQty;
                $old['qty'] = zim_qty($cur['products_quantity']); $new['qty'] = zim_qty($newQty);
            }
            if ($hasBarcode && array_key_exists('barcode', $row)) {
                $bc = trim((string)$row['barcode']);
                if ($bc !== trim((string)($cur['products_barcode'] ?? ''))) {
                    $dup = false;
                    if ($bc !== '') {
                        $d = $db->Execute("SELECT products_id, products_model FROM " . TABLE_PRODUCTS
                            . " WHERE products_barcode = '" . zen_db_input($bc) . "' AND products_id <> " . $pid . " LIMIT 1");
                        $dup = !$d->EOF;
                        if ($dup) $warnings[] = 'Barcode ' . $bc . ' already belongs to model ' . $d->fields['products_model'] . ' — barcode not changed.';
                    }
                    if (!$dup) {
                        $sets[] = "products_barcode = '" . zen_db_input($bc) . "'";
                        $old['barcode'] = (string)($cur['products_barcode'] ?? ''); $new['barcode'] = $bc;
                    }
                }
            }
            $loc = ($row['location'] ?? '') === 'instore' ? 'instore' : 'vendor';
            $curLoc = (($hasShipping && ($cur['Shipping'] ?? '') === 'Stock') || ($hasShipsVendor && (int)($cur['ships_from_vendor'] ?? 1) === 0 && ($cur['Shipping'] ?? '') === 'Stock')) ? 'instore' : 'vendor';
            $tag = trim((string)($row['tag'] ?? ($cur['Shipping'] ?? '')));
            if ($tag === '__zim_new__') $tag = trim((string)($row['tag_new'] ?? ''));
            if ($loc === 'instore') {
                if ($hasShipping && ($cur['Shipping'] ?? '') !== 'Stock') { $sets[] = "Shipping = 'Stock'"; $old['tag'] = (string)($cur['Shipping'] ?? ''); $new['tag'] = 'Stock'; }
                if ($hasShipsVendor && (int)($cur['ships_from_vendor'] ?? 0) !== 0) { $sets[] = "ships_from_vendor = 0"; $old['ships_from_vendor'] = (string)$cur['ships_from_vendor']; $new['ships_from_vendor'] = '0'; }
            } else {
                if ($tag === 'Stock') { $tag = ''; $warnings[] = 'Model ' . ($cur['products_model'] ?? $pid) . ' set to drop-ship with no vendor shipping tag — pick its vendor tag so shipping can rate it.'; }
                if ($hasShipping && $tag !== (string)($cur['Shipping'] ?? '')) { $sets[] = "Shipping = '" . zen_db_input($tag) . "'"; $old['tag'] = (string)($cur['Shipping'] ?? ''); $new['tag'] = $tag; }
                if ($hasShipsVendor && (int)($cur['ships_from_vendor'] ?? 0) !== 1) { $sets[] = "ships_from_vendor = 1"; $old['ships_from_vendor'] = (string)$cur['ships_from_vendor']; $new['ships_from_vendor'] = '1'; }
            }
            if ($loc !== $curLoc) { $old['location'] = $curLoc; $new['location'] = $loc; }
            if ($hasStockLoc && array_key_exists('stock_location', $row)) {
                $sl = trim((string)$row['stock_location']);
                if ($sl !== trim((string)($cur['products_stock_location'] ?? ''))) {
                    $sets[] = "products_stock_location = '" . zen_db_input($sl) . "'";
                    $old['stock_location'] = (string)($cur['products_stock_location'] ?? ''); $new['stock_location'] = $sl;
                }
            }
            if (array_key_exists('status', $row)) {
                $st = !empty($row['status']) ? 1 : 0;
                if ($st !== (int)$cur['products_status']) {
                    $sets[] = "products_status = " . $st;
                    $old['status'] = (string)$cur['products_status']; $new['status'] = (string)$st;
                }
            }
            if ($sets) {
                $sets[] = "products_last_modified = NOW()";
                $db->Execute("UPDATE " . TABLE_PRODUCTS . " SET " . implode(', ', $sets) . " WHERE products_id = " . $pid . " LIMIT 1");
                zim_audit($db, $pid, 'save', $old, $new);
                $saved++;
            }
        }
        $messageStack->add_session($saved . ' product(s) updated.', $saved ? 'success' : 'warning');
        foreach ($warnings as $w) $messageStack->add_session($w, 'warning');
        zen_redirect(zen_href_link(FILENAME_ZENX_INVENTORY_MAINTENANCE, $postFilterQs));
    }
}

// ---- category tree (for filter datalist + descendant matching) ----
$catNames = []; $catParent = []; $catChildren = [];
$cats = $db->Execute("SELECT c.categories_id, c.parent_id, cd.categories_name FROM " . TABLE_CATEGORIES . " c"
    . " LEFT JOIN " . TABLE_CATEGORIES_DESCRIPTION . " cd ON cd.categories_id = c.categories_id AND cd.language_id = " . (int)$_SESSION['languages_id']);
while (!$cats->EOF) {
    $id = (int)$cats->fields['categories_id'];
    $catNames[$id] = (string)($cats->fields['categories_name'] ?? ('Category ' . $id));
    $catParent[$id] = (int)$cats->fields['parent_id'];
    $catChildren[(int)$cats->fields['parent_id']][] = $id;
    $cats->MoveNext();
}
function zim_cat_path(int $id, array $names, array $parents): string {
    $parts = []; $guard = 0;
    while ($id > 0 && isset($names[$id]) && $guard++ < 12) {
        array_unshift($parts, $names[$id]);
        $id = $parents[$id] ?? 0;
    }
    return implode(' > ', $parts);
}
$catDescendants = [];
if ($catId > 0 && isset($catNames[$catId])) {
    $stack = [$catId];
    while ($stack) {
        $cur = array_pop($stack);
        $catDescendants[] = $cur;
        foreach ($catChildren[$cur] ?? [] as $child) $stack[] = $child;
    }
}

// ---- build query ----
$where = [];
if (!$includeInactive) $where[] = "p.products_status = 1";
if ($q !== '') {
    $like = "'%" . zen_db_input(addcslashes($q, '%_\\')) . "%'";
    $ors = ["pd.products_name LIKE $like", "p.products_model LIKE $like"];
    if ($hasBarcode) $ors[] = "p.products_barcode LIKE $like";
    if ($hasMpn) $ors[] = "p.products_mpn LIKE $like";
    if ($hasVendor) $ors[] = "p.vendor LIKE $like";
    if (ctype_digit($q)) $ors[] = "p.products_id = " . (int)$q;
    $where[] = '(' . implode(' OR ', $ors) . ')';
}
if ($mfrId > 0) $where[] = "p.manufacturers_id = " . $mfrId;
if ($catDescendants) {
    $ids = implode(',', array_map('intval', $catDescendants));
    $where[] = "(p.master_categories_id IN ($ids) OR EXISTS (SELECT 1 FROM " . TABLE_PRODUCTS_TO_CATEGORIES . " pc WHERE pc.products_id = p.products_id AND pc.categories_id IN ($ids)))";
}
switch ($stock) {
    case 'instock': $where[] = "p.products_quantity > 0"; break;
    case 'instore_zero': $where[] = "p.products_quantity <= 0" . ($hasShipping ? " AND p.Shipping = 'Stock'" : ''); break;
    case 'low': $where[] = "p.products_quantity > 0 AND p.products_quantity <= " . $low; break;
    case 'dropship': $where[] = $hasShipsVendor ? "p.ships_from_vendor = 1" : "1=0"; break;
    case 'missing_barcode': $where[] = $hasBarcode ? "(p.products_barcode IS NULL OR p.products_barcode = '')" : "1=0"; break;
}
$whereSql = $where ? (' WHERE ' . implode(' AND ', $where)) : '';
$fromSql = " FROM " . TABLE_PRODUCTS . " p"
    . " LEFT JOIN " . TABLE_PRODUCTS_DESCRIPTION . " pd ON pd.products_id = p.products_id AND pd.language_id = " . (int)$_SESSION['languages_id']
    . " LEFT JOIN " . TABLE_MANUFACTURERS . " m ON m.manufacturers_id = p.manufacturers_id";

$stats = ['total'=>0,'instock'=>0,'low'=>0,'missing'=>0,'instore'=>0];
$st = $db->Execute("SELECT COUNT(*) AS total,"
    . " SUM(p.products_quantity > 0) AS instock,"
    . " SUM(p.products_quantity > 0 AND p.products_quantity <= " . $low . ") AS lowc,"
    . ($hasBarcode ? " SUM(p.products_barcode IS NULL OR p.products_barcode = '') AS missing," : " 0 AS missing,")
    . ($hasShipping ? " SUM(p.Shipping = 'Stock') AS instore" : " 0 AS instore")
    . $fromSql . $whereSql);
if (!$st->EOF) {
    $stats = ['total'=>(int)$st->fields['total'],'instock'=>(int)$st->fields['instock'],'low'=>(int)$st->fields['lowc'],
              'missing'=>(int)$st->fields['missing'],'instore'=>(int)$st->fields['instore']];
}
$totalPages = max(1, (int)ceil($stats['total'] / $perPage));
if ($zimPage > $totalPages) $zimPage = $totalPages;

$orderSql = " ORDER BY pd.products_name";
if ($sort === 'model') $orderSql = " ORDER BY p.products_model, pd.products_name";
if ($sort === 'qty_asc') $orderSql = " ORDER BY p.products_quantity ASC, pd.products_name";
if ($sort === 'qty_desc') $orderSql = " ORDER BY p.products_quantity DESC, pd.products_name";
if ($sort === 'recent') $orderSql = " ORDER BY p.products_last_modified DESC, pd.products_name";
if ($sort === 'exact' && $q !== '') {
    $qe = "'" . zen_db_input($q) . "'";
    $orderSql = " ORDER BY (" . ($hasBarcode ? "p.products_barcode = $qe" : "0") . ") DESC, (p.products_model = $qe) DESC, pd.products_name";
}

$rows = [];
$rs = $db->Execute("SELECT p.products_id, p.products_model, p.products_quantity, p.products_price, p.products_status,"
    . " p.products_image, p.master_categories_id,"
    . ($hasVendor ? " p.vendor," : " '' AS vendor,")
    . ($hasBarcode ? " p.products_barcode," : " '' AS products_barcode,")
    . ($hasMpn ? " p.products_mpn," : " '' AS products_mpn,")
    . ($hasShipping ? " p.Shipping," : " '' AS Shipping,")
    . ($hasShipsVendor ? " p.ships_from_vendor," : " 1 AS ships_from_vendor,")
    . ($hasStockLoc ? " p.products_stock_location," : " '' AS products_stock_location,")
    . " pd.products_name, m.manufacturers_name"
    . $fromSql . $whereSql . $orderSql
    . " LIMIT " . $perPage . " OFFSET " . (($zimPage - 1) * $perPage));
while (!$rs->EOF) { $rows[] = $rs->fields; $rs->MoveNext(); }

$manufacturers = [];
$mr = $db->Execute("SELECT manufacturers_id, manufacturers_name FROM " . TABLE_MANUFACTURERS . " ORDER BY manufacturers_name");
while (!$mr->EOF) { $manufacturers[] = $mr->fields; $mr->MoveNext(); }

$tags = [];
if ($hasShipping) {
    $tr = $db->Execute("SELECT DISTINCT Shipping FROM " . TABLE_PRODUCTS . " WHERE Shipping IS NOT NULL AND Shipping <> '' ORDER BY Shipping");
    while (!$tr->EOF) { $tags[] = (string)$tr->fields['Shipping']; $tr->MoveNext(); }
    // Stock first (in-store), then the rest alphabetical as queried.
    $tags = array_values(array_unique(array_merge(['Stock'], $tags)));
}

$quick = null;
if ($q !== '' && $stats['total'] === 1 && count($rows) === 1) $quick = $rows[0];
$pageUrl = fn(array $extra) => zen_href_link(FILENAME_ZENX_INVENTORY_MAINTENANCE, http_build_query(array_merge($filterParams, $extra)));
?>
<!doctype html>
<html <?php echo HTML_PARAMS; ?>>
<head>
<meta charset="<?php echo CHARSET; ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>zenX Inventory Updater — Maintenance</title>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
<style>
.zim-tabs{display:flex;gap:8px;flex-wrap:wrap;margin:14px 0}.zim-tabs a{padding:12px 20px;border:2px solid #2b6cb0;border-radius:10px;text-decoration:none;font-size:17px;font-weight:700;color:#2b6cb0;background:#fff!important}.zim-tabs a.on{background:#2b6cb0!important;color:#fff!important}
.zim-wrap{max-width:1200px;margin:0 auto;padding:10px 10px 90px;color:#14213d!important;font-size:15px}
.zim-wrap h1{color:#fff!important;margin:6px 0 14px}
/* v1.1.4: core admin stylesheet.css sets form{display:inline} — the Find
   panel is a <form class=zim-panel>, so its border drew only a stray
   rounded arc above the heading. Panel forms must be block. */
#zim-page form{display:block!important}
.zim-panel{display:block;background:#fff!important;color:#14213d!important;border:1px solid #b9c4d3;border-radius:12px;padding:6px 18px;margin:12px 0}
.zim-panel h2{color:#14213d!important;font-size:19px;margin:12px 0 4px}
.zim-field{display:grid;grid-template-columns:230px 1fr;gap:14px;align-items:center;padding:9px 0;border-bottom:1px solid #e3e9f2}
.zim-field:last-child{border-bottom:0}
.zim-field>label,.zim-flabel{display:block!important;color:#14213d!important;font-weight:700!important;font-size:15px!important;text-align:right;margin:0!important;opacity:1!important;visibility:visible!important}
.zim-field input[type=text],.zim-field input[type=number],.zim-field select{width:100%!important;max-width:640px;padding:11px 12px!important;font-size:16px!important;border:1px solid #7d92ad!important;border-radius:8px!important;background:#fff!important;color:#111827!important;box-sizing:border-box;opacity:1!important}
.zim-field input::placeholder{color:#5b6b82!important}
.zim-search input{font-size:19px!important;padding:14px!important;border:2px solid #1a73e8!important;max-width:none}
.zim-check{display:flex;align-items:center;gap:8px;color:#14213d!important;font-weight:600}
.zim-check input{width:20px;height:20px}
.zim-btn{font-size:16px;padding:12px 22px;border-radius:9px;border:0;cursor:pointer;background:#1a73e8!important;color:#fff!important;font-weight:700}
.zim-btn.green{background:#188038!important}
.zim-hint{color:#5f6b7a!important;font-size:13px;margin-top:4px}
.zim-stats{display:flex;gap:8px;flex-wrap:wrap;margin:12px 0}
.zim-stat{color:#14213d!important;background:#eef3fa!important;border:1px solid #cfdbee;border-radius:10px;padding:8px 12px;font-size:14px}
.zim-stat b{font-size:18px}
.zim-quick{color:#14213d!important;border:3px solid #188038;border-radius:14px;padding:16px;margin:12px 0;background:#f2fbf4!important}
.zim-quick h3{margin:0 0 6px;font-size:20px;color:#14213d!important}
.zim-sub{color:#44546a!important;font-size:13.5px;margin-top:3px;line-height:1.5}
.zim-quick label{color:#14213d!important;opacity:1!important;visibility:visible!important;font-weight:700!important}
.zim-qtyrow{display:flex;gap:14px;align-items:center;flex-wrap:wrap;margin-top:10px;color:#14213d!important}
.zim-quick .zim-field{border-bottom:1px solid #cfe3d4}
.zim-choice{display:inline-flex!important;align-items:center;gap:7px;padding:9px 12px;border:1px solid #9db8a5;border-radius:9px;background:#fff!important;cursor:pointer}
.zim-choice input{width:20px;height:20px;margin:0!important}
.zim-qtyrow input[type=number]{width:130px;font-size:24px;padding:12px;border-radius:10px;border:2px solid #188038;text-align:center;background:#fff!important;color:#111827!important}
.zim-step{width:52px;height:52px;font-size:26px;border-radius:10px;border:1px solid #b9c4d3;background:#fff!important;color:#14213d!important;cursor:pointer}
.zim-row{background:#fff!important;color:#14213d!important;border:1px solid #b9c4d3;border-radius:12px;padding:14px 18px;margin:12px 0}
.zim-row.dirty{border-color:#f29900;background:#fffaf0!important}
.zim-rowhead{display:grid;grid-template-columns:30px 72px 1fr;gap:12px;align-items:start;padding-bottom:10px;border-bottom:1px solid #e3e9f2}
.zim-rowhead img{width:72px;height:72px;object-fit:contain;border:1px solid #eee;border-radius:8px;background:#fff}
.zim-name{font-weight:700;font-size:17px;line-height:1.3;color:#14213d!important}
.zim-badge{display:inline-block;padding:2px 9px;border-radius:999px;font-size:12px;font-weight:700}
.zim-in{background:#e6f4ea;color:#137333}.zim-drop{background:#fef7e0;color:#b06000}.zim-low{background:#fce8e6;color:#a50e0e}.zim-off{background:#eee;color:#666}
.zim-fields{display:grid;grid-template-columns:1fr 1fr;gap:0 36px}
.zim-fields .zim-field{grid-template-columns:150px 1fr}
.zim-qtycell{display:flex;gap:5px;max-width:300px}
.zim-qtycell input{text-align:center;font-size:19px!important}
.zim-qtycell button{width:46px;font-size:21px;border-radius:8px;border:1px solid #b9c4d3;background:#fff!important;color:#14213d!important;cursor:pointer}
.zim-savebar{position:sticky;bottom:0;background:#0b2a4a!important;color:#fff!important;padding:14px 18px;border-radius:12px;display:flex;gap:14px;align-items:center;flex-wrap:wrap;z-index:50;box-shadow:0 4px 18px rgba(0,0,0,.35);margin-top:16px}
.zim-pager{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin:14px 0;color:#fff!important}
.zim-pager a{padding:9px 14px;border:1px solid #b9c4d3;border-radius:8px;background:#fff!important;color:#14213d!important;text-decoration:none}
@media(max-width:860px){
 .zim-field{grid-template-columns:1fr;gap:5px}
 .zim-field>label,.zim-flabel{text-align:left}
 .zim-fields{grid-template-columns:1fr}
 .zim-fields .zim-field{grid-template-columns:1fr}
 .zim-rowhead{grid-template-columns:26px 56px 1fr}
 .zim-rowhead img{width:56px;height:56px}
}

/* v1.0.6: beat zenX Admin dark skin (body.zenx-admin-skin.zenx-dark label{color:#f2f6fb!important}
   specificity 0,2,2 beat .zim-quick label 0,1,1 -> white text on light panels).
   ID selector (1,x,x) + inline styles below win in both themes. */
#zim-page .zim-panel,#zim-page .zim-quick,#zim-page .zim-row{background:#ffffff!important;color:#111111!important}
#zim-page .zim-quick{background:#f2fbf4!important}
#zim-page .zim-panel h2,#zim-page .zim-quick h3,#zim-page .zim-name{color:#111111!important;opacity:1!important}
#zim-page label,#zim-page .zim-flabel,#zim-page .zim-check,#zim-page .zim-choice,#zim-page .zim-sub,#zim-page .zim-hint,#zim-page .zim-stat,#zim-page .zim-stat b{color:#111111!important;opacity:1!important;visibility:visible!important}
#zim-page .zim-sub,#zim-page .zim-hint{color:#333f52!important}
#zim-page .zim-choice,#zim-page .zim-check{background:#ffffff!important}
#zim-page input[type=text],#zim-page input[type=number],#zim-page select{background:#ffffff!important;color:#111111!important;opacity:1!important}
#zim-page .zim-row a{color:#0b57d0!important}
#zim-page .zim-badge.zim-in{color:#0d652d!important}#zim-page .zim-badge.zim-drop{color:#8a4b00!important}
#zim-page .zim-badge.zim-low{color:#8c1d18!important}#zim-page .zim-badge.zim-off{color:#444444!important}
#zim-page .zim-step,#zim-page .zim-qtycell button{background:#ffffff!important;color:#111111!important}
/* v1.1.3: the hidden cmd/securityToken inputs at the top of the Find and
   Bulk panels were rendering as a small stray rounded "D" outline above
   the panel heading in the admin skin. Force them fully hidden. */
#zim-page input[type=hidden]{display:none!important;width:0!important;height:0!important;min-height:0!important;padding:0!important;margin:0!important;border:0!important;background:transparent!important}
#zim-page .zim-panel{padding:6px 18px!important}
/* v1.1.3: dark-mode labels — the text sits in a <span> inside each
   <label> and carried an inline color:#111111!important, which beats
   every external rule and which the JS flip missed, leaving
   Search/Category/etc. dark-on-dark. Inline forced colours are gone;
   CSS below handles light and dark, no JS timing involved. */
body.zenx-dark #zim-page label,body.zenx-dark #zim-page label span,body.zenx-dark #zim-page .zim-flabel,body.zenx-dark #zim-page .zim-panel h2,body.zenx-dark #zim-page .zim-quick h3,body.zenx-dark #zim-page .zim-name,body.zenx-dark #zim-page .zim-sub,body.zenx-dark #zim-page .zim-hint,body.zenx-dark #zim-page .zim-stat,body.zenx-dark #zim-page .zim-stat b,body.zenx-dark #zim-page .zim-badge,body.zenx-dark #zim-page .zim-check,body.zenx-dark #zim-page .zim-choice{color:#f4f8fc!important;opacity:1!important;visibility:visible!important}
body.zenx-dark #zim-page .zim-panel,body.zenx-dark #zim-page .zim-row,body.zenx-dark #zim-page .zim-quick,body.zenx-dark #zim-page .zim-stat,body.zenx-dark #zim-page .zim-choice,body.zenx-dark #zim-page .zim-check,body.zenx-dark #zim-page .zim-step,body.zenx-dark #zim-page .zim-qtycell button,body.zenx-dark #zim-page .zim-row-step,body.zenx-dark #zim-page .zim-tabs a:not(.on),body.zenx-dark #zim-page .zim-pager a{background-color:#1e242e!important;color:#f4f8fc!important;border-color:#465262!important}
body.zenx-dark #zim-page input[type=text],body.zenx-dark #zim-page input[type=number],body.zenx-dark #zim-page input[type=search],body.zenx-dark #zim-page select{background-color:#14181f!important;color:#f4f8fc!important;border-color:#465262!important}
</style>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<div class="container-fluid"><div class="zim-wrap" id="zim-page">
<h1>zenX Inventory Updater <span style="font-size:16px;opacity:.85">v1.1.8</span></h1>
<div class="zim-tabs" role="navigation" aria-label="Inventory">
  <a href="<?php echo zen_href_link(FILENAME_ZENX_INVENTORY_UPDATER, 'tab=bulk'); ?>">Bulk edit</a>
  <a class="on" href="<?php echo zen_href_link(FILENAME_ZENX_INVENTORY_MAINTENANCE); ?>">Maintenance</a>
  <a href="<?php echo zen_href_link(FILENAME_ZENX_INVENTORY_UPDATER, 'tab=scan'); ?>">Scan count</a>
  <a href="<?php echo zen_href_link(FILENAME_ZENX_INVENTORY_UPDATER, 'tab=csv'); ?>">CSV import / export</a>
  <a href="<?php echo zen_href_link(FILENAME_ZENX_INVENTORY_UPDATER, 'tab=audit'); ?>">Audit</a>
  <a href="<?php echo zen_href_link(FILENAME_ZENX_INVENTORY_UPDATER, 'tab=settings'); ?>">Settings</a>
</div>
<p style="color:#fff!important;margin:4px 0 10px">Maintenance: barcode, In Store / Ships from Vendor, shipping tag and stock location. Prices are display-only here — edit prices on Bulk edit.</p>


<?php if ($quick) { $qloc = (($quick['Shipping'] ?? '') === 'Stock') ? 'In Store' : 'Ships from Vendor'; ?>
<section class="zim-quick" aria-label="Quick count">
  <h3><?php echo zim_e($quick['products_name']); ?></h3>
  <div class="zim-sub">Model <b><?php echo zim_e($quick['products_model']); ?></b>
    <?php if (!empty($quick['products_barcode'])) echo ' · Barcode <b>' . zim_e($quick['products_barcode']) . '</b>'; ?>
    · <?php echo zim_e($qloc); ?> · Current qty <b><?php echo zim_qty($quick['products_quantity']); ?></b></div>
  <?php echo zim_barcode_svg((string)$quick['products_barcode']); ?>
  <form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_INVENTORY_MAINTENANCE); ?>">
    <input type="hidden" name="securityToken" value="<?php echo zim_e($_SESSION['securityToken'] ?? ''); ?>">
    <input type="hidden" name="action" value="quick">
    <input type="hidden" name="pid" value="<?php echo (int)$quick['products_id']; ?>">
    <div class="zim-field"><span class="zim-flabel">Quantity action:</span>
      <div class="zim-qtyrow" style="margin-top:0">
        <label class="zim-choice" title="Replace the current quantity with the number below"><input type="radio" name="mode" value="set" checked> <span>Set qty to</span></label>
        <label class="zim-choice" title="Add the number below to the current quantity"><input type="radio" name="mode" value="add"> <span>Add</span></label>
        <label class="zim-choice" title="Subtract the number below from the current quantity"><input type="radio" name="mode" value="sub"> <span>Subtract</span></label>
      </div>
    </div>
    <div class="zim-field"><label for="zim-quick-qty"><span>Quantity:</span></label>
      <div class="zim-qtyrow" style="margin-top:0">
        <button type="button" class="zim-step" data-step="-1" aria-label="Minus one" title="Decrease the quantity number by 1">−</button>
        <input type="number" name="amount" id="zim-quick-qty" value="<?php echo zim_qty($quick['products_quantity']); ?>" min="0" step="any" inputmode="decimal" title="Quantity number used by Set, Add or Subtract">
        <button type="button" class="zim-step" data-step="1" aria-label="Plus one" title="Increase the quantity number by 1">+</button>
      </div>
    </div>
    <div class="zim-field"><span class="zim-flabel">Badge selector:</span>
      <div class="zim-qtyrow" style="margin-top:0">
        <label class="zim-choice" title="Ticked = this product is stocked In Store. Unticked = Ships from Vendor (drop-ship)."><input type="checkbox" name="quick_instore" value="1" <?php echo $qloc === 'In Store' ? 'checked' : ''; ?>> <span>In Store</span></label>
        <button type="submit" class="zim-btn green" title="Save the quantity action and In Store setting for this product">Save qty</button>
      </div>
    </div>
  </form>
</section>
<?php } elseif ($q !== '' && $stats['total'] === 0) { ?>
<div class="alert alert-warning">No product matches “<?php echo zim_e($q); ?>”. Check the barcode, or search by model/name below. If this barcode is not assigned yet, find the product by model and type the barcode into its Barcode box, then Save.</div>
<?php } ?>

<form method="get" action="<?php echo zen_href_link(FILENAME_ZENX_INVENTORY_MAINTENANCE); ?>" class="zim-panel">
  <input type="hidden" name="cmd" value="zenx_inventory_maintenance">
  <h2>Find products</h2>
  <div class="zim-field zim-search"><label for="zim-q"><span>Search:</span></label>
    <input type="text" name="q" id="zim-q" value="<?php echo zim_e($q); ?>" placeholder="Name, model / SKU, MPN or barcode — e.g. Tigertail, 20101N" autocomplete="off" autocapitalize="off" inputmode="search"></div>
  <div class="zim-field"><label for="zim-cat"><span>Category:</span></label>
    <div><input type="text" name="cat" id="zim-cat" list="zim-cats" value="<?php echo $catId ? zim_e($catId . ' — ' . zim_cat_path($catId, $catNames, $catParent)) : ''; ?>" placeholder="All categories — type to find">
    <datalist id="zim-cats">
      <?php foreach ($catNames as $id => $name) { echo '<option value="' . $id . ' — ' . zim_e(zim_cat_path($id, $catNames, $catParent)) . '">'; } ?>
    </datalist></div></div>
  <div class="zim-field"><label for="zim-mfr"><span>Manufacturer:</span></label>
    <select name="mfr" id="zim-mfr"><option value="">All manufacturers</option>
      <?php foreach ($manufacturers as $mf) { echo '<option value="' . (int)$mf['manufacturers_id'] . '"' . ($mfrId === (int)$mf['manufacturers_id'] ? ' selected' : '') . '>' . zim_e($mf['manufacturers_name']) . '</option>'; } ?>
    </select></div>
  <div class="zim-field"><label for="zim-stock"><span>Stock:</span></label>
    <select name="stock" id="zim-stock">
      <?php foreach (['all'=>'All','instock'=>'Qty in stock (> 0)','low'=>'Low stock','instore_zero'=>'In Store but qty 0','dropship'=>'Drop-ship / ships from vendor','missing_barcode'=>'Missing barcode'] as $k=>$label) {
        echo '<option value="' . $k . '"' . ($stock === $k ? ' selected' : '') . '>' . $label . '</option>'; } ?>
    </select></div>
  <div class="zim-field"><label for="zim-low"><span>Low-stock threshold:</span></label>
    <input type="number" name="low" id="zim-low" value="<?php echo zim_qty($low); ?>" min="0" step="any" style="max-width:180px"></div>
  <div class="zim-field"><label for="zim-sort"><span>Sort:</span></label>
    <select name="sort" id="zim-sort">
      <?php foreach (['exact'=>'Exact barcode/model first','name'=>'Name','model'=>'Model','qty_asc'=>'Qty low → high','qty_desc'=>'Qty high → low','recent'=>'Recently changed'] as $k=>$label) {
        echo '<option value="' . $k . '"' . ($sort === $k ? ' selected' : '') . '>' . $label . '</option>'; } ?>
    </select></div>
  <div class="zim-field"><label for="zim-per"><span>Per page:</span></label>
    <select name="per" id="zim-per" style="max-width:180px">
      <?php foreach ([25,50,100] as $n) echo '<option value="' . $n . '"' . ($perPage === $n ? ' selected' : '') . '>' . $n . '</option>'; ?>
    </select></div>
  <div class="zim-field"><span class="zim-flabel">Active / Inactive:</span>
    <label class="zim-check"><input type="checkbox" name="inactive" value="1" <?php echo $includeInactive ? 'checked' : ''; ?>> <span>Include inactive products</span></label></div>
  <div class="zim-field"><span class="zim-flabel"></span>
    <div><button type="submit" class="zim-btn">Search</button>
    <a href="<?php echo zen_href_link(FILENAME_ZENX_INVENTORY_MAINTENANCE); ?>" style="margin-left:14px">Clear filters</a></div></div>
</form>

<div class="zim-stats">
  <span class="zim-stat"><b><?php echo number_format($stats['total']); ?></b> matching</span>
  <span class="zim-stat"><b><?php echo number_format($stats['instock']); ?></b> with qty &gt; 0</span>
  <span class="zim-stat"><b><?php echo number_format($stats['instore']); ?></b> In Store</span>
  <span class="zim-stat"><b><?php echo number_format($stats['low']); ?></b> low (≤ <?php echo zim_qty($low); ?>)</span>
  <span class="zim-stat"><b><?php echo number_format($stats['missing']); ?></b> missing barcode</span>
</div>

<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_INVENTORY_MAINTENANCE); ?>" id="zim-save-form">
<input type="hidden" name="securityToken" value="<?php echo zim_e($_SESSION['securityToken'] ?? ''); ?>">
<input type="hidden" name="action" value="save">
<input type="hidden" name="filter_qs" value="<?php echo zim_e($filterQs . ($zimPage > 1 ? '&page=' . $zimPage : '')); ?>">

<div class="zim-panel">
  <h2>Bulk actions</h2>
  <div class="zim-field"><span class="zim-flabel">Select:</span>
    <label class="zim-check"><input type="checkbox" id="zim-check-all"> <span>Select all products on this page</span></label></div>
  <div class="zim-field"><label for="zim-bulk-loc"><span>Set location:</span></label>
    <select id="zim-bulk-loc"><option value="">— choose —</option><option value="instore">In Store</option><option value="vendor">Ships from Vendor</option></select></div>
  <div class="zim-field"><label for="zim-bulk-qty"><span>Set quantity:</span></label>
    <input type="number" id="zim-bulk-qty" min="0" step="any" placeholder="Qty" style="max-width:180px"></div>
  <div class="zim-field"><label for="zim-bulk-tag"><span>Set shipping tag:</span></label>
    <select id="zim-bulk-tag"><option value="">— choose —</option>
      <?php foreach ($tags as $t) echo '<option value="' . zim_e($t) . '">' . zim_e($t) . '</option>'; ?>
    </select></div>
  <div class="zim-field"><span class="zim-flabel"></span>
    <div><button type="button" class="zim-btn" id="zim-bulk-apply">Apply to selected</button>
    <span class="zim-hint">Fills the rows below — then press Save changes.</span></div></div>
</div>

<?php if (!$rows) { echo '<div class="alert alert-info">No products match these filters.</div>'; } ?>
<?php foreach ($rows as $r) {
    $pid = (int)$r['products_id'];
    $loc = (($r['Shipping'] ?? '') === 'Stock') ? 'instore' : 'vendor';
    $qty = (float)$r['products_quantity'];
    $img = trim((string)($r['products_image'] ?? ''));
?>
<article class="zim-row" data-pid="<?php echo $pid; ?>">
  <div class="zim-rowhead">
    <div><input type="checkbox" class="zim-check" style="width:20px;height:20px" aria-label="Select <?php echo zim_e($r['products_model']); ?>"></div>
    <div><?php if ($img !== '') echo '<img src="../images/' . zim_e($img) . '" alt="" loading="lazy">'; ?></div>
    <div>
      <div class="zim-name"><?php echo zim_e($r['products_name']); ?></div>
      <div class="zim-sub">Model <b><?php echo zim_e($r['products_model']); ?></b>
        <?php if (!empty($r['products_mpn'])) echo ' · MPN ' . zim_e($r['products_mpn']); ?>
        <?php if (!empty($r['manufacturers_name'])) echo ' · ' . zim_e($r['manufacturers_name']); ?>
        <?php if (!empty($r['vendor'])) echo ' · Vendor ' . zim_e($r['vendor']); ?><br>
        <?php $mc = (int)$r['master_categories_id']; if ($mc && isset($catNames[$mc])) echo zim_e(zim_cat_path($mc, $catNames, $catParent)) . '<br>'; ?>
        Price $<?php echo number_format((float)$r['products_price'], 2); ?> (display only)
        · <a href="<?php echo zen_href_link('product', 'pID=' . $pid . '&action=new_product'); ?>">Edit product</a>
        <?php if (defined('FILENAME_ZENX_BARCODE_LABELS')) { ?>· <a href="<?php echo zen_href_link(FILENAME_ZENX_BARCODE_LABELS, 'q=' . urlencode((string)$r['products_model'])); ?>">Print label</a><?php } ?>
      </div>
      <div style="margin-top:6px">
        <?php if ($loc === 'instore') echo '<span class="zim-badge zim-in">In Store</span>'; else echo '<span class="zim-badge zim-drop">Ships from Vendor</span>'; ?>
        <?php if ($qty > 0 && $qty <= $low) echo ' <span class="zim-badge zim-low">Low stock</span>'; ?>
        <?php if ((int)$r['products_status'] !== 1) echo ' <span class="zim-badge zim-off">Inactive</span>'; ?>
      </div>
    </div>
  </div>
  <div class="zim-fields">
    <div class="zim-field"><label for="qty-<?php echo $pid; ?>"><span>Quantity:</span></label>
      <div class="zim-qtycell">
        <button type="button" class="zim-row-step" data-step="-1" aria-label="Minus one">−</button>
        <input type="number" id="qty-<?php echo $pid; ?>" name="rows[<?php echo $pid; ?>][qty]" value="<?php echo zim_qty($qty); ?>" min="0" step="any" inputmode="decimal" class="zim-track zim-qty">
        <button type="button" class="zim-row-step" data-step="1" aria-label="Plus one">+</button>
      </div></div>
    <div class="zim-field"><label for="bc-<?php echo $pid; ?>"><span>Barcode:</span></label>
      <div><input type="text" id="bc-<?php echo $pid; ?>" name="rows[<?php echo $pid; ?>][barcode]" value="<?php echo zim_e($r['products_barcode']); ?>" placeholder="No barcode — type to assign" autocomplete="off" class="zim-track">
      <?php if (!empty($r['products_barcode'])) echo '<div style="margin-top:5px">' . zim_barcode_svg((string)$r['products_barcode']) . '</div>'; ?></div></div>
    <div class="zim-field"><label for="loc-<?php echo $pid; ?>"><span>Badge selector:</span></label>
      <select id="loc-<?php echo $pid; ?>" name="rows[<?php echo $pid; ?>][location]" class="zim-track zim-loc">
        <option value="instore" <?php echo $loc === 'instore' ? 'selected' : ''; ?>>In Store</option>
        <option value="vendor" <?php echo $loc === 'vendor' ? 'selected' : ''; ?>>Ships from Vendor (drop-ship)</option>
      </select></div>
    <div class="zim-field"><label for="tag-<?php echo $pid; ?>"><span>Shipping tag:</span></label>
      <div><select id="tag-<?php echo $pid; ?>" name="rows[<?php echo $pid; ?>][tag]" class="zim-track zim-tag" title="Shipping tag — pick the vendor/method tag shipping rates by">
        <?php $curTag = trim((string)($r['Shipping'] ?? ''));
              echo '<option value=""' . ($curTag === '' ? ' selected' : '') . '>(no tag)</option>';
              foreach ($tags as $t) echo '<option value="' . zim_e($t) . '"' . ($curTag === $t ? ' selected' : '') . '>' . zim_e($t) . '</option>';
              if ($curTag !== '' && !in_array($curTag, $tags, true)) echo '<option value="' . zim_e($curTag) . '" selected>' . zim_e($curTag) . '</option>';
              echo '<option value="__zim_new__">Other — type a new tag…</option>'; ?>
      </select>
      <input type="text" name="rows[<?php echo $pid; ?>][tag_new]" value="" placeholder="Type the new shipping tag" autocomplete="off" class="zim-track zim-tag-new" style="display:none;margin-top:6px">
      <div class="zim-hint">In Store forces tag “Stock”. Drop-ship needs its vendor tag.</div></div></div>
    <div class="zim-field"><label for="sl-<?php echo $pid; ?>"><span>Stock location:</span></label>
      <input type="text" id="sl-<?php echo $pid; ?>" name="rows[<?php echo $pid; ?>][stock_location]" value="<?php echo zim_e($r['products_stock_location']); ?>" placeholder="e.g. Aisle 3 / Tower" class="zim-track"></div>
    <div class="zim-field"><span class="zim-flabel">Active:</span>
      <label class="zim-check"><input type="hidden" name="rows[<?php echo $pid; ?>][status]" value="0">
        <input type="checkbox" name="rows[<?php echo $pid; ?>][status]" value="1" class="zim-track" <?php echo (int)$r['products_status'] === 1 ? 'checked' : ''; ?>> <span>Active on website</span></label></div>
  </div>
</article>
<?php } ?>

<div class="zim-savebar">
  <button type="submit" class="zim-btn green">Save changes</button>
  <span id="zim-dirty-count">No changes yet</span>
  <span style="opacity:.85">Only changed rows are saved. Every save is written to the audit trail.</span>
</div>
</form>

<nav class="zim-pager" aria-label="Pages">
  <?php if ($zimPage > 1) echo '<a href="' . $pageUrl(['page'=>$zimPage-1]) . '">← Previous</a>'; ?>
  <span>Page <?php echo $zimPage; ?> of <?php echo $totalPages; ?> · <?php echo number_format($stats['total']); ?> products</span>
  <?php if ($zimPage < $totalPages) echo '<a href="' . $pageUrl(['page'=>$zimPage+1]) . '">Next →</a>'; ?>
</nav>

</div></div>
<script>
(function(){
  var scanInput=document.getElementById('zim-q');
  var quickQty=document.getElementById('zim-quick-qty');
  if(quickQty){quickQty.focus();quickQty.select();}
  else if(scanInput){scanInput.focus();scanInput.select();}

  document.querySelectorAll('.zim-step').forEach(function(b){
    b.addEventListener('click',function(){
      if(!quickQty)return;
      quickQty.value=Math.max(0,(parseFloat(quickQty.value)||0)+parseFloat(b.dataset.step));
      quickQty.focus();
    });
  });

  var zimDirty=false;
  window.addEventListener('beforeunload',function(e){if(zimDirty){e.preventDefault();e.returnValue='';}});
  var zimForm=document.getElementById('zim-save-form');
  if(zimForm)zimForm.addEventListener('submit',function(){zimDirty=false;});
  function markDirty(el){
    zimDirty=true;
    var row=el.closest('.zim-row'); if(row)row.classList.add('dirty');
    var n=document.querySelectorAll('.zim-row.dirty').length;
    document.getElementById('zim-dirty-count').textContent=n? n+' row(s) changed':'No changes yet';
  }
  document.querySelectorAll('.zim-track').forEach(function(el){
    el.addEventListener('input',function(){markDirty(el);});
    el.addEventListener('change',function(){markDirty(el);syncTag(el);});
  });
  function syncTag(el){
    var row=el.closest('.zim-row'); if(!row)return;
    var loc=row.querySelector('.zim-loc'), tag=row.querySelector('.zim-tag');
    if(loc&&tag&&loc.value==='instore'&&el!==tag){tag.value='Stock';}
    if(tag){var nt=row.querySelector('.zim-tag-new');
      if(nt){nt.style.display=(tag.value==='__zim_new__')?'':'none';
        if(tag.value==='__zim_new__'&&el===tag)nt.focus();}}
  }
  document.querySelectorAll('.zim-tag').forEach(function(t){
    t.addEventListener('change',function(){syncTag(t);});
  });
  document.querySelectorAll('.zim-row-step').forEach(function(b){
    b.addEventListener('click',function(){
      var row=b.closest('.zim-row'), input=row.querySelector('.zim-qty');
      input.value=Math.max(0,(parseFloat(input.value)||0)+parseFloat(b.dataset.step));
      markDirty(input);
    });
  });
  var checkAll=document.getElementById('zim-check-all');
  if(checkAll)checkAll.addEventListener('change',function(){
    document.querySelectorAll('.zim-check').forEach(function(c){c.checked=checkAll.checked;});
  });
  var bulkBtn=document.getElementById('zim-bulk-apply');
  if(bulkBtn)bulkBtn.addEventListener('click',function(){
    var loc=document.getElementById('zim-bulk-loc').value;
    var qty=document.getElementById('zim-bulk-qty').value;
    var btag=document.getElementById('zim-bulk-tag').value;
    document.querySelectorAll('.zim-row').forEach(function(row){
      if(!row.querySelector('.zim-check').checked)return;
      if(loc){var s=row.querySelector('.zim-loc');s.value=loc;syncTag(s);markDirty(s);}
      if(qty!==''){var i=row.querySelector('.zim-qty');i.value=qty;markDirty(i);}
      if(btag){var tg=row.querySelector('.zim-tag');tg.value=btag;
        var lc=row.querySelector('.zim-loc');if(lc)lc.value=(btag==='Stock')?'instore':'vendor';
        syncTag(tg);markDirty(tg);}
    });
  });


  // Dark-aware label forcing: near-black text on the light panels in
  // light mode; near-white labels on dark panels when the admin skin
  // dark mode is on (body.zenx-dark). Inline !important styles in the
  // markup pin #111111, so this runs after render and on timers.
  function zimForceDark(){
    var dark=document.body.classList.contains('zenx-dark');
    var fg=dark?'#f4f8fc':'#111111';
    document.querySelectorAll('#zim-page .zim-panel label,#zim-page .zim-panel label span,#zim-page .zim-quick label,#zim-page .zim-quick label span,#zim-page .zim-row label,#zim-page .zim-row label span,#zim-page .zim-flabel,#zim-page .zim-choice span,#zim-page .zim-check span,#zim-page .zim-panel h2,#zim-page .zim-quick h3,#zim-page .zim-name,#zim-page .zim-sub,#zim-page .zim-hint,#zim-page .zim-stat,#zim-page .zim-stat b,#zim-page .zim-badge').forEach(function(el){
      el.style.setProperty('color',fg,'important');
      el.style.setProperty('opacity','1','important');
      el.style.setProperty('visibility','visible','important');
    });
    if(dark){
      document.querySelectorAll('#zim-page .zim-panel,#zim-page .zim-row,#zim-page .zim-quick,#zim-page .zim-stat,#zim-page .zim-choice,#zim-page .zim-step,#zim-page .zim-qtycell button,#zim-page .zim-tabs a:not(.on),#zim-page .zim-pager a').forEach(function(el){
        el.style.setProperty('background-color','#1e242e','important');
        el.style.setProperty('color','#f4f8fc','important');
        el.style.setProperty('border-color','#465262','important');
      });
      document.querySelectorAll('#zim-page input[type=text],#zim-page input[type=number],#zim-page select').forEach(function(el){
        el.style.setProperty('background-color','#14181f','important');
        el.style.setProperty('color','#f4f8fc','important');
        el.style.setProperty('border-color','#465262','important');
      });
    }
  }
  zimForceDark();
  document.addEventListener('DOMContentLoaded',zimForceDark);
  setTimeout(zimForceDark,300); setTimeout(zimForceDark,1200);
})();
</script>
<!-- footer //-->
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
<!-- footer_eof //-->
</body>
</html>
<?php require DIR_WS_INCLUDES . 'application_bottom.php'; ?>
