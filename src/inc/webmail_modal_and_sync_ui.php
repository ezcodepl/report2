<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../db/importer.php';
require_once __DIR__ . '/../mail/TotpService.php';
require_once __DIR__ . '/../mail/WebmailAuthService.php';
require_once __DIR__ . '/../mail/ZipReportProcessor.php';
require_once __DIR__ . '/../mail/ImapFetcherService.php';

use Raporty2\Mail\ImapFetcherService;
use Raporty2\Mail\WebmailAuthService;

if (!function_exists('raporty2_get_topbar_mail_state')) {
    /**
     * Pobiera stan kont pocztowych oraz waznosc autoryzacji Webmail 2FA (zielony szklany < 24h vs czerwony >= 24h / zmiana IP).
     *
     * @return array{
     *   accounts: array<int, array<string, mixed>>,
     *   settings: array<string, string>,
     *   current_ip: string,
     *   primary_account: ?array<string, mixed>,
     *   webmail_valid: bool
     * }
     */
    function raporty2_get_topbar_mail_state(): array
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }

        try {
            raport2_bootstrap_schema();
            $pdo = raport2_db();
            $imap = new ImapFetcherService($pdo);
            $accounts = $imap->getAllAccounts();
            $settings = $imap->getAllSettings();
            $currentIp = $accounts !== [] ? WebmailAuthService::getCurrentPublicIp(300) : '';

            $primaryAccount = null;
            if ($accounts !== []) {
                $primaryAccount = $accounts[0];
                foreach ($accounts as $cand) {
                    if ((int) ($cand['is_active'] ?? 0) === 1) {
                        $primaryAccount = $cand;
                        break;
                    }
                }
            }

            $webmailValid = $primaryAccount !== null
                ? WebmailAuthService::isWebmailAuthValid($primaryAccount, $settings, $currentIp)
                : false;

            $cached = [
                'accounts' => $accounts,
                'settings' => $settings,
                'current_ip' => $currentIp,
                'primary_account' => $primaryAccount,
                'webmail_valid' => $webmailValid,
            ];
        } catch (Throwable $e) {
            $cached = [
                'accounts' => [],
                'settings' => [],
                'current_ip' => '',
                'primary_account' => null,
                'webmail_valid' => false,
            ];
        }

        return $cached;
    }
}

if (!function_exists('raporty2_render_topbar_mail_buttons')) {
    function raporty2_render_topbar_mail_buttons(): void
    {
        $state = raporty2_get_topbar_mail_state();
        $primaryAcc = $state['primary_account'];
        $wmValid = $state['webmail_valid'];

        // Zielony szklany gdy autoryzacja MFA/Webmail aktywna (< 24h dla biezacego IP), czerwony gdy brak / wygasla po 24h
        $wmBtnClass = $wmValid
            ? 'bg-emerald-500/15 backdrop-blur-md hover:bg-emerald-500/25 text-emerald-700 border-emerald-400/60 shadow-sm shadow-emerald-500/10 ring-1 ring-emerald-400/30'
            : 'bg-rose-600 hover:bg-rose-700 text-white border-rose-600 shadow-sm shadow-rose-500/20';
        $wmDotClass = $wmValid ? 'bg-emerald-500 animate-pulse' : 'bg-white';
        $wmTitle = $primaryAcc === null
            ? 'Skonfiguruj konto pocztowe w module Ustawienia, aby uzyc Webmail 2FA'
            : ($wmValid
                ? 'Autoryzacja MFA / Webmail aktywna (< 24h dla biezacego IP serwera)'
                : 'Brak aktywnej autoryzacji MFA / Webmail (minelo 24h lub zmienilo sie IP) — kliknij, aby autoryzowac');
        ?>
        <button type="button" id="topSyncAllBtn" onclick="startImapSync('all')"
                class="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-slate-100 hover:bg-slate-200 px-3.5 py-2.5 text-sm font-semibold text-slate-800 shadow-xs transition-all cursor-pointer"
                title="Pobierz wiadomosci z raportami ZIP ze skonfigurowanych kont pocztowych">
            <span id="topSyncIcon" class="inline-flex items-center"><i data-lucide="refresh-cw" class="h-4 w-4 text-blue-600"></i></span>
            <span>Pobierz wiadomości</span>
        </button>

        <?php if ($primaryAcc !== null): ?>
            <button type="button"
                    id="topWebmailAuthBtn"
                    data-wm-account-btn="<?php echo (int) $primaryAcc['id']; ?>"
                    onclick="openWebmailAuthModal(<?php echo (int) $primaryAcc['id']; ?>, <?php echo htmlspecialchars(json_encode((string) $primaryAcc['account_name'], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8'); ?>, <?php echo htmlspecialchars(json_encode((string) $primaryAcc['username'], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8'); ?>, <?php echo htmlspecialchars(json_encode((string) $primaryAcc['password'], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8'); ?>, <?php echo trim((string) ($primaryAcc['totp_secret'] ?? '')) !== '' ? 'true' : 'false'; ?>, <?php echo htmlspecialchars(json_encode((string) ($primaryAcc['webmail_url'] ?? ''), JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8'); ?>)"
                    class="inline-flex items-center gap-2 rounded-xl border px-3.5 py-2.5 text-sm font-bold transition-all cursor-pointer <?php echo $wmBtnClass; ?>"
                    title="<?php echo htmlspecialchars($wmTitle, ENT_QUOTES, 'UTF-8'); ?>">
                <span data-wm-dot="<?php echo (int) $primaryAcc['id']; ?>" class="h-2 w-2 rounded-full <?php echo $wmDotClass; ?>"></span>
                <i data-lucide="globe" class="h-4 w-4"></i>
                <span>Webmail 2FA</span>
            </button>
        <?php else: ?>
            <a href="settings.php#imap-accounts-section"
               class="inline-flex items-center gap-2 rounded-xl border px-3.5 py-2.5 text-sm font-bold transition-all <?php echo $wmBtnClass; ?>"
               title="<?php echo htmlspecialchars($wmTitle, ENT_QUOTES, 'UTF-8'); ?>">
                <span class="h-2 w-2 rounded-full bg-white"></span>
                <i data-lucide="globe" class="h-4 w-4"></i>
                <span>Webmail 2FA</span>
            </a>
        <?php endif; ?>
        <?php
    }
}

if (!function_exists('raporty2_render_mail_progress_and_modal')) {
    function raporty2_render_mail_progress_and_modal(): void
    {
        ?>
        <!-- PANEL POSTEPU POBIERANIA WIADOMOSCI IMAP (NA ZYWO) -->
        <div id="imapProgressPanel" class="hidden fixed bottom-5 right-5 z-50 w-full max-w-lg rounded-2xl border-2 border-blue-500/70 bg-white/95 backdrop-blur-md p-5 shadow-2xl transition-all">
            <div class="flex items-start justify-between gap-3 mb-3">
                <div class="flex items-center gap-2.5">
                    <span id="imapProgressSpinner" class="inline-block h-4 w-4 rounded-full border-2 border-blue-600 border-t-transparent animate-spin"></span>
                    <h4 id="imapProgressTitle" class="text-sm font-extrabold text-slate-900">Pobieranie wiadomości ze skrzynek IMAP...</h4>
                </div>
                <div class="flex items-center gap-2">
                    <span id="imapProgressPercent" class="text-xs font-extrabold text-blue-600 bg-blue-50 px-2 py-0.5 rounded-lg">5%</span>
                    <button type="button" id="imapProgressCloseBtn" onclick="closeImapProgress()" class="hidden text-slate-400 hover:text-slate-700 font-bold text-sm px-1.5 cursor-pointer">✕</button>
                </div>
            </div>

            <div class="w-full h-2.5 bg-slate-100 rounded-full overflow-hidden mb-3">
                <div id="imapProgressBar" class="h-full bg-gradient-to-r from-blue-600 via-indigo-500 to-emerald-500 rounded-full transition-all duration-300 ease-out" style="width: 5%"></div>
            </div>

            <p id="imapProgressStatusText" class="text-xs text-slate-600 font-medium mb-3">Inicjowanie połączenia z serwerem IMAP...</p>

            <div class="grid grid-cols-3 gap-2 text-center bg-slate-50 rounded-xl p-2.5 border border-slate-100 text-xs">
                <div>
                    <div class="text-[10px] font-bold uppercase text-slate-400">Przeskanowano</div>
                    <div id="imapStatScanned" class="font-extrabold text-slate-800 mt-0.5">0 / 0</div>
                </div>
                <div>
                    <div class="text-[10px] font-bold uppercase text-slate-400">Nowe raporty</div>
                    <div id="imapStatImported" class="font-extrabold text-emerald-600 mt-0.5">0</div>
                </div>
                <div>
                    <div class="text-[10px] font-bold uppercase text-slate-400">Duplikaty</div>
                    <div id="imapStatDuplicates" class="font-extrabold text-slate-500 mt-0.5">0</div>
                </div>
            </div>

            <div id="imapProgressErrors" class="hidden mt-3 rounded-xl border border-rose-200 bg-rose-50 p-3 text-xs text-rose-700"></div>
        </div>

        <!-- MODAL LOGOWANIA WEBMAIL (ROUNDCUBE 2FA -> AUTORYZACJA IP NA 24H) -->
        <div id="webmailAuthModal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/70 backdrop-blur-xs p-4">
            <div class="bg-white border border-slate-200 rounded-2xl shadow-2xl w-full max-w-md overflow-hidden">
                <div class="px-6 py-4 bg-slate-50 border-b border-slate-200 flex items-center justify-between">
                    <div>
                        <h3 class="text-sm font-extrabold text-slate-900 flex items-center gap-2">
                            <span>🌐 Autoryzacja Webmail 2FA</span>
                        </h3>
                        <p id="wmAccountSubtitle" class="text-xs text-slate-500 mt-0.5"></p>
                    </div>
                    <button type="button" onclick="closeWebmailAuthModal()" class="text-slate-400 hover:text-slate-700 text-lg font-bold px-2 cursor-pointer">✕</button>
                </div>

                <div class="p-6 space-y-4">
                    <div id="wmAlertBox" class="hidden px-3.5 py-2.5 rounded-xl border text-xs font-semibold"></div>

                    <!-- KROK 1: LOGIN I HASLO -->
                    <form id="wmStep1" onsubmit="submitWebmailStep1(event)" class="space-y-3.5">
                        <div>
                            <label class="block text-[11px] font-bold text-slate-600 mb-1">Adres Webmaila (Roundcube)</label>
                            <input type="url" id="wmUrlInput" value="" placeholder="https://webmail.twojadomena.pl" required
                                   class="w-full px-3 py-2 text-xs bg-white border border-slate-300 text-slate-900 rounded-xl focus:ring-2 focus:ring-emerald-500 focus:outline-none">
                        </div>
                        <div>
                            <label class="block text-[11px] font-bold text-slate-600 mb-1">Adres e-mail (Login)</label>
                            <input type="text" id="wmUserInput" required
                                   class="w-full px-3 py-2 text-xs bg-white border border-slate-300 text-slate-900 rounded-xl focus:ring-2 focus:ring-emerald-500 focus:outline-none">
                        </div>
                        <div>
                            <label class="block text-[11px] font-bold text-slate-600 mb-1">Hasło do skrzynki</label>
                            <div class="flex gap-2">
                                <input type="password" id="wmPassInput" required
                                       class="w-full px-3 py-2 text-xs bg-white border border-slate-300 text-slate-900 rounded-xl focus:ring-2 focus:ring-emerald-500 focus:outline-none">
                                <button type="button" onclick="toggleWmPasswordVisibility()" title="Pokaż / ukryj hasło"
                                        class="px-3 py-2 rounded-xl bg-slate-100 border border-slate-300 text-xs text-slate-600 cursor-pointer">
                                    👁️
                                </button>
                            </div>
                        </div>
                        <p class="text-[11px] text-slate-500 leading-relaxed">
                            Logowanie odbywa się bezpośrednio z serwera Raporty 2.0, co odblokowuje jego adres IP dla IMAP na 24 godziny.
                        </p>
                        <div class="flex justify-end gap-2 pt-2">
                            <button type="button" onclick="closeWebmailAuthModal()" class="px-4 py-2 rounded-xl text-xs font-bold text-slate-600 hover:bg-slate-100 cursor-pointer">Anuluj</button>
                            <button type="submit" id="wmStep1Btn" class="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold transition cursor-pointer">
                                🔐 Zaloguj do Webmaila
                            </button>
                        </div>
                    </form>

                    <!-- KROK 2: KOD 2FA -->
                    <form id="wmStep2" onsubmit="submitWebmailStep2(event)" class="hidden space-y-3.5">
                        <div>
                            <div class="flex items-center justify-between mb-1">
                                <label class="block text-[11px] font-bold text-slate-600">Jednorazowy kod 2FA (6 cyfr)</label>
                                <button type="button" id="wmRefreshTotpBtn" onclick="refreshWebmailTotp()"
                                        class="hidden text-[11px] font-bold text-blue-600 hover:underline cursor-pointer">
                                    ↻ Wygeneruj nowy kod TOTP
                                </button>
                            </div>
                            <input type="text" id="wmCodeInput" inputmode="numeric" maxlength="12" placeholder="np. 123456" required
                                   class="w-full px-3 py-2.5 text-base font-mono font-extrabold tracking-widest text-center bg-white border border-emerald-400 text-slate-900 rounded-xl focus:ring-2 focus:ring-emerald-500 focus:outline-none">
                            <p id="wmTotpHint" class="hidden text-[11px] text-emerald-600 mt-1.5 font-semibold"></p>
                        </div>
                        <div class="flex justify-between items-center pt-2">
                            <button type="button" onclick="showWebmailStep(1)" class="px-3 py-2 rounded-xl text-xs font-bold text-slate-500 hover:bg-slate-100 cursor-pointer">← Wróć</button>
                            <button type="submit" id="wmStep2Btn" class="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold transition cursor-pointer">
                                ✅ Zaloguj (Zatwierdź kod 2FA)
                            </button>
                        </div>
                    </form>

                    <!-- KROK 3: SUKCES -->
                    <div id="wmStep3" class="hidden space-y-4">
                        <p class="text-xs text-slate-600 leading-relaxed">
                            Sesja Webmaila została potwierdzona, a adres IP serwera został odblokowany na 24 godziny. Możesz teraz pobrać wiadomości z raportami ZIP ze skrzynki.
                        </p>
                        <div class="flex justify-end gap-2">
                            <button type="button" onclick="closeWebmailAuthModal()" class="px-4 py-2 rounded-xl text-xs font-bold text-slate-600 hover:bg-slate-100 cursor-pointer">Zamknij</button>
                            <button type="button" onclick="syncAfterWebmailAuth()" class="px-4 py-2 rounded-xl bg-blue-600 hover:bg-blue-700 text-white text-xs font-bold transition cursor-pointer">
                                📥 Pobierz wiadomości teraz
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <script>
        let imapSyncInProgress = false;

        function closeImapProgress() {
            const panel = document.getElementById('imapProgressPanel');
            if (panel) panel.classList.add('hidden');
        }

        async function startImapSync(mode = 'all', accountId = 0, accountLabel = '') {
            if (imapSyncInProgress) {
                return;
            }
            imapSyncInProgress = true;

            const panel = document.getElementById('imapProgressPanel');
            const spinner = document.getElementById('imapProgressSpinner');
            const titleEl = document.getElementById('imapProgressTitle');
            const percentEl = document.getElementById('imapProgressPercent');
            const barEl = document.getElementById('imapProgressBar');
            const statusEl = document.getElementById('imapProgressStatusText');
            const scannedEl = document.getElementById('imapStatScanned');
            const importedEl = document.getElementById('imapStatImported');
            const duplicatesEl = document.getElementById('imapStatDuplicates');
            const errorsEl = document.getElementById('imapProgressErrors');
            const closeBtn = document.getElementById('imapProgressCloseBtn');
            const topBtn = document.getElementById('topSyncAllBtn');
            const topIcon = document.getElementById('topSyncIcon');

            if (panel) {
                panel.classList.remove('hidden', 'border-emerald-500', 'border-rose-500');
                panel.classList.add('border-blue-500/70');
            }
            if (spinner) spinner.classList.remove('hidden');
            if (closeBtn) closeBtn.classList.add('hidden');
            if (errorsEl) {
                errorsEl.classList.add('hidden');
                errorsEl.innerHTML = '';
            }
            if (titleEl) {
                titleEl.textContent = mode === 'single' && accountLabel
                    ? `Pobieranie wiadomości z konta: ${accountLabel}...`
                    : 'Pobieranie wiadomości ze skrzynek IMAP...';
            }
            if (percentEl) percentEl.textContent = '5%';
            if (barEl) {
                barEl.style.width = '5%';
                barEl.className = 'h-full bg-gradient-to-r from-blue-600 via-indigo-500 to-emerald-500 rounded-full transition-all duration-300 ease-out';
            }
            if (statusEl) statusEl.textContent = 'Inicjowanie połączenia z serwerem IMAP...';
            if (scannedEl) scannedEl.textContent = '0 / 0';
            if (importedEl) importedEl.textContent = '0';
            if (duplicatesEl) duplicatesEl.textContent = '0';
            if (topBtn) topBtn.disabled = true;
            if (topIcon) topIcon.classList.add('animate-spin');

            const url = mode === 'single'
                ? `mail_api.php?ajax_sync=single&account_id=${encodeURIComponent(accountId)}`
                : 'mail_api.php?ajax_sync=all';

            let finalSummary = null;

            try {
                const response = await fetch(url, {
                    method: 'GET',
                    headers: { 'Accept': 'application/x-ndjson' },
                    cache: 'no-store'
                });

                if (!response.ok || !response.body) {
                    throw new Error(`Błąd HTTP ${response.status} podczas połączenia z serwerem.`);
                }

                const reader = response.body.getReader();
                const decoder = new TextDecoder('utf-8');
                let buffer = '';

                while (true) {
                    const { value, done } = await reader.read();
                    if (done) break;
                    buffer += decoder.decode(value, { stream: true });

                    const lines = buffer.split('\n');
                    buffer = lines.pop() || '';

                    for (const line of lines) {
                        const trimmed = line.trim();
                        if (!trimmed) continue;

                        let ev;
                        try {
                            ev = JSON.parse(trimmed);
                        } catch (e) {
                            continue;
                        }

                        if (ev.type === 'progress') {
                            const accIdx = Math.max(1, Number(ev.account_index || 1));
                            const accTot = Math.max(1, Number(ev.account_total || 1));
                            const cur = Number(ev.current || 0);
                            const tot = Number(ev.total || 0);

                            let withinAcc = 0.1;
                            if (ev.stage === 'connecting') withinAcc = 0.12;
                            else if (ev.stage === 'searching') withinAcc = 0.25;
                            else if (ev.stage === 'fetching') {
                                withinAcc = tot > 0 ? (0.25 + 0.75 * (cur / tot)) : 0.9;
                            } else if (ev.stage === 'account_done') {
                                withinAcc = 1.0;
                            }

                            const overallPct = Math.min(99, Math.max(5, Math.round((((accIdx - 1) + withinAcc) / accTot) * 100)));

                            if (percentEl) percentEl.textContent = `${overallPct}%`;
                            if (barEl) barEl.style.width = `${overallPct}%`;
                            if (statusEl && ev.message) statusEl.textContent = ev.message;
                            if (scannedEl) scannedEl.textContent = tot > 0 ? `${cur} / ${tot}` : `${cur}`;
                            if (importedEl) importedEl.textContent = String(ev.imported ?? 0);
                            if (duplicatesEl) duplicatesEl.textContent = String(ev.duplicates ?? 0);
                        } else if (ev.type === 'done') {
                            finalSummary = ev;
                        }
                    }
                }

                if (buffer.trim()) {
                    try {
                        const lastEv = JSON.parse(buffer.trim());
                        if (lastEv.type === 'done') finalSummary = lastEv;
                    } catch (e) {}
                }

                if (spinner) spinner.classList.add('hidden');
                if (closeBtn) closeBtn.classList.remove('hidden');
                if (percentEl) percentEl.textContent = '100%';
                if (barEl) barEl.style.width = '100%';

                if (finalSummary) {
                    if (scannedEl) scannedEl.textContent = `${finalSummary.messages_scanned ?? 0}`;
                    if (importedEl) importedEl.textContent = String(finalSummary.imported ?? 0);
                    if (duplicatesEl) duplicatesEl.textContent = String(finalSummary.duplicates ?? 0);
                    if (statusEl) statusEl.textContent = finalSummary.message || 'Zakończono pobieranie.';

                    if (finalSummary.ok) {
                        if (titleEl) titleEl.textContent = '✅ Pobieranie raportów zakończone pomyślnie';
                        if (panel) {
                            panel.classList.remove('border-blue-500/70');
                            panel.classList.add('border-emerald-500');
                        }
                        if (barEl) {
                            barEl.className = 'h-full bg-emerald-500 rounded-full transition-all duration-300';
                        }
                    } else {
                        if (titleEl) titleEl.textContent = '⚠️ Synchronizacja zakończona z ostrzeżeniami / błędami';
                        if (panel) {
                            panel.classList.remove('border-blue-500/70');
                            panel.classList.add('border-rose-500');
                        }
                        if (barEl) {
                            barEl.className = 'h-full bg-rose-500 rounded-full transition-all duration-300';
                        }
                    }

                    if (Array.isArray(finalSummary.errors) && finalSummary.errors.length > 0 && errorsEl) {
                        errorsEl.classList.remove('hidden');
                        errorsEl.innerHTML = '<strong>Szczegóły błędów:</strong><ul class="list-disc list-inside mt-1">' +
                            finalSummary.errors.map(err => `<li>${String(err).replace(/</g, '&lt;')}</li>`).join('') +
                            '</ul>';
                    }

                    if (Number(finalSummary.imported || 0) > 0) {
                        if (statusEl) {
                            statusEl.textContent += ' Odświeżanie widoku raportów...';
                        }
                        setTimeout(() => {
                            window.location.reload();
                        }, 1400);
                    }
                }
            } catch (err) {
                if (spinner) spinner.classList.add('hidden');
                if (closeBtn) closeBtn.classList.remove('hidden');
                if (titleEl) titleEl.textContent = '❌ Błąd podczas pobierania poczty';
                if (statusEl) statusEl.textContent = err.message || 'Wystąpił nieoczekiwany błąd sieci.';
                if (panel) {
                    panel.classList.remove('border-blue-500/70');
                    panel.classList.add('border-rose-500');
                }
                if (barEl) {
                    barEl.style.width = '100%';
                    barEl.className = 'h-full bg-rose-500 rounded-full';
                }
            } finally {
                imapSyncInProgress = false;
                if (topBtn) topBtn.disabled = false;
                if (topIcon) topIcon.classList.remove('animate-spin');
            }
        }

        // =====================================================================
        // MODAL AUTORYZACJI WEBMAILA (ROUNDCUBE 2FA -> AUTORYZACJA IP NA 24H)
        // =====================================================================
        const wmState = {
            accountId: 0,
            accountName: '',
            sessionId: '',
            hasTotp: false
        };

        function openWebmailAuthModal(accountId, accountName, username, password, hasTotp, webmailUrl) {
            wmState.accountId = accountId;
            wmState.accountName = accountName || 'Konto pocztowe';
            wmState.sessionId = '';
            wmState.hasTotp = Boolean(hasTotp);

            const modal = document.getElementById('webmailAuthModal');
            const subEl = document.getElementById('wmAccountSubtitle');
            const urlEl = document.getElementById('wmUrlInput');
            const userEl = document.getElementById('wmUserInput');
            const passEl = document.getElementById('wmPassInput');
            const codeEl = document.getElementById('wmCodeInput');

            if (subEl) subEl.textContent = wmState.accountName;
            if (urlEl) urlEl.value = (webmailUrl || '').trim();
            if (userEl) userEl.value = username || '';
            if (passEl) {
                passEl.value = password || '';
                passEl.type = 'password';
            }
            if (codeEl) codeEl.value = '';

            setWebmailAlert('', '');
            showWebmailStep(1);

            if (modal) {
                modal.classList.remove('hidden');
                modal.classList.add('flex');
            }
        }

        function closeWebmailAuthModal() {
            const modal = document.getElementById('webmailAuthModal');
            if (modal) {
                modal.classList.add('hidden');
                modal.classList.remove('flex');
            }
        }

        function toggleWmPasswordVisibility() {
            const passEl = document.getElementById('wmPassInput');
            if (!passEl) return;
            passEl.type = passEl.type === 'password' ? 'text' : 'password';
        }

        function showWebmailStep(step) {
            const s1 = document.getElementById('wmStep1');
            const s2 = document.getElementById('wmStep2');
            const s3 = document.getElementById('wmStep3');
            if (s1) s1.classList.toggle('hidden', step !== 1);
            if (s2) s2.classList.toggle('hidden', step !== 2);
            if (s3) s3.classList.toggle('hidden', step !== 3);
        }

        function setWebmailAlert(type, msg) {
            const box = document.getElementById('wmAlertBox');
            if (!box) return;
            if (!msg) {
                box.classList.add('hidden');
                box.textContent = '';
                return;
            }
            box.classList.remove('hidden', 'bg-rose-50', 'border-rose-200', 'text-rose-700', 'bg-emerald-50', 'border-emerald-200', 'text-emerald-700');
            if (type === 'error') {
                box.classList.add('bg-rose-50', 'border-rose-200', 'text-rose-700');
            } else {
                box.classList.add('bg-emerald-50', 'border-emerald-200', 'text-emerald-700');
            }
            box.textContent = msg;
        }

        function markWebmailButtonsAuthorized(accountId) {
            const redClasses = ['bg-rose-600', 'hover:bg-rose-700', 'text-white', 'border-rose-600', 'shadow-sm', 'shadow-rose-500/20'];
            const greenClasses = ['bg-emerald-500/15', 'backdrop-blur-md', 'hover:bg-emerald-500/25', 'text-emerald-700', 'border-emerald-400/60', 'shadow-sm', 'shadow-emerald-500/10', 'ring-1', 'ring-emerald-400/30'];
            document.querySelectorAll(`[data-wm-account-btn="${accountId}"]`).forEach(btn => {
                btn.classList.remove(...redClasses);
                btn.classList.add(...greenClasses);
                btn.title = 'Autoryzacja MFA / Webmail aktywna (< 24h dla bieżącego IP serwera)';
            });
            document.querySelectorAll(`[data-wm-dot="${accountId}"]`).forEach(dot => {
                dot.classList.remove('bg-white');
                dot.classList.add('bg-emerald-500', 'animate-pulse');
            });
        }

        async function parseJsonSafe(res) {
            const raw = await res.text();
            try {
                return JSON.parse(raw);
            } catch (_) {
                const clean = raw.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
                throw new Error(clean ? 'Nieprawidłowa odpowiedź serwera: ' + clean.slice(0, 220) : 'Pusta odpowiedź serwera.');
            }
        }

        async function submitWebmailStep1(e) {
            if (e) e.preventDefault();
            const btn = document.getElementById('wmStep1Btn');
            const urlEl = document.getElementById('wmUrlInput');
            const userEl = document.getElementById('wmUserInput');
            const passEl = document.getElementById('wmPassInput');

            setWebmailAlert('', '');
            if (btn) {
                btn.disabled = true;
                btn.textContent = '⏳ Logowanie do Webmaila...';
            }

            try {
                const res = await fetch('mail_api.php?ajax_webmail_auth=step1', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        account_id: wmState.accountId,
                        webmail_url: urlEl ? urlEl.value.trim() : '',
                        username: userEl ? userEl.value : '',
                        password: passEl ? passEl.value : ''
                    })
                });
                const data = await parseJsonSafe(res);

                if (data.status === 'authenticated') {
                    markWebmailButtonsAuthorized(wmState.accountId);
                    setWebmailAlert('success', data.message || 'Zalogowano pomyślnie!');
                    showWebmailStep(3);
                } else if (data.status === 'needs_2fa') {
                    wmState.sessionId = data.session_id || '';
                    wmState.hasTotp = Boolean(data.has_totp_secret);
                    const codeEl = document.getElementById('wmCodeInput');
                    const totpHintEl = document.getElementById('wmTotpHint');
                    const refreshBtn = document.getElementById('wmRefreshTotpBtn');

                    if (codeEl) {
                        codeEl.value = data.generated_code || '';
                        codeEl.focus();
                    }
                    if (totpHintEl) {
                        if (data.generated_code) {
                            totpHintEl.textContent = `Kod wygenerowany automatycznie z klucza TOTP (ważny jeszcze ok. ${data.remaining_seconds || 30} s).`;
                            totpHintEl.classList.remove('hidden');
                        } else {
                            totpHintEl.classList.add('hidden');
                        }
                    }
                    if (refreshBtn) {
                        refreshBtn.classList.toggle('hidden', !wmState.hasTotp);
                    }
                    showWebmailStep(2);
                } else {
                    setWebmailAlert('error', data.message || 'Nie udało się zalogować do Webmaila.');
                }
            } catch (err) {
                setWebmailAlert('error', err.message || 'Błąd sieci podczas łączenia z Webmailem.');
            } finally {
                if (btn) {
                    btn.disabled = false;
                    btn.textContent = '🔐 Zaloguj do Webmaila';
                }
            }
        }

        async function submitWebmailStep2(e) {
            if (e) e.preventDefault();
            const btn = document.getElementById('wmStep2Btn');
            const codeEl = document.getElementById('wmCodeInput');

            setWebmailAlert('', '');
            if (btn) {
                btn.disabled = true;
                btn.textContent = '⏳ Weryfikacja kodu 2FA...';
            }

            try {
                const res = await fetch('mail_api.php?ajax_webmail_auth=step2', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        account_id: wmState.accountId,
                        session_id: wmState.sessionId,
                        code: codeEl ? codeEl.value : ''
                    })
                });
                const data = await parseJsonSafe(res);

                if (data.status === 'authenticated') {
                    markWebmailButtonsAuthorized(wmState.accountId);
                    setWebmailAlert('success', data.message || 'Zalogowano pomyślnie przez 2FA!');
                    showWebmailStep(3);
                } else {
                    setWebmailAlert('error', data.message || 'Kod 2FA został odrzucony.');
                    if (!data.can_retry_2fa) {
                        showWebmailStep(1);
                    }
                }
            } catch (err) {
                setWebmailAlert('error', err.message || 'Błąd sieci podczas weryfikacji 2FA.');
            } finally {
                if (btn) {
                    btn.disabled = false;
                    btn.textContent = '✅ Zaloguj (Zatwierdź kod 2FA)';
                }
            }
        }

        async function refreshWebmailTotp() {
            const codeEl = document.getElementById('wmCodeInput');
            const totpHintEl = document.getElementById('wmTotpHint');
            try {
                const res = await fetch('mail_api.php?ajax_webmail_auth=refresh_totp', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ account_id: wmState.accountId })
                });
                const data = await parseJsonSafe(res);
                if (data.ok && codeEl) {
                    codeEl.value = data.code || '';
                    if (totpHintEl) {
                        totpHintEl.textContent = `Odświeżono kod TOTP (ważny jeszcze ok. ${data.remaining_seconds || 30} s).`;
                        totpHintEl.classList.remove('hidden');
                    }
                } else {
                    setWebmailAlert('error', data.message || 'Nie udało się wygenerować kodu.');
                }
            } catch (err) {
                setWebmailAlert('error', err.message || 'Błąd odświeżania kodu TOTP.');
            }
        }

        function syncAfterWebmailAuth() {
            const accId = wmState.accountId;
            const accName = wmState.accountName;
            closeWebmailAuthModal();
            if (typeof startImapSync === 'function' && accId > 0) {
                startImapSync('single', accId, accName);
            }
        }
        </script>
        <?php
    }
}
