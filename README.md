# zenX Time Clock

Employee time clock for a shared register terminal (POS optional).
Employees tap their own name, enter their own PIN (created on their
first punch), and tap one big Clock In / Clock Out button.

- Clock screen: `index.php?main_page=time_clock`. Shows who is
  currently clocked in and since when. No customer login required —
  it is a shared terminal; each punch records who/what recorded it.
- Admin: Tools > zenX Time Clock (tabs: Clock In / Out, Hours Report, Employees, Edit Protection, Audit Log) — hours report by day/week
  (default: current week, Monday–Sunday), totals per employee,
  open shifts flagged, CSV export, employee list
  (add / rename / activate / deactivate), employee-PIN reset.
- Edit protection: correcting/deleting punches and employee changes
  are Superuser-only and require the master PIN (hashed, 15-minute
  unlock); every edit is written to an append-only audit log.
- Timezone: stored in the settings table, seeded from the server
  timezone on fresh installs. Check it in Tools > zenX Time Clock
  and change it (master-PIN unlock) **before the first punch** if
  the server timezone is not the store's. Changing it later does
  not move stored punches.
- Hours only. No pay rates, no payroll math, no emails.
- Tables: `zenx_time_clock_employees`, `zenx_time_clock_events`,
  `zenx_time_clock_audit`, `zenx_time_clock_settings`
  (all kept on uninstall). Add employees in admin; none are seeded.
- Zen Cart 2.2.0–2.2.2. Install via Tools > Plugin Manager.
  ZX POS is optional — the clock page works standalone.

See INSTRUCTIONS.md for the full walkthrough.

## License

GNU General Public License v2.0. See LICENSE.

## v1.0.5 (2026-12-21)

admin layout cleanup — unsaved-changes warning on employee and edit-protection forms. Layout only — no settings, data or behavior changes.
