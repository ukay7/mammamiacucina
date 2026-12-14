(() => {
    const vault = document.querySelector('[data-password-vault]');
    if (!vault) return;

    const clearReveal = bindReveal(vault.querySelector('[data-vault-reveal-panel]'));
    const countdown = vault.querySelector('[data-vault-countdown]');
    const remainingSeconds = Number(vault.dataset.vaultExpires) - Number(vault.dataset.vaultNow);
    const expiresAt = Date.now() + Math.max(0, remainingSeconds) * 1000;
    let leavingVault = false;

    function clearPage() {
        clearReveal();
        vault.querySelectorAll('input[type="password"]').forEach(input => { input.value = ''; });
        vault.hidden = true;
    }

    function returnToVault() {
        if (leavingVault) return;
        leavingVault = true;
        clearPage();
        window.location.replace(vault.dataset.vaultHome);
    }

    function showRemainingTime() {
        const seconds = Math.ceil((expiresAt - Date.now()) / 1000);
        if (seconds <= 0) {
            returnToVault();
            return;
        }
        const minutes = Math.floor(seconds / 60);
        countdown.textContent = `Locks in ${minutes}:${String(seconds % 60).padStart(2, '0')}`;
    }

    if (countdown) {
        showRemainingTime();
        window.setInterval(showRemainingTime, 1000);
    }

    vault.querySelector('[data-vault-lock]')?.addEventListener('submit', clearPage);
    window.addEventListener('pagehide', clearPage);
    window.addEventListener('pageshow', event => {
        if (!event.persisted) return;
        if (vault.querySelector('[data-recovery-key]')) returnToVault();
        else window.location.reload();
    });
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) clearReveal();
        else if (countdown) showRemainingTime();
    });

    const search = vault.querySelector('[data-vault-search]');
    if (search) {
        const rows = [...vault.querySelectorAll('[data-vault-row]')].map(row => ({
            row,
            terms: [...row.cells].map(cell => cell.textContent.trim()).join(' ').toLocaleLowerCase(),
        }));
        const noMatches = vault.querySelector('[data-vault-no-results]');
        vault.querySelector('[data-vault-search-field]').hidden = false;
        search.addEventListener('input', () => {
            const query = search.value.trim().toLocaleLowerCase();
            for (const item of rows) item.row.hidden = !item.terms.includes(query);
            noMatches.hidden = rows.some(item => !item.row.hidden);
        });
    }

    function bindReveal(panel) {
        if (!panel) return () => {};

        const mask = panel.querySelector('[data-vault-mask]');
        const value = panel.querySelector('[data-vault-value]');
        const reveal = panel.querySelector('[data-vault-reveal]');
        const hide = panel.querySelector('[data-vault-hide]');
        const copy = panel.querySelector('[data-vault-copy]');
        const status = panel.querySelector('[data-vault-reveal-status]');
        let pendingRequest;
        let hideTimer;

        function conceal() {
            window.clearTimeout(hideTimer);
            pendingRequest?.abort();
            pendingRequest = undefined;
            value.textContent = '';
            value.hidden = true;
            mask.hidden = false;
            hide.hidden = true;
            copy.hidden = true;
            reveal.hidden = false;
            reveal.disabled = false;
            status.textContent = '';
        }

        reveal.addEventListener('click', async () => {
            const request = new AbortController();
            pendingRequest = request;
            reveal.disabled = true;
            status.textContent = '';
            try {
                const csrf = vault.querySelector('[data-vault-entry-form] input[name="_token"]').value;
                const response = await fetch(reveal.dataset.vaultReveal, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                    credentials: 'same-origin',
                    cache: 'no-store',
                    signal: request.signal,
                });
                if (pendingRequest !== request) return;
                if (response.redirected || [401, 403, 419, 423].includes(response.status)) {
                    returnToVault();
                    return;
                }
                if (!response.ok) throw new Error('Reveal request failed');
                const result = await response.json();
                if (pendingRequest !== request || document.hidden) return;
                if (typeof result.password !== 'string') throw new Error('Invalid reveal response');

                value.textContent = result.password;
                value.hidden = false;
                mask.hidden = true;
                reveal.hidden = true;
                hide.hidden = false;
                copy.hidden = !window.isSecureContext || !navigator.clipboard?.writeText;
                hide.focus();
                status.textContent = 'Password shown for 30 seconds.';
                hideTimer = window.setTimeout(conceal, 30000);
            } catch {
                if (!request.signal.aborted) status.textContent = 'Could not reveal the password. Try again.';
            } finally {
                if (pendingRequest === request) {
                    pendingRequest = undefined;
                    reveal.disabled = false;
                }
            }
        });

        hide.addEventListener('click', () => {
            conceal();
            reveal.focus();
        });

        copy.addEventListener('click', async () => {
            if (value.hidden) return;
            try {
                await navigator.clipboard.writeText(value.textContent);
                if (!value.hidden) status.textContent = 'Password copied.';
            } catch {
                if (!value.hidden) status.textContent = 'Could not copy the password.';
            }
        });

        return conceal;
    }
})();
