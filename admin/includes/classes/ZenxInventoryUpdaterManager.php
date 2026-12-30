<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/**
 * zenX Inventory Updater — manager.
 * Original code. Bulk stock/price/status editing, scan-to-count,
 * CSV import/export with dry-run preview, POSM variant stock,
 * and a full audit trail with undo.
 */
class ZenxInventoryUpdaterManager
{
    public static function e($v): string
    {
        return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
    }

    public static function setting(string $key, string $default = ''): string
    {
        return defined($key) ? (string)constant($key) : $default;
    }

    public static function enabled(): bool
    {
        return self::setting('ZENX_INVENTORY_UPDATER_ENABLED', 'true') === 'true';
    }

    private static function p(): string
    {
        return defined('DB_PREFIX') ? DB_PREFIX : '';
    }

    private static $columns = null;
    public static function hasColumn(string $col): bool
    {
        global $db;
        if (self::$columns === null) {
            self::$columns = [];
            $r = $db->Execute("SHOW COLUMNS FROM " . self::p() . "products");
            while (!$r->EOF) { self::$columns[$r->fields['Field']] = true; $r->MoveNext(); }
        }
        return !empty(self::$columns[$col]);
    }

    private static $tables = [];
    public static function hasTable(string $table): bool
    {
        global $db;
        if (!isset(self::$tables[$table])) {
            $r = $db->Execute("SHOW TABLES LIKE '" . self::p() . $table . "'");
            self::$tables[$table] = !$r->EOF;
        }
        return self::$tables[$table];
    }

    public static function esc(string $v): string
    {
        global $db;
        return method_exists($db, 'prepare_input') ? $db->prepare_input($v) : addslashes($v);
    }

    // ---------- listing ----------

    public static function manufacturers(): array
    {
        global $db;
        $out = [];
        $r = $db->Execute("SELECT manufacturers_id, manufacturers_name FROM " . self::p()
            . "manufacturers ORDER BY manufacturers_name");
        while (!$r->EOF) { $out[] = $r->fields; $r->MoveNext(); }
        return $out;
    }

    public static function categories(): array
    {
        global $db;
        $out = [];
        $r = $db->Execute("SELECT c.categories_id, c.parent_id, cd.categories_name FROM " . self::p()
            . "categories c JOIN " . self::p() . "categories_description cd"
            . " ON cd.categories_id = c.categories_id AND cd.language_id = 1"
            . " ORDER BY cd.categories_name LIMIT 6000");
        $byId = [];
        while (!$r->EOF) { $byId[(int)$r->fields['categories_id']] = $r->fields; $r->MoveNext(); }
        foreach ($byId as $id => $row) {
            $path = [$row['categories_name']];
            $pid = (int)$row['parent_id']; $guard = 0;
            while ($pid > 0 && isset($byId[$pid]) && $guard++ < 10) {
                array_unshift($path, $byId[$pid]['categories_name']);
                $pid = (int)$byId[$pid]['parent_id'];
            }
            $out[] = ['categories_id' => $id, 'path' => implode(' > ', $path)];
        }
        usort($out, fn($a, $b) => strcasecmp($a['path'], $b['path']));
        return $out;
    }

    private static function whereClause(array $f): string
    {
        $where = ['1=1'];
        $q = trim((string)($f['q'] ?? ''));
        if ($q !== '') {
            $qe = self::esc($q);
            $parts = ["p.products_model LIKE '%$qe%'", "pd.products_name LIKE '%$qe%'"];
            if (self::hasColumn('products_barcode')) $parts[] = "p.products_barcode LIKE '%$qe%'";
            if (ctype_digit($q)) $parts[] = "p.products_id = " . (int)$q;
            $where[] = '(' . implode(' OR ', $parts) . ')';
        }
        if (!empty($f['manufacturer_id'])) $where[] = 'p.manufacturers_id = ' . (int)$f['manufacturer_id'];
        if (!empty($f['category_id'])) {
            $cid = (int)$f['category_id'];
            $where[] = "(p.master_categories_id = $cid OR EXISTS (SELECT 1 FROM " . self::p()
                . "products_to_categories p2c WHERE p2c.products_id = p.products_id AND p2c.categories_id = $cid))";
        }
        $status = (string)($f['status'] ?? '1');
        if ($status === '1' || $status === '0') $where[] = 'p.products_status = ' . (int)$status;
        $low = max(0, (int)self::setting('ZENX_INVENTORY_UPDATER_LOW_STOCK', '5'));
        switch ((string)($f['stock'] ?? 'all')) {
            case 'in':  $where[] = 'p.products_quantity > 0'; break;
            case 'out': $where[] = 'p.products_quantity = 0'; break;
            case 'low': $where[] = "p.products_quantity > 0 AND p.products_quantity <= $low"; break;
            case 'neg': $where[] = 'p.products_quantity < 0'; break;
        }
        if (!empty($f['call_only']) && self::hasColumn('product_is_call')) $where[] = 'p.product_is_call = 1';
        return implode(' AND ', $where);
    }

    public static function search(array $f, int $page, int $perPage): array
    {
        global $db;
        $where = self::whereClause($f);
        $from = " FROM " . self::p() . "products p"
            . " JOIN " . self::p() . "products_description pd ON pd.products_id = p.products_id AND pd.language_id = 1"
            . " LEFT JOIN " . self::p() . "manufacturers m ON m.manufacturers_id = p.manufacturers_id";
        $cnt = $db->Execute("SELECT COUNT(*) AS c" . $from . " WHERE $where");
        $total = (int)$cnt->fields['c'];
        $sorts = [
            'name' => 'pd.products_name', 'model' => 'p.products_model',
            'qty_asc' => 'p.products_quantity ASC', 'qty_desc' => 'p.products_quantity DESC',
            'price_asc' => 'p.products_price ASC', 'price_desc' => 'p.products_price DESC',
            'modified' => 'p.products_last_modified DESC',
        ];
        $sort = $sorts[(string)($f['sort'] ?? 'name')] ?? $sorts['name'];
        $qTrim = trim((string)($f['q'] ?? ''));
        if ($qTrim !== '') {
            // Exact model/barcode match first, so scanning a model lands on it.
            $qe = self::esc($qTrim);
            $sort = "(p.products_model = '$qe') DESC, " . $sort;
        }
        $offset = max(0, ($page - 1) * $perPage);
        $extra = '';
        if (self::hasColumn('products_barcode')) $extra .= ', p.products_barcode';
        if (self::hasColumn('products_cost')) $extra .= ', p.products_cost';
        if (self::hasColumn('product_is_call')) $extra .= ', p.product_is_call';
        $variant = self::hasTable('products_options_stock')
            ? ", (SELECT COUNT(*) FROM " . self::p() . "products_options_stock s WHERE s.products_id = p.products_id) AS variant_count"
            . ", (SELECT COALESCE(SUM(s2.products_quantity),0) FROM " . self::p() . "products_options_stock s2 WHERE s2.products_id = p.products_id) AS variant_qty"
            : ", 0 AS variant_count, 0 AS variant_qty";
        $r = $db->Execute("SELECT p.products_id, p.products_model, p.products_quantity, p.products_price,"
            . " p.products_status, p.products_image, p.manufacturers_id, pd.products_name,"
            . " m.manufacturers_name" . $extra . $variant . $from
            . " WHERE $where ORDER BY $sort LIMIT $perPage OFFSET $offset");
        $rows = [];
        while (!$r->EOF) { $rows[] = $r->fields; $r->MoveNext(); }
        return ['rows' => $rows, 'total' => $total];
    }

    public static function variants(int $productsId): array
    {
        global $db;
        if (!self::hasTable('products_options_stock')) return [];
        $r = $db->Execute("SELECT s.pos_id, s.pos_model, s.products_quantity,"
            . " GROUP_CONCAT(DISTINCT ovd.products_options_values_name ORDER BY ovd.products_options_values_name SEPARATOR ' / ') AS label"
            . " FROM " . self::p() . "products_options_stock s"
            . " LEFT JOIN " . self::p() . "products_options_stock_attributes a ON a.pos_id = s.pos_id"
            . " LEFT JOIN " . self::p() . "products_options_values ovd"
            . "   ON ovd.products_options_values_id = a.options_values_id AND ovd.language_id = 1"
            . " WHERE s.products_id = $productsId GROUP BY s.pos_id ORDER BY label, s.pos_model");
        $out = [];
        while (!$r->EOF) { $out[] = $r->fields; $r->MoveNext(); }
        return $out;
    }

    public static function findByScan(string $code): ?array
    {
        global $db;
        $code = trim($code);
        if ($code === '') return null;
        $ce = self::esc($code);
        $extra = self::hasColumn('products_barcode') ? ', p.products_barcode' : '';
        $base = "SELECT p.products_id, p.products_model, p.products_quantity, p.products_price,"
            . " p.products_status, pd.products_name" . $extra
            . " FROM " . self::p() . "products p"
            . " JOIN " . self::p() . "products_description pd ON pd.products_id = p.products_id AND pd.language_id = 1";
        // Variant (POSM) model first — a scanned color bag is that variant.
        if (self::hasTable('products_options_stock')) {
            $r = $db->Execute("SELECT s.pos_id, s.pos_model, s.products_quantity AS variant_quantity, s.products_id"
                . " FROM " . self::p() . "products_options_stock s WHERE s.pos_model = '$ce' LIMIT 1");
            if (!$r->EOF) {
                $prod = $db->Execute($base . " WHERE p.products_id = " . (int)$r->fields['products_id']);
                if (!$prod->EOF) {
                    $row = $prod->fields;
                    $row['variant'] = $r->fields;
                    return $row;
                }
            }
        }
        $conds = ["p.products_model = '$ce'"];
        if (self::hasColumn('products_barcode')) $conds[] = "p.products_barcode = '$ce'";
        $r = $db->Execute($base . " WHERE (" . implode(' OR ', $conds) . ") ORDER BY p.products_status DESC LIMIT 1");
        if (!$r->EOF) return $r->fields;
        // Fall back to a contains search, single best match.
        $res = self::search(['q' => $code, 'status' => 'all'], 1, 1);
        return $res['rows'][0] ?? null;
    }

    // ---------- writing (always audited) ----------

    private static function audit(int $pid, string $model, string $field, $old, $new,
                                  string $source, string $reason, int $adminId, string $adminName, string $batch): void
    {
        global $db;
        if (!self::hasTable('zenx_inventory_audit')) return;
        $db->Execute("INSERT INTO " . self::p() . "zenx_inventory_audit"
            . " (products_id, products_model, field_name, old_value, new_value, source, reason,"
            . "  admin_id, admin_name, batch_id, date_added) VALUES ("
            . $pid . ", '" . self::esc($model) . "', '" . self::esc($field) . "', '"
            . self::esc((string)$old) . "', '" . self::esc((string)$new) . "', '"
            . self::esc($source) . "', '" . self::esc($reason) . "', $adminId, '"
            . self::esc($adminName) . "', '" . self::esc($batch) . "', NOW())");
    }

    private static function clearCache(): void
    {
        global $db;
        if (self::hasTable('db_cache')) $db->Execute("TRUNCATE TABLE " . self::p() . "db_cache");
    }

    private static function fmtQty($v): string
    {
        return rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.');
    }

    /**
     * Apply a set of field changes to one product. $changes keys:
     * quantity, price, status, call. Returns number of fields changed.
     */
    public static function applyChanges(int $pid, array $changes, string $source, string $reason,
                                        int $adminId, string $adminName, string $batch, bool $forcePrice = false): int
    {
        global $db;
        $r = $db->Execute("SELECT products_model, products_quantity, products_price, products_status"
            . (self::hasColumn('product_is_call') ? ', product_is_call' : '')
            . " FROM " . self::p() . "products WHERE products_id = $pid");
        if ($r->EOF) return 0;
        $cur = $r->fields;
        $sets = []; $pending = [];
        if (isset($changes['quantity']) && $changes['quantity'] !== '' && $changes['quantity'] !== null) {
            $new = (float)$changes['quantity'];
            if (abs($new - (float)$cur['products_quantity']) > 0.0001) {
                $sets[] = 'products_quantity = ' . $new;
                $pending[] = ['quantity', self::fmtQty($cur['products_quantity']), self::fmtQty($new)];
            }
        }
        if (isset($changes['price']) && $changes['price'] !== '' && $changes['price'] !== null
            && ($forcePrice || self::setting('ZENX_INVENTORY_UPDATER_ALLOW_PRICE', 'true') === 'true')) {
            $new = round((float)$changes['price'], 4);
            if (abs($new - (float)$cur['products_price']) > 0.0001) {
                $sets[] = 'products_price = ' . $new;
                if (self::hasColumn('products_price_sorter')) $sets[] = 'products_price_sorter = ' . $new;
                $pending[] = ['price', number_format((float)$cur['products_price'], 2, '.', ''),
                              number_format($new, 2, '.', '')];
            }
        }
        if (isset($changes['status']) && $changes['status'] !== '' && $changes['status'] !== null) {
            $new = (int)$changes['status'] ? 1 : 0;
            if ($new !== (int)$cur['products_status']) {
                $sets[] = 'products_status = ' . $new;
                $pending[] = ['status', (string)(int)$cur['products_status'], (string)$new];
            }
        }
        if (isset($changes['call']) && self::hasColumn('product_is_call')) {
            $new = (int)$changes['call'] ? 1 : 0;
            if ($new !== (int)($cur['product_is_call'] ?? 0)) {
                $sets[] = 'product_is_call = ' . $new;
                $pending[] = ['call_for_price', (string)(int)($cur['product_is_call'] ?? 0), (string)$new];
            }
        }
        if (!$sets) return 0;
        $sets[] = 'products_last_modified = NOW()';
        $db->Execute("UPDATE " . self::p() . "products SET " . implode(', ', $sets)
            . " WHERE products_id = $pid");
        foreach ($pending as [$field, $old, $new]) {
            self::audit($pid, (string)$cur['products_model'], $field, $old, $new,
                        $source, $reason, $adminId, $adminName, $batch);
        }
        return count($pending);
    }

    public static function applyVariantQty(int $posId, float $newQty, string $source, string $reason,
                                           int $adminId, string $adminName, string $batch): int
    {
        global $db;
        if (!self::hasTable('products_options_stock')) return 0;
        $r = $db->Execute("SELECT s.products_id, s.pos_model, s.products_quantity, p.products_model"
            . " FROM " . self::p() . "products_options_stock s"
            . " JOIN " . self::p() . "products p ON p.products_id = s.products_id"
            . " WHERE s.pos_id = $posId");
        if ($r->EOF) return 0;
        $old = (float)$r->fields['products_quantity'];
        if (abs($newQty - $old) < 0.0001) return 0;
        $db->Execute("UPDATE " . self::p() . "products_options_stock SET products_quantity = $newQty"
            . " WHERE pos_id = $posId");
        $pid = (int)$r->fields['products_id'];
        // Resync parent quantity from the variant sum (stock truth).
        $sum = $db->Execute("SELECT COALESCE(SUM(products_quantity),0) AS s FROM " . self::p()
            . "products_options_stock WHERE products_id = $pid");
        $db->Execute("UPDATE " . self::p() . "products SET products_quantity = " . (float)$sum->fields['s']
            . ", products_last_modified = NOW() WHERE products_id = $pid");
        self::audit($pid, (string)$r->fields['products_model'],
                    'variant_quantity:' . (string)$r->fields['pos_model'],
                    self::fmtQty($old), self::fmtQty($newQty),
                    $source, $reason, $adminId, $adminName, $batch);
        return 1;
    }

    public static function finishBatch(): void { self::clearCache(); }

    public static function newBatch(): string
    {
        return date('YmdHis') . '-' . substr(md5(uniqid('', true)), 0, 6);
    }

    // ---------- CSV ----------

    public static function exportRows(array $f, int $limit = 10000): array
    {
        return self::search($f, 1, $limit)['rows'];
    }

    /** Parse uploaded CSV into normalized rows + errors. */
    public static function parseCsv(string $path): array
    {
        $fh = fopen($path, 'r');
        if (!$fh) return ['rows' => [], 'error' => 'Could not read the uploaded file.'];
        $header = fgetcsv($fh);
        if (!$header) { fclose($fh); return ['rows' => [], 'error' => 'Empty CSV.']; }
        $map = [];
        $aliases = [
            'model' => ['model', 'products_model', 'sku', 'item', 'item_number'],
            'barcode' => ['barcode', 'products_barcode', 'upc', 'ean'],
            'quantity' => ['quantity', 'qty', 'stock', 'products_quantity', 'on_hand', 'count'],
            'price' => ['price', 'products_price', 'retail', 'sell_price'],
            'status' => ['status', 'products_status', 'active', 'enabled'],
        ];
        foreach ($header as $i => $h) {
            $h = strtolower(trim(str_replace([' ', '-'], '_', (string)$h)));
            foreach ($aliases as $field => $names) {
                if (in_array($h, $names, true)) $map[$field] = $i;
            }
        }
        if (!isset($map['model']) && !isset($map['barcode'])) {
            fclose($fh);
            return ['rows' => [], 'error' => 'CSV needs a model (or barcode) column. Headers seen: '
                    . implode(', ', array_map('strval', $header))];
        }
        if (!isset($map['quantity']) && !isset($map['price']) && !isset($map['status'])) {
            fclose($fh);
            return ['rows' => [], 'error' => 'CSV needs at least one of: quantity, price, status.'];
        }
        $rows = []; $line = 1;
        while (($cols = fgetcsv($fh)) !== false && count($rows) < 5000) {
            $line++;
            if ($cols === [null] || trim(implode('', array_map('strval', $cols))) === '') continue;
            $row = ['line' => $line];
            foreach ($map as $field => $i) $row[$field] = trim((string)($cols[$i] ?? ''));
            $rows[] = $row;
        }
        fclose($fh);
        return ['rows' => $rows, 'error' => ''];
    }

    /** Dry-run: match each CSV row and compute the diff. Nothing is written. */
    public static function previewCsv(array $rows): array
    {
        global $db;
        $out = [];
        foreach ($rows as $row) {
            $entry = $row + ['match' => null, 'problem' => '', 'changes' => []];
            $conds = [];
            if (!empty($row['model'])) $conds[] = "p.products_model = '" . self::esc($row['model']) . "'";
            if (!empty($row['barcode']) && self::hasColumn('products_barcode'))
                $conds[] = "p.products_barcode = '" . self::esc($row['barcode']) . "'";
            if (!$conds) { $entry['problem'] = 'No model/barcode on row'; $out[] = $entry; continue; }
            $r = $db->Execute("SELECT p.products_id, p.products_model, p.products_quantity,"
                . " p.products_price, p.products_status, pd.products_name FROM " . self::p() . "products p"
                . " JOIN " . self::p() . "products_description pd ON pd.products_id = p.products_id AND pd.language_id = 1"
                . " WHERE (" . implode(' OR ', $conds) . ") LIMIT 3");
            $found = [];
            while (!$r->EOF) { $found[] = $r->fields; $r->MoveNext(); }
            if (!$found) { $entry['problem'] = 'No product matches'; $out[] = $entry; continue; }
            if (count($found) > 1) {
                // Prefer an exact model match among duplicates.
                $exact = array_values(array_filter($found,
                    fn($x) => ($row['model'] ?? '') !== '' && $x['products_model'] === $row['model']));
                if (count($exact) === 1) $found = $exact;
                else { $entry['problem'] = count($found) . ' products match — skipped'; $out[] = $entry; continue; }
            }
            $cur = $found[0];
            $entry['match'] = $cur;
            if (isset($row['quantity']) && $row['quantity'] !== '' && is_numeric($row['quantity'])
                && abs((float)$row['quantity'] - (float)$cur['products_quantity']) > 0.0001) {
                $entry['changes']['quantity'] = [(float)$cur['products_quantity'], (float)$row['quantity']];
            }
            if (isset($row['price']) && $row['price'] !== '' && is_numeric(str_replace(['$', ','], '', $row['price']))) {
                $newPrice = (float)str_replace(['$', ','], '', $row['price']);
                if (abs($newPrice - (float)$cur['products_price']) > 0.0001) {
                    $entry['changes']['price'] = [(float)$cur['products_price'], $newPrice];
                }
            }
            if (isset($row['status']) && $row['status'] !== '') {
                $s = strtolower($row['status']);
                $newStatus = in_array($s, ['1', 'active', 'enabled', 'yes', 'true', 'on'], true) ? 1
                    : (in_array($s, ['0', 'inactive', 'disabled', 'no', 'false', 'off'], true) ? 0 : null);
                if ($newStatus !== null && $newStatus !== (int)$cur['products_status']) {
                    $entry['changes']['status'] = [(int)$cur['products_status'], $newStatus];
                }
            }
            $out[] = $entry;
        }
        return $out;
    }

    // ---------- audit ----------

    public static function auditRows(string $q, int $limit = 200): array
    {
        global $db;
        if (!self::hasTable('zenx_inventory_audit')) return [];
        $where = '1=1';
        if (trim($q) !== '') {
            $qe = self::esc(trim($q));
            $where = "(products_model LIKE '%$qe%' OR admin_name LIKE '%$qe%' OR source LIKE '%$qe%'"
                   . " OR reason LIKE '%$qe%' OR batch_id LIKE '%$qe%')";
        }
        $r = $db->Execute("SELECT * FROM " . self::p() . "zenx_inventory_audit WHERE $where"
            . " ORDER BY audit_id DESC LIMIT " . max(1, $limit));
        $out = [];
        while (!$r->EOF) { $out[] = $r->fields; $r->MoveNext(); }
        return $out;
    }

    /** Undo one audit entry, only if the current value is still the "new" value. */
    public static function undo(int $auditId, int $adminId, string $adminName): array
    {
        global $db;
        if (!self::hasTable('zenx_inventory_audit')) return [false, 'No audit table.'];
        $r = $db->Execute("SELECT * FROM " . self::p() . "zenx_inventory_audit WHERE audit_id = $auditId");
        if ($r->EOF) return [false, 'Audit entry not found.'];
        $a = $r->fields;
        $pid = (int)$a['products_id']; $field = (string)$a['field_name'];
        $batch = self::newBatch();
        if (str_starts_with($field, 'variant_quantity:')) {
            $posModel = substr($field, strlen('variant_quantity:'));
            $v = $db->Execute("SELECT pos_id, products_quantity FROM " . self::p()
                . "products_options_stock WHERE products_id = $pid AND pos_model = '" . self::esc($posModel) . "'");
            if ($v->EOF) return [false, 'Variant no longer exists.'];
            if (abs((float)$v->fields['products_quantity'] - (float)$a['new_value']) > 0.0001) {
                return [false, 'Variant stock changed since — undo skipped so nothing is overwritten.'];
            }
            self::applyVariantQty((int)$v->fields['pos_id'], (float)$a['old_value'],
                                  'undo', 'Undo audit #' . $auditId, $adminId, $adminName, $batch);
            self::clearCache();
            return [true, 'Variant stock restored to ' . $a['old_value'] . '.'];
        }
        $map = ['quantity' => 'quantity', 'price' => 'price', 'status' => 'status',
                'call_for_price' => 'call'];
        if (!isset($map[$field])) return [false, 'This entry cannot be undone automatically.'];
        $cur = $db->Execute("SELECT products_quantity, products_price, products_status"
            . (self::hasColumn('product_is_call') ? ', product_is_call' : '')
            . " FROM " . self::p() . "products WHERE products_id = $pid");
        if ($cur->EOF) return [false, 'Product no longer exists.'];
        $colMap = ['quantity' => 'products_quantity', 'price' => 'products_price',
                   'status' => 'products_status', 'call_for_price' => 'product_is_call'];
        $current = $cur->fields[$colMap[$field]] ?? null;
        if (abs((float)$current - (float)$a['new_value']) > 0.0001) {
            return [false, 'Value changed since — undo skipped so nothing is overwritten.'];
        }
        $changed = self::applyChanges($pid, [$map[$field] => $a['old_value']],
                                      'undo', 'Undo audit #' . $auditId, $adminId, $adminName, $batch, true);
        self::clearCache();
        return $changed ? [true, 'Restored ' . $field . ' to ' . $a['old_value'] . '.']
                        : [false, 'Nothing to undo.'];
    }
}
