(() => {
    const form = document.querySelector('[data-statement-selection]');
    if (!form) return;

    const all = form.querySelector('[data-select-all]');
    const rows = [...form.querySelectorAll('input[name="customers[]"]')];
    const actions = form.querySelectorAll('[data-needs-selection]');
    const count = form.querySelector('[data-selection-count]');

    function updateSelection() {
        const selected = rows.filter(row => row.checked).length;
        all.checked = selected === rows.length;
        all.indeterminate = selected > 0 && selected < rows.length;
        count.textContent = `${selected} of ${rows.length} selected`;
        actions.forEach(action => { action.disabled = selected === 0; });
    }

    form.addEventListener('change', event => {
        if (event.target === all) {
            rows.forEach(row => { row.checked = all.checked; });
        }
        updateSelection();
    });

    form.addEventListener('formdata', event => {
        if (all.checked || event.formData.get('selection') === 'all') {
            event.formData.set('selection', 'all');
            event.formData.delete('customers[]');
        }
    });

    form.querySelector('[data-select-all-label]').hidden = false;
    count.hidden = false;
    updateSelection();
})();
