# zenX Time Clock

Employee time clock for the POS register. Employees tap their own name and
one big button to clock in or out. All times are America/New_York.

- **Version:** v1.0.0
- **Requires:** Zen Cart 2.2.0–2.2.2
- **Author:** zenX
- **Repository:** `jimmieJNS/zenx-time-clock`

## Install

1. Download the latest release zip from this repo's [Releases](../../releases) page.
2. In Zen Cart admin go to **Tools > Plugin Manager**, click **Upload**, and upload the zip.
3. Find the plugin in the list and click **Install**, then **Enable** it.
4. Configure it as described in [INSTRUCTIONS.md](INSTRUCTIONS.md).

## What it does

- **Clock screen:** `index.php?main_page=time_clock`, linked from the POS
  home screen ("Time Clock" button) when ZX POS is installed. Shows who is
  currently clocked in and since when. Each employee punches with their
  own PIN (self-set on first punch, hashed, 5 wrong tries locks it for
  15 minutes); the POS staff member / IP is recorded with each punch.
- **Admin:** Tools > Time Clock (Superuser only) — Clock In/Out cards,
  hours report by day/week (default: current week, Monday–Sunday),
  totals per employee, open shifts flagged, CSV export, employee list
  (add / rename / activate / deactivate).
- **Edit protection:** correcting/deleting a punch or changing employees
  requires a master PIN, a reason, and is written to an audit log that
  cannot be edited from admin. Punch times always come from the server
  clock — nobody can backdate.
- **Hours only.** No pay rates, no payroll math, no emails.
- **Tables:** `jns_time_clock_employees`, `jns_time_clock_events`,
  `jns_time_clock_audit`, `jns_time_clock_settings` (kept on uninstall).
  Starts with no employees — add them in Tools > Time Clock.

ZX POS is recommended (the clock screen is linked from the POS home screen)
but not required — the clock page works standalone at
`index.php?main_page=time_clock`.

Full step-by-step instructions — every setting, where it lives, and day-to-day use — are in **[INSTRUCTIONS.md](INSTRUCTIONS.md)**.

## Support

Please report problems by opening an **Issue** on this repo (once it is published). Include your Zen Cart version, the plugin version, and the steps to reproduce the problem.

## Contributing

Pull requests are welcome. Please keep changes focused, test them on a clean Zen Cart install, and update INSTRUCTIONS.md if a setting changes.

## License

Licensed under the **GNU General Public License v2.0** (the same licence Zen Cart itself uses) — see [LICENSE](LICENSE).
