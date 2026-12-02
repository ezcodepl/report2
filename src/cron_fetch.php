<?php

declare(strict_types=1);

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/db/importer.php';
require_once __DIR__ . '/mail/TotpService.php';
require_once __DIR__ . '/mail/ZipReportProcessor.php';
require_once __DIR__ . '/mail/ImapFetcherService.php';

use Raporty2\Mail\ImapFetcherService;

try {
    raport2_bootstrap_schema();
    $pdo = raport2_db();
    $imap = new ImapFetcherService($pdo);

    $intervalMinutes = (int) $imap->getSetting('sync_interval_minutes', '10');
    if ($intervalMinutes <= 0) {
        exit(0);
    }
    if ($intervalMinutes < 5) {
        $intervalMinutes = 5;
    }

    $lastSyncTs = (int) $imap->getSetting('last_auto_sync_ts', '0');
    $now = time();

    if (($now - $lastSyncTs) < ($intervalMinutes * 60)) {
        exit(0);
    }

    $res = $imap->syncAllActiveAccounts();
    $errInfo = $res['errors'] !== [] ? ' | Bledy: ' . implode('; ', $res['errors']) : '';
    echo '[' . gmdate('Y-m-d H:i:s') . " UTC] Auto-sync (co {$intervalMinutes} min). Kont: {$res['accounts']}, Przeskanowano: {$res['messages_scanned']}, Nowe: {$res['imported']}, Duplikaty: {$res['duplicates']}{$errInfo}" . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'CRON Error: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
