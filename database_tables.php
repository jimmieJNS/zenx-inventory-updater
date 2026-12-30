<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
if (!defined('FILENAME_ZENX_INVENTORY_UPDATER')) define('FILENAME_ZENX_INVENTORY_UPDATER', 'zenx_inventory_updater');
if (!defined('TABLE_ZENX_INVENTORY_AUDIT')) define('TABLE_ZENX_INVENTORY_AUDIT', DB_PREFIX . 'zenx_inventory_audit');
if (!defined('FILENAME_ZENX_INVENTORY_MAINTENANCE')) define('FILENAME_ZENX_INVENTORY_MAINTENANCE', 'zenx_inventory_maintenance');
if (!defined('TABLE_ZENX_INVENTORY_MAINTENANCE_AUDIT')) define('TABLE_ZENX_INVENTORY_MAINTENANCE_AUDIT', DB_PREFIX . 'zenx_inventory_maintenance_audit');
