<?php
/**
 * zenX Time Clock page.
 * URL: index.php?main_page=time_clock (linked from the POS home screen).
 * Shared register terminal: no login required — employees tap their own
 * name. The POS staff member on duty (if any) is recorded as recorded_by.
 */
$zco_notifier->notify('NOTIFY_HEADER_START_TIME_CLOCK');

require_once dirname(__DIR__, 4) . '/includes/classes/JnsTimeClockManager.php';
JnsTimeClockManager::ensureSchema();

$jns_tc_message = (string)($_SESSION['jns_tc_message'] ?? '');
$jns_tc_message_error = !empty($_SESSION['jns_tc_message_error']);
unset($_SESSION['jns_tc_message'], $_SESSION['jns_tc_message_error']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['jns_tc_action'] ?? '') === 'clock') {
    // CSRF: Zen Cart also enforces securityToken on POST in init_sanitize.
    if (!isset($_POST['securityToken'])
        || !hash_equals((string)($_SESSION['securityToken'] ?? ''), (string)$_POST['securityToken'])) {
        $_SESSION['jns_tc_message'] = 'Security token mismatch. Please try again.';
        $_SESSION['jns_tc_message_error'] = 1;
    } else {
        $employeeId = (int)($_POST['employee_id'] ?? 0);
        $action = (string)($_POST['clock_action'] ?? '');
        $recordedBy = (string)($_SESSION['POSstaff'] ?? 'POS');
        [$ok, $msg] = JnsTimeClockManager::clock($employeeId, $action, $recordedBy);
        $_SESSION['jns_tc_message'] = $msg;
        if (!$ok) {
            $_SESSION['jns_tc_message_error'] = 1;
        }
    }
    zen_redirect(zen_href_link(FILENAME_TIME_CLOCK, '', 'SSL'));
}

require DIR_WS_MODULES . zen_get_module_directory('require_languages.php');

$jns_tc_employees = JnsTimeClockManager::employees(true);
$jns_tc_status = [];
foreach ($jns_tc_employees as $emp) {
    $jns_tc_status[(int)$emp['employee_id']] = JnsTimeClockManager::isClockedIn((int)$emp['employee_id']);
}
$jns_tc_currently_in = JnsTimeClockManager::currentlyIn();
$jns_tc_now = JnsTimeClockManager::nowLocal();
$breadcrumb->add(NAVBAR_TITLE);
