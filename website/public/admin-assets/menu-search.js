(() => {
    const dialog = document.querySelector('#admin-menu-search');
    if (!dialog) return;

    const trigger = document.querySelector('#open-admin-menu-search');
    const input = dialog.querySelector('input');
    const list = dialog.querySelector('ul');
    const empty = dialog.querySelector('[data-menu-search-empty]');
    const documentReport = dialog.dataset.documentReport;
    const entries = Array.from(document.querySelectorAll('.primary-nav .nav-menu a[href]'), link => ({
        label: link.textContent.trim(),
        group: link.closest('details')?.querySelector('summary span')?.textContent.trim() ?? '',
        href: link.href,
        target: link.target,
    }));
    let opener;

    let searchTimer;
    let generation = 0;
    let pendingSearch;
    function fetchCustomers(query, version) {
        const url = new URL(dialog.dataset.customerSearch);
        url.searchParams.set('q', query);
        return fetch(url, {headers: {Accept: 'application/json'}})
            .then(response => response.ok ? response.json() : [])
            .then(customers => {
                if (version === generation && dialog.open && input.value.trim() === query) render(customers);
            })
            .catch(() => {}); // Menu and document links still work if lookup fails.
    }
    function startSearch(query, version) {
        clearTimeout(searchTimer);
        return pendingSearch ??= fetchCustomers(query, version);
    }
    function render(customers = []) {
        const query = input.value.trim();
        const terms = query.toLocaleLowerCase().split(/\s+/).filter(Boolean);
        const matches = entries.filter(({ label, group }) => terms.every(term => `${label} ${group}`.toLocaleLowerCase().includes(term)));
        if (documentReport && query) {
            const url = new URL(documentReport);
            url.searchParams.set('document_number', query);
            const documentLink = { label: `Find document “${query}”`, group: 'Accounting Reports', href: url.href };
            if (/\d/.test(query)) matches.unshift(documentLink);
            else matches.push(documentLink);
        }
        matches.unshift(...customers);
        list.replaceChildren(...matches.map(({ label, group, href, target }) => {
            const row = document.createElement('li');
            const link = document.createElement('a');
            link.href = href;
            link.textContent = label;
            if (target) {
                link.target = target;
                link.rel = 'noopener noreferrer';
            }
            if (group) {
                const context = document.createElement('small');
                context.textContent = group;
                link.append(context);
            }
            row.append(link);
            return row;
        }));
        empty.hidden = matches.length > 0;
    }

    function open() {
        if (document.querySelector('dialog[open], .modal.show')) return;
        clearTimeout(searchTimer);
        generation++;
        pendingSearch = null;
        opener = document.activeElement;
        input.value = '';
        render();
        dialog.showModal();
        input.focus();
    }

    trigger.addEventListener('click', open);
    dialog.querySelector('[data-menu-search-close]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('close', () => opener?.focus());
    input.addEventListener('input', () => {
        clearTimeout(searchTimer);
        pendingSearch = null;
        const version = ++generation;
        const query = input.value.trim();
        render();
        if (!query || !dialog.dataset.customerSearch) return;
        searchTimer = setTimeout(() => startSearch(query, version), 100);
    });
    input.addEventListener('keydown', async event => {
        if (event.isComposing) return;
        const first = list.querySelector('a');
        if (event.key === 'ArrowDown' && first) {
            event.preventDefault();
            first.focus();
        } else if (event.key === 'Enter' && input.value.trim()) {
            event.preventDefault();
            const query = input.value.trim(), version = generation;
            if (dialog.dataset.customerSearch) await startSearch(query, version);
            if (dialog.open && generation === version && document.activeElement === input) list.querySelector('a')?.click();
        }
    });

    document.addEventListener('keydown', event => {
        const shortcut = event.key === '*' || (event.key === '8' && (documentReport || dialog.dataset.customerSearch));
        if (!shortcut || event.defaultPrevented || event.repeat || event.isComposing || event.ctrlKey || event.altKey || event.metaKey) return;
        if (event.target.isContentEditable || event.target.closest?.('input, textarea, select, [role="textbox"], [role="combobox"]')) return;
        open();
        if (dialog.open) event.preventDefault();
    });
})();
