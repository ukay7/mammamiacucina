(() => {
    'use strict';
    const root = document.getElementById('helcim-checkout');
    if (!root) return;
    const button = document.getElementById('helcim-pay-button');
    const message = document.getElementById('card-payment-message');
    const token = root.dataset.checkoutToken;
    const frameId = 'helcimPayIframe';
    let checkoutSource = null;
    let confirming = false;

    function closeCheckout() {
        const frame = document.getElementById(frameId);
        checkoutSource = null;
        if (!frame) return;
        try {
            window.removeHelcimPayIframe?.();
        } catch (_) {
            // Still remove the frame if SDK cleanup fails.
        }
        frame.remove();
    }

    function openCheckout() {
        if (confirming || document.getElementById(frameId)) return;
        if (typeof window.appendHelcimPayIframe !== 'function') {
            message.textContent = 'Secure payment could not load. Reload this page to try again.';
            return;
        }
        button.disabled = true;
        try {
            window.appendHelcimPayIframe(token, true);
            const frame = document.getElementById(frameId);
            if (!(frame instanceof HTMLIFrameElement) || !frame.contentWindow) throw new Error('Missing checkout frame');
            checkoutSource = frame.contentWindow;
            // Helcim uses 998, below the fixed customer portal sidebar on mobile.
            if (root.closest('.mmc-admin')) frame.style.zIndex = '1200';
            message.textContent = 'Enter your card details in Helcim’s secure payment window.';
        } catch (_) {
            closeCheckout();
            button.disabled = false;
            message.textContent = 'The secure payment window could not open. Try again or check your payment status below.';
        }
    }

    button.addEventListener('click', openCheckout);
    window.addEventListener('message', async (event) => {
        if (event.origin !== 'https://secure.helcim.app' || !checkoutSource || event.source !== checkoutSource ||
            event.data?.eventName !== 'helcim-pay-js-' + token) return;
        if (event.data.eventStatus === 'ABORTED') {
            if (!confirming) {
                message.textContent = 'Card payment was declined. Check your details in the secure window or check payment status below.';
            }
            return;
        }
        if (event.data.eventStatus === 'HIDE') {
            closeCheckout();
            if (!confirming) {
                button.disabled = false;
                message.textContent = 'The payment window closed. You can reopen it or check your payment status below.';
            }
            return;
        }
        if (event.data.eventStatus !== 'SUCCESS' || confirming) return;
        confirming = true;
        button.disabled = true;
        message.textContent = 'Confirming your payment. Please do not pay again.';
        try {
            let payload = event.data.eventMessage;
            if (typeof payload === 'string') payload = JSON.parse(payload);
            // Support both documented response envelopes. Only the transaction ID goes to our server.
            const data = payload?.data?.data ?? payload?.data ?? payload;
            const transaction = String(data?.transactionId ?? '');
            if (!/^\d{1,20}$/.test(transaction)) throw new Error('Pending confirmation');
            const response = await fetch(root.dataset.confirmUrl, {
                method: 'POST', credentials: 'same-origin',
                headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': root.dataset.csrf},
                body: JSON.stringify({transaction_id: transaction})
            });
            const result = await response.json();
            if (!response.ok || !result.paid || !result.redirect) throw new Error('Pending confirmation');
            window.location.assign(result.redirect);
        } catch (_) {
            message.textContent = 'Your payment confirmation is pending. Do not pay again. Use Check payment status below.';
            closeCheckout();
        }
    });
    if (root.hasAttribute('data-open-on-load')) openCheckout();
})();
