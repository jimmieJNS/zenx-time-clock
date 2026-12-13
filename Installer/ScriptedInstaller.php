<?php
use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;

class ScriptedInstaller extends ScriptedInstallBase
{
    protected function executeInstall()
    {
        global $db;
        if (!defined('IS_ADMIN_FLAG')) define('IS_ADMIN_FLAG', true);
        require_once dirname(__DIR__) . '/catalog/includes/classes/JnsTimeClockManager.php';
        JnsTimeClockManager::ensureSchema();

        zen_deregister_admin_pages(['toolsJnsTimeClock']);
        zen_register_admin_page('toolsJnsTimeClock', 'BOX_TOOLS_JNS_TIME_CLOCK',
            'FILENAME_JNS_TIME_CLOCK', '', 'tools', 'Y', 20);
        // Superuser only: this page can correct punches (PIN-gated and
        // audit-logged), so it is not granted to other profiles.
        $db->Execute("INSERT IGNORE INTO " . TABLE_ADMIN_PAGES_TO_PROFILES . " (profile_id, page_key)
            VALUES (1, 'toolsJnsTimeClock')");
        parent::executeInstall();
    }

    protected function executeUninstall()
    {
        // Keep jns_time_clock_employees / jns_time_clock_events data on uninstall.
        zen_deregister_admin_pages(['toolsJnsTimeClock']);
        parent::executeUninstall();
    }
}
