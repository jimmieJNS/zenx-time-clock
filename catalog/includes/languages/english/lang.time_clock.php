<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
$define = [
    'NAVBAR_TITLE' => 'Time Clock',
    'HEADING_TITLE' => 'Time Clock',
    'TEXT_CLOCK_IN' => 'Clock In',
    'TEXT_CLOCK_OUT' => 'Clock Out',
    'TEXT_CLOCKED_IN_SINCE' => 'Clocked in since',
    'TEXT_CLOCKED_OUT' => 'Clocked out',
    'TEXT_CURRENTLY_IN' => 'Currently clocked in',
    'TEXT_NOBODY_IN' => 'Nobody is clocked in right now.',
    'TEXT_BACK_TO_POS' => 'Back to POS',
];
return $define;
