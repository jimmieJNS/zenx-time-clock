<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
$define = [
    'BOX_HEADING_TIME_CLOCK' => 'Time Clock',
];
return $define;
