# zenX Time Clock — Instructions

## What it does
An employee time clock on the POS register. Employees clock in and out by
tapping their name and one big button. Admin gets an hours report with CSV
export. Hours only — no pay rates, no payroll math.

## Requirements
Zen Cart 2.2.0, 2.2.1 or 2.2.2. ZX POS is recommended (the clock screen is
linked from the POS home screen) but not required — the clock page works
standalone at `index.php?main_page=time_clock`.

## Install
1. Tools > Plugin Manager, find "zenX Time Clock", click Install.
2. The installer creates two tables (`jns_time_clock_employees`,
   `jns_time_clock_events`), and adds Tools > Time Clock to the admin
   menu. It starts with no employees — add them in Tools > Time Clock.
3. Open the clock screen from the POS home screen (Time Clock button) or
   directly at `index.php?main_page=time_clock`.

## Using it (employees)
- Tap your name, then the big green **Clock In** button when you start, and
  the big red **Clock Out** button when you finish.
- The screen shows who is currently clocked in and since when.
- If you tap Clock In while already clocked in (or Clock Out while out),
  it tells you and records nothing.

## Admin (Tools > Time Clock)
- **Hours report:** pick a From/To date range (default: current week,
  Monday–Sunday) and optionally one employee. Each row is one employee,
  one day, with total hours (H:MM and decimal) and the in/out times.
  An open shift (clocked in, not yet out) is flagged and counts as 0
  hours until the employee clocks out.
- **Download CSV:** same report as a spreadsheet, with per-employee totals.
- **Employees:** add a new employee by name, or activate/deactivate
  existing ones. Deactivated employees cannot clock in and do not show
  on the clock screen (their past hours stay in the report).

## Notes / limits (v1)
- No PIN or password on the clock screen — it is a shared register
  terminal, and employees tap their own name. If you need PINs, say so
  before relying on this for payroll.
- Times are stored in America/New_York local time.
- Uninstalling the plugin keeps the clock tables and all history.

## Version history

- v1.0.0 — initial release, December 11, 2026. Built and tested on the
  staging store (Zen Cart 2.2.2 / PHP 8.3) with the ZX POS register.
