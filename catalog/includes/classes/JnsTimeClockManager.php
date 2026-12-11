<?php
/**
 * zenX Time Clock — employee clock in / clock out for the POS register.
 *
 * Data lives in two tables (created by ensureSchema(), also called on
 * every page load so a manual copy of the plugin still works):
 *   jns_time_clock_employees (employee_id, name, active, sort_order, date_added)
 *   jns_time_clock_events    (event_id, employee_id, action 'in'/'out',
 *                             event_at DATETIME in America/New_York,
 *                             recorded_by, date_added)
 * No pay rates, no payroll math — hours only. Times are stored in
 * America/New_York local time, the store's timezone.
 */
class JnsTimeClockManager
{
    public const TZ = 'America/New_York';
    public const TABLE_EMPLOYEES = 'jns_time_clock_employees';
    public const TABLE_EVENTS = 'jns_time_clock_events';

    public static function nowLocal(): DateTime
    {
        return new DateTime('now', new DateTimeZone(self::TZ));
    }

    public static function ensureSchema(): void
    {
        global $db;
        $db->Execute("CREATE TABLE IF NOT EXISTS " . self::TABLE_EMPLOYEES . " (
            employee_id INT(11) NOT NULL AUTO_INCREMENT,
            name VARCHAR(100) NOT NULL,
            active TINYINT(1) NOT NULL DEFAULT 1,
            sort_order INT(11) NOT NULL DEFAULT 0,
            date_added DATETIME NOT NULL,
            PRIMARY KEY (employee_id)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        $db->Execute("CREATE TABLE IF NOT EXISTS " . self::TABLE_EVENTS . " (
            event_id INT(11) NOT NULL AUTO_INCREMENT,
            employee_id INT(11) NOT NULL,
            action ENUM('in','out') NOT NULL,
            event_at DATETIME NOT NULL,
            recorded_by VARCHAR(100) NOT NULL DEFAULT '',
            date_added DATETIME NOT NULL,
            PRIMARY KEY (event_id),
            KEY employee_id (employee_id),
            KEY event_at (event_at)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");

        // Seed with the two people Jimmie named (Dec 11, 2026). More
        // employees are added from Tools > Time Clock in admin.
        $count = $db->Execute("SELECT COUNT(*) AS c FROM " . self::TABLE_EMPLOYEES);
        if ((int)$count->fields['c'] === 0) {
            foreach (['Jimmie', 'Gina'] as $i => $name) {
                $db->Execute("INSERT INTO " . self::TABLE_EMPLOYEES . "
                    (name, active, sort_order, date_added)
                    VALUES ('" . zen_db_input($name) . "', 1, " . ($i + 1) . ", NOW())");
            }
        }
    }

    public static function employees(bool $activeOnly = true): array
    {
        global $db;
        self::ensureSchema();
        $sql = "SELECT employee_id, name, active, sort_order FROM " . self::TABLE_EMPLOYEES;
        if ($activeOnly) {
            $sql .= " WHERE active = 1";
        }
        $sql .= " ORDER BY sort_order, name";
        $r = $db->Execute($sql);
        $out = [];
        while (!$r->EOF) {
            $out[] = $r->fields;
            $r->MoveNext();
        }
        return $out;
    }

    public static function addEmployee(string $name): int
    {
        global $db;
        self::ensureSchema();
        $name = trim($name);
        if ($name === '') {
            return 0;
        }
        $max = $db->Execute("SELECT MAX(sort_order) AS m FROM " . self::TABLE_EMPLOYEES);
        $sort = (int)$max->fields['m'] + 1;
        $db->Execute("INSERT INTO " . self::TABLE_EMPLOYEES . "
            (name, active, sort_order, date_added)
            VALUES ('" . zen_db_input($name) . "', 1, " . $sort . ", NOW())");
        return (int)$db->Insert_ID();
    }

    public static function setActive(int $employeeId, bool $active): void
    {
        global $db;
        $db->Execute("UPDATE " . self::TABLE_EMPLOYEES . " SET active = " . ($active ? 1 : 0)
            . " WHERE employee_id = " . $employeeId);
    }

    public static function lastEvent(int $employeeId): ?array
    {
        global $db;
        $r = $db->Execute("SELECT event_id, action, event_at, recorded_by FROM " . self::TABLE_EVENTS
            . " WHERE employee_id = " . $employeeId
            . " ORDER BY event_at DESC, event_id DESC LIMIT 1");
        return $r->EOF ? null : $r->fields;
    }

    public static function isClockedIn(int $employeeId): ?array
    {
        $last = self::lastEvent($employeeId);
        return ($last !== null && $last['action'] === 'in') ? $last : null;
    }

    /** Clock an employee in or out. Returns [ok, message]. */
    public static function clock(int $employeeId, string $action, string $recordedBy): array
    {
        global $db;
        self::ensureSchema();
        $action = ($action === 'out') ? 'out' : 'in';
        $emp = $db->Execute("SELECT name, active FROM " . self::TABLE_EMPLOYEES
            . " WHERE employee_id = " . $employeeId . " LIMIT 1");
        if ($emp->EOF) {
            return [false, 'Unknown employee.'];
        }
        if ((int)$emp->fields['active'] !== 1) {
            return [false, $emp->fields['name'] . ' is not active.'];
        }
        $name = $emp->fields['name'];
        $in = self::isClockedIn($employeeId);
        if ($action === 'in' && $in !== null) {
            return [false, $name . ' is already clocked in (since ' . self::fmtTime($in['event_at']) . ').'];
        }
        if ($action === 'out' && $in === null) {
            return [false, $name . ' is not clocked in.'];
        }
        $at = self::nowLocal()->format('Y-m-d H:i:s');
        $db->Execute("INSERT INTO " . self::TABLE_EVENTS . "
            (employee_id, action, event_at, recorded_by, date_added)
            VALUES (" . $employeeId . ", '" . $action . "', '" . $at . "', '"
            . zen_db_input($recordedBy) . "', NOW())");
        $verb = ($action === 'in') ? 'Clocked in' : 'Clocked out';
        return [true, $verb . ' ' . $name . ' at ' . self::fmtTime($at) . '.'];
    }

    public static function currentlyIn(): array
    {
        $out = [];
        foreach (self::employees(true) as $emp) {
            $in = self::isClockedIn((int)$emp['employee_id']);
            if ($in !== null) {
                $out[] = ['employee' => $emp, 'since' => $in['event_at']];
            }
        }
        return $out;
    }

    /** Events for a date range, newest first. */
    public static function events(string $fromDate, string $toDate, int $employeeId = 0): array
    {
        global $db;
        self::ensureSchema();
        $sql = "SELECT e.event_id, e.employee_id, e.action, e.event_at, e.recorded_by, emp.name
            FROM " . self::TABLE_EVENTS . " e
            JOIN " . self::TABLE_EMPLOYEES . " emp ON emp.employee_id = e.employee_id
            WHERE DATE(e.event_at) >= '" . zen_db_input($fromDate) . "'
              AND DATE(e.event_at) <= '" . zen_db_input($toDate) . "'";
        if ($employeeId > 0) {
            $sql .= " AND e.employee_id = " . $employeeId;
        }
        $sql .= " ORDER BY e.event_at DESC, e.event_id DESC";
        $r = $db->Execute($sql);
        $out = [];
        while (!$r->EOF) {
            $out[] = $r->fields;
            $r->MoveNext();
        }
        return $out;
    }

    /**
     * Hours report: per employee per day, in/out pairs summed.
     * Returns rows: [employee_id, name, date, seconds, open (bool), events[]].
     * An open shift (clocked in, not yet out) counts 0 toward the total
     * and is flagged so it is not mistaken for worked hours.
     */
    public static function report(string $fromDate, string $toDate): array
    {
        $events = self::events($fromDate, $toDate);
        // Pair in chronological order.
        $events = array_reverse($events);
        $days = [];
        $open = []; // employee_id => ['at' => ..., 'date' => ...]
        foreach ($events as $ev) {
            $eid = (int)$ev['employee_id'];
            $date = substr($ev['event_at'], 0, 10);
            $key = $eid . '|' . $date;
            if (!isset($days[$key])) {
                $days[$key] = ['employee_id' => $eid, 'name' => $ev['name'], 'date' => $date,
                    'seconds' => 0, 'open' => false, 'events' => []];
            }
            $days[$key]['events'][] = $ev;
            if ($ev['action'] === 'in') {
                $open[$eid] = $ev['event_at'];
            } else {
                if (isset($open[$eid])) {
                    $in = new DateTime($open[$eid], new DateTimeZone(self::TZ));
                    $out = new DateTime($ev['event_at'], new DateTimeZone(self::TZ));
                    $days[$key]['seconds'] += max(0, $out->getTimestamp() - $in->getTimestamp());
                    unset($open[$eid]);
                }
                // An 'out' with no matching 'in' in range is ignored for
                // hours (its 'in' was before the range); it still lists.
            }
        }
        foreach ($open as $eid => $at) {
            $date = substr($at, 0, 10);
            $key = $eid . '|' . $date;
            if (isset($days[$key])) {
                $days[$key]['open'] = true;
            }
        }
        ksort($days);
        return array_values($days);
    }

    public static function fmtTime(string $datetime): string
    {
        $d = new DateTime($datetime, new DateTimeZone(self::TZ));
        return $d->format('g:i A');
    }

    public static function fmtHours(int $seconds): string
    {
        $h = floor($seconds / 3600);
        $m = (int)round(($seconds % 3600) / 60);
        if ($m === 60) {
            $h++;
            $m = 0;
        }
        return $h . ':' . str_pad((string)$m, 2, '0', STR_PAD_LEFT)
            . ' (' . number_format($seconds / 3600, 2) . ' hrs)';
    }
}
