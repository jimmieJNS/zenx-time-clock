<?php
/** zenX Time Clock: filenames + tables (admin). */
if (!defined('FILENAME_JNS_TIME_CLOCK')) {
    define('FILENAME_JNS_TIME_CLOCK', 'jns_time_clock');
}
if (!defined('FILENAME_TIME_CLOCK')) {
    define('FILENAME_TIME_CLOCK', 'time_clock');
}
if (!defined('TABLE_JNS_TIME_CLOCK_EMPLOYEES')) {
    define('TABLE_JNS_TIME_CLOCK_EMPLOYEES', DB_PREFIX . 'jns_time_clock_employees');
}
if (!defined('TABLE_JNS_TIME_CLOCK_EVENTS')) {
    define('TABLE_JNS_TIME_CLOCK_EVENTS', DB_PREFIX . 'jns_time_clock_events');
}
