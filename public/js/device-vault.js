(() => {
    'use strict';
    const bytes = text => new TextEncoder().encode(text);
    const base64 = data => btoa(String.fromCharCode(...new Uint8Array(data)));

    async function seal(spki, nonce, action, password, repeat) {
        const label = bytes('cmprovision/switch-vault/v1/' + nonce + '/' + action);
        const publicKey = await crypto.subtle.importKey('spki', Uint8Array.from(atob(spki), x => x.charCodeAt(0)),
            {name: 'RSA-OAEP', hash: 'SHA-256'}, false, ['wrapKey']);
        const key = await crypto.subtle.generateKey({name: 'AES-GCM', length: 256}, true, ['encrypt']);
        const iv = crypto.getRandomValues(new Uint8Array(12));
        const box = await crypto.subtle.encrypt({name: 'AES-GCM', iv, additionalData: label}, key,
            bytes(JSON.stringify({password, repeat})));
        const wrapped = await crypto.subtle.wrapKey('raw', key, publicKey, {name: 'RSA-OAEP', label});
        return {nonce, iv: base64(iv), key: base64(wrapped), box: base64(box)};
    }

    if (typeof module !== 'undefined') module.exports = {seal};
    if (typeof document === 'undefined') return;
    const byId = id => document.getElementById(id);
    const page = byId('switch-accounts');
    if (!page) return;
    const secure = window.isSecureContext && Boolean(window.crypto?.subtle);
    const secureMessage = 'Open the trusted HTTPS management address to encrypt passwords.';
    const openers = new WeakMap();
    let pending = null;
    let posted = false;

    function error(message, dialog) {
        const output = dialog?.querySelector('[data-vault-error]') || byId('vault-browser-error');
        output.textContent = message;
        output.hidden = false;
    }

    function removalButton(button, data) {
        button.hidden = !data.id;
        button.dataset.id = data.id || '';
        button.dataset.label = data.label || '';
    }

    function prepareAccount(data) {
        const form = byId('vault-account-form');
        form.reset();
        const editing = Boolean(data.id);
        const currentDefault = data.default === '1';
        form.elements.namedItem('id').value = data.id || '';
        form.elements.namedItem('id').disabled = !editing;
        form.elements.namedItem('label').value = data.label || '';
        form.elements.namedItem('username').value = data.username || '';
        form.elements.namedItem('default').disabled = currentDefault;
        form.querySelector('[data-password]').required = !editing;
        byId('vault-password-label').textContent = editing ? 'Replace password (optional)' : 'Device password';
        byId('vault-account-title').textContent = editing ? 'Edit account' : 'Add account';
        byId('vault-account-default').hidden = currentDefault;
        byId('vault-is-default').hidden = !currentDefault;
        const resume = byId('vault-resume');
        resume.elements.namedItem('id').value = data.id || '';
        resume.hidden = data.paused !== '1';
        const remove = byId('vault-account-remove');
        removalButton(remove, data);
        remove.disabled = data.inUse === '1';
        byId('vault-account-in-use').hidden = !remove.disabled;
    }

    function prepareEnrol(data) {
        const form = byId('vault-enrol-form');
        form.reset();
        const editing = Boolean(data.id);
        const select = form.querySelector('select[name="id"]');
        const fixed = form.querySelector('input[name="id"]');
        select.disabled = editing;
        select.closest('label').hidden = editing;
        fixed.disabled = !editing;
        fixed.value = data.id || '';
        byId('vault-enrol-title').textContent = editing ? 'Edit enrolment' : 'Enrol switch';
        const identity = byId('vault-enrol-switch');
        identity.hidden = !editing;
        byId('vault-enrol-history').hidden = !editing;
        if (editing) {
            identity.textContent = data.label === data.address ? data.label : data.label + ' · ' + data.address;
            form.elements.namedItem('profile').value = data.profile;
            form.elements.namedItem('port').value = data.port;
            form.elements.namedItem('username').value = data.username;
        }
        form.elements.namedItem('pin').toggleAttribute('data-vault-focus', editing);
        removalButton(byId('vault-enrol-remove'), data);
    }

    function prepareRemoval(data) {
        const form = byId('vault-remove-form');
        const account = data.kind === 'account';
        const label = account ? 'Remove account' : 'Remove enrolment';
        form.action = account ? form.dataset.accountAction : form.dataset.enrolmentAction;
        form.elements.namedItem('id').value = data.id;
        byId('vault-remove-title').textContent = label + '?';
        byId('vault-remove-description').textContent = account
            ? 'Remove “' + data.label + '” and its saved device password?'
            : 'Stop scheduled SSH inventory for “' + data.label + '” and remove its saved host key and inventory record?';
        byId('vault-remove-submit').textContent = label;
    }

    function cancelSeal(dialog) {
        if (pending?.dialog !== dialog) return;
        pending.button.disabled = false;
        pending = null;
    }

    page.addEventListener('submit', event => {
        if (event.target.hasAttribute('data-seal')) return;
        if (posted || pending) event.preventDefault();
        else posted = true;
    });

    page.addEventListener('click', event => {
        const button = event.target.closest('button');
        if (!button) return;
        if (button.hasAttribute('data-vault-close')) {
            const dialog = button.closest('dialog');
            cancelSeal(dialog);
            dialog.close();
            return;
        }
        if (!button.dataset.vaultOpen) return;
        event.preventDefault();
        if (posted) return;
        if (pending) cancelSeal(pending.dialog);
        const dialog = byId(button.dataset.vaultOpen);
        if (dialog.id === 'vault-account') prepareAccount(button.dataset);
        if (dialog.id === 'vault-enrol') prepareEnrol(button.dataset);
        if (dialog.id === 'vault-remove') prepareRemoval(button.dataset);
        openers.set(dialog, button);
        dialog.showModal();
        (dialog.querySelector('[data-vault-focus]:not(:disabled)') || dialog.querySelector('h2')).focus();
        if (!secure && dialog.querySelector('[data-seal]')) error(secureMessage, dialog);
    });

    for (const dialog of page.querySelectorAll('dialog')) {
        dialog.addEventListener('cancel', () => cancelSeal(dialog));
        dialog.addEventListener('close', () => {
            if (dialog.open) return;
            for (const field of dialog.querySelectorAll('input[type="password"]')) field.value = '';
            const notice = dialog.querySelector('[data-vault-error]');
            if (notice) notice.hidden = true;
            cancelSeal(dialog);
            openers.get(dialog)?.focus();
        });
        dialog.addEventListener('click', event => {
            if (event.target !== dialog) return;
            const box = dialog.getBoundingClientRect();
            if (event.clientX < box.left || event.clientX > box.right || event.clientY < box.top || event.clientY > box.bottom) {
                cancelSeal(dialog);
                dialog.close();
            }
        });
    }

    if (!secure) { error(secureMessage); return; }
    for (const form of page.querySelectorAll('form[data-seal]')) {
        const dialog = form.closest('dialog');
        const button = dialog.querySelector('[data-seal-submit]');
        button.disabled = false;
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (posted || pending || button.disabled) return;
            const password = form.querySelector('[data-password]');
            const repeat = form.querySelector('[data-repeat]');
            if (repeat && password.value !== repeat.value) {
                error('Master passphrases differ.', dialog);
                repeat.focus();
                return;
            }
            const submission = {dialog, button};
            pending = submission;
            button.disabled = true;
            try {
                if (password.value) {
                    const envelope = await seal(page.dataset.spki, page.dataset.nonce, form.dataset.seal, password.value, repeat?.value);
                    if (pending !== submission || !dialog.open) return;
                    const field = document.createElement('input');
                    field.type = 'hidden'; field.name = 'envelope'; field.value = JSON.stringify(envelope);
                    form.append(field);
                }
                password.value = '';
                if (repeat) repeat.value = '';
                form.submit();
                posted = true;
            } catch {
                if (pending === submission && dialog.open) {
                    error('Could not encrypt this form. Reload the page and try again.', dialog);
                }
            } finally {
                if (pending === submission && !posted) {
                    form.querySelector('input[name="envelope"]')?.remove();
                    button.disabled = false;
                    pending = null;
                }
            }
        });
    }
})();
