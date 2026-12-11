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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    jns_tc_check_token();
    $action = (string)($_POST['jns_tc_action'] ?? '');
    if ($action === 'add_employee') {
        $id = JnsTimeClockManager::addEmployee((string)($_POST['name'] ?? ''));
        $messageStack->add_session($id > 0 ? 'Employee added.' : 'Enter a name.', $id > 0 ? 'success' : 'error');
    } elseif ($action === 'set_active') {
        JnsTimeClockManager::setActive((int)($_POST['employee_id'] ?? 0), !empty($_POST['active']));
        $messageStack->add_session('Employee updated.', 'success');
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
    $evText = [];
    foreach ($row['events'] as $ev) {
        $evText[] = ($ev['action'] === 'in' ? 'In ' : 'Out ') . JnsTimeClockManager::fmtTime($ev['event_at']);
    }
?>
<tr><td><?php echo jns_tc_e($row['name']); ?></td><td><?php echo jns_tc_e($row['date']); ?></td>
<td><?php echo JnsTimeClockManager::fmtHours((int)$row['seconds']); ?><?php echo $row['open'] ? ' <span class="badge bg-warning text-dark">still clocked in</span>' : ''; ?></td>
<td><?php echo jns_tc_e(implode(' · ', $evText)); ?></td></tr>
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
<thead><tr><th>Name</th><th>Active</th><th>Status</th><th></th></tr></thead>
<tbody>
<?php foreach ($employees as $emp) {
    $in = JnsTimeClockManager::isClockedIn((int)$emp['employee_id']);
?>
<tr><td><?php echo jns_tc_e($emp['name']); ?></td><td><?php echo (int)$emp['active'] === 1 ? 'Yes' : 'No'; ?></td>
<td><?php echo $in !== null ? 'Clocked in since ' . JnsTimeClockManager::fmtTime($in['event_at']) : 'Clocked out'; ?></td>
<td>
<form method="post" action="<?php echo zen_href_link(FILENAME_JNS_TIME_CLOCK, 'from=' . $fromDate . '&to=' . $toDate); ?>" style="display:inline">
<?php echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<input type="hidden" name="jns_tc_action" value="set_active">
<input type="hidden" name="employee_id" value="<?php echo (int)$emp['employee_id']; ?>">
<input type="hidden" name="active" value="<?php echo (int)$emp['active'] === 1 ? '0' : '1'; ?>">
<button type="submit" class="btn btn-sm btn-secondary"><?php echo (int)$emp['active'] === 1 ? 'Deactivate' : 'Activate'; ?></button>
</form></td></tr>
<?php } ?>
</tbody>
</table>
<form method="post" action="<?php echo zen_href_link(FILENAME_JNS_TIME_CLOCK); ?>" class="row g-2">
<?php echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<input type="hidden" name="jns_tc_action" value="add_employee">
<div class="col-auto"><input type="text" name="name" placeholder="New employee name" class="form-control" maxlength="100"></div>
<div class="col-auto"><button type="submit" class="btn btn-primary">Add employee</button></div>
</form>
<p class="mt-3"><a href="<?php echo zen_href_link(FILENAME_TIME_CLOCK, '', 'SSL'); ?>" target="_blank" rel="noopener">Open the Time Clock screen</a> (the page employees use at the register).</p>
</div>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body>
</html>
