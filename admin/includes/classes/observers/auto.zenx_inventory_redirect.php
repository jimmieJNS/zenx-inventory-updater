<?php
/** Legacy Inventory Maintenance (cmd=inventory, InvUpdator) had no
 *  search and no barcodes. Send every visit to zenX Inventory
 *  Maintenance instead, preserving the category filter. */
if (!defined('IS_ADMIN_FLAG')) { die('Illegal Access'); }

class zcObserverZenxInventoryRedirect extends base
{
    public function __construct()
    {
        $cmd = (string)($_GET['cmd'] ?? '');
        // Only redirect the legacy page, or this page when it still carries
        // legacy cid/active params that need translating. Redirecting a
        // plain zenx_inventory_maintenance visit to itself loops forever
        // (browser: too many redirects, page never loads).
        $hasLegacyParams = isset($_GET['cid']) || isset($_GET['active']);
        if ($cmd !== 'inventory' && !($cmd === 'zenx_inventory_maintenance' && $hasLegacyParams)) return;
        if (empty($_SESSION['admin_id'])) return; // login first; redirect after
        $params = $_GET;
        $params['cmd'] = 'zenx_inventory_maintenance';
        $cid = isset($_GET['cid']) ? (int)$_GET['cid'] : 0;
        if ($cid > 0) $params['cat'] = $cid;
        unset($params['cid'], $params['active']);
        if (isset($_GET['active']) && (string)$_GET['active'] === '0') $params['inactive'] = 1;
        header('Location: index.php?' . http_build_query($params));
        exit;
    }
}
