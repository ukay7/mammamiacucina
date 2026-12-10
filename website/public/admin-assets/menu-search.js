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

    function render() {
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
        opener = document.activeElement;
        input.value = '';
        render();
        dialog.showModal();
        input.focus();
    }

    trigger.addEventListener('click', open);
    dialog.querySelector('[data-menu-search-close]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('close', () => opener?.focus());
    input.addEventListener('input', render);
    input.addEventListener('keydown', event => {
        if (event.isComposing) return;
        const first = list.querySelector('a');
        if (!first) return;
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            first.focus();
        } else if (event.key === 'Enter' && input.value.trim()) {
            event.preventDefault();
            first.click();
        }
    });

    document.addEventListener('keydown', event => {
        const shortcut = event.key === '*' || (event.key === '8' && documentReport);
        if (!shortcut || event.defaultPrevented || event.repeat || event.isComposing || event.ctrlKey || event.altKey || event.metaKey) return;
        if (event.target.isContentEditable || event.target.closest?.('input, textarea, select, [role="textbox"], [role="combobox"]')) return;
        open();
        if (dialog.open) event.preventDefault();
    });
})();
