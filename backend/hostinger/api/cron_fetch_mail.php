<?php
// Server cron (Hostinger → Cron jobs, every 10 minutes):  php /home/<user>/domains/quadrotechs.com/public_html/erpsaudi/api/cron_fetch_mail.php
// Reads the orders mailbox of every company that has one set up. Command line only.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require getenv('ALANAD_CONFIG') ?: __DIR__ . '/config.php';
require __DIR__ . '/helpers.php';
require __DIR__ . '/core/mailbox.php';
foreach (db()->query("SELECT DISTINCT company_id FROM settings WHERE setting_key = 'intake.mail_host' AND setting_value <> ''")->fetchAll(PDO::FETCH_COLUMN) as $cid) {
    try { $r = mb_fetch((int)$cid); echo date('c') . " company $cid: " . json_encode($r) . "\n"; }
    catch (Throwable $e) { echo date('c') . " company $cid: " . $e->getMessage() . "\n"; }
}
