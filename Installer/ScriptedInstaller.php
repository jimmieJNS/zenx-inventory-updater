<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;

/**
 * zenX Inventory Updater installer (v1.1.0, combined with Inventory Maintenance).
 * Creates the audit table, Configuration > zenX Inventory Updater
 * settings, and the Catalog > zenX Inventory Updater admin page.
 * Uninstall deregisters the page and removes settings; the audit
 * table is retained so stock history is never destroyed.
 */
class ScriptedInstaller extends ScriptedInstallBase
{

    /** ScriptedInstallHelpers (addConfigurationKey/deleteConfigurationKeys/
     *  addConfigurationGroup) arrived in Zen Cart 2.0.1, and
     *  addConfigurationGroup took (string $title, array $properties) there
     *  before switching to (array $properties) in 2.1. These wrappers use
     *  the core helpers when present (either signature) and do the same
     *  work directly on 2.0.0. */
    private function zenxAddConfigurationKey(string $key, array $properties): void
    {
        if (method_exists($this, 'addConfigurationKey')) {
            $this->addConfigurationKey($key, $properties);
            return;
        }
        global $db;
        $exists = $db->Execute("SELECT configuration_id FROM " . TABLE_CONFIGURATION
            . " WHERE configuration_key = '" . $db->prepare_input($key) . "' LIMIT 1");
        if (!$exists->EOF) return;
        $data = ['configuration_key' => $key, 'date_added' => 'now()'];
        foreach (['configuration_title', 'configuration_value', 'configuration_description',
                  'configuration_group_id', 'sort_order', 'use_function', 'set_function',
                  'val_function'] as $field) {
            if (isset($properties[$field])) $data[$field] = $properties[$field];
        }
        zen_db_perform(TABLE_CONFIGURATION, $data);
    }

    private function zenxDeleteConfigurationKeys(array $keys): void
    {
        if (method_exists($this, 'deleteConfigurationKeys')) {
            $this->deleteConfigurationKeys($keys);
            return;
        }
        if (empty($keys)) return;
        global $db;
        $list = implode("','", array_map(static fn ($v) => $db->prepare_input((string)$v), $keys));
        $db->Execute("DELETE FROM " . TABLE_CONFIGURATION
            . " WHERE configuration_key IN ('" . $list . "')");
    }

    private function zenxAddConfigurationGroup(array $properties): int
    {
        global $db;
        $title = (string)($properties['configuration_group_title'] ?? '');
        if ($title !== '') {
            $exists = $db->Execute("SELECT configuration_group_id FROM " . TABLE_CONFIGURATION_GROUP
                . " WHERE configuration_group_title = '" . $db->prepare_input($title) . "' LIMIT 1");
            if (!$exists->EOF) return (int)$exists->fields['configuration_group_id'];
        }
        if (empty($properties['sort_order'])) {
            // Zen Cart 2.0.1's helper fatals fixing up an empty sort_order
            // (double WHERE in its UPDATE); supply one so it never tries.
            $max = $db->Execute("SELECT COALESCE(MAX(configuration_group_id), 0) + 1 AS nxt FROM " . TABLE_CONFIGURATION_GROUP);
            $properties['sort_order'] = (int)$max->fields['nxt'];
        }
        if (method_exists($this, 'addConfigurationGroup')) {
            $method = new ReflectionMethod($this, 'addConfigurationGroup');
            $params = $method->getParameters();
            $firstType = !empty($params) ? $params[0]->getType() : null;
            if (count($params) >= 2 || ($firstType instanceof ReflectionNamedType && $firstType->getName() === 'string')) {
                // Zen Cart 2.0.1 signature: (string $group_title, array $properties)
                return (int)$this->addConfigurationGroup($title, $properties);
            }
            return (int)$this->addConfigurationGroup($properties);
        }
        $data = [];
        foreach (['configuration_group_title', 'configuration_group_description', 'sort_order', 'visible'] as $field) {
            if (isset($properties[$field])) $data[$field] = $properties[$field];
        }
        zen_db_perform(TABLE_CONFIGURATION_GROUP, $data);
        $groupId = (int)$db->insert_ID();
        if (empty($properties['sort_order']) && $groupId > 0) {
            $db->Execute("UPDATE " . TABLE_CONFIGURATION_GROUP . " SET sort_order = " . $groupId
                . " WHERE configuration_group_id = " . $groupId);
        }
        return $groupId;
    }
    private function createTables(): void
    {
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $p . "zenx_inventory_audit (
            audit_id int(11) NOT NULL AUTO_INCREMENT,
            products_id int(11) NOT NULL DEFAULT 0,
            products_model varchar(64) NOT NULL DEFAULT '',
            field_name varchar(96) NOT NULL DEFAULT '',
            old_value varchar(64) NOT NULL DEFAULT '',
            new_value varchar(64) NOT NULL DEFAULT '',
            source varchar(32) NOT NULL DEFAULT 'bulk',
            reason varchar(255) NOT NULL DEFAULT '',
            admin_id int(11) NOT NULL DEFAULT 0,
            admin_name varchar(128) NOT NULL DEFAULT '',
            batch_id varchar(32) NOT NULL DEFAULT '',
            date_added datetime DEFAULT NULL,
            PRIMARY KEY (audit_id),
            KEY idx_products (products_id), KEY idx_batch (batch_id), KEY idx_date (date_added)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $p . "zenx_inventory_maintenance_audit (
            audit_id int(11) NOT NULL AUTO_INCREMENT,
            products_id int(11) NOT NULL,
            admin_id int(11) NOT NULL DEFAULT 0,
            action varchar(32) NOT NULL DEFAULT 'save',
            old_values text NULL, new_values text NULL,
            date_added datetime NOT NULL,
            PRIMARY KEY (audit_id), KEY idx_products (products_id), KEY idx_date (date_added)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
    }

    private function installSettings(): void
    {
        $groupId = $this->zenxAddConfigurationGroup([
            'configuration_group_title' => 'zenX Inventory Updater',
            'configuration_group_description' => 'Bulk stock/price editing, scan count, CSV import/export',
            'visible' => 1,
        ]);
        $bool = "zen_cfg_select_option(['true', 'false'], ";
        $settings = [
            'ZENX_INVENTORY_UPDATER_ENABLED' => ['Inventory Updater Enabled', 'true', 'Allow bulk stock/price editing with zenX Inventory Updater.', $bool],
            'ZENX_INVENTORY_UPDATER_ALLOW_PRICE' => ['Allow Price Edits', 'true', 'Allow price changes in bulk edit, bulk adjust and CSV import. Turn off to make this a stock-only tool.', $bool],
            'ZENX_INVENTORY_UPDATER_ALLOW_CSV' => ['Allow CSV Import', 'true', 'Allow CSV import (always previewed before applying). Export stays available.', $bool],
            'ZENX_INVENTORY_UPDATER_REQUIRE_REASON' => ['Require Change Reason', 'false', 'Require a reason note on bulk saves, bulk adjust, scan counts and CSV imports (written to the audit trail).', $bool],
            'ZENX_INVENTORY_UPDATER_LOW_STOCK' => ['Low Stock Threshold', '5', 'Quantity at or below this (and above zero) counts as low stock in filters and highlighting.', null],
            'ZENX_INVENTORY_UPDATER_SHOW_LEGEND' => ['Show Row-Color Legend', 'true', 'Show the row-color legend (out of stock / low / negative / variant) above the bulk-edit table.', $bool],
            'ZENX_INVENTORY_UPDATER_PAGE_SIZE' => ['Rows Per Page', '50', 'Products shown per page in bulk edit (10-200).', null],
        ];
        $sort = 1;
        foreach ($settings as $key => [$title, $default, $description, $setFunction]) {
            $properties = [
                'configuration_title' => $title,
                'configuration_value' => $default,
                'configuration_description' => $description,
                'configuration_group_id' => $groupId,
                'sort_order' => $sort++,
            ];
            if ($setFunction !== null) $properties['set_function'] = $setFunction;
            $this->zenxAddConfigurationKey($key, $properties);
        }
    }

    private function registerAdminPage(): void
    {
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        if (function_exists('zen_register_admin_page') && function_exists('zen_page_key_exists')) {
            if (!zen_page_key_exists('zenxInventoryUpdater')) {
                zen_register_admin_page('zenxInventoryUpdater', 'BOX_ZENX_INVENTORY_UPDATER',
                    'FILENAME_ZENX_INVENTORY_UPDATER', '', 'catalog', 'Y', 35);
            }
        } else {
            $db->Execute("INSERT IGNORE INTO " . $p . "admin_pages"
                . " (page_key, language_key, main_page, page_params, menu_key, display_on_menu, sort_order)"
                . " VALUES ('zenxInventoryUpdater','BOX_ZENX_INVENTORY_UPDATER','FILENAME_ZENX_INVENTORY_UPDATER','','catalog','Y',35)");
        }
        $db->Execute("INSERT IGNORE INTO " . $p . "admin_pages_to_profiles (profile_id, page_key) VALUES (1, 'zenxInventoryUpdater')");
        $db->Execute("INSERT IGNORE INTO " . $p . "admin_pages_to_profiles (profile_id, page_key) VALUES (2, 'zenxInventoryUpdater')");
        // Combined Maintenance tab (v1.1.0): same page_key the old separate
        // plugin used, so profile access carries over; hidden from the menu
        // because it is reached from the Updater tab bar. One menu entry.
        if (function_exists('zen_register_admin_page') && function_exists('zen_page_key_exists')) {
            if (!zen_page_key_exists('catalogZenxInventoryMaintenance')) {
                zen_register_admin_page('catalogZenxInventoryMaintenance', 'BOX_CATALOG_ZENX_INVENTORY_MAINTENANCE',
                    'FILENAME_ZENX_INVENTORY_MAINTENANCE', '', 'catalog', 'N', 33);
            } else {
                $db->Execute("UPDATE " . $p . "admin_pages SET display_on_menu = 'N', main_page = 'FILENAME_ZENX_INVENTORY_MAINTENANCE' WHERE page_key = 'catalogZenxInventoryMaintenance'");
            }
        } else {
            $db->Execute("INSERT IGNORE INTO " . $p . "admin_pages"
                . " (page_key, language_key, main_page, page_params, menu_key, display_on_menu, sort_order)"
                . " VALUES ('catalogZenxInventoryMaintenance','BOX_CATALOG_ZENX_INVENTORY_MAINTENANCE','FILENAME_ZENX_INVENTORY_MAINTENANCE','','catalog','N',33)");
            $db->Execute("UPDATE " . $p . "admin_pages SET display_on_menu = 'N' WHERE page_key = 'catalogZenxInventoryMaintenance'");
        }
        $db->Execute("INSERT IGNORE INTO " . $p . "admin_pages_to_profiles (profile_id, page_key) VALUES (1, 'catalogZenxInventoryMaintenance')");
        $db->Execute("INSERT IGNORE INTO " . $p . "admin_pages_to_profiles (profile_id, page_key) VALUES (2, 'catalogZenxInventoryMaintenance')");
    }

    protected function executeInstall()
    {
        $this->createTables();
        $this->installSettings();
        $this->registerAdminPage();
        parent::executeInstall();
    }
    protected function executeUpgrade($oldVersion = null)
    {
        $this->createTables();
        $this->installSettings();
        $this->registerAdminPage();
        parent::executeUpgrade($oldVersion);
    }
    protected function executeUninstall()
    {
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        if (function_exists('zen_deregister_admin_pages')) {
            zen_deregister_admin_pages(['zenxInventoryUpdater', 'catalogZenxInventoryMaintenance']);
        } else {
            $db->Execute("DELETE FROM " . $p . "admin_pages WHERE page_key IN ('zenxInventoryUpdater', 'catalogZenxInventoryMaintenance')");
        }
        $db->Execute("DELETE FROM " . $p . "admin_pages_to_profiles WHERE page_key IN ('zenxInventoryUpdater', 'catalogZenxInventoryMaintenance')");
        $configTable = defined('TABLE_CONFIGURATION') ? TABLE_CONFIGURATION : $p . 'configuration';
        $groupTable = defined('TABLE_CONFIGURATION_GROUP') ? TABLE_CONFIGURATION_GROUP : $p . 'configuration_group';
        $db->Execute("DELETE FROM " . $configTable . " WHERE configuration_key LIKE 'ZENX_INVENTORY_UPDATER_%'");
        $db->Execute("DELETE FROM " . $groupTable . " WHERE configuration_group_title = 'zenX Inventory Updater'");
        // Audit table retained intentionally; see README purge SQL.
        parent::executeUninstall();
    }
}
