<?php
if (!defined('IS_ADMIN_FLAG') && !is_file('includes/application_top.php')) { die('Illegal Access'); }
/** Tools > Time Clock: hours report + employee list. Admin only. */
require 'includes/application_top.php';
global $db, $messageStack;

require_once dirname(__DIR__) . '/catalog/includes/classes/ZenxTimeClockManager.php';
ZenxTimeClockManager::ensureSchema();

function zenx_tc_e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function zenx_tc_check_token() {
    global $messageStack;
    if (!isset($_POST['securityToken'])
        || !hash_equals((string)($_SESSION['securityToken'] ?? ''), (string)$_POST['securityToken'])) {
        $messageStack->add_session('Security token mismatch. Please try again.', 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_TIME_CLOCK));
    }
}

// Default range: current week, Monday–Sunday (store timezone).
$now = ZenxTimeClockManager::nowLocal();
$monday = clone $now;
$monday->modify('Monday this week');
$sunday = clone $monday;
$sunday->modify('+6 days');
$fromDate = (string)($_GET['from'] ?? $monday->format('Y-m-d'));
$toDate = (string)($_GET['to'] ?? $sunday->format('Y-m-d'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate)) $fromDate = $monday->format('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $toDate)) $toDate = $sunday->format('Y-m-d');
$employeeFilter = (int)($_GET['employee_id'] ?? 0);

// Who is signed in, and may they edit? Punch edits/deletes, employee
// add/rename/deactivate are Superuser-only (profile 1) AND require the
// master PIN unlock below. Clock in/out needs the employee's own PIN.
$zenxTcAdminId = (int)($_SESSION['admin_id'] ?? 0);
$zenxTcAdminName = 'admin';
$zenxTcProfile = 0;
if ($zenxTcAdminId > 0) {
    $r = $db->Execute("SELECT admin_name, admin_profile FROM " . TABLE_ADMIN . " WHERE admin_id = " . $zenxTcAdminId . " LIMIT 1");
    if (!$r->EOF) {
        $zenxTcAdminName = (string)$r->fields['admin_name'];
        $zenxTcProfile = (int)$r->fields['admin_profile'];
    }
}
$zenxTcIsSuperuser = ($zenxTcProfile === 1);
$zenxTcPinSet = ZenxTimeClockManager::pinIsSet();
$zenxTcUnlocked = $zenxTcIsSuperuser && $zenxTcPinSet
    && max((int)($_SESSION['zenx_tc_unlocked_until'] ?? 0),
           (int)($_SESSION['jns_tc_unlocked_until'] ?? 0)) > time(); // legacy session dual-read

$zenxTcReturnTab = 'clock';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    zenx_tc_check_token();
    $action = (string)($_POST['zenx_tc_action'] ?? '');
    // Layout only (v1.0.4 tabs): saves land back on their own tab.
    $zenxTcReturnTab = [
        'clock' => 'clock',
        'set_pin' => 'protection', 'unlock' => 'protection',
        'lock' => 'protection', 'set_timezone' => 'protection',
        'add_employee' => 'employees', 'set_reminder' => 'employees', 'rename_employee' => 'employees',
        'set_active' => 'employees', 'reset_employee_pin' => 'employees',
        'edit_event' => 'hours', 'delete_event' => 'hours',
    ][$action] ?? 'clock';

    if ($action === 'clock') {
        // Clock in/out: the employee's own PIN, same as the register
        // page. First punch creates it (with confirmation).
        [$ok, $msg] = ZenxTimeClockManager::clockWithPin(
            (int)($_POST['employee_id'] ?? 0),
            (string)($_POST['clock_action'] ?? ''),
            $zenxTcAdminName,
            (string)($_POST['employee_pin'] ?? ''),
            (string)($_POST['employee_pin_confirm'] ?? ''),
            $zenxTcAdminName
        );
        $messageStack->add_session($msg, $ok ? 'success' : 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate . '&tab=' . $zenxTcReturnTab));
    }

    // Everything below changes records: Superuser only.
    if (!$zenxTcIsSuperuser) {
        ZenxTimeClockManager::audit($zenxTcAdminId, $zenxTcAdminName, 'edit_blocked_not_superuser', 0, 0, null, ['attempted' => $action], '');
        $messageStack->add_session('Only a Superuser admin can edit Time Clock records.', 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate . '&tab=' . $zenxTcReturnTab));
    }

    if ($action === 'set_pin') {
        $newPin = (string)($_POST['new_pin'] ?? '');
        $confirmPin = (string)($_POST['confirm_pin'] ?? '');
        if ($zenxTcPinSet && !ZenxTimeClockManager::verifyPin((string)($_POST['current_pin'] ?? ''))) {
            ZenxTimeClockManager::audit($zenxTcAdminId, $zenxTcAdminName, 'pin_change_failed', 0, 0, null, null, 'Wrong current PIN');
            $messageStack->add_session('Current PIN is wrong — PIN not changed.', 'error');
        } elseif (strlen($newPin) < 4) {
            $messageStack->add_session('PIN must be at least 4 characters.', 'error');
        } elseif ($newPin !== $confirmPin) {
            $messageStack->add_session('New PIN and confirmation do not match.', 'error');
        } elseif (ZenxTimeClockManager::setPin($newPin)) {
            $_SESSION['zenx_tc_unlocked_until'] = time() + 900;
            ZenxTimeClockManager::audit($zenxTcAdminId, $zenxTcAdminName, $zenxTcPinSet ? 'pin_changed' : 'pin_set', 0, 0, null, null, '');
            $messageStack->add_session('Master PIN saved. Editing is unlocked for 15 minutes.', 'success');
        } else {
            $messageStack->add_session('Could not save PIN.', 'error');
        }
        zen_redirect(zen_href_link(FILENAME_ZENX_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate . '&tab=' . $zenxTcReturnTab));
    }

    if ($action === 'unlock') {
        if (!$zenxTcPinSet) {
            $messageStack->add_session('Set a master PIN first (below), then editing unlocks with it.', 'error');
        } elseif (ZenxTimeClockManager::verifyPin((string)($_POST['pin'] ?? ''))) {
            $_SESSION['zenx_tc_unlocked_until'] = time() + 900;
            ZenxTimeClockManager::audit($zenxTcAdminId, $zenxTcAdminName, 'edit_unlocked', 0, 0, null, null, '');
            $messageStack->add_session('Editing unlocked for 15 minutes.', 'success');
        } else {
            unset($_SESSION['zenx_tc_unlocked_until']);
            ZenxTimeClockManager::audit($zenxTcAdminId, $zenxTcAdminName, 'unlock_failed', 0, 0, null, null, 'Wrong PIN');
            $messageStack->add_session('Wrong PIN.', 'error');
        }
        zen_redirect(zen_href_link(FILENAME_ZENX_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate . '&tab=' . $zenxTcReturnTab));
    }

    if ($action === 'lock') {
        unset($_SESSION['zenx_tc_unlocked_until']);
        $messageStack->add_session('Editing locked.', 'success');
        zen_redirect(zen_href_link(FILENAME_ZENX_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate . '&tab=' . $zenxTcReturnTab));
    }

    // Edit actions require the PIN unlock.
    if (!$zenxTcUnlocked) {
        ZenxTimeClockManager::audit($zenxTcAdminId, $zenxTcAdminName, 'edit_blocked_locked', 0, 0, null, ['attempted' => $action], '');
        $messageStack->add_session($zenxTcPinSet
            ? 'Editing is locked — enter the master PIN to unlock first.'
            : 'Set a master PIN first — edits stay locked until one exists.', 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate . '&tab=' . $zenxTcReturnTab));
    }
    // Each edit extends the unlock window a little.
    $_SESSION['zenx_tc_unlocked_until'] = time() + 900;

    if ($action === 'set_timezone') {
        $newTz = trim((string)($_POST['timezone'] ?? ''));
        $oldTz = ZenxTimeClockManager::tzName();
        if (ZenxTimeClockManager::setTimezone($newTz)) {
            ZenxTimeClockManager::audit($zenxTcAdminId, $zenxTcAdminName, 'timezone_changed', 0, 0, ['timezone' => $oldTz], ['timezone' => $newTz], '');
            $messageStack->add_session('Time Clock timezone saved: ' . $newTz . '. Existing punches keep their stored local times.', 'success');
        } else {
            $messageStack->add_session('That is not a valid timezone name (use e.g. America/New_York or Europe/London).', 'error');
        }
        zen_redirect(zen_href_link(FILENAME_ZENX_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate . '&tab=' . $zenxTcReturnTab));
    }

    if ($action === 'add_employee') {
        $name = trim((string)($_POST['name'] ?? ''));
        $id = ZenxTimeClockManager::addEmployee($name);
        if ($id > 0) {
            ZenxTimeClockManager::audit($zenxTcAdminId, $zenxTcAdminName, 'add_employee', $id, 0, null, ['name' => $name], '');
        }
        $messageStack->add_session($id > 0 ? 'Employee added.' : 'Enter a name.', $id > 0 ? 'success' : 'error');
    } elseif ($action === 'rename_employee') {
        $eid = (int)($_POST['employee_id'] ?? 0);
        $before = null;
        foreach (ZenxTimeClockManager::employees(false) as $emp) {
            if ((int)$emp['employee_id'] === $eid) $before = ['name' => $emp['name']];
        }
        $ok = ZenxTimeClockManager::renameEmployee($eid, (string)($_POST['name'] ?? ''));
        if ($ok) {
            ZenxTimeClockManager::audit($zenxTcAdminId, $zenxTcAdminName, 'rename_employee', $eid, 0,
                $before, ['name' => trim((string)($_POST['name'] ?? ''))], '');
        }
        $messageStack->add_session($ok ? 'Employee renamed.' : 'Enter a name.', $ok ? 'success' : 'error');
    } elseif ($action === 'set_active') {
        $eid = (int)($_POST['employee_id'] ?? 0);
        $active = !empty($_POST['active']);
        ZenxTimeClockManager::setActive($eid, $active);
        ZenxTimeClockManager::audit($zenxTcAdminId, $zenxTcAdminName, $active ? 'activate_employee' : 'deactivate_employee', $eid, 0, null, ['active' => $active ? 1 : 0], '');
        $messageStack->add_session('Employee updated.', 'success');
    } elseif ($action === 'reset_employee_pin') {
        // Master-PIN reset (Superuser + unlocked, checked above).
        [$ok, $msg] = ZenxTimeClockManager::resetEmployeePin(
            (int)($_POST['employee_id'] ?? 0), $zenxTcAdminId, $zenxTcAdminName);
        $messageStack->add_session($msg, $ok ? 'success' : 'error');
    } elseif ($action === 'set_reminder') {
        $users = [];
        foreach (explode(',', (string)($_POST['reminder_usernames'] ?? '')) as $u) {
            $u = strtolower(trim($u));
            if ($u !== '') $users[] = $u;
        }
        $users = array_values(array_unique($users));
        $earliest = trim((string)($_POST['reminder_earliest'] ?? '08:00'));
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $earliest)) {
            $messageStack->add_session('Earliest clock-in must be a time like 08:00.', 'error');
        } else {
            ZenxTimeClockManager::setSetting('admin_reminder_usernames', implode(',', $users));
            ZenxTimeClockManager::setSetting('admin_reminder_earliest', $earliest);
            ZenxTimeClockManager::audit($zenxTcAdminId, $zenxTcAdminName, 'reminder_settings',
                0, 0, null, ['usernames' => implode(',', $users), 'earliest' => $earliest], '');
            $messageStack->add_session('Clock-in reminder saved.', 'success');
        }
    } elseif ($action === 'edit_event') {
        [$ok, $msg] = ZenxTimeClockManager::editEvent(
            (int)($_POST['event_id'] ?? 0),
            (string)($_POST['event_action'] ?? ''),
            (string)($_POST['event_at'] ?? ''),
            (string)($_POST['reason'] ?? ''),
            $zenxTcAdminId, $zenxTcAdminName
        );
        $messageStack->add_session($msg, $ok ? 'success' : 'error');
    } elseif ($action === 'delete_event') {
        [$ok, $msg] = ZenxTimeClockManager::deleteEvent(
            (int)($_POST['event_id'] ?? 0),
            (string)($_POST['reason'] ?? ''),
            $zenxTcAdminId, $zenxTcAdminName
        );
        $messageStack->add_session($msg, $ok ? 'success' : 'error');
    }
    zen_redirect(zen_href_link(FILENAME_ZENX_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate . '&tab=' . $zenxTcReturnTab));
}

if (($_GET['export'] ?? '') === 'csv') {
    $rows = ZenxTimeClockManager::report($fromDate, $toDate);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="time-clock-' . $fromDate . '-to-' . $toDate . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Employee', 'Date', 'Hours (H:MM)', 'Hours (decimal)', 'Open shift?', 'Events']);
    $totals = [];
    foreach ($rows as $row) {
        if ($employeeFilter > 0 && (int)$row['employee_id'] !== $employeeFilter) continue;
        $evText = [];
        foreach ($row['events'] as $ev) {
            $evText[] = $ev['action'] . ' ' . ZenxTimeClockManager::fmtTime($ev['event_at']);
        }
        fputcsv($out, [$row['name'], $row['date'], ZenxTimeClockManager::fmtHours((int)$row['seconds']),
            number_format($row['seconds'] / 3600, 2), $row['open'] ? 'yes' : 'no', implode('; ', $evText)]);
        $totals[$row['name']] = ($totals[$row['name']] ?? 0) + (int)$row['seconds'];
    }
    fputcsv($out, []);
    foreach ($totals as $name => $sec) {
        fputcsv($out, [$name, 'TOTAL ' . $fromDate . ' to ' . $toDate, ZenxTimeClockManager::fmtHours($sec), number_format($sec / 3600, 2), '', '']);
    }
    fclose($out);
    exit;
}

$rows = ZenxTimeClockManager::report($fromDate, $toDate);
$employees = ZenxTimeClockManager::employees(false);
$currentlyIn = ZenxTimeClockManager::currentlyIn();
$totals = [];
foreach ($rows as $row) {
    if ($employeeFilter > 0 && (int)$row['employee_id'] !== $employeeFilter) continue;
    $totals[$row['name']] = ($totals[$row['name']] ?? 0) + (int)$row['seconds'];
}
// v1.0.4 layout: tabs, each section its own page (Quote style).
$zenxTcTabs = ['clock', 'hours', 'employees', 'protection', 'audit'];
$zenxTcTab = (string)($_GET['tab'] ?? '');
if (!in_array($zenxTcTab, $zenxTcTabs, true)) {
    $zenxTcTab = (isset($_GET['from']) || isset($_GET['to'])) ? 'hours' : 'clock';
}
$zenxTcActiveCount = 0;
foreach ($employees as $emp) { if ((int)$emp['active'] === 1) $zenxTcActiveCount++; }
?>
<!doctype html>
<html <?php echo HTML_PARAMS; ?>>
<head>
<title>zenX Time Clock</title>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
<style>
/* v1.0.4 layout: sticky tabs, sections, save bar (Quote style) */
.zenx-tc{max-width:1400px;padding:18px 22px 90px}
.zenx-tc h1{color:var(--zenx-primary,#1b3a5c);font-weight:700;margin-top:0}
body.zenx-admin-skin.zenx-dark .zenx-tc h1{color:#fff}
.zenx-tc .ztc-sub{opacity:.78;margin:0 0 10px;max-width:980px}
.zenx-tc .ztc-tabs{display:flex;flex-wrap:wrap;gap:8px;margin:14px 0;position:sticky;top:0;z-index:30;padding:10px 0;background:#f4f6f9}
body.zenx-admin-skin.zenx-dark .zenx-tc .ztc-tabs{background:#161b22}
.zenx-tc .ztc-tabs a{padding:11px 26px;font-size:16px;font-weight:700;border-radius:999px;border:2px solid #2b6cb0;color:#2b6cb0;background:#fff;text-decoration:none}
.zenx-tc .ztc-tabs a:hover{background:#e8f1fa;color:#1d4e79;text-decoration:none}
.zenx-tc .ztc-tabs a.active{background:#2b6cb0;color:#fff}
body.zenx-admin-skin.zenx-dark .zenx-tc .ztc-tabs a{background:#1e242e;color:#8fc1f0;border-color:#8fc1f0}
body.zenx-admin-skin.zenx-dark .zenx-tc .ztc-tabs a:hover{background:#27313f;color:#bcd9f7}
body.zenx-admin-skin.zenx-dark .zenx-tc .ztc-tabs a.active{background:#2b6cb0;color:#fff;border-color:#2b6cb0}
.zenx-tc .ztc-card{background:#fff;border:1px solid #dbe3ec;border-radius:12px;padding:16px 18px;margin:14px 0;color:#1c2733;box-shadow:0 1px 4px rgba(0,0,0,.06)}
body.zenx-admin-skin.zenx-dark .zenx-tc .ztc-card{background:#1e242e;border-color:#39434f;color:#e2e8f0}
.zenx-tc .ztc-card h2,.zenx-tc .ztc-card h3{margin-top:0}
.zenx-tc .ztc-chips{display:flex;gap:10px;flex-wrap:wrap;margin:12px 0}
.zenx-tc .ztc-chip{background:#eef3f8;border:1px solid #cfdce9;border-radius:999px;padding:7px 16px;font-weight:700;color:#1b3a5c}
body.zenx-admin-skin.zenx-dark .zenx-tc .ztc-chip{background:#27313f;border-color:#3d4a5a;color:#cfe2f5}
.zenx-tc .ztc-chip.ztc-c-warn{background:#fdf0d3;border-color:#ecd28f;color:#713f12}
body.zenx-admin-skin.zenx-dark .zenx-tc .ztc-chip.ztc-c-warn{background:#4a3a17;border-color:#7a5f22;color:#f5dfae}
.zenx-tc .badge{display:inline-block;padding:3px 10px;border-radius:999px;background:#e8eef5;color:#1b3a5c;font-size:12px;font-weight:700;white-space:nowrap}
body.zenx-admin-skin.zenx-dark .zenx-tc .badge{background:#31435a;color:#d6e7f8}
.zenx-tc .badge.ztc-good{background:#dff2e2;color:#14532d}
.zenx-tc .badge.ztc-bad{background:#fbe0e0;color:#7f1d1d}
.zenx-tc .badge.ztc-warn{background:#fdf0d3;color:#713f12}
body.zenx-admin-skin.zenx-dark .zenx-tc .badge.ztc-good{background:#1d4028;color:#b7e4c7}
body.zenx-admin-skin.zenx-dark .zenx-tc .badge.ztc-bad{background:#4a2222;color:#f3c2c2}
body.zenx-admin-skin.zenx-dark .zenx-tc .badge.ztc-warn{background:#4a3a17;color:#f5dfae}
.zenx-tc .ztc-toolbar{position:sticky;top:64px;z-index:20;display:flex;gap:12px;flex-wrap:wrap;align-items:end;background:#fff;border:1px solid #dbe3ec;border-radius:12px;padding:14px 16px;margin:14px 0;color:#1c2733}
body.zenx-admin-skin.zenx-dark .zenx-tc .ztc-toolbar{background:#1e242e;border-color:#39434f;color:#e2e8f0}
.zenx-tc .ztc-toolbar label{display:block;font-weight:700;margin:0 0 4px}
.zenx-tc .ztc-toolbar .ztc-grow{flex:1 1 260px}
.zenx-tc .form-control{width:100%;max-width:520px}
body.zenx-admin-skin.zenx-dark .zenx-tc .form-control{background:#232b36;color:#dde3ea;border-color:#3a4452}
.zenx-tc table{width:100%;border-collapse:collapse}
.zenx-tc th,.zenx-tc td{padding:8px 10px;border-bottom:1px solid #e6edf4;text-align:left;vertical-align:top}
body.zenx-admin-skin.zenx-dark .zenx-tc th,body.zenx-admin-skin.zenx-dark .zenx-tc td{border-bottom-color:#333c48}
.zenx-tc .ztc-section{border:1px solid #dbe3ec;border-radius:12px;margin:14px 0;background:#fff;overflow:hidden;color:#1c2733}
body.zenx-admin-skin.zenx-dark .zenx-tc .ztc-section{background:#1e242e;border-color:#39434f;color:#e2e8f0}
.zenx-tc .ztc-section>summary{cursor:pointer;font-size:17px;font-weight:700;padding:15px 18px;list-style:none}
.zenx-tc .ztc-section>summary::-webkit-details-marker{display:none}
.zenx-tc .ztc-section>summary:before{content:"\25B8 ";color:#2b6cb0}
.zenx-tc .ztc-section[open]>summary:before{content:"\25BE "}
.zenx-tc .ztc-rows{padding:2px 18px 14px}
.zenx-tc .ztc-row{display:grid;grid-template-columns:minmax(220px,1fr) minmax(240px,1.2fr);gap:18px;padding:13px 0;border-top:1px solid #e6edf4;align-items:start}
body.zenx-admin-skin.zenx-dark .zenx-tc .ztc-row{border-top-color:#333c48}
.zenx-tc .ztc-row label{font-weight:700;display:block;margin:0}
.zenx-tc .ztc-help{opacity:.72;font-size:13px;margin-top:3px}
.zenx-tc .btn{min-height:34px;border-radius:999px}
@media(max-width:760px){.zenx-tc{padding:14px 12px 90px}.zenx-tc .ztc-row{grid-template-columns:1fr;gap:6px}.zenx-tc .ztc-toolbar{top:0}.zenx-tc .ztc-tabs a{padding:9px 17px;font-size:15px}}
.zenx-tc .ztc-section .ztc-section-body{padding:2px 18px 16px}
.zenx-tc .card{background:#fff;border:1px solid #dbe3ec;border-radius:12px;color:#1c2733}
body.zenx-admin-skin.zenx-dark .zenx-tc .card{background:#1e242e;border-color:#39434f;color:#e2e8f0}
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
<div class="container-fluid zenx-tc" id="zenxTimeClockAdmin">
<h1>zenX Time Clock</h1>
<p class="ztc-sub">Employee clock in/out with each person's own PIN, hours report with CSV export,
and master-PIN edit protection. Hours only &mdash; no pay rates, no payroll math.
Timezone: <strong><?php echo zenx_tc_e(ZenxTimeClockManager::tzName()); ?></strong>.</p>
<?php echo $messageStack->output(); ?>

<nav class="ztc-tabs">
<a href="<?php echo zen_href_link(FILENAME_ZENX_TIME_CLOCK, 'tab=clock'); ?>"<?php echo $zenxTcTab === 'clock' ? ' class="active"' : ''; ?>>Clock In / Out</a>
<a href="<?php echo zen_href_link(FILENAME_ZENX_TIME_CLOCK, 'tab=hours&from=' . $fromDate . '&to=' . $toDate); ?>"<?php echo $zenxTcTab === 'hours' ? ' class="active"' : ''; ?>>Hours Report</a>
<a href="<?php echo zen_href_link(FILENAME_ZENX_TIME_CLOCK, 'tab=employees'); ?>"<?php echo $zenxTcTab === 'employees' ? ' class="active"' : ''; ?>>Employees</a>
<a href="<?php echo zen_href_link(FILENAME_ZENX_TIME_CLOCK, 'tab=protection'); ?>"<?php echo $zenxTcTab === 'protection' ? ' class="active"' : ''; ?>>Edit Protection</a>
<a href="<?php echo zen_href_link(FILENAME_ZENX_TIME_CLOCK, 'tab=audit'); ?>"<?php echo $zenxTcTab === 'audit' ? ' class="active"' : ''; ?>>Audit Log</a>
</nav>

<div class="ztc-chips">
<span class="ztc-chip"><?php echo count($currentlyIn); ?> clocked in now</span>
<span class="ztc-chip"><?php echo $zenxTcActiveCount; ?> active employees</span>
<span class="ztc-chip"><?php echo count($employees); ?> employees total</span>
<span class="ztc-chip">Editing <?php echo $zenxTcUnlocked ? 'unlocked' : 'locked'; ?></span>
</div>

<?php if ($zenxTcTab === 'protection') { ?>
<div class="ztc-card">
<h2>Edit protection</h2>
<p class="text-muted">Time Clock timezone: <strong><?php echo zenx_tc_e(ZenxTimeClockManager::tzName()); ?></strong> (seeded from the server timezone on fresh installs; set it before the first punch — changing it later does not move stored punches).</p>
<?php if (!$zenxTcIsSuperuser) { ?>
<p class="mb-0">You can view hours. Clock in/out needs each employee's own PIN. Editing punches or employees is Superuser-only and master-PIN-protected.</p>
<?php } elseif (!$zenxTcPinSet) { ?>
<p>No master PIN is set yet, so <strong>all editing is locked</strong> (punch corrections, add/rename/deactivate employee). Set one now — only someone who knows it can edit time or reset an employee PIN. Clock in/out uses each employee's own PIN instead.</p>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate . '&tab=' . $zenxTcReturnTab); ?>" class="row g-2 align-items-end" data-zxmg-dirty>
<?php echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<input type="hidden" name="zenx_tc_action" value="set_pin">
<div class="col-auto"><label>New master PIN <input type="password" name="new_pin" class="form-control" autocomplete="new-password" minlength="4" required></label></div>
<div class="col-auto"><label>Confirm PIN <input type="password" name="confirm_pin" class="form-control" autocomplete="new-password" minlength="4" required></label></div>
<div class="col-auto"><button type="submit" class="btn btn-primary">Set master PIN</button> <span class="zxmg-unsaved">Unsaved changes</span></div>
</form>
<?php } elseif ($zenxTcUnlocked) { ?>
<p class="mb-2"><span class="badge ztc-good">Editing unlocked</span> until <?php echo date('g:i A', (int)$_SESSION['zenx_tc_unlocked_until']); ?>. Every edit is audit-logged with before/after and your reason.</p>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate . '&tab=' . $zenxTcReturnTab); ?>" style="display:inline">
<?php echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<input type="hidden" name="zenx_tc_action" value="lock">
<button type="submit" class="btn btn-sm btn-secondary">Lock editing now</button>
</form>
<details class="ztc-section"><summary>Change master PIN</summary><div class="ztc-section-body">
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate . '&tab=' . $zenxTcReturnTab); ?>" class="row g-2 align-items-end mt-1" data-zxmg-dirty>
<?php echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<input type="hidden" name="zenx_tc_action" value="set_pin">
<div class="col-auto"><label>Current PIN <input type="password" name="current_pin" class="form-control" autocomplete="current-password" required></label></div>
<div class="col-auto"><label>New PIN <input type="password" name="new_pin" class="form-control" autocomplete="new-password" minlength="4" required></label></div>
<div class="col-auto"><label>Confirm new PIN <input type="password" name="confirm_pin" class="form-control" autocomplete="new-password" minlength="4" required></label></div>
<div class="col-auto"><button type="submit" class="btn btn-primary">Change PIN</button> <span class="zxmg-unsaved">Unsaved changes</span></div>
</form></div></details>
<details class="ztc-section"><summary>Change Time Clock timezone</summary><div class="ztc-section-body">
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate . '&tab=' . $zenxTcReturnTab); ?>" class="row g-2 align-items-end mt-1" data-zxmg-dirty>
<?php echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<input type="hidden" name="zenx_tc_action" value="set_timezone">
<div class="col-auto"><label>Timezone <input type="text" name="timezone" class="form-control" value="<?php echo zenx_tc_e(ZenxTimeClockManager::tzName()); ?>" required></label></div>
<div class="col-auto"><button type="submit" class="btn btn-primary">Save timezone</button> <span class="zxmg-unsaved">Unsaved changes</span></div>
</form>
<p class="text-muted mt-1">Use a PHP timezone name such as America/New_York, America/Chicago or Europe/London.</p>
</div></details>
<?php } else { ?>
<p><span class="badge ztc-warn">Editing locked</span> Enter the master PIN to correct punches, edit employees, or reset an employee PIN. Clock in/out on the Clock In / Out tab uses each employee's own PIN.</p>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate . '&tab=' . $zenxTcReturnTab); ?>" class="row g-2 align-items-end">
<?php echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<input type="hidden" name="zenx_tc_action" value="unlock">
<div class="col-auto"><label>Master PIN <input type="password" name="pin" class="form-control" autocomplete="current-password" required></label></div>
<div class="col-auto"><button type="submit" class="btn btn-primary">Unlock editing</button></div>
</form>
<?php } ?>
</div>
<?php } ?>

<?php if ($zenxTcTab === 'clock') { ?>
<div class="ztc-card">
<h2>Currently clocked in</h2>
<?php if (empty($currentlyIn)) { ?>
<p>Nobody is clocked in right now.</p>
<?php } else { ?>
<ul>
<?php foreach ($currentlyIn as $row) { ?>
<li><strong><?php echo zenx_tc_e($row['employee']['name']); ?></strong> <span class="badge ztc-good">clocked in</span> since <?php echo ZenxTimeClockManager::fmtTime($row['since']); ?></li>
<?php } ?>
</ul>
<?php } ?>

</div>
<div class="ztc-card">
<h2>Clock In / Out</h2>
<p class="text-muted">Clock in or out right here in admin — same Time Clock the POS button opens, and each person enters their own PIN (created on their first punch).</p>
<div class="row g-3 mb-4">
<?php foreach ($employees as $emp) {
    if ((int)$emp['active'] !== 1) continue;
    $in = ZenxTimeClockManager::isClockedIn((int)$emp['employee_id']);
?>
<div class="col-md-4">
<div class="card h-100"><div class="card-body text-center">
<h3 class="card-title"><?php echo zenx_tc_e($emp['name']); ?></h3>
<p><?php echo $in !== null ? '<span class="badge ztc-good">Clocked in</span> since ' . ZenxTimeClockManager::fmtTime($in['event_at']) : '<span class="badge">Clocked out</span>'; ?></p>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate . '&tab=' . $zenxTcReturnTab); ?>">
<?php echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<input type="hidden" name="zenx_tc_action" value="clock">
<input type="hidden" name="employee_id" value="<?php echo (int)$emp['employee_id']; ?>">
<input type="hidden" name="clock_action" value="<?php echo $in !== null ? 'out' : 'in'; ?>">
<?php if (empty($emp['has_pin'])) { ?>
<p class="text-muted mb-2">First time? Create your PIN (4–6 digits) and confirm it.</p>
<input type="password" name="employee_pin" class="form-control form-control-lg mb-2 text-center" inputmode="numeric" autocomplete="new-password" pattern="[0-9]{4,6}" maxlength="6" placeholder="Create your PIN" aria-label="Create your PIN" required>
<input type="password" name="employee_pin_confirm" class="form-control form-control-lg mb-3 text-center" inputmode="numeric" autocomplete="new-password" pattern="[0-9]{4,6}" maxlength="6" placeholder="Confirm PIN" aria-label="Confirm PIN" required>
<?php } else { ?>
<input type="password" name="employee_pin" class="form-control form-control-lg mb-3 text-center" inputmode="numeric" autocomplete="off" pattern="[0-9]{4,6}" maxlength="6" placeholder="Your PIN" aria-label="Your PIN" required>
<?php } ?>
<button type="submit" class="btn btn-lg w-100 <?php echo $in !== null ? 'btn-danger' : 'btn-success'; ?>"><?php echo $in !== null ? 'Clock Out' : 'Clock In'; ?></button>
</form>
</div></div>
</div>
<?php } ?>
</div>
</div>
<?php } ?>

<?php if ($zenxTcTab === 'hours') { ?>
<div class="ztc-card">
<h2>Hours report</h2>
<form method="get" action="<?php echo zen_href_link(FILENAME_ZENX_TIME_CLOCK); ?>" class="ztc-toolbar">
<input type="hidden" name="cmd" value="<?php echo zenx_tc_e($_GET['cmd'] ?? 'zenx_time_clock'); ?>">
<input type="hidden" name="tab" value="hours">
<div class="col-auto"><label>From <input type="date" name="from" value="<?php echo zenx_tc_e($fromDate); ?>" class="form-control"></label></div>
<div class="col-auto"><label>To <input type="date" name="to" value="<?php echo zenx_tc_e($toDate); ?>" class="form-control"></label></div>
<div class="col-auto"><label>Employee
<select name="employee_id" class="form-control">
<option value="0">All employees</option>
<?php foreach ($employees as $emp) { ?>
<option value="<?php echo (int)$emp['employee_id']; ?>"<?php echo $employeeFilter === (int)$emp['employee_id'] ? ' selected' : ''; ?>><?php echo zenx_tc_e($emp['name']); ?></option>
<?php } ?>
</select></label></div>
<div class="col-auto"><button type="submit" class="btn btn-primary">Show</button>
<a class="btn btn-secondary" href="<?php echo zen_href_link(FILENAME_ZENX_TIME_CLOCK, 'export=csv&from=' . $fromDate . '&to=' . $toDate . '&employee_id=' . $employeeFilter); ?>">Download CSV</a></div>
</form>

<table class="table table-striped">
<thead><tr><th>Employee</th><th>Date</th><th>Hours</th><th>Events</th></tr></thead>
<tbody>
<?php $shown = 0; foreach ($rows as $row) {
    if ($employeeFilter > 0 && (int)$row['employee_id'] !== $employeeFilter) continue;
    $shown++;
?>
<tr><td><?php echo zenx_tc_e($row['name']); ?></td><td><?php echo zenx_tc_e($row['date']); ?></td>
<td><?php echo ZenxTimeClockManager::fmtHours((int)$row['seconds']); ?><?php echo $row['open'] ? ' <span class="badge ztc-warn">still clocked in</span>' : ''; ?></td>
<td>
<?php foreach ($row['events'] as $ev) { ?>
<div><?php echo ($ev['action'] === 'in' ? 'In ' : 'Out ') . ZenxTimeClockManager::fmtTime($ev['event_at']); ?>
<?php if (!empty($ev['recorded_by'])) { ?><span class="text-muted">(<?php echo zenx_tc_e($ev['recorded_by']); ?>)</span><?php } ?>
<?php if ($zenxTcUnlocked) { ?>
<details style="display:inline-block"><summary class="btn btn-sm btn-outline-primary">Edit punch</summary>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate . '&tab=' . $zenxTcReturnTab); ?>" class="row g-1 align-items-end mt-1">
<?php echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<input type="hidden" name="zenx_tc_action" value="edit_event">
<input type="hidden" name="event_id" value="<?php echo (int)$ev['event_id']; ?>">
<div class="col-auto"><select name="event_action" class="form-control form-control-sm">
<option value="in"<?php echo $ev['action'] === 'in' ? ' selected' : ''; ?>>In</option>
<option value="out"<?php echo $ev['action'] === 'out' ? ' selected' : ''; ?>>Out</option></select></div>
<div class="col-auto"><input type="datetime-local" name="event_at" class="form-control form-control-sm" value="<?php echo zenx_tc_e(str_replace(' ', 'T', substr($ev['event_at'], 0, 16))); ?>" required></div>
<div class="col-auto"><input type="text" name="reason" class="form-control form-control-sm" placeholder="Reason (required)" maxlength="255" required></div>
<div class="col-auto"><button type="submit" class="btn btn-sm btn-primary">Save correction</button></div>
</form>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate . '&tab=' . $zenxTcReturnTab); ?>" class="row g-1 align-items-end mt-1" onsubmit="return confirm('Delete this punch? It stays in the audit log.');">
<?php echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<input type="hidden" name="zenx_tc_action" value="delete_event">
<input type="hidden" name="event_id" value="<?php echo (int)$ev['event_id']; ?>">
<div class="col-auto"><input type="text" name="reason" class="form-control form-control-sm" placeholder="Delete reason (required)" maxlength="255" required></div>
<div class="col-auto"><button type="submit" class="btn btn-sm btn-outline-danger">Delete punch</button></div>
</form>
</details>
<?php } ?>
</div>
<?php } ?>
</td></tr>
<?php } if ($shown === 0) { ?>
<tr><td colspan="4">No clock events in this range.</td></tr>
<?php } ?>
</tbody>
</table>

<h3>Totals for this range</h3>
<?php if (empty($totals)) { ?><p>—</p><?php } else { ?><ul>
<?php foreach ($totals as $name => $sec) { ?>
<li><strong><?php echo zenx_tc_e($name); ?>:</strong> <?php echo ZenxTimeClockManager::fmtHours($sec); ?></li>
<?php } ?>
</ul><?php } ?>
<p class="text-muted">Open shifts (clocked in, not yet out) count as 0 hours until the employee clocks out. Hours only — no pay rates or payroll math in this version.</p>

</div>
<?php } ?>

<?php if ($zenxTcTab === 'employees') { ?>
<div class="ztc-card">
<h2>Employees</h2>
<div class="ztc-toolbar"><div class="ztc-grow"><label for="ztcEmpSearch">Search employees</label>
<input class="form-control" type="search" id="ztcEmpSearch" placeholder="Name, PIN status&hellip;"></div></div>
<table class="table table-striped" id="ztcEmployees">
<thead><tr><th>Name</th><th>Active</th><th>Status</th><th>Clock PIN</th><th></th></tr></thead>
<tbody>
<?php foreach ($employees as $emp) {
    $in = ZenxTimeClockManager::isClockedIn((int)$emp['employee_id']);
?>
<tr><td><?php if (!$zenxTcUnlocked) { echo zenx_tc_e($emp['name']); } else { ?><form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate . '&tab=' . $zenxTcReturnTab); ?>" style="display:flex;gap:.25rem" data-zxmg-dirty>
<?php echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<input type="hidden" name="zenx_tc_action" value="rename_employee">
<input type="hidden" name="employee_id" value="<?php echo (int)$emp['employee_id']; ?>">
<input type="text" name="name" value="<?php echo zenx_tc_e($emp['name']); ?>" class="form-control form-control-sm" maxlength="100" style="max-width:180px">
<button type="submit" class="btn btn-sm btn-outline-primary">Rename</button> <span class="zxmg-unsaved">Unsaved</span>
</form><?php } ?></td><td><?php echo (int)$emp['active'] === 1 ? '<span class="badge ztc-good">Active</span>' : '<span class="badge ztc-bad">Inactive</span>'; ?></td>
<td><?php echo $in !== null ? '<span class="badge ztc-good">Clocked in</span> since ' . ZenxTimeClockManager::fmtTime($in['event_at']) : '<span class="badge">Clocked out</span>'; ?></td>
<td><?php
    $pinLocked = !empty($emp['pin_locked_until'])
        && new DateTime((string)$emp['pin_locked_until'], ZenxTimeClockManager::tz()) > ZenxTimeClockManager::nowLocal();
    if ($pinLocked) {
        echo '<span class="badge ztc-bad">Locked until '
            . ZenxTimeClockManager::fmtTime((string)$emp['pin_locked_until']) . '</span>';
    } elseif (!empty($emp['has_pin'])) {
        echo '<span class="badge ztc-good">PIN set</span>';
    } else {
        echo '<span class="badge ztc-warn">No PIN yet</span>';
    }
?></td>
<td>
<?php if ($zenxTcUnlocked) { ?>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate . '&tab=' . $zenxTcReturnTab); ?>" style="display:inline" onsubmit="return confirm('Reset this employee PIN? They create a new PIN on their next punch.');">
<?php echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<input type="hidden" name="zenx_tc_action" value="reset_employee_pin">
<input type="hidden" name="employee_id" value="<?php echo (int)$emp['employee_id']; ?>">
<button type="submit" class="btn btn-sm btn-outline-warning">Reset PIN</button>
</form>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate . '&tab=' . $zenxTcReturnTab); ?>" style="display:inline">
<?php echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<input type="hidden" name="zenx_tc_action" value="set_active">
<input type="hidden" name="employee_id" value="<?php echo (int)$emp['employee_id']; ?>">
<input type="hidden" name="active" value="<?php echo (int)$emp['active'] === 1 ? '0' : '1'; ?>">
<button type="submit" class="btn btn-sm btn-secondary"><?php echo (int)$emp['active'] === 1 ? 'Deactivate' : 'Activate'; ?></button>
</form>
<?php } ?></td></tr>
<?php } ?>
</tbody>
</table>
<?php if ($zenxTcUnlocked) { ?>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_TIME_CLOCK, 'tab=employees'); ?>" class="row g-2" data-zxmg-dirty>
<?php echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<input type="hidden" name="zenx_tc_action" value="add_employee">
<div class="col-auto"><input type="text" name="name" placeholder="New employee name" class="form-control" maxlength="100"></div>
<div class="col-auto"><button type="submit" class="btn btn-primary">Add employee</button> <span class="zxmg-unsaved">Unsaved changes</span></div>
</form>
<?php } else { ?><p class="text-muted">Add / rename / deactivate employee and reset an employee PIN: unlock editing with the master PIN on the Edit Protection tab.</p><?php } ?>
<hr>
<h3>Admin clock-in reminder</h3>
<p class="text-muted">Admin usernames listed here (comma-separated, matched to the employee record by name) get a popup when they sign in to the backend with no clock-in yet today: before the earliest time it says how many minutes they have to wait, after it asks &ldquo;Did you clock in today?&rdquo; with a Clock Me In button. They cannot clock in before the earliest time. Leave usernames blank to turn it off.</p>
<?php if ($zenxTcUnlocked) { ?>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_TIME_CLOCK, 'tab=employees'); ?>" class="row g-2" data-zxmg-dirty>
<?php echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<input type="hidden" name="zenx_tc_action" value="set_reminder">
<div class="col-auto"><label>Admin usernames<br><input type="text" name="reminder_usernames" value="<?php echo zenx_tc_e(implode(',', ZenxTimeClockManager::reminderUsernames())); ?>" class="form-control" placeholder="e.g. gina"></label></div>
<div class="col-auto"><label>Earliest clock-in<br><input type="time" name="reminder_earliest" value="<?php echo zenx_tc_e(ZenxTimeClockManager::earliestClockIn()); ?>" class="form-control"></label></div>
<div class="col-auto"><br><button type="submit" class="btn btn-primary">Save reminder</button> <span class="zxmg-unsaved">Unsaved changes</span></div>
</form>
<?php } else { ?><p>Reminder usernames: <strong><?php echo zenx_tc_e(implode(', ', ZenxTimeClockManager::reminderUsernames()) ?: '(off)'); ?></strong> &middot; earliest clock-in <strong><?php echo zenx_tc_e(ZenxTimeClockManager::earliestClockIn()); ?></strong>. Unlock editing to change.</p><?php } ?>
<p class="mt-3"><a href="<?php echo zen_href_link(FILENAME_TIME_CLOCK, '', 'SSL'); ?>" target="_blank" rel="noopener">Open the Time Clock screen</a> (the page employees use at the register).</p>

</div>
<?php } ?>

<?php if ($zenxTcTab === 'audit') { ?>
<div class="ztc-card">
<h2>Edit audit log</h2>
<div class="ztc-toolbar"><div class="ztc-grow"><label for="ztcAuditSearch">Search audit log</label>
<input class="form-control" type="search" id="ztcAuditSearch" placeholder="Who, action, reason&hellip;"></div></div>
<p class="text-muted">Every punch edit/delete, employee change, employee-PIN set/reset/failure/lockout, master-PIN unlock and failed master-PIN attempt — who, when, before → after, and the reason. This log cannot be edited or deleted from here.</p>
<?php $auditRows = ZenxTimeClockManager::auditLog(50); if (empty($auditRows)) { ?>
<p>No edits recorded yet.</p>
<?php } else { ?>
<table class="table table-sm table-striped" id="ztcAudit">
<thead><tr><th>When</th><th>Who</th><th>Action</th><th>Before → After</th><th>Reason</th></tr></thead>
<tbody>
<?php foreach ($auditRows as $a) { ?>
<tr><td><?php echo zenx_tc_e($a['date_added']); ?></td>
<td><?php echo zenx_tc_e($a['admin_name']); ?></td>
<td><?php echo zenx_tc_e($a['action']); ?><?php echo (int)$a['event_id'] > 0 ? ' #' . (int)$a['event_id'] : ''; ?></td>
<td><small><?php echo zenx_tc_e((string)($a['before_value'] ?? '')); ?><?php echo !empty($a['before_value']) && !empty($a['after_value']) ? ' → ' : ''; ?><?php echo zenx_tc_e((string)($a['after_value'] ?? '')); ?></small></td>
<td><?php echo zenx_tc_e($a['reason']); ?></td></tr>
<?php } ?>
</tbody></table>
<?php } ?>
</div>
<?php } ?>
</div>
<script>
(function(){
  function wire(id, tableId){
    var search=document.getElementById(id);
    if(!search)return;
    search.addEventListener('input',function(){
      var q=search.value.toLowerCase();
      document.querySelectorAll('#'+tableId+' tbody tr').forEach(function(row){
        row.style.display=row.textContent.toLowerCase().indexOf(q)>-1?'':'none';
      });
    });
  }
  wire('ztcEmpSearch','ztcEmployees');
  wire('ztcAuditSearch','ztcAudit');
})();
</script>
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
