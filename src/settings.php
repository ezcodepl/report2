<?php
ini_set('display_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/db/importer.php';
require_once __DIR__ . '/mail/TotpService.php';
require_once __DIR__ . '/mail/WebmailAuthService.php';
require_once __DIR__ . '/mail/ZipReportProcessor.php';
require_once __DIR__ . '/mail/ImapFetcherService.php';
require_once __DIR__ . '/inc/webmail_modal_and_sync_ui.php';

use Raporty2\Mail\ImapFetcherService;
use Raporty2\Mail\WebmailAuthService;

function h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$dbOk = false;
$dbError = null;
$pdo = null;
$imapService = null;

try {
    raport2_bootstrap_schema();
    $pdo = raport2_db();
    $imapService = new ImapFetcherService($pdo);
    $dbOk = true;
} catch (Throwable $e) {
    $dbError = $e->getMessage();
}

$flashMessage = null;
$flashType = 'success';

if ($dbOk && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'add_mail_account') {
            $imapService->addAccount($_POST);
            $flashMessage = 'Dodano nową skrzynkę pocztową IMAP do pobierania raportów ZIP Logsign.';
            $flashType = 'success';
        } elseif ($action === 'update_mail_account') {
            $id = (int) ($_POST['account_id'] ?? 0);
            if ($id > 0) {
                $imapService->updateAccount($id, $_POST);
                $flashMessage = 'Zaktualizowano ustawienia konta pocztowego IMAP oraz konfigurację MFA / Webmail.';
                $flashType = 'success';
            }
        } elseif ($action === 'test_mail_account') {
            $id = (int) ($_POST['account_id'] ?? 0);
            $acc = $id > 0 ? $imapService->getAccountById($id) : null;
            if ($acc !== null) {
                $res = $imapService->testConnection($acc);
                $flashMessage = $res['message'];
                $flashType = $res['ok'] ? 'success' : 'error';
            }
        } elseif ($action === 'submit_mfa_code') {
            $id = (int) ($_POST['account_id'] ?? 0);
            $code = (string) ($_POST['mfa_code'] ?? '');
            $res = $imapService->submitManualMfaCode($id, $code);
            $flashMessage = $res['message'];
            $flashType = $res['ok'] ? 'success' : 'error';
        } elseif ($action === 'toggle_mail_account') {
            $id = (int) ($_POST['account_id'] ?? 0);
            if ($id > 0) {
                $imapService->toggleAccount($id);
                $flashMessage = 'Zmieniono status aktywności skrzynki pocztowej.';
                $flashType = 'success';
            }
        } elseif ($action === 'delete_mail_account') {
            $id = (int) ($_POST['account_id'] ?? 0);
            if ($id > 0) {
                $imapService->deleteAccount($id);
                $flashMessage = 'Usunięto skrzynkę pocztową z harmonogramu.';
                $flashType = 'success';
            }
        } elseif ($action === 'save_schedule_settings') {
            $interval = (int) ($_POST['sync_interval_minutes'] ?? 10);
            if ($interval < 0) {
                $interval = 0;
            }
            if ($interval > 0 && $interval < 5) {
                $interval = 5;
            }
            $imapService->setSetting('sync_interval_minutes', (string) $interval);
            $flashMessage = $interval > 0
                ? "Zapisano harmonogram automatycznego pobierania wiadomości z raportami ZIP: co {$interval} minut."
                : 'Automatyczne pobieranie wiadomości z poczty w tle zostało wyłączone.';
            $flashType = 'success';
        }
    } catch (Throwable $e) {
        $flashMessage = 'Błąd operacji: ' . $e->getMessage();
        $flashType = 'error';
    }
}

$accounts = $dbOk ? $imapService->getAllAccounts() : [];
$settings = $dbOk ? $imapService->getAllSettings() : ['sync_interval_minutes' => '10', 'last_auto_sync_ts' => '0'];
$accountsNeedingMfa = $dbOk ? $imapService->getAccountsRequiringMfa() : [];
$currentPublicIp = ($dbOk && $accounts !== []) ? WebmailAuthService::getCurrentPublicIp(300) : '';

$editAccountId = isset($_GET['edit_account']) ? (int) $_GET['edit_account'] : 0;
$editingAccount = ($dbOk && $editAccountId > 0) ? $imapService->getAccountById($editAccountId) : null;
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Raporty 2.0 - Ustawienia IMAP, Webmail 2FA i Harmonogram</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://unpkg.com/lucide@latest"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Inter', sans-serif; background-color: #f8fafc; }
        ::-webkit-scrollbar { width: 6px; height: 6px; }
        ::-webkit-scrollbar-track { background: #f1f5f9; }
        ::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 4px; }
    </style>
</head>
<body class="text-slate-800 antialiased">

<!-- Górny pasek nawigacyjny -->
<header class="sticky top-0 z-40 w-full border-b border-slate-200 bg-white/85 backdrop-blur-md">
    <div class="flex h-16 items-center justify-between px-6">
        <div class="flex items-center gap-3">
            <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-slate-900 text-white shadow-md shadow-slate-200">
                <i data-lucide="settings" class="h-5 w-5"></i>
            </div>
            <div>
                <h1 class="font-bold text-slate-900 leading-none text-lg">Raporty z alertów SOC system Logsign - Ustawienia ver. 2.0</h1>
                <span class="text-xs text-slate-400 font-medium font-mono">Konfiguracja poczty IMAP, autoryzacji Webmail 2FA i harmonogramu</span>
            </div>
        </div>
        <div class="flex items-center gap-2 flex-wrap">
            <a href="index.php" class="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-3.5 py-2.5 text-sm font-bold text-slate-700 hover:bg-slate-50 transition-colors">
                <i data-lucide="layout-dashboard" class="h-4 w-4"></i>
                Dashboard
            </a>
            <a href="stats.php" class="inline-flex items-center gap-2 rounded-xl bg-indigo-600 px-3.5 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-indigo-500 transition-colors">
                <i data-lucide="chart-pie" class="h-4 w-4"></i>
                Statystyki
            </a>
            <a href="settings.php" class="inline-flex items-center gap-2 rounded-xl bg-slate-900 px-3.5 py-2.5 text-sm font-semibold text-white shadow-sm">
                <i data-lucide="settings" class="h-4 w-4"></i>
                Ustawienia
            </a>
            <?php raporty2_render_topbar_mail_buttons(); ?>
        </div>
    </div>
</header>

<main class="mx-auto max-w-[1440px] px-4 py-6 sm:px-6 lg:px-8 space-y-6">

    <?php if (!$dbOk): ?>
        <div class="rounded-2xl border border-red-200 bg-red-50 p-6 text-red-800 shadow-sm">
            <h2 class="text-lg font-extrabold">Brak połączenia z bazą MySQL</h2>
            <p class="mt-2 text-sm">Sprawdź plik .env oraz kontener <code>raport2-db</code>. Szczegóły: <?php echo h($dbError); ?></p>
        </div>
    <?php else: ?>

        <?php if ($flashMessage !== null): ?>
            <div class="flex items-center gap-3 rounded-2xl border p-4 shadow-sm <?php echo $flashType === 'success' ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-rose-200 bg-rose-50 text-rose-800'; ?>">
                <i data-lucide="<?php echo $flashType === 'success' ? 'check-circle' : 'alert-circle'; ?>" class="h-5 w-5 shrink-0"></i>
                <div class="text-sm font-semibold"><?php echo h($flashMessage); ?></div>
            </div>
        <?php endif; ?>

        <!-- BANER PILNEGO ODŚWIEŻENIA MFA (2FA) CO 24H -->
        <?php if ($accountsNeedingMfa !== []): ?>
            <div class="rounded-2xl border-2 border-amber-400 bg-amber-50/90 p-5 shadow-md">
                <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
                    <div class="space-y-1">
                        <div class="flex items-center gap-2 text-amber-800 font-extrabold text-sm">
                            <span class="inline-block h-2.5 w-2.5 rounded-full bg-amber-500 animate-ping"></span>
                            <span>Wymagane odświeżenie sesji MFA / Webmail 2FA (ważność 24h wygasła lub zmieniło się IP serwera)</span>
                        </div>
                        <p class="text-xs text-slate-600">
                            Serwer poczty wymaga jednorazowej weryfikacji 2FA przed automatycznym pobieraniem załączników ZIP z raportami Logsign.
                        </p>
                    </div>

                    <div class="flex flex-col sm:flex-row flex-wrap items-stretch sm:items-center gap-2.5">
                        <?php foreach ($accountsNeedingMfa as $mfaAcc): ?>
                            <?php if (trim((string) ($mfaAcc['webmail_url'] ?? '')) !== ''): ?>
                                <button type="button"
                                        onclick="openWebmailAuthModal(<?php echo (int) $mfaAcc['id']; ?>, <?php echo h(json_encode((string) $mfaAcc['account_name'], JSON_UNESCAPED_UNICODE)); ?>, <?php echo h(json_encode((string) $mfaAcc['username'], JSON_UNESCAPED_UNICODE)); ?>, <?php echo h(json_encode((string) $mfaAcc['password'], JSON_UNESCAPED_UNICODE)); ?>, <?php echo trim((string) ($mfaAcc['totp_secret'] ?? '')) !== '' ? 'true' : 'false'; ?>, <?php echo h(json_encode((string) ($mfaAcc['webmail_url'] ?? ''), JSON_UNESCAPED_UNICODE)); ?>)"
                                        class="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-extrabold transition shadow-xs cursor-pointer">
                                    🌐 Zaloguj przez Webmail 2FA (<?php echo h($mfaAcc['account_name']); ?>)
                                </button>
                            <?php endif; ?>
                            <form method="POST" action="settings.php" class="flex items-center gap-2 bg-white border border-amber-300 rounded-xl px-3 py-1.5 shadow-2xs">
                                <input type="hidden" name="action" value="submit_mfa_code">
                                <input type="hidden" name="account_id" value="<?php echo (int) $mfaAcc['id']; ?>">
                                <span class="text-xs font-bold text-slate-700 whitespace-nowrap"><?php echo h($mfaAcc['account_name']); ?>:</span>
                                <input type="text" name="mfa_code" inputmode="numeric" maxlength="12" placeholder="Kod 6 cyfr" required
                                       class="w-28 px-2.5 py-1 text-xs font-mono font-bold bg-slate-50 border border-slate-300 text-slate-900 rounded-lg focus:ring-2 focus:ring-amber-500 focus:outline-none">
                                <button type="submit" class="px-3 py-1 rounded-lg bg-amber-600 hover:bg-amber-700 text-white text-xs font-bold transition cursor-pointer whitespace-nowrap">
                                    Odśwież 24h
                                </button>
                            </form>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <!-- SEKCJA 1: HARMONOGRAM AUTOMATYCZNEGO POBIERANIA WIADOMOŚCI Z POCZTY -->
        <div class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
            <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4 border-b border-slate-100 pb-4 mb-5">
                <div>
                    <h2 class="flex items-center gap-2 text-base font-extrabold text-slate-900">
                        <i data-lucide="clock" class="h-5 w-5 text-blue-600"></i>
                        Harmonogram automatycznego pobierania raportów ZIP z poczty
                    </h2>
                    <p class="mt-1 text-xs text-slate-500">
                        Kontener <code>raport2-app</code> uruchamia w tle proces CRON sprawdzający skrzynki IMAP i automatycznie rozpakowujący załączniki ZIP do katalogu <code>/dane/RRRR-MM-DD/</code> oraz bazy MySQL.
                    </p>
                </div>
                <div class="text-xs text-slate-500 font-mono bg-slate-50 border border-slate-200 px-3 py-2 rounded-xl">
                    Ostatnia synchronizacja auto:
                    <strong class="text-slate-800">
                        <?php
                        $lastTs = (int) ($settings['last_auto_sync_ts'] ?? 0);
                        echo $lastTs > 0 ? gmdate('Y-m-d H:i:s', $lastTs) . ' UTC' : 'jeszcze nie uruchomiono';
                        ?>
                    </strong>
                </div>
            </div>

            <form method="POST" action="settings.php" class="flex flex-col sm:flex-row sm:items-end gap-4">
                <input type="hidden" name="action" value="save_schedule_settings">
                <div>
                    <label class="block text-xs font-bold text-slate-600 mb-1.5">Częstotliwość sprawdzania poczty przez CRON</label>
                    <select name="sync_interval_minutes" class="px-3.5 py-2.5 text-sm font-semibold bg-white border border-slate-300 text-slate-900 rounded-xl focus:ring-2 focus:ring-blue-500 focus:outline-none">
                        <?php
                        $curInterval = (string) ($settings['sync_interval_minutes'] ?? '10');
                        $intervals = [
                            '0' => 'Wyłączone (tylko ręczne pobieranie przyciskiem)',
                            '5' => 'Co 5 minut (maksymalna szybkość)',
                            '10' => 'Co 10 minut (zalecane)',
                            '15' => 'Co 15 minut',
                            '30' => 'Co 30 minut',
                            '60' => 'Co 1 godzinę',
                            '360' => 'Co 6 godzin',
                            '1440' => 'Raz dziennie (co 24 godziny)',
                        ];
                        foreach ($intervals as $val => $label):
                        ?>
                            <option value="<?php echo h($val); ?>" <?php echo $curInterval === $val ? 'selected' : ''; ?>><?php echo h($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="submit" class="px-5 py-2.5 rounded-xl bg-slate-900 hover:bg-slate-800 text-white text-sm font-bold transition shadow-xs cursor-pointer">
                    Zapisz harmonogram
                </button>
                <button type="button" onclick="startImapSync('all')" class="px-5 py-2.5 rounded-xl bg-blue-600 hover:bg-blue-500 text-white text-sm font-bold transition shadow-xs cursor-pointer inline-flex items-center gap-2">
                    <i data-lucide="download-cloud" class="h-4 w-4"></i>
                    Pobierz wiadomości teraz
                </button>
            </form>
        </div>

        <!-- SEKCJA 2: SKRZYNKI POCZTOWE IMAP (ROUNDCUBE / CYBER_FOLKS / EXCHANGE / GMAIL) -->
        <div id="imap-accounts-section" class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm space-y-6">
            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 border-b border-slate-100 pb-4">
                <div>
                    <h2 class="flex items-center gap-2 text-base font-extrabold text-slate-900">
                        <i data-lucide="mail" class="h-5 w-5 text-indigo-600"></i>
                        Skrzynki pocztowe IMAP do pobierania paczek ZIP z alertami Logsign
                    </h2>
                    <p class="mt-1 text-xs text-slate-500">
                        System obsługuje standardowy IMAP (SSL/STARTTLS), autoryzację przez Webmail Roundcube 2FA (odblokowującą IP serwera na 24h) oraz kody jednorazowe TOTP / 24h.
                    </p>
                </div>
                <?php if ($currentPublicIp !== ''): ?>
                    <div class="text-xs font-mono bg-slate-50 border border-slate-200 px-3 py-2 rounded-xl text-slate-600">
                        Publiczne IP serwera: <strong class="text-slate-900"><?php echo h($currentPublicIp); ?></strong>
                    </div>
                <?php endif; ?>
            </div>

            <!-- FORMULARZ DODAWANIA / EDYCJI KONTA IMAP -->
            <form method="POST" action="settings.php#imap-accounts-section"
                  class="rounded-2xl border <?php echo $editingAccount !== null ? 'border-blue-400 bg-blue-50/40' : 'border-slate-200 bg-slate-50/70'; ?> p-5 space-y-5">
                <input type="hidden" name="action" value="<?php echo $editingAccount !== null ? 'update_mail_account' : 'add_mail_account'; ?>">
                <?php if ($editingAccount !== null): ?>
                    <input type="hidden" name="account_id" value="<?php echo (int) $editingAccount['id']; ?>">
                <?php endif; ?>

                <div class="flex items-center justify-between">
                    <h3 class="text-sm font-extrabold text-slate-900">
                        <?php echo $editingAccount !== null
                            ? '✏️ Edycja konta pocztowego: ' . h($editingAccount['account_name'])
                            : '➕ Dodaj nową skrzynkę pocztową IMAP'; ?>
                    </h3>
                    <?php if ($editingAccount !== null): ?>
                        <a href="settings.php#imap-accounts-section" class="text-xs font-bold text-slate-500 hover:text-slate-900 underline">
                            Anuluj edycję
                        </a>
                    <?php endif; ?>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
                    <div>
                        <label class="block text-xs font-bold text-slate-600 mb-1">Nazwa konta (opisowa)</label>
                        <input type="text" name="account_name" required
                               value="<?php echo h($editingAccount['account_name'] ?? ''); ?>"
                               placeholder="np. Raporty SOC Logsign"
                               class="w-full px-3 py-2 text-sm bg-white border border-slate-300 text-slate-900 rounded-xl focus:ring-2 focus:ring-blue-500 focus:outline-none">
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-slate-600 mb-1">Serwer IMAP (host)</label>
                        <input type="text" name="imap_host" required
                               value="<?php echo h($editingAccount['imap_host'] ?? ''); ?>"
                               placeholder="np. poczta.twojadomena.pl"
                               class="w-full px-3 py-2 text-sm bg-white border border-slate-300 text-slate-900 rounded-xl focus:ring-2 focus:ring-blue-500 focus:outline-none">
                    </div>

                    <div class="grid grid-cols-2 gap-2">
                        <div>
                            <label class="block text-xs font-bold text-slate-600 mb-1">Port IMAP</label>
                            <input type="number" name="imap_port" value="<?php echo (int) ($editingAccount['imap_port'] ?? 993); ?>" required
                                   class="w-full px-3 py-2 text-sm bg-white border border-slate-300 text-slate-900 rounded-xl focus:ring-2 focus:ring-blue-500 focus:outline-none">
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-slate-600 mb-1">Szyfrowanie</label>
                            <?php $curEnc = (string) ($editingAccount['imap_encryption'] ?? 'ssl'); ?>
                            <select name="imap_encryption" class="w-full px-3 py-2 text-sm bg-white border border-slate-300 text-slate-900 rounded-xl focus:ring-2 focus:ring-blue-500 focus:outline-none">
                                <option value="ssl" <?php echo $curEnc === 'ssl' ? 'selected' : ''; ?>>SSL/TLS (993)</option>
                                <option value="tls" <?php echo $curEnc === 'tls' ? 'selected' : ''; ?>>STARTTLS (143)</option>
                                <option value="none" <?php echo $curEnc === 'none' ? 'selected' : ''; ?>>Brak</option>
                            </select>
                        </div>
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-slate-600 mb-1">Folder IMAP</label>
                        <input type="text" name="folder" value="<?php echo h($editingAccount['folder'] ?? 'INBOX'); ?>" required
                               class="w-full px-3 py-2 text-sm bg-white border border-slate-300 text-slate-900 rounded-xl focus:ring-2 focus:ring-blue-500 focus:outline-none">
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-slate-600 mb-1">Login (adres e-mail)</label>
                        <input type="text" name="username" required
                               value="<?php echo h($editingAccount['username'] ?? ''); ?>"
                               placeholder="logsign@twojadomena.pl"
                               class="w-full px-3 py-2 text-sm bg-white border border-slate-300 text-slate-900 rounded-xl focus:ring-2 focus:ring-blue-500 focus:outline-none">
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-slate-600 mb-1">
                            Hasło do skrzynki <?php echo $editingAccount !== null ? '<span class="text-slate-400 font-normal">(puste = bez zmian)</span>' : ''; ?>
                        </label>
                        <input type="password" name="password" <?php echo $editingAccount === null ? 'required' : ''; ?>
                               placeholder="<?php echo $editingAccount !== null ? '•••••••• (pozostaw puste)' : 'Hasło do poczty'; ?>"
                               class="w-full px-3 py-2 text-sm bg-white border border-slate-300 text-slate-900 rounded-xl focus:ring-2 focus:ring-blue-500 focus:outline-none">
                    </div>

                    <div class="lg:col-span-2">
                        <label class="block text-xs font-bold text-slate-600 mb-1">Adres Webmaila (Roundcube 2FA — odblokowuje IP na 24h)</label>
                        <input type="url" name="webmail_url"
                               value="<?php echo h($editingAccount['webmail_url'] ?? ''); ?>"
                               placeholder="np. https://webmail.twojadomena.pl"
                               class="w-full px-3 py-2 text-sm bg-white border border-slate-300 text-slate-900 rounded-xl focus:ring-2 focus:ring-emerald-500 focus:outline-none">
                    </div>
                </div>

                <!-- SEKCJA MFA / 2FA -->
                <div class="pt-4 border-t border-slate-200 grid grid-cols-1 md:grid-cols-3 gap-4 items-end">
                    <div>
                        <label class="block text-xs font-bold text-slate-600 mb-1">Uwierzytelnianie wieloskładnikowe (MFA / 2FA)</label>
                        <?php $curMfaMode = (string) ($editingAccount['mfa_mode'] ?? 'none'); ?>
                        <select name="mfa_mode" id="mfaModeSelect" onchange="toggleMfaFields()"
                                class="w-full px-3 py-2 text-sm bg-white border border-slate-300 text-slate-900 rounded-xl focus:ring-2 focus:ring-blue-500 focus:outline-none">
                            <option value="none" <?php echo $curMfaMode === 'none' ? 'selected' : ''; ?>>Brak (lub logowanie przez przycisk Webmail 2FA)</option>
                            <option value="totp_secret" <?php echo $curMfaMode === 'totp_secret' ? 'selected' : ''; ?>>Automatyczny generator TOTP (Klucz Base32)</option>
                            <option value="manual_24h" <?php echo $curMfaMode === 'manual_24h' ? 'selected' : ''; ?>>Jednorazowy kod 6-cyfrowy (sesja 24h w IMAP)</option>
                        </select>
                    </div>

                    <div id="mfaFormatWrap" class="<?php echo $curMfaMode === 'none' ? 'hidden' : ''; ?>">
                        <label class="block text-xs font-bold text-slate-600 mb-1">Format doklejania kodu OTP w IMAP</label>
                        <?php $curMfaFmt = (string) ($editingAccount['mfa_format'] ?? 'plus'); ?>
                        <select name="mfa_format" class="w-full px-3 py-2 text-sm bg-white border border-slate-300 text-slate-900 rounded-xl focus:ring-2 focus:ring-blue-500 focus:outline-none">
                            <option value="plus" <?php echo $curMfaFmt === 'plus' ? 'selected' : ''; ?>>hasło+KOD (standard cyber_Folks / Dovecot)</option>
                            <option value="colon" <?php echo $curMfaFmt === 'colon' ? 'selected' : ''; ?>>hasło:KOD</option>
                            <option value="concat" <?php echo $curMfaFmt === 'concat' ? 'selected' : ''; ?>>hasłoKOD (bez separatora)</option>
                            <option value="only_code" <?php echo $curMfaFmt === 'only_code' ? 'selected' : ''; ?>>Tylko KOD</option>
                        </select>
                    </div>

                    <div id="totpSecretWrap" class="<?php echo $curMfaMode === 'totp_secret' ? '' : 'hidden'; ?>">
                        <label class="block text-xs font-bold text-slate-600 mb-1">
                            Klucz sekretny TOTP (Base32)
                            <?php if ($editingAccount !== null && trim((string) ($editingAccount['totp_secret'] ?? '')) !== ''): ?>
                                <span class="text-emerald-600 font-semibold">(zapisany)</span>
                            <?php endif; ?>
                        </label>
                        <input type="text" name="totp_secret" autocomplete="off"
                               placeholder="<?php echo ($editingAccount !== null && trim((string) ($editingAccount['totp_secret'] ?? '')) !== '') ? '•••••••••••••••• (puste = bez zmian)' : 'np. JBSWY3DPEHPK3PXP'; ?>"
                               class="w-full px-3 py-2 text-sm font-mono bg-white border border-slate-300 text-slate-900 rounded-xl focus:ring-2 focus:ring-blue-500 focus:outline-none">
                    </div>

                    <div id="manualMfaWrap" class="<?php echo $curMfaMode === 'manual_24h' ? '' : 'hidden'; ?>">
                        <label class="block text-xs font-bold text-slate-600 mb-1">Aktualny kod 6-cyfrowy (ważny 24h)</label>
                        <input type="text" name="manual_mfa_code" inputmode="numeric" maxlength="12" placeholder="np. 123456"
                               class="w-full px-3 py-2 text-sm font-mono bg-white border border-slate-300 text-slate-900 rounded-xl focus:ring-2 focus:ring-blue-500 focus:outline-none">
                    </div>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-4 pt-2">
                    <div class="flex flex-wrap items-center gap-6 text-xs font-semibold text-slate-700">
                        <label class="inline-flex items-center gap-2 cursor-pointer">
                            <input type="checkbox" name="only_unseen"
                                   <?php echo ($editingAccount === null || (int) ($editingAccount['only_unseen'] ?? 1) === 1) ? 'checked' : ''; ?>
                                   class="rounded border-slate-300 text-blue-600 focus:ring-blue-500">
                            <span>Pobieraj tylko nieprzeczytane wiadomości (UNSEEN)</span>
                        </label>
                        <label class="inline-flex items-center gap-2 cursor-pointer">
                            <input type="checkbox" name="mark_seen"
                                   <?php echo ($editingAccount === null || (int) ($editingAccount['mark_seen'] ?? 1) === 1) ? 'checked' : ''; ?>
                                   class="rounded border-slate-300 text-blue-600 focus:ring-blue-500">
                            <span>Oznacz wiadomość jako przeczytaną po imporcie paczki ZIP</span>
                        </label>
                    </div>
                    <div class="flex items-center gap-2">
                        <?php if ($editingAccount !== null): ?>
                            <a href="settings.php#imap-accounts-section" class="px-4 py-2.5 rounded-xl bg-slate-200 hover:bg-slate-300 text-slate-800 text-xs font-bold transition">
                                Anuluj
                            </a>
                        <?php endif; ?>
                        <button type="submit" class="px-5 py-2.5 rounded-xl bg-blue-600 hover:bg-blue-500 text-white text-xs font-extrabold transition shadow-sm cursor-pointer">
                            <?php echo $editingAccount !== null ? '💾 Zapisz zmiany skrzynki' : '➕ Dodaj skrzynkę pocztową'; ?>
                        </button>
                    </div>
                </div>
            </form>

            <!-- LISTA SKONFIGUROWANYCH SKRZYNEK -->
            <?php if ($accounts === []): ?>
                <div class="rounded-2xl border border-dashed border-slate-200 p-8 text-center text-slate-500 text-sm">
                    Nie dodano jeszcze żadnej skrzynki pocztowej. Użyj formularza powyżej, aby podłączyć skrzynkę odbierającą raporty Logsign w załącznikach ZIP.
                </div>
            <?php else: ?>
                <div class="overflow-x-auto">
                    <table class="w-full text-left border-collapse text-xs">
                        <thead>
                            <tr class="border-b border-slate-200 text-slate-500 uppercase tracking-wider text-[11px]">
                                <th class="py-3 pr-3">Nazwa konta / Webmail</th>
                                <th class="py-3 pr-3">Serwer IMAP</th>
                                <th class="py-3 pr-3">Login / Folder</th>
                                <th class="py-3 pr-3">Status Webmail 2FA / MFA</th>
                                <th class="py-3 pr-3">Ostatnia synchronizacja</th>
                                <th class="py-3 text-right">Akcje</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <?php foreach ($accounts as $acc): ?>
                                <?php
                                $wmAuthValid = WebmailAuthService::isWebmailAuthValid($acc, $settings, $currentPublicIp);
                                $wmAuthAt = (int) ($settings['webmail_auth_at_' . (int) $acc['id']] ?? 0);
                                $wmRemSec = max(0, 86400 - (time() - $wmAuthAt));
                                $wmRemHours = (int) floor($wmRemSec / 3600);
                                $wmRemMins = (int) floor(($wmRemSec % 3600) / 60);
                                ?>
                                <tr class="hover:bg-slate-50/80">
                                    <td class="py-3.5 pr-3 font-bold text-slate-900">
                                        <div class="flex items-center gap-2">
                                            <span class="h-2.5 w-2.5 rounded-full <?php echo (int) $acc['is_active'] === 1 ? 'bg-emerald-500' : 'bg-slate-400'; ?>"></span>
                                            <span><?php echo h($acc['account_name']); ?></span>
                                        </div>
                                        <?php if (trim((string) ($acc['webmail_url'] ?? '')) !== ''): ?>
                                            <div class="text-[11px] font-normal text-slate-400 mt-0.5 truncate max-w-[240px]">
                                                <?php echo h($acc['webmail_url']); ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="py-3.5 pr-3 font-mono text-slate-600">
                                        <?php echo h($acc['imap_host']); ?>:<?php echo (int) $acc['imap_port']; ?> (<?php echo strtoupper(h($acc['imap_encryption'])); ?>)
                                    </td>
                                    <td class="py-3.5 pr-3">
                                        <div class="font-semibold text-slate-800"><?php echo h($acc['username']); ?></div>
                                        <div class="text-[11px] text-slate-400 font-mono">Folder: <?php echo h($acc['folder']); ?></div>
                                    </td>
                                    <td class="py-3.5 pr-3">
                                        <?php if ($wmAuthValid): ?>
                                            <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-bold bg-emerald-500/15 text-emerald-700 border border-emerald-400/50">
                                                <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>
                                                Webmail 2FA aktywny (pozostało <?php echo $wmRemHours; ?>h <?php echo $wmRemMins; ?>m)
                                            </span>
                                        <?php else: ?>
                                            <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-bold bg-rose-50 text-rose-700 border border-rose-200">
                                                <span class="h-1.5 w-1.5 rounded-full bg-rose-600"></span>
                                                Wymaga autoryzacji Webmail 2FA (wygasło >24h / zmiana IP)
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="py-3.5 pr-3 text-slate-600">
                                        <div><?php echo h($acc['last_sync_at'] ?? 'Brak'); ?></div>
                                        <div class="text-[11px] text-slate-400 max-w-xs truncate" title="<?php echo h($acc['last_sync_status'] ?? ''); ?>">
                                            <?php echo h($acc['last_sync_status'] ?? ''); ?>
                                        </div>
                                    </td>
                                    <td class="py-3.5 text-right">
                                        <div class="inline-flex flex-wrap justify-end items-center gap-1.5">
                                            <button type="button"
                                                    data-wm-account-btn="<?php echo (int) $acc['id']; ?>"
                                                    onclick="openWebmailAuthModal(<?php echo (int) $acc['id']; ?>, <?php echo h(json_encode((string) $acc['account_name'], JSON_UNESCAPED_UNICODE)); ?>, <?php echo h(json_encode((string) $acc['username'], JSON_UNESCAPED_UNICODE)); ?>, <?php echo h(json_encode((string) $acc['password'], JSON_UNESCAPED_UNICODE)); ?>, <?php echo trim((string) ($acc['totp_secret'] ?? '')) !== '' ? 'true' : 'false'; ?>, <?php echo h(json_encode((string) ($acc['webmail_url'] ?? ''), JSON_UNESCAPED_UNICODE)); ?>)"
                                                    class="px-2.5 py-1.5 rounded-lg border text-xs font-bold transition cursor-pointer inline-flex items-center gap-1.5 <?php echo $wmAuthValid ? 'bg-emerald-500/15 backdrop-blur-md hover:bg-emerald-500/25 text-emerald-700 border-emerald-400/60' : 'bg-rose-600 hover:bg-rose-700 text-white border-rose-600'; ?>">
                                                <span data-wm-dot="<?php echo (int) $acc['id']; ?>" class="h-1.5 w-1.5 rounded-full <?php echo $wmAuthValid ? 'bg-emerald-500' : 'bg-white'; ?>"></span>
                                                🌐 Webmail 2FA
                                            </button>

                                            <a href="settings.php?edit_account=<?php echo (int) $acc['id']; ?>#imap-accounts-section"
                                               class="px-2.5 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold transition">
                                                Edytuj
                                            </a>

                                            <form method="POST" action="settings.php" class="inline">
                                                <input type="hidden" name="action" value="test_mail_account">
                                                <input type="hidden" name="account_id" value="<?php echo (int) $acc['id']; ?>">
                                                <button type="submit" class="px-2.5 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold transition cursor-pointer">
                                                    Testuj
                                                </button>
                                            </form>

                                            <button type="button"
                                                    onclick="startImapSync('single', <?php echo (int) $acc['id']; ?>, <?php echo h(json_encode((string) $acc['account_name'], JSON_UNESCAPED_UNICODE)); ?>)"
                                                    class="px-2.5 py-1.5 rounded-lg bg-blue-50 hover:bg-blue-100 text-blue-700 text-xs font-bold transition cursor-pointer">
                                                Pobierz teraz
                                            </button>

                                            <form method="POST" action="settings.php" class="inline">
                                                <input type="hidden" name="action" value="toggle_mail_account">
                                                <input type="hidden" name="account_id" value="<?php echo (int) $acc['id']; ?>">
                                                <button type="submit" class="px-2.5 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-600 text-xs font-semibold transition cursor-pointer">
                                                    <?php echo (int) $acc['is_active'] === 1 ? 'Wstrzymaj' : 'Aktywuj'; ?>
                                                </button>
                                            </form>

                                            <form method="POST" action="settings.php" class="inline" onsubmit="return confirm('Czy na pewno usunąć to konto pocztowe?');">
                                                <input type="hidden" name="action" value="delete_mail_account">
                                                <input type="hidden" name="account_id" value="<?php echo (int) $acc['id']; ?>">
                                                <button type="submit" class="px-2.5 py-1.5 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-700 text-xs font-semibold transition cursor-pointer">
                                                    Usuń
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

    <?php endif; ?>
</main>

<?php raporty2_render_mail_progress_and_modal(); ?>

<script>
function toggleMfaFields() {
    const modeEl = document.getElementById('mfaModeSelect');
    if (!modeEl) return;
    const val = modeEl.value;
    const fmtWrap = document.getElementById('mfaFormatWrap');
    const totpWrap = document.getElementById('totpSecretWrap');
    const manualWrap = document.getElementById('manualMfaWrap');

    if (fmtWrap) fmtWrap.classList.toggle('hidden', val === 'none');
    if (totpWrap) totpWrap.classList.toggle('hidden', val !== 'totp_secret');
    if (manualWrap) manualWrap.classList.toggle('hidden', val !== 'manual_24h');
}
lucide.createIcons();
</script>
</body>
</html>
