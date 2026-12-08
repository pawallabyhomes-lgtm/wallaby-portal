<?php
// ct1_run.php - CT1 (3 Dec 2026): the 5-minute run of the client text alerts (looks for new photos, files and schedule
// dates on the jobs that text their clients, then sends whatever is due). Run by wallaby-portal-ct1.timer as the
// portal's own user:   php /var/www/portal/ct1_run.php
// Command line only: a browser gets "Not found." Prints a line only when it sent something (the timer's log stays short).
if (PHP_SAPI !== 'cli'){ http_response_code(404); exit('Not found.'); }
chdir(__DIR__);
$_SERVER['REQUEST_METHOD'] = 'CLI'; $_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['SCRIPT_NAME'] = 'ct1_run.php';
ob_start(); require __DIR__ . '/lib.php'; ob_end_clean();
if (!function_exists('ct1_on') || !ct1_on()) exit(0);
$n = ct1_run();
if ($n > 0 || in_array('-v', $argv, true)) echo date('Y-m-d H:i:s') . " CT1: $n text" . ($n === 1 ? '' : 's') . " sent\n";
exit(0);
