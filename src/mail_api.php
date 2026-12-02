<?php

declare(strict_types=1);

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/db/importer.php';
require_once __DIR__ . '/mail/TotpService.php';
require_once __DIR__ . '/mail/WebmailAuthService.php';
require_once __DIR__ . '/mail/ZipReportProcessor.php';
require_once __DIR__ . '/mail/ImapFetcherService.php';

use Raporty2\Mail\ImapFetcherService;
use Raporty2\Mail\TotpService;
use Raporty2\Mail\WebmailAuthService;

try {
    raport2_bootstrap_schema();
    $pdo = raport2_db();
    $imapService = new ImapFetcherService($pdo);
    $webmailAuth = new WebmailAuthService();
} catch (Throwable $e) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['status' => 'error', 'ok' => false, 'message' => 'Blad polaczenia z baza danych MySQL: ' . $e->getMessage()], JSON_UNESCAPED_UNICODE);
    exit;
}

// =====================================================================
// ENDPOINT STREAMINGU POSTEPU POBIERANIA WIADOMOSCI IMAP (NDJSON / AJAX)
// =====================================================================
if (isset($_GET['ajax_sync'])) {
    @set_time_limit(300);
    @ini_set('zlib.output_compression', '0');
    @ini_set('implicit_flush', '1');
    while (ob_get_level() > 0) {
        @ob_end_flush();
    }

    header('Content-Type: application/x-ndjson; charset=utf-8');
    header('Cache-Control: no-cache, no-store, must-revalidate');
    header('X-Accel-Buffering: no');

    $emitProgress = static function (array $payload): void {
        echo json_encode($payload, JSON_UNESCAPED_UNICODE) . "\n";
        if (ob_get_level() > 0) {
            @ob_flush();
        }
        @flush();
    };

    $mode = (string) ($_GET['ajax_sync'] ?? 'all');
    $accountId = isset($_GET['account_id']) ? (int) $_GET['account_id'] : 0;

    try {
        if ($mode === 'single' && $accountId > 0) {
            $res = $imapService->syncSingleAccount($accountId, true, static function (array $ev) use ($emitProgress): void {
                $emitProgress([
                    'type' => 'progress',
                    'stage' => $ev['stage'] ?? 'fetching',
                    'message' => $ev['message'] ?? 'Pobieranie...',
                    'account_index' => 1,
                    'account_total' => 1,
                    'account_name' => $ev['account_name'] ?? '',
                    'current' => (int) ($ev['current'] ?? 0),
                    'total' => (int) ($ev['total'] ?? 0),
                    'imported' => (int) ($ev['imported'] ?? 0),
                    'duplicates' => (int) ($ev['duplicates'] ?? 0),
                ]);
            });

            if ($res['error'] !== null) {
                $emitProgress([
                    'type' => 'done',
                    'ok' => false,
                    'message' => 'Blad pobierania poczty: ' . $res['error'],
                    'messages_scanned' => $res['messages_scanned'],
                    'imported' => $res['imported'],
                    'duplicates' => $res['duplicates'],
                    'errors' => [$res['error']],
                ]);
            } else {
                $emitProgress([
                    'type' => 'done',
                    'ok' => true,
                    'message' => "Synchronizacja zakonczona: przeskanowano {$res['messages_scanned']} wiadomosci, dodano nowych raportow: {$res['imported']}, duplikatow: {$res['duplicates']}.",
                    'messages_scanned' => $res['messages_scanned'],
                    'imported' => $res['imported'],
                    'duplicates' => $res['duplicates'],
                    'errors' => [],
                ]);
            }
        } else {
            $res = $imapService->syncAllActiveAccounts(static function (array $ev) use ($emitProgress): void {
                $emitProgress([
                    'type' => 'progress',
                    'stage' => $ev['stage'] ?? 'fetching',
                    'message' => $ev['message'] ?? 'Pobieranie...',
                    'account_index' => (int) ($ev['account_index'] ?? 1),
                    'account_total' => (int) ($ev['account_total'] ?? 1),
                    'account_name' => $ev['account_name'] ?? '',
                    'current' => (int) ($ev['current'] ?? 0),
                    'total' => (int) ($ev['total'] ?? 0),
                    'imported' => (int) ($ev['total_imported'] ?? $ev['imported'] ?? 0),
                    'duplicates' => (int) ($ev['total_duplicates'] ?? $ev['duplicates'] ?? 0),
                ]);
            });

            $emitProgress([
                'type' => 'done',
                'ok' => $res['errors'] === [],
                'message' => "Zsynchronizowano kont: {$res['accounts']} • Przeskanowano maili: {$res['messages_scanned']} • Nowe raporty: {$res['imported']} • Duplikaty: {$res['duplicates']}",
                'messages_scanned' => $res['messages_scanned'],
                'imported' => $res['imported'],
                'duplicates' => $res['duplicates'],
                'errors' => $res['errors'],
            ]);
        }
    } catch (Throwable $e) {
        $emitProgress([
            'type' => 'done',
            'ok' => false,
            'message' => 'Blad krytyczny synchronizacji: ' . $e->getMessage(),
            'messages_scanned' => 0,
            'imported' => 0,
            'duplicates' => 0,
            'errors' => [$e->getMessage()],
        ]);
    }
    exit;
}

// =====================================================================
// ENDPOINT AUTORYZACJI WEBMAILA (ROUNDCUBE + 2FA -> ODBLOKOWANIE IP NA 24H)
// =====================================================================
if (isset($_GET['ajax_webmail_auth'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-cache, no-store, must-revalidate');

    $rawInput = file_get_contents('php://input');
    $jsonBody = is_string($rawInput) && $rawInput !== '' ? json_decode($rawInput, true) : null;
    $input = is_array($jsonBody) ? $jsonBody : $_POST;

    $step = (string) $_GET['ajax_webmail_auth'];
    $accountId = (int) ($input['account_id'] ?? 0);
    $acc = $accountId > 0 ? $imapService->getAccountById($accountId) : null;

    if ($acc === null) {
        echo json_encode(['status' => 'error', 'message' => 'Nie znaleziono wybranego konta IMAP. Dodaj skrzynke w module Ustawienia.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($step === 'step1') {
        $webmailUrl = trim((string) ($input['webmail_url'] ?? ''));
        if ($webmailUrl === '') {
            $webmailUrl = trim((string) ($acc['webmail_url'] ?? ''));
        }
        $username = trim((string) ($input['username'] ?? (string) $acc['username']));
        $password = (string) ($input['password'] ?? '');
        if ($password === '') {
            $password = (string) ($acc['password'] ?? '');
        }
        $totpSecret = (string) ($acc['totp_secret'] ?? '');

        if ($webmailUrl !== '' && $webmailUrl !== trim((string) ($acc['webmail_url'] ?? ''))) {
            $updUrlStmt = $pdo->prepare('UPDATE mail_accounts SET webmail_url = :wm WHERE id = :id');
            $updUrlStmt->execute([':wm' => $webmailUrl, ':id' => $accountId]);
        }

        $res = $webmailAuth->startLogin($webmailUrl, $username, $password, $totpSecret);
        if (($res['status'] ?? '') === 'authenticated') {
            $pubIp = WebmailAuthService::getCurrentPublicIp(0);
            $imapService->setSetting('webmail_auth_at_' . $accountId, (string) time());
            if ($pubIp !== '') {
                $imapService->setSetting('webmail_auth_ip_' . $accountId, $pubIp);
            }
            $stmt = $pdo->prepare('UPDATE mail_accounts SET mfa_required_alert = 0, last_sync_status = :st WHERE id = :id');
            $stmt->execute([
                ':st' => 'Webmail autoryzowany (IP' . ($pubIp !== '' ? " {$pubIp}" : '') . ' odblokowane na 24h)',
                ':id' => $accountId,
            ]);
        }
        echo json_encode($res, JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($step === 'step2') {
        $sessionId = (string) ($input['session_id'] ?? '');
        $code = (string) ($input['code'] ?? '');
        $res = $webmailAuth->submitTwoFactor($sessionId, $code);
        if (($res['status'] ?? '') === 'authenticated') {
            $pubIp = WebmailAuthService::getCurrentPublicIp(0);
            $imapService->setSetting('webmail_auth_at_' . $accountId, (string) time());
            if ($pubIp !== '') {
                $imapService->setSetting('webmail_auth_ip_' . $accountId, $pubIp);
            }
            $stmt = $pdo->prepare('UPDATE mail_accounts SET mfa_required_alert = 0, last_sync_status = :st WHERE id = :id');
            $stmt->execute([
                ':st' => 'Webmail 2FA autoryzowany (IP' . ($pubIp !== '' ? " {$pubIp}" : '') . ' odblokowane na 24h)',
                ':id' => $accountId,
            ]);
        }
        echo json_encode($res, JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($step === 'refresh_totp') {
        $secret = trim((string) ($acc['totp_secret'] ?? ''));
        if ($secret === '') {
            echo json_encode(['ok' => false, 'message' => 'Brak zapisanego klucza TOTP (Base32) dla tego konta.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        try {
            echo json_encode([
                'ok' => true,
                'code' => TotpService::generateCode($secret),
                'remaining_seconds' => TotpService::getRemainingSeconds(),
            ], JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) {
            echo json_encode(['ok' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
        exit;
    }

    echo json_encode(['status' => 'error', 'message' => 'Nieznana akcja Webmaila.'], JSON_UNESCAPED_UNICODE);
    exit;
}

header('Content-Type: application/json; charset=utf-8');
echo json_encode(['status' => 'error', 'message' => 'Brak parametru akcji.'], JSON_UNESCAPED_UNICODE);
