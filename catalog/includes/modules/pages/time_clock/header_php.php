<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/**
 * zenX Time Clock page.
 * URL: index.php?main_page=time_clock (linked from the POS home screen).
 * Shared register terminal: no login required — employees tap their own
 * name and enter their own PIN (created on their first punch). The POS
 * staff member on duty (if any) is recorded as recorded_by.
 */
$zco_notifier->notify('NOTIFY_HEADER_START_TIME_CLOCK');

require_once dirname(__DIR__, 4) . '/includes/classes/ZenxTimeClockManager.php';
ZenxTimeClockManager::ensureSchema();

$zenx_tc_message = (string)($_SESSION['zenx_tc_message'] ?? $_SESSION['jns_tc_message'] ?? ''); // legacy session dual-read
$zenx_tc_message_error = !empty($_SESSION['zenx_tc_message_error']) || !empty($_SESSION['jns_tc_message_error']);
unset($_SESSION['zenx_tc_message'], $_SESSION['zenx_tc_message_error'], $_SESSION['jns_tc_message'], $_SESSION['jns_tc_message_error']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['zenx_tc_action'] ?? '') === 'clock') {
    // CSRF: Zen Cart also enforces securityToken on POST in init_sanitize.
    if (!isset($_POST['securityToken'])
        || !hash_equals((string)($_SESSION['securityToken'] ?? ''), (string)$_POST['securityToken'])) {
        $_SESSION['zenx_tc_message'] = 'Security token mismatch. Please try again.';
        $_SESSION['zenx_tc_message_error'] = 1;
    } else {
        $employeeId = (int)($_POST['employee_id'] ?? 0);
        $action = (string)($_POST['clock_action'] ?? '');
        // Punch time is always the server clock — no time can be typed
        // in here. Record who/where it came from for the audit trail.
        $recordedBy = (string)($_SESSION['POSstaff'] ?? 'POS');
        if (!empty($_SERVER['REMOTE_ADDR'])) {
            $recordedBy = substr($recordedBy . ' [' . $_SERVER['REMOTE_ADDR'] . ']', 0, 100);
        }
        [$ok, $msg] = ZenxTimeClockManager::clockWithPin($employeeId, $action, $recordedBy,
            (string)($_POST['employee_pin'] ?? ''),
            (string)($_POST['employee_pin_confirm'] ?? ''));
        $_SESSION['zenx_tc_message'] = $msg;
        if (!$ok) {
            $_SESSION['zenx_tc_message_error'] = 1;
        }
    }
    zen_redirect(zen_href_link(FILENAME_TIME_CLOCK, '', 'SSL'));
}

require DIR_WS_MODULES . zen_get_module_directory('require_languages.php');

$zenx_tc_employees = ZenxTimeClockManager::employees(true);
$zenx_tc_status = [];
foreach ($zenx_tc_employees as $emp) {
    $zenx_tc_status[(int)$emp['employee_id']] = ZenxTimeClockManager::isClockedIn((int)$emp['employee_id']);
}
$zenx_tc_currently_in = ZenxTimeClockManager::currentlyIn();
$zenx_tc_now = ZenxTimeClockManager::nowLocal();
$breadcrumb->add(NAVBAR_TITLE);
