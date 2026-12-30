<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/**
 * zenX Time Clock — employee clock in / clock out for the POS register.
 *
 * Data lives in two tables (created by ensureSchema(), also called on
 * every page load so a manual copy of the plugin still works):
 *   zenx_time_clock_employees (employee_id, name, active, sort_order, date_added)
 *   zenx_time_clock_events    (event_id, employee_id, action 'in'/'out',
 *                             event_at DATETIME in the configured
 *                             store timezone (see tzName()),
 *                             recorded_by, date_added)
 * No pay rates, no payroll math — hours only. Times are stored in
 * the configured store timezone (settings table, seeded from the
 * server timezone on fresh installs; change it in admin before
 * the first punch, never after punches exist).
 */
class ZenxTimeClockManager
{
    public const TABLE_EMPLOYEES = 'zenx_time_clock_employees';
    public const TABLE_EVENTS = 'zenx_time_clock_events';
    public const TABLE_AUDIT = 'zenx_time_clock_audit';
    public const TABLE_SETTINGS = 'zenx_time_clock_settings';
    // Per-employee clock PIN: 5 wrong tries locks that employee's PIN
    // for 15 minutes. The master PIN (admin) can reset it sooner.
    public const EMP_PIN_MAX_FAILS = 5;
    public const EMP_PIN_LOCK_MINUTES = 15;

    private static ?string $tzNameCache = null;

    /** Configured store timezone: settings-table value when valid,
     *  otherwise the server/PHP timezone. Never hard-coded. */
    public static function tzName(): string
    {
        if (self::$tzNameCache !== null) return self::$tzNameCache;
        $valid = timezone_identifiers_list();
        $name = '';
        try {
            global $db;
            if (isset($db) && is_object($db)) {
                $r = $db->Execute("SELECT setting_value FROM " . self::TABLE_SETTINGS
                    . " WHERE setting_key = 'timezone' LIMIT 1");
                if (!$r->EOF) $name = trim((string)$r->fields['setting_value']);
            }
        } catch (Throwable $e) {
            $name = '';
        }
        if (!in_array($name, $valid, true)) {
            $name = date_default_timezone_get();
        }
        if (!in_array($name, $valid, true)) $name = 'UTC';
        return self::$tzNameCache = $name;
    }

    public static function tz(): DateTimeZone
    {
        return new DateTimeZone(self::tzName());
    }

    public static function setTimezone(string $name): bool
    {
        if (!in_array($name, timezone_identifiers_list(), true)) return false;
        global $db;
        self::ensureSchema();
        $db->Execute("INSERT INTO " . self::TABLE_SETTINGS . " (setting_key, setting_value)"
            . " VALUES ('timezone', '" . zen_db_input($name) . "')"
            . " ON DUPLICATE KEY UPDATE setting_value = '" . zen_db_input($name) . "'");
        self::$tzNameCache = $name;
        return true;
    }

    public static function nowLocal(): DateTime
    {
        return new DateTime('now', self::tz());
    }

    /** Generic settings-table read/write (reminder config etc.). */
    public static function getSetting(string $key, string $default = ''): string
    {
        global $db;
        try {
            self::ensureSchema();
            $r = $db->Execute("SELECT setting_value FROM " . self::TABLE_SETTINGS
                . " WHERE setting_key = '" . zen_db_input($key) . "' LIMIT 1");
            return $r->EOF ? $default : (string)$r->fields['setting_value'];
        } catch (Throwable $e) {
            return $default;
        }
    }

    public static function setSetting(string $key, string $value): void
    {
        global $db;
        self::ensureSchema();
        $db->Execute("INSERT INTO " . self::TABLE_SETTINGS . " (setting_key, setting_value)"
            . " VALUES ('" . zen_db_input($key) . "', '" . zen_db_input($value) . "')"
            . " ON DUPLICATE KEY UPDATE setting_value = '" . zen_db_input($value) . "'");
    }

    /** Admin usernames (lowercase) who get the clock-in reminder popup
     *  and the earliest-clock-in block. Empty = feature off. The
     *  employee record is matched by name (admin 'gina' -> employee
     *  'Gina'). Configured in Tools > zenX Time Clock > Employees. */
    public static function reminderUsernames(): array
    {
        $raw = self::getSetting('admin_reminder_usernames', '');
        $out = [];
        foreach (explode(',', $raw) as $u) {
            $u = strtolower(trim($u));
            if ($u !== '') $out[] = $u;
        }
        return array_values(array_unique($out));
    }

    /** Earliest clock-in time (HH:MM, store timezone) for reminder
     *  employees. Default 08:00. */
    public static function earliestClockIn(): string
    {
        $v = trim(self::getSetting('admin_reminder_earliest', '08:00'));
        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v) ? $v : '08:00';
    }

    /** Minutes until earliest clock-in today, 0 when reached/passed. */
    public static function minutesUntilEarliest(): int
    {
        $now = self::nowLocal();
        [$h, $m] = array_map('intval', explode(':', self::earliestClockIn()));
        $start = (clone $now)->setTime($h, $m, 0);
        if ($now >= $start) return 0;
        return (int)ceil(($start->getTimestamp() - $now->getTimestamp()) / 60);
    }

    public static function employeeByName(string $name): ?array
    {
        global $db;
        self::ensureSchema();
        $r = $db->Execute("SELECT employee_id, name, active FROM " . self::TABLE_EMPLOYEES
            . " WHERE LOWER(name) = '" . zen_db_input(strtolower(trim($name))) . "'"
            . " AND active = 1 LIMIT 1");
        return $r->EOF ? null : $r->fields;
    }

    /** True when this employee already has a clock-in punch today
     *  (store timezone). */
    public static function hasClockInToday(int $employeeId): bool
    {
        global $db;
        $today = self::nowLocal()->format('Y-m-d');
        $r = $db->Execute("SELECT event_id FROM " . self::TABLE_EVENTS
            . " WHERE employee_id = " . $employeeId . " AND action = 'in'"
            . " AND DATE(event_at) = '" . $today . "' LIMIT 1");
        return !$r->EOF;
    }

    /** Block reason when a reminder employee tries to clock in before
     *  the earliest time, else null. */
    public static function earlyClockInBlock(string $employeeName): ?string
    {
        if (!in_array(strtolower(trim($employeeName)), self::reminderUsernames(), true)) {
            return null;
        }
        $wait = self::minutesUntilEarliest();
        if ($wait <= 0) return null;
        [$h, $m] = array_map('intval', explode(':', self::earliestClockIn()));
        $startLabel = (clone self::nowLocal())->setTime($h, $m, 0)->format('g:i A');
        return $employeeName . ', you start at ' . $startLabel
            . ' — you have ' . $wait . ' minute' . ($wait === 1 ? '' : 's') . ' to wait.';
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

        // Append-only audit trail: every admin edit/delete of a punch
        // (and employee add/rename/deactivate) is recorded with the
        // before and after values, who did it, and the reason given.
        // Employees never see this table; there is no delete for it.
        $db->Execute("CREATE TABLE IF NOT EXISTS " . self::TABLE_AUDIT . " (
            audit_id INT(11) NOT NULL AUTO_INCREMENT,
            admin_id INT(11) NOT NULL DEFAULT 0,
            admin_name VARCHAR(100) NOT NULL DEFAULT '',
            action VARCHAR(50) NOT NULL,
            employee_id INT(11) NOT NULL DEFAULT 0,
            event_id INT(11) NOT NULL DEFAULT 0,
            before_value TEXT,
            after_value TEXT,
            reason VARCHAR(255) NOT NULL DEFAULT '',
            date_added DATETIME NOT NULL,
            PRIMARY KEY (audit_id),
            KEY employee_id (employee_id),
            KEY date_added (date_added)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");

        $db->Execute("CREATE TABLE IF NOT EXISTS " . self::TABLE_SETTINGS . " (
            setting_key VARCHAR(100) NOT NULL,
            setting_value TEXT,
            PRIMARY KEY (setting_key)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        // Seed the timezone once (server timezone on fresh installs);
        // an existing value is never overwritten on upgrade.
        $seedTz = date_default_timezone_get();
        if (!in_array($seedTz, timezone_identifiers_list(), true)) $seedTz = 'UTC';
        $db->Execute("INSERT IGNORE INTO " . self::TABLE_SETTINGS
            . " (setting_key, setting_value) VALUES ('timezone', '"
            . zen_db_input($seedTz) . "')");

        // Per-employee clock PIN columns (added Dec 12, 2026). Only a
        // password_hash() of the PIN is stored, never the PIN itself.
        foreach ([
            'pin_hash' => "VARCHAR(255) DEFAULT NULL",
            'pin_set_at' => "DATETIME DEFAULT NULL",
            'pin_failed_attempts' => "INT(11) NOT NULL DEFAULT 0",
            'pin_locked_until' => "DATETIME DEFAULT NULL",
        ] as $col => $def) {
            $check = $db->Execute("SHOW COLUMNS FROM " . self::TABLE_EMPLOYEES
                . " LIKE '" . $col . "'");
            if ($check->EOF) {
                $db->Execute("ALTER TABLE " . self::TABLE_EMPLOYEES
                    . " ADD COLUMN " . $col . " " . $def);
            }
        }

        // No employees are seeded; add them from Tools > zenX Time
        // Clock in admin. Existing employee data is never altered.
    }

    public static function employees(bool $activeOnly = true): array
    {
        global $db;
        self::ensureSchema();
        $sql = "SELECT employee_id, name, active, sort_order,
            (pin_hash IS NOT NULL AND pin_hash <> '') AS has_pin,
            pin_set_at, pin_failed_attempts, pin_locked_until
            FROM " . self::TABLE_EMPLOYEES;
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

    public static function renameEmployee(int $employeeId, string $name): bool
    {
        global $db;
        $name = trim($name);
        if ($employeeId <= 0 || $name === '') return false;
        $db->Execute("UPDATE " . TABLE_ZENX_TIME_CLOCK_EMPLOYEES . " SET name = '" . zen_db_input($name) . "' WHERE employee_id = " . (int)$employeeId);
        return true;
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
        if ($action === 'in') {
            $early = self::earlyClockInBlock((string)$name);
            if ($early !== null) {
                return [false, $early];
            }
        }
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

    // ---- Per-employee clock PIN ----
    // Tap name -> enter PIN -> punch. First time (no PIN set yet) the
    // employee creates their own PIN and confirms it, then the punch
    // goes through. Wrong PINs are audit-logged; 5 wrong tries locks
    // that employee's PIN for 15 minutes. The master PIN (admin,
    // PIN-unlocked) can reset an employee PIN, clearing the lock —
    // the employee then creates a new PIN on their next punch.

    private static function employeePinRow(int $employeeId): ?array
    {
        global $db;
        self::ensureSchema();
        $r = $db->Execute("SELECT employee_id, name, active, pin_hash,
            pin_failed_attempts, pin_locked_until FROM " . self::TABLE_EMPLOYEES
            . " WHERE employee_id = " . $employeeId . " LIMIT 1");
        return $r->EOF ? null : $r->fields;
    }

    /** Clock in/out gated by the employee's own PIN. Returns [ok, message]. */
    public static function clockWithPin(int $employeeId, string $action, string $recordedBy,
        string $pin, string $confirmPin = '', string $actorLabel = ''): array
    {
        global $db;
        $actor = $actorLabel !== '' ? $actorLabel : $recordedBy;
        $emp = self::employeePinRow($employeeId);
        if ($emp === null) {
            return [false, 'Unknown employee.'];
        }
        $name = (string)$emp['name'];
        if ((int)$emp['active'] !== 1) {
            return [false, $name . ' is not active.'];
        }
        $pin = trim($pin);

        if (empty($emp['pin_hash'])) {
            // First punch ever: employee creates their PIN.
            if (!preg_match('/^\d{4,6}$/', $pin)) {
                return [false, 'First time, ' . $name . ': create a PIN of 4 to 6 digits, confirm it, then tap again.'];
            }
            if ($pin !== trim($confirmPin)) {
                self::audit(0, $actor, 'employee_pin_setup_failed', $employeeId, 0,
                    null, ['name' => $name], 'PIN confirmation did not match');
                return [false, 'PINs do not match — create your PIN again, same number twice.'];
            }
            $hash = password_hash($pin, PASSWORD_DEFAULT);
            $db->Execute("UPDATE " . self::TABLE_EMPLOYEES . " SET pin_hash = '"
                . zen_db_input($hash) . "', pin_set_at = NOW(), pin_failed_attempts = 0,
                pin_locked_until = NULL WHERE employee_id = " . $employeeId);
            self::audit(0, $actor, 'employee_pin_set', $employeeId, 0,
                null, ['name' => $name], 'Employee created their clock PIN');
            [$ok, $msg] = self::clock($employeeId, $action, $recordedBy);
            return [$ok, 'PIN saved for ' . $name . '. ' . $msg];
        }

        $now = self::nowLocal();
        if (!empty($emp['pin_locked_until'])) {
            $until = new DateTime((string)$emp['pin_locked_until'], self::tz());
            if ($until > $now) {
                self::audit(0, $actor, 'employee_pin_locked_attempt', $employeeId, 0,
                    null, ['name' => $name, 'locked_until' => (string)$emp['pin_locked_until']],
                    'Punch attempted while PIN locked');
                return [false, $name . "'s PIN is locked until " . $until->format('g:i A')
                    . ' after too many wrong tries. Wait, or ask for a master-PIN reset.'];
            }
        }

        if ($pin === '') {
            return [false, $name . ', enter your PIN to clock ' . ($action === 'out' ? 'out' : 'in') . '.'];
        }

        if (!password_verify($pin, (string)$emp['pin_hash'])) {
            $fails = (int)$emp['pin_failed_attempts'] + 1;
            $lockedUntil = null;
            if ($fails >= self::EMP_PIN_MAX_FAILS) {
                $lockedUntil = (clone $now)->modify('+' . self::EMP_PIN_LOCK_MINUTES . ' minutes')
                    ->format('Y-m-d H:i:s');
            }
            $db->Execute("UPDATE " . self::TABLE_EMPLOYEES . " SET pin_failed_attempts = " . $fails
                . ", pin_locked_until = " . ($lockedUntil === null ? 'NULL' : "'" . $lockedUntil . "'")
                . " WHERE employee_id = " . $employeeId);
            self::audit(0, $actor, 'employee_pin_failed', $employeeId, 0,
                null, ['name' => $name, 'failed_attempts' => $fails,
                    'locked_until' => $lockedUntil], 'Wrong employee PIN');
            if ($lockedUntil !== null) {
                return [false, 'Wrong PIN. ' . $name . "'s PIN is now locked for "
                    . self::EMP_PIN_LOCK_MINUTES . ' minutes after ' . $fails
                    . ' wrong tries. Ask for a master-PIN reset if it cannot wait.'];
            }
            $left = self::EMP_PIN_MAX_FAILS - $fails;
            return [false, 'Wrong PIN for ' . $name . '. ' . $left
                . ($left === 1 ? ' try' : ' tries') . ' left before it locks.'];
        }

        // Correct PIN: clear the failure count, then punch.
        if ((int)$emp['pin_failed_attempts'] > 0 || !empty($emp['pin_locked_until'])) {
            $db->Execute("UPDATE " . self::TABLE_EMPLOYEES
                . " SET pin_failed_attempts = 0, pin_locked_until = NULL
                WHERE employee_id = " . $employeeId);
        }
        return self::clock($employeeId, $action, $recordedBy);
    }

    /**
     * Master-PIN reset: clear an employee's PIN (and any lock) so they
     * create a new one on their next punch. Caller must already have
     * verified Superuser + master-PIN unlock. Audit-logged.
     */
    public static function resetEmployeePin(int $employeeId, int $adminId, string $adminName): array
    {
        global $db;
        $emp = self::employeePinRow($employeeId);
        if ($emp === null) {
            return [false, 'Unknown employee.'];
        }
        $db->Execute("UPDATE " . self::TABLE_EMPLOYEES . " SET pin_hash = NULL,
            pin_set_at = NULL, pin_failed_attempts = 0, pin_locked_until = NULL
            WHERE employee_id = " . $employeeId);
        self::audit($adminId, $adminName, 'employee_pin_reset', $employeeId, 0,
            ['name' => (string)$emp['name'], 'had_pin' => !empty($emp['pin_hash']) ? 1 : 0],
            ['name' => (string)$emp['name'], 'had_pin' => 0],
            'Master-PIN reset — employee creates a new PIN on next punch');
        return [true, 'PIN reset for ' . $emp['name']
            . ' — they create a new PIN on their next punch.'];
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
                    $in = new DateTime($open[$eid], self::tz());
                    $out = new DateTime($ev['event_at'], self::tz());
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

    /** Write one append-only audit row. */
    public static function audit(int $adminId, string $adminName, string $action,
        int $employeeId, int $eventId, ?array $before, ?array $after, string $reason = ''): void
    {
        global $db;
        self::ensureSchema();
        $db->Execute("INSERT INTO " . self::TABLE_AUDIT . "
            (admin_id, admin_name, action, employee_id, event_id, before_value, after_value, reason, date_added)
            VALUES (" . $adminId . ", '" . zen_db_input($adminName) . "', '" . zen_db_input($action) . "', "
            . $employeeId . ", " . $eventId . ", "
            . ($before === null ? 'NULL' : "'" . zen_db_input(json_encode($before)) . "'") . ", "
            . ($after === null ? 'NULL' : "'" . zen_db_input(json_encode($after)) . "'") . ", '"
            . zen_db_input($reason) . "', NOW())");
    }

    public static function getEvent(int $eventId): ?array
    {
        global $db;
        $r = $db->Execute("SELECT e.event_id, e.employee_id, e.action, e.event_at, e.recorded_by, emp.name
            FROM " . self::TABLE_EVENTS . " e
            JOIN " . self::TABLE_EMPLOYEES . " emp ON emp.employee_id = e.employee_id
            WHERE e.event_id = " . $eventId . " LIMIT 1");
        return $r->EOF ? null : $r->fields;
    }

    /**
     * Correct a punch. Admin/Superuser path only — the caller must have
     * verified the admin profile. Reason is required; before/after are
     * audit-logged. Returns [ok, message].
     */
    public static function editEvent(int $eventId, string $action, string $eventAt,
        string $reason, int $adminId, string $adminName): array
    {
        global $db;
        $reason = trim($reason);
        if ($reason === '') return [false, 'A reason is required to edit a punch.'];
        $action = ($action === 'out') ? 'out' : 'in';
        $dt = DateTime::createFromFormat('Y-m-d H:i:s', $eventAt, self::tz())
            ?: DateTime::createFromFormat('Y-m-d\TH:i', $eventAt, self::tz())
            ?: DateTime::createFromFormat('Y-m-d\TH:i:s', $eventAt, self::tz());
        if ($dt === false) return [false, 'Enter a valid date and time.'];
        $before = self::getEvent($eventId);
        if ($before === null) return [false, 'Punch not found.'];
        $newAt = $dt->format('Y-m-d H:i:s');
        $db->Execute("UPDATE " . self::TABLE_EVENTS . " SET action = '" . $action
            . "', event_at = '" . $newAt . "' WHERE event_id = " . $eventId);
        $after = self::getEvent($eventId);
        self::audit($adminId, $adminName, 'edit_punch', (int)$before['employee_id'], $eventId,
            ['name' => $before['name'], 'action' => $before['action'], 'event_at' => $before['event_at'], 'recorded_by' => $before['recorded_by']],
            ['name' => $after['name'], 'action' => $after['action'], 'event_at' => $after['event_at'], 'recorded_by' => $after['recorded_by']],
            $reason);
        return [true, 'Punch corrected for ' . $before['name'] . ' (audit-logged).'];
    }

    /** Delete a punch. Superuser path only; reason required; audit-logged. */
    public static function deleteEvent(int $eventId, string $reason, int $adminId, string $adminName): array
    {
        global $db;
        $reason = trim($reason);
        if ($reason === '') return [false, 'A reason is required to delete a punch.'];
        $before = self::getEvent($eventId);
        if ($before === null) return [false, 'Punch not found.'];
        $db->Execute("DELETE FROM " . self::TABLE_EVENTS . " WHERE event_id = " . $eventId);
        self::audit($adminId, $adminName, 'delete_punch', (int)$before['employee_id'], $eventId,
            ['name' => $before['name'], 'action' => $before['action'], 'event_at' => $before['event_at'], 'recorded_by' => $before['recorded_by']],
            null, $reason);
        return [true, 'Punch deleted for ' . $before['name'] . ' (audit-logged).'];
    }

    /** Most recent audit rows, newest first. */
    public static function auditLog(int $limit = 50): array
    {
        global $db;
        self::ensureSchema();
        $r = $db->Execute("SELECT * FROM " . self::TABLE_AUDIT
            . " ORDER BY audit_id DESC LIMIT " . max(1, $limit));
        $out = [];
        while (!$r->EOF) {
            $out[] = $r->fields;
            $r->MoveNext();
        }
        return $out;
    }

    // ---- Master PIN (edit gate) ----
    // The PIN itself is never stored — only a password_hash() of it.
    // Clock in/out never needs the PIN; editing does.
    public static function pinIsSet(): bool
    {
        global $db;
        self::ensureSchema();
        $r = $db->Execute("SELECT setting_value FROM " . self::TABLE_SETTINGS
            . " WHERE setting_key = 'edit_pin_hash' LIMIT 1");
        return !$r->EOF && trim((string)$r->fields['setting_value']) !== '';
    }

    public static function setPin(string $pin): bool
    {
        global $db;
        self::ensureSchema();
        if (strlen($pin) < 4 || strlen($pin) > 64) return false;
        $hash = password_hash($pin, PASSWORD_DEFAULT);
        $db->Execute("INSERT INTO " . self::TABLE_SETTINGS . " (setting_key, setting_value)
            VALUES ('edit_pin_hash', '" . zen_db_input($hash) . "')
            ON DUPLICATE KEY UPDATE setting_value = '" . zen_db_input($hash) . "'");
        return true;
    }

    public static function verifyPin(string $pin): bool
    {
        global $db;
        self::ensureSchema();
        if ($pin === '') return false;
        $r = $db->Execute("SELECT setting_value FROM " . self::TABLE_SETTINGS
            . " WHERE setting_key = 'edit_pin_hash' LIMIT 1");
        if ($r->EOF) return false;
        return password_verify($pin, (string)$r->fields['setting_value']);
    }

    public static function fmtTime(string $datetime): string
    {
        $d = new DateTime($datetime, self::tz());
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
