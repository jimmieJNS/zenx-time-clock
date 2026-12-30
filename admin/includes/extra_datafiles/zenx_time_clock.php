<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/** zenX Time Clock: filenames + tables (admin). */
if (!defined('FILENAME_ZENX_TIME_CLOCK')) {
    define('FILENAME_ZENX_TIME_CLOCK', 'zenx_time_clock');
}
if (!defined('FILENAME_TIME_CLOCK')) {
    define('FILENAME_TIME_CLOCK', 'time_clock');
}
if (!defined('TABLE_ZENX_TIME_CLOCK_EMPLOYEES')) {
    define('TABLE_ZENX_TIME_CLOCK_EMPLOYEES', DB_PREFIX . 'zenx_time_clock_employees');
}
if (!defined('TABLE_ZENX_TIME_CLOCK_EVENTS')) {
    define('TABLE_ZENX_TIME_CLOCK_EVENTS', DB_PREFIX . 'zenx_time_clock_events');
}
