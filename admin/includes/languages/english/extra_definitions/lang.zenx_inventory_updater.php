<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
$define = [
    'BOX_ZENX_INVENTORY_UPDATER' => 'zenX Inventory Updater',
    'BOX_CATALOG_ZENX_INVENTORY_MAINTENANCE' => 'zenX Inventory Maintenance',
];
return $define;
