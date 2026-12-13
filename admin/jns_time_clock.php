<?php
/** Tools > Time Clock: hours report + employee list. Admin only. */
require 'includes/application_top.php';
global $db, $messageStack;

require_once dirname(__DIR__) . '/catalog/includes/classes/JnsTimeClockManager.php';
JnsTimeClockManager::ensureSchema();

function jns_tc_e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function jns_tc_check_token() {
    global $messageStack;
    if (!isset($_POST['securityToken'])
        || !hash_equals((string)($_SESSION['securityToken'] ?? ''), (string)$_POST['securityToken'])) {
        $messageStack->add_session('Security token mismatch. Please try again.', 'error');
        zen_redirect(zen_href_link(FILENAME_JNS_TIME_CLOCK));
    }
}

// Default range: current week, Monday–Sunday (America/New_York).
$now = JnsTimeClockManager::nowLocal();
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
$jnsTcAdminId = (int)($_SESSION['admin_id'] ?? 0);
$jnsTcAdminName = 'admin';
$jnsTcProfile = 0;
if ($jnsTcAdminId > 0) {
    $r = $db->Execute("SELECT admin_name, admin_profile FROM " . TABLE_ADMIN . " WHERE admin_id = " . $jnsTcAdminId . " LIMIT 1");
    if (!$r->EOF) {
        $jnsTcAdminName = (string)$r->fields['admin_name'];
        $jnsTcProfile = (int)$r->fields['admin_profile'];
    }
}
$jnsTcIsSuperuser = ($jnsTcProfile === 1);
$jnsTcPinSet = JnsTimeClockManager::pinIsSet();
$jnsTcUnlocked = $jnsTcIsSuperuser && $jnsTcPinSet
    && !empty($_SESSION['jns_tc_unlocked_until'])
    && (int)$_SESSION['jns_tc_unlocked_until'] > time();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    jns_tc_check_token();
    $action = (string)($_POST['jns_tc_action'] ?? '');

    if ($action === 'clock') {
        // Clock in/out: the employee's own PIN, same as the register
        // page. First punch creates it (with confirmation).
        [$ok, $msg] = JnsTimeClockManager::clockWithPin(
            (int)($_POST['employee_id'] ?? 0),
            (string)($_POST['clock_action'] ?? ''),
            $jnsTcAdminName,
            (string)($_POST['employee_pin'] ?? ''),
            (string)($_POST['employee_pin_confirm'] ?? ''),
            $jnsTcAdminName
        );
        $messageStack->add_session($msg, $ok ? 'success' : 'error');
        zen_redirect(zen_href_link(FILENAME_JNS_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate));
    }

    // Everything below changes records: Superuser only.
    if (!$jnsTcIsSuperuser) {
        JnsTimeClockManager::audit($jnsTcAdminId, $jnsTcAdminName, 'edit_blocked_not_superuser', 0, 0, null, ['attempted' => $action], '');
        $messageStack->add_session('Only a Superuser admin can edit Time Clock records.', 'error');
        zen_redirect(zen_href_link(FILENAME_JNS_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate));
    }

    if ($action === 'set_pin') {
        $newPin = (string)($_POST['new_pin'] ?? '');
        $confirmPin = (string)($_POST['confirm_pin'] ?? '');
        if ($jnsTcPinSet && !JnsTimeClockManager::verifyPin((string)($_POST['current_pin'] ?? ''))) {
            JnsTimeClockManager::audit($jnsTcAdminId, $jnsTcAdminName, 'pin_change_failed', 0, 0, null, null, 'Wrong current PIN');
            $messageStack->add_session('Current PIN is wrong — PIN not changed.', 'error');
        } elseif (strlen($newPin) < 4) {
            $messageStack->add_session('PIN must be at least 4 characters.', 'error');
        } elseif ($newPin !== $confirmPin) {
            $messageStack->add_session('New PIN and confirmation do not match.', 'error');
        } elseif (JnsTimeClockManager::setPin($newPin)) {
            $_SESSION['jns_tc_unlocked_until'] = time() + 900;
            JnsTimeClockManager::audit($jnsTcAdminId, $jnsTcAdminName, $jnsTcPinSet ? 'pin_changed' : 'pin_set', 0, 0, null, null, '');
            $messageStack->add_session('Master PIN saved. Editing is unlocked for 15 minutes.', 'success');
        } else {
            $messageStack->add_session('Could not save PIN.', 'error');
        }
        zen_redirect(zen_href_link(FILENAME_JNS_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate));
    }

    if ($action === 'unlock') {
        if (!$jnsTcPinSet) {
            $messageStack->add_session('Set a master PIN first (below), then editing unlocks with it.', 'error');
        } elseif (JnsTimeClockManager::verifyPin((string)($_POST['pin'] ?? ''))) {
            $_SESSION['jns_tc_unlocked_until'] = time() + 900;
            JnsTimeClockManager::audit($jnsTcAdminId, $jnsTcAdminName, 'edit_unlocked', 0, 0, null, null, '');
            $messageStack->add_session('Editing unlocked for 15 minutes.', 'success');
        } else {
            unset($_SESSION['jns_tc_unlocked_until']);
            JnsTimeClockManager::audit($jnsTcAdminId, $jnsTcAdminName, 'unlock_failed', 0, 0, null, null, 'Wrong PIN');
            $messageStack->add_session('Wrong PIN.', 'error');
        }
        zen_redirect(zen_href_link(FILENAME_JNS_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate));
    }

    if ($action === 'lock') {
        unset($_SESSION['jns_tc_unlocked_until']);
        $messageStack->add_session('Editing locked.', 'success');
        zen_redirect(zen_href_link(FILENAME_JNS_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate));
    }

    // Edit actions require the PIN unlock.
    if (!$jnsTcUnlocked) {
        JnsTimeClockManager::audit($jnsTcAdminId, $jnsTcAdminName, 'edit_blocked_locked', 0, 0, null, ['attempted' => $action], '');
        $messageStack->add_session($jnsTcPinSet
            ? 'Editing is locked — enter the master PIN to unlock first.'
            : 'Set a master PIN first — edits stay locked until one exists.', 'error');
        zen_redirect(zen_href_link(FILENAME_JNS_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate));
    }
    // Each edit extends the unlock window a little.
    $_SESSION['jns_tc_unlocked_until'] = time() + 900;

    if ($action === 'add_employee') {
        $name = trim((string)($_POST['name'] ?? ''));
        $id = JnsTimeClockManager::addEmployee($name);
        if ($id > 0) {
            JnsTimeClockManager::audit($jnsTcAdminId, $jnsTcAdminName, 'add_employee', $id, 0, null, ['name' => $name], '');
        }
        $messageStack->add_session($id > 0 ? 'Employee added.' : 'Enter a name.', $id > 0 ? 'success' : 'error');
    } elseif ($action === 'rename_employee') {
        $eid = (int)($_POST['employee_id'] ?? 0);
        $before = null;
        foreach (JnsTimeClockManager::employees(false) as $emp) {
            if ((int)$emp['employee_id'] === $eid) $before = ['name' => $emp['name']];
        }
        $ok = JnsTimeClockManager::renameEmployee($eid, (string)($_POST['name'] ?? ''));
        if ($ok) {
            JnsTimeClockManager::audit($jnsTcAdminId, $jnsTcAdminName, 'rename_employee', $eid, 0,
                $before, ['name' => trim((string)($_POST['name'] ?? ''))], '');
        }
        $messageStack->add_session($ok ? 'Employee renamed.' : 'Enter a name.', $ok ? 'success' : 'error');
    } elseif ($action === 'set_active') {
        $eid = (int)($_POST['employee_id'] ?? 0);
        $active = !empty($_POST['active']);
        JnsTimeClockManager::setActive($eid, $active);
        JnsTimeClockManager::audit($jnsTcAdminId, $jnsTcAdminName, $active ? 'activate_employee' : 'deactivate_employee', $eid, 0, null, ['active' => $active ? 1 : 0], '');
        $messageStack->add_session('Employee updated.', 'success');
    } elseif ($action === 'reset_employee_pin') {
        // Master-PIN reset (Superuser + unlocked, checked above).
        [$ok, $msg] = JnsTimeClockManager::resetEmployeePin(
            (int)($_POST['employee_id'] ?? 0), $jnsTcAdminId, $jnsTcAdminName);
        $messageStack->add_session($msg, $ok ? 'success' : 'error');
    } elseif ($action === 'edit_event') {
        [$ok, $msg] = JnsTimeClockManager::editEvent(
            (int)($_POST['event_id'] ?? 0),
            (string)($_POST['event_action'] ?? ''),
            (string)($_POST['event_at'] ?? ''),
            (string)($_POST['reason'] ?? ''),
            $jnsTcAdminId, $jnsTcAdminName
        );
        $messageStack->add_session($msg, $ok ? 'success' : 'error');
    } elseif ($action === 'delete_event') {
        [$ok, $msg] = JnsTimeClockManager::deleteEvent(
            (int)($_POST['event_id'] ?? 0),
            (string)($_POST['reason'] ?? ''),
            $jnsTcAdminId, $jnsTcAdminName
        );
        $messageStack->add_session($msg, $ok ? 'success' : 'error');
    }
    zen_redirect(zen_href_link(FILENAME_JNS_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate));
}

if (($_GET['export'] ?? '') === 'csv') {
    $rows = JnsTimeClockManager::report($fromDate, $toDate);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="time-clock-' . $fromDate . '-to-' . $toDate . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Employee', 'Date', 'Hours (H:MM)', 'Hours (decimal)', 'Open shift?', 'Events']);
    $totals = [];
    foreach ($rows as $row) {
        if ($employeeFilter > 0 && (int)$row['employee_id'] !== $employeeFilter) continue;
        $evText = [];
        foreach ($row['events'] as $ev) {
            $evText[] = $ev['action'] . ' ' . JnsTimeClockManager::fmtTime($ev['event_at']);
        }
        fputcsv($out, [$row['name'], $row['date'], JnsTimeClockManager::fmtHours((int)$row['seconds']),
            number_format($row['seconds'] / 3600, 2), $row['open'] ? 'yes' : 'no', implode('; ', $evText)]);
        $totals[$row['name']] = ($totals[$row['name']] ?? 0) + (int)$row['seconds'];
    }
    fputcsv($out, []);
    foreach ($totals as $name => $sec) {
        fputcsv($out, [$name, 'TOTAL ' . $fromDate . ' to ' . $toDate, JnsTimeClockManager::fmtHours($sec), number_format($sec / 3600, 2), '', '']);
    }
    fclose($out);
    exit;
}

$rows = JnsTimeClockManager::report($fromDate, $toDate);
$employees = JnsTimeClockManager::employees(false);
$currentlyIn = JnsTimeClockManager::currentlyIn();
$totals = [];
foreach ($rows as $row) {
    if ($employeeFilter > 0 && (int)$row['employee_id'] !== $employeeFilter) continue;
    $totals[$row['name']] = ($totals[$row['name']] ?? 0) + (int)$row['seconds'];
}
?>
<!doctype html>
<html <?php echo HTML_PARAMS; ?>>
<head>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<div class="container-fluid">
<h1>Time Clock</h1>
<?php echo $messageStack->output(); ?>

<div class="card mb-4"><div class="card-body">
<h2 class="h5">Edit protection</h2>
<?php if (!$jnsTcIsSuperuser) { ?>
<p class="mb-0">You can view hours. Clock in/out needs each employee's own PIN. Editing punches or employees is Superuser-only and master-PIN-protected.</p>
<?php } elseif (!$jnsTcPinSet) { ?>
<p>No master PIN is set yet, so <strong>all editing is locked</strong> (punch corrections, add/rename/deactivate employee). Set one now — only someone who knows it can edit time or reset an employee PIN. Clock in/out uses each employee's own PIN instead.</p>
<form method="post" action="<?php echo zen_href_link(FILENAME_JNS_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate); ?>" class="row g-2 align-items-end">
<?php echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<input type="hidden" name="jns_tc_action" value="set_pin">
<div class="col-auto"><label>New master PIN <input type="password" name="new_pin" class="form-control" autocomplete="new-password" minlength="4" required></label></div>
<div class="col-auto"><label>Confirm PIN <input type="password" name="confirm_pin" class="form-control" autocomplete="new-password" minlength="4" required></label></div>
<div class="col-auto"><button type="submit" class="btn btn-primary">Set master PIN</button></div>
</form>
<?php } elseif ($jnsTcUnlocked) { ?>
<p class="mb-2"><span class="badge bg-success">Editing unlocked</span> until <?php echo date('g:i A', (int)$_SESSION['jns_tc_unlocked_until']); ?>. Every edit is audit-logged with before/after and your reason.</p>
<form method="post" action="<?php echo zen_href_link(FILENAME_JNS_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate); ?>" style="display:inline">
<?php echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<input type="hidden" name="jns_tc_action" value="lock">
<button type="submit" class="btn btn-sm btn-secondary">Lock editing now</button>
</form>
<details class="mt-2"><summary>Change master PIN</summary>
<form method="post" action="<?php echo zen_href_link(FILENAME_JNS_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate); ?>" class="row g-2 align-items-end mt-1">
<?php echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<input type="hidden" name="jns_tc_action" value="set_pin">
<div class="col-auto"><label>Current PIN <input type="password" name="current_pin" class="form-control" autocomplete="current-password" required></label></div>
<div class="col-auto"><label>New PIN <input type="password" name="new_pin" class="form-control" autocomplete="new-password" minlength="4" required></label></div>
<div class="col-auto"><label>Confirm new PIN <input type="password" name="confirm_pin" class="form-control" autocomplete="new-password" minlength="4" required></label></div>
<div class="col-auto"><button type="submit" class="btn btn-primary">Change PIN</button></div>
</form></details>
<?php } else { ?>
<p><span class="badge bg-secondary">Editing locked</span> Enter the master PIN to correct punches, edit employees, or reset an employee PIN. Clock in/out below uses each employee's own PIN.</p>
<form method="post" action="<?php echo zen_href_link(FILENAME_JNS_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate); ?>" class="row g-2 align-items-end">
<?php echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<input type="hidden" name="jns_tc_action" value="unlock">
<div class="col-auto"><label>Master PIN <input type="password" name="pin" class="form-control" autocomplete="current-password" required></label></div>
<div class="col-auto"><button type="submit" class="btn btn-primary">Unlock editing</button></div>
</form>
<?php } ?>
</div></div>

<h2>Currently clocked in</h2>
<?php if (empty($currentlyIn)) { ?>
<p>Nobody is clocked in right now.</p>
<?php } else { ?>
<ul>
<?php foreach ($currentlyIn as $row) { ?>
<li><strong><?php echo jns_tc_e($row['employee']['name']); ?></strong> — since <?php echo JnsTimeClockManager::fmtTime($row['since']); ?></li>
<?php } ?>
</ul>
<?php } ?>

<h2>Clock In / Out</h2>
<p class="text-muted">Clock in or out right here in admin — same Time Clock the POS button opens, and each person enters their own PIN (created on their first punch). Hours flow into Zen Books payroll the same way.</p>
<div class="row g-3 mb-4">
<?php foreach ($employees as $emp) {
    if ((int)$emp['active'] !== 1) continue;
    $in = JnsTimeClockManager::isClockedIn((int)$emp['employee_id']);
?>
<div class="col-md-4">
<div class="card h-100"><div class="card-body text-center">
<h3 class="card-title"><?php echo jns_tc_e($emp['name']); ?></h3>
<p class="text-muted"><?php echo $in !== null ? 'Clocked in since ' . JnsTimeClockManager::fmtTime($in['event_at']) : 'Clocked out'; ?></p>
<form method="post" action="<?php echo zen_href_link(FILENAME_JNS_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate); ?>">
<?php echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<input type="hidden" name="jns_tc_action" value="clock">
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

<h2>Hours report</h2>
<form method="get" action="<?php echo zen_href_link(FILENAME_JNS_TIME_CLOCK); ?>" class="row g-2 align-items-end mb-3">
<input type="hidden" name="cmd" value="<?php echo jns_tc_e($_GET['cmd'] ?? 'jns_time_clock'); ?>">
<div class="col-auto"><label>From <input type="date" name="from" value="<?php echo jns_tc_e($fromDate); ?>" class="form-control"></label></div>
<div class="col-auto"><label>To <input type="date" name="to" value="<?php echo jns_tc_e($toDate); ?>" class="form-control"></label></div>
<div class="col-auto"><label>Employee
<select name="employee_id" class="form-control">
<option value="0">All employees</option>
<?php foreach ($employees as $emp) { ?>
<option value="<?php echo (int)$emp['employee_id']; ?>"<?php echo $employeeFilter === (int)$emp['employee_id'] ? ' selected' : ''; ?>><?php echo jns_tc_e($emp['name']); ?></option>
<?php } ?>
</select></label></div>
<div class="col-auto"><button type="submit" class="btn btn-primary">Show</button>
<a class="btn btn-secondary" href="<?php echo zen_href_link(FILENAME_JNS_TIME_CLOCK, 'export=csv&from=' . $fromDate . '&to=' . $toDate . '&employee_id=' . $employeeFilter); ?>">Download CSV</a></div>
</form>

<table class="table table-striped">
<thead><tr><th>Employee</th><th>Date</th><th>Hours</th><th>Events</th></tr></thead>
<tbody>
<?php $shown = 0; foreach ($rows as $row) {
    if ($employeeFilter > 0 && (int)$row['employee_id'] !== $employeeFilter) continue;
    $shown++;
?>
<tr><td><?php echo jns_tc_e($row['name']); ?></td><td><?php echo jns_tc_e($row['date']); ?></td>
<td><?php echo JnsTimeClockManager::fmtHours((int)$row['seconds']); ?><?php echo $row['open'] ? ' <span class="badge bg-warning text-dark">still clocked in</span>' : ''; ?></td>
<td>
<?php foreach ($row['events'] as $ev) { ?>
<div><?php echo ($ev['action'] === 'in' ? 'In ' : 'Out ') . JnsTimeClockManager::fmtTime($ev['event_at']); ?>
<?php if (!empty($ev['recorded_by'])) { ?><span class="text-muted">(<?php echo jns_tc_e($ev['recorded_by']); ?>)</span><?php } ?>
<?php if ($jnsTcUnlocked) { ?>
<details style="display:inline-block"><summary class="btn btn-sm btn-outline-primary">Edit punch</summary>
<form method="post" action="<?php echo zen_href_link(FILENAME_JNS_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate); ?>" class="row g-1 align-items-end mt-1">
<?php echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<input type="hidden" name="jns_tc_action" value="edit_event">
<input type="hidden" name="event_id" value="<?php echo (int)$ev['event_id']; ?>">
<div class="col-auto"><select name="event_action" class="form-control form-control-sm">
<option value="in"<?php echo $ev['action'] === 'in' ? ' selected' : ''; ?>>In</option>
<option value="out"<?php echo $ev['action'] === 'out' ? ' selected' : ''; ?>>Out</option></select></div>
<div class="col-auto"><input type="datetime-local" name="event_at" class="form-control form-control-sm" value="<?php echo jns_tc_e(str_replace(' ', 'T', substr($ev['event_at'], 0, 16))); ?>" required></div>
<div class="col-auto"><input type="text" name="reason" class="form-control form-control-sm" placeholder="Reason (required)" maxlength="255" required></div>
<div class="col-auto"><button type="submit" class="btn btn-sm btn-primary">Save correction</button></div>
</form>
<form method="post" action="<?php echo zen_href_link(FILENAME_JNS_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate); ?>" class="row g-1 align-items-end mt-1" onsubmit="return confirm('Delete this punch? It stays in the audit log.');">
<?php echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<input type="hidden" name="jns_tc_action" value="delete_event">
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
<li><strong><?php echo jns_tc_e($name); ?>:</strong> <?php echo JnsTimeClockManager::fmtHours($sec); ?></li>
<?php } ?>
</ul><?php } ?>
<p class="text-muted">Open shifts (clocked in, not yet out) count as 0 hours until the employee clocks out. Hours only — no pay rates or payroll math in this version.</p>

<h2>Employees</h2>
<table class="table table-striped">
<thead><tr><th>Name</th><th>Active</th><th>Status</th><th>Clock PIN</th><th></th></tr></thead>
<tbody>
<?php foreach ($employees as $emp) {
    $in = JnsTimeClockManager::isClockedIn((int)$emp['employee_id']);
?>
<tr><td><?php if (!$jnsTcUnlocked) { echo jns_tc_e($emp['name']); } else { ?><form method="post" action="<?php echo zen_href_link(FILENAME_JNS_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate); ?>" style="display:flex;gap:.25rem">
<?php echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<input type="hidden" name="jns_tc_action" value="rename_employee">
<input type="hidden" name="employee_id" value="<?php echo (int)$emp['employee_id']; ?>">
<input type="text" name="name" value="<?php echo jns_tc_e($emp['name']); ?>" class="form-control form-control-sm" maxlength="100" style="max-width:180px">
<button type="submit" class="btn btn-sm btn-outline-primary">Rename</button>
</form><?php } ?></td><td><?php echo (int)$emp['active'] === 1 ? 'Yes' : 'No'; ?></td>
<td><?php echo $in !== null ? 'Clocked in since ' . JnsTimeClockManager::fmtTime($in['event_at']) : 'Clocked out'; ?></td>
<td><?php
    $pinLocked = !empty($emp['pin_locked_until'])
        && new DateTime((string)$emp['pin_locked_until'], new DateTimeZone(JnsTimeClockManager::TZ)) > JnsTimeClockManager::nowLocal();
    if ($pinLocked) {
        echo '<span class="badge bg-danger">Locked until '
            . JnsTimeClockManager::fmtTime((string)$emp['pin_locked_until']) . '</span>';
    } elseif (!empty($emp['has_pin'])) {
        echo '<span class="badge bg-success">PIN set</span>';
    } else {
        echo '<span class="badge bg-secondary">No PIN yet</span>';
    }
?></td>
<td>
<?php if ($jnsTcUnlocked) { ?>
<form method="post" action="<?php echo zen_href_link(FILENAME_JNS_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate); ?>" style="display:inline" onsubmit="return confirm('Reset this employee PIN? They create a new PIN on their next punch.');">
<?php echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<input type="hidden" name="jns_tc_action" value="reset_employee_pin">
<input type="hidden" name="employee_id" value="<?php echo (int)$emp['employee_id']; ?>">
<button type="submit" class="btn btn-sm btn-outline-warning">Reset PIN</button>
</form>
<form method="post" action="<?php echo zen_href_link(FILENAME_JNS_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate); ?>" style="display:inline">
<?php echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<input type="hidden" name="jns_tc_action" value="set_active">
<input type="hidden" name="employee_id" value="<?php echo (int)$emp['employee_id']; ?>">
<input type="hidden" name="active" value="<?php echo (int)$emp['active'] === 1 ? '0' : '1'; ?>">
<button type="submit" class="btn btn-sm btn-secondary"><?php echo (int)$emp['active'] === 1 ? 'Deactivate' : 'Activate'; ?></button>
</form>
<?php } ?></td></tr>
<?php } ?>
</tbody>
</table>
<?php if ($jnsTcUnlocked) { ?>
<form method="post" action="<?php echo zen_href_link(FILENAME_JNS_TIME_CLOCK); ?>" class="row g-2">
<?php echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<input type="hidden" name="jns_tc_action" value="add_employee">
<div class="col-auto"><input type="text" name="name" placeholder="New employee name" class="form-control" maxlength="100"></div>
<div class="col-auto"><button type="submit" class="btn btn-primary">Add employee</button></div>
</form>
<?php } else { ?><p class="text-muted">Add / rename / deactivate employee and reset an employee PIN: unlock editing with the master PIN above.</p><?php } ?>
<p class="mt-3"><a href="<?php echo zen_href_link(FILENAME_TIME_CLOCK, '', 'SSL'); ?>" target="_blank" rel="noopener">Open the Time Clock screen</a> (the page employees use at the register).</p>

<h2>Edit audit log</h2>
<p class="text-muted">Every punch edit/delete, employee change, employee-PIN set/reset/failure/lockout, master-PIN unlock and failed master-PIN attempt — who, when, before → after, and the reason. This log cannot be edited or deleted from here.</p>
<?php $auditRows = JnsTimeClockManager::auditLog(50); if (empty($auditRows)) { ?>
<p>No edits recorded yet.</p>
<?php } else { ?>
<table class="table table-sm table-striped">
<thead><tr><th>When</th><th>Who</th><th>Action</th><th>Before → After</th><th>Reason</th></tr></thead>
<tbody>
<?php foreach ($auditRows as $a) { ?>
<tr><td><?php echo jns_tc_e($a['date_added']); ?></td>
<td><?php echo jns_tc_e($a['admin_name']); ?></td>
<td><?php echo jns_tc_e($a['action']); ?><?php echo (int)$a['event_id'] > 0 ? ' #' . (int)$a['event_id'] : ''; ?></td>
<td><small><?php echo jns_tc_e((string)($a['before_value'] ?? '')); ?><?php echo !empty($a['before_value']) && !empty($a['after_value']) ? ' → ' : ''; ?><?php echo jns_tc_e((string)($a['after_value'] ?? '')); ?></small></td>
<td><?php echo jns_tc_e($a['reason']); ?></td></tr>
<?php } ?>
</tbody></table>
<?php } ?>
</div>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body>
</html>
