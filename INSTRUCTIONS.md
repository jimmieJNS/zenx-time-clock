# zenX Time Clock — Instructions

## What it does
An employee time clock on the POS register. Employees clock in and out by
tapping their name, entering their own PIN, and one big button. Admin gets an hours report with CSV
export. Hours only — no pay rates, no payroll math.

## Requirements
Zen Cart 2.2.0, 2.2.1 or 2.2.2. ZX POS is recommended (the clock screen is
linked from the POS home screen) but not required — the clock page works
standalone at `index.php?main_page=time_clock`.

## Install
1. Tools > Plugin Manager, find "zenX Time Clock", click Install.
2. The installer creates two tables (`zenx_time_clock_employees`,
   `zenx_time_clock_events`), adds
   Tools > zenX Time Clock to the admin menu.
3. Open the clock screen from the POS home screen (Time Clock button) or
   directly at `index.php?main_page=time_clock`.

## Using it (employees)
- Tap your name, enter your PIN, then the big green **Clock In** button
  when you start, and the big red **Clock Out** button when you finish.
- **First punch ever:** you create your own PIN (4–6 digits) and confirm
  it on your card, then tap the button. After that, every punch asks for
  that PIN. Nobody else's PIN clocks you in or out.
- Wrong PINs are logged. **5 wrong tries locks your PIN for 15 minutes**
  (the screen says until when). A master-PIN reset in admin clears it
  sooner — you then create a new PIN on your next punch.
- The screen shows who is currently clocked in and since when.
- If you tap Clock In while already clocked in (or Clock Out while out),
  it tells you and records nothing.

## Admin (Tools > zenX Time Clock)
The admin page has tabs across the top — **Clock In / Out**, **Hours Report**, **Employees**, **Edit Protection** and **Audit Log** — each its own page, so there is no long scroll. Saves return to the tab they came from.
- **Hours report:** pick a From/To date range (default: current week,
  Monday–Sunday) and optionally one employee. Each row is one employee,
  one day, with total hours (H:MM and decimal) and the in/out times.
  An open shift (clocked in, not yet out) is flagged and counts as 0
  hours until the employee clocks out.
- **Download CSV:** same report as a spreadsheet, with per-employee totals.
- **Employees:** add a new employee by name, or activate/deactivate
  existing ones. Deactivated employees cannot clock in and do not show
  on the clock screen (their past hours stay in the report).

## Edit protection (master PIN)
- Employees can only clock in/out, with their own PIN. Punch time is
  always the server
  clock — nobody can type in or backdate a time on the clock screen.
- Correcting/deleting a punch, and adding/renaming/deactivating an
  employee, is **Superuser-admin only** and requires the **master PIN**:
  Tools > zenX Time Clock > Edit protection. Set the PIN there (stored
  hashed, never in plain text), enter it to unlock editing for
  15 minutes, then use "Edit punch" on any punch in the report.
  A reason is required for every correction/deletion.
- Every edit, deletion, employee change, PIN unlock and failed PIN
  attempt is written to the **Edit audit log** on the same page with
  who, when, before → after, and the reason. The log cannot be edited
  or deleted from the admin.
- Until a master PIN is set, all editing stays locked.

## Employee PINs
- Each employee's PIN is stored only as a hash, never in plain text.
- Tools > zenX Time Clock > Employees shows PIN status (set / not set /
  locked). **Reset PIN** there requires Superuser + master-PIN unlock
  and is audit-logged; the employee creates a new PIN next punch.
- Employee-PIN set/reset, every wrong try, and every lockout attempt
  are written to the audit log.

## Notes / limits (v1)
- The clock screen is a shared register terminal: tap your name and
  enter your PIN. Each punch records the POS staff member / IP (or the
  admin name, from the admin cards) it came from. The master PIN
  protects edits and PIN resets; employee PINs protect punching.
- Times are stored in the configured Time Clock timezone (shown at
  the top of Tools > zenX Time Clock; seeded from the server
  timezone on fresh installs). If that is not the store's timezone,
  set the master PIN, unlock editing, and change the timezone
  **before the first punch**. Changing it later does not move
  stored punches.
- Uninstalling the plugin keeps the clock tables and all history.

## License

GNU General Public License v2.0. See LICENSE.

## v1.0.5 (2026-12-21)

admin layout cleanup — unsaved-changes warning on employee and edit-protection forms. Layout only — no settings, data or behavior changes.
