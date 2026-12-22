<?php
return [
    'pluginVersion' => 'v1.0.5',
    'pluginName' => 'zenX Time Clock',
    'pluginDescription' => 'Employee time clock for the POS register (main_page=time_clock, linked from the POS home screen): big Clock In / Clock Out buttons per employee, who is currently clocked in and since when, all times in the configured store timezone (seeded from the server timezone; changeable in admin). Tools > Time Clock admin: hours report by day/week with CSV export, employee list management. Hours only — no pay rates, no payroll math, no emails.',
    'pluginAuthor' => 'zenX',
    'pluginId' => '0',
    'zcVersions' => ['v2.2.0', 'v2.2.1', 'v2.2.2'],
    'changelog' => 'v1.0.5 2026-12-21: admin layout cleanup — unsaved-changes warning on employee and edit-protection forms; v1.0.4 2026-12-21: admin page restyled in the zenX Quote layout — sticky tabs (Clock In / Out, Hours Report, Employees, Edit Protection, Audit Log), each section its own page, count chips, sticky filter/search toolbars, status badges, dark/light readable; layout only, handlers/field names/data unchanged, saves return to their own tab. v1.0.3 2026-12-20: generic timezone (settings-table timezone seeded from the server timezone on fresh installs, changeable in Tools > zenX Time Clock after master-PIN unlock, audit-logged; existing punches keep stored local times), GPL LICENSE added, README/INSTRUCTIONS synced (employee PINs, audit/settings tables). v1.0.2 2026-12-17: renamed to zenX (ZenxTimeClock folder, zenx_time_clock admin page/functions, zenx_tc_* session keys; main_page=time_clock unchanged, no employees seeded on fresh installs), with installer migration from the pre-rename registration, admin page and stored setting helpers - settings, tables and data preserved, delete the old plugin folder after installing; v1.0.1 2026-12-17: database tables renamed to zenx_ prefix (installer migrates legacy table names preserving data; uninstall/purge lists zenx_ tables only). v1.0.0 initial release 2026-12-11 (staging)',
    'github_repo' => '',
    'pluginGroups' => [],
];
