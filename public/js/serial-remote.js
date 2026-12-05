(() => {
    'use strict';

    const page = document.querySelector('.sc-remote');
    if (!page) return;

    const paths = {
        network: 'M3 7h3m5 0h10M6 4v6h5V4zM3 17h10m5 0h3m-8-3v6h5v-6z',
        add: 'M12 5v14M5 12h14',
        edit: 'm14 5 5 5M3 21l5-1 13-13a2 2 0 0 0-5-5L3 15z',
        copy: 'M8 8h12v13H8zM16 5V3H4v13h1'
    };
    for (const control of page.querySelectorAll('[data-sc-icon]')) {
        const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        svg.setAttribute('class', 'sc-icon');
        svg.setAttribute('width', '16');
        svg.setAttribute('height', '16');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('fill', 'none');
        svg.setAttribute('stroke', 'currentColor');
        svg.setAttribute('stroke-width', '1.6');
        svg.setAttribute('stroke-linecap', 'round');
        svg.setAttribute('stroke-linejoin', 'round');
        const path = document.createElementNS(svg.namespaceURI, 'path');
        path.setAttribute('d', paths[control.dataset.scIcon]);
        svg.append(path);
        control.prepend(svg);
    }

    function syncPort(form) {
        const fields = form.elements;
        const ssh = fields.protocol.value === 'ssh';
        const auth = form.querySelector('[data-sc-auth]');
        auth.hidden = !ssh;
        auth.disabled = !ssh;
        form.querySelector('[data-sc-raw]').hidden = ssh;
        if (fields.keep_password) {
            const sameCable = fields.adapter.value === fields.saved_adapter.value;
            form.querySelector('[data-sc-keep]').hidden = !sameCable;
            fields.keep_password.disabled = !sameCable || fields.password.value !== '';
        }
    }

    for (const form of page.querySelectorAll('[data-sc-port-form]')) {
        syncPort(form);
        form.addEventListener('input', () => syncPort(form));
        form.addEventListener('change', () => syncPort(form));
    }
    for (const inherited of page.querySelectorAll('[data-sc-inherited]')) {
        const select = inherited.form.elements.bind;
        const sync = () => { inherited.disabled = select.value !== inherited.dataset.scInherited; };
        select.addEventListener('change', sync);
        inherited.form.addEventListener('reset', () => queueMicrotask(sync));
        sync();
    }

    function openEditor(dialog) {
        dialog.showModal();
        dialog.querySelector('select, input:not([type="hidden"]), textarea')?.focus();
    }
    for (const dialog of page.querySelectorAll('dialog.sc-sheet')) {
        if (typeof dialog.showModal !== 'function') continue;
        dialog.addEventListener('close', () => {
            for (const form of dialog.querySelectorAll('form')) {
                form.reset();
                if (form.hasAttribute('data-sc-port-form')) syncPort(form);
            }
            for (const disclosure of dialog.querySelectorAll('details[open]')) disclosure.open = false;
            const url = new URL(location.href);
            if (url.searchParams.get('edit') === dialog.id.slice(3)) {
                url.searchParams.delete('edit');
                history.replaceState(null, '', url);
            }
            page.querySelector('[aria-controls="' + dialog.id + '"]')?.focus();
        });
        if (dialog.open) {
            dialog.removeAttribute('open');
            openEditor(dialog);
        }
    }

    async function copyCommand(button) {
        const command = button.closest('.sc-command-line').querySelector('code');
        let copied = false;
        try {
            await navigator.clipboard.writeText(command.textContent);
            copied = true;
        } catch {
            const range = document.createRange();
            range.selectNodeContents(command);
            const selection = window.getSelection();
            selection.removeAllRanges();
            selection.addRange(range);
            try { copied = document.execCommand('copy'); } catch { /* Leave the command selected for manual copy. */ }
        }
        page.querySelector('[data-sc-copy-status]').textContent = copied ? 'Copied to clipboard.' : 'Command selected. Use your device’s Copy action.';
        if (copied) {
            button.lastChild.textContent = 'Copied';
            window.setTimeout(() => { button.lastChild.textContent = 'Copy'; }, 1800);
        }
    }
    page.addEventListener('click', event => {
        const copy = event.target.closest('.sc-copy');
        if (copy) {
            copyCommand(copy);
            return;
        }
        const link = event.target.closest('a');
        if (!link || event.button !== 0 || event.ctrlKey || event.shiftKey || event.altKey || event.metaKey) return;
        const dialog = link.hasAttribute('data-sc-close') ? link.closest('dialog') : document.getElementById(link.getAttribute('aria-controls'));
        if (!dialog || typeof dialog.showModal !== 'function') return;
        event.preventDefault();
        if (dialog.open) dialog.close();
        else openEditor(dialog);
    });

    page.addEventListener('submit', event => {
        const form = event.target;
        const enabled = form.elements.enabled;
        if (form.getAttribute('aria-busy') === 'true' ||
            (enabled?.defaultChecked && !enabled.checked && !window.confirm('Disable remote console access and close active sessions?'))) {
            event.preventDefault();
            return;
        }
        form.setAttribute('aria-busy', 'true');
    });
    window.addEventListener('pageshow', () => {
        for (const form of page.querySelectorAll('form[aria-busy]')) form.removeAttribute('aria-busy');
    });
})();
