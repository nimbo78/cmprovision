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
    const page = document.getElementById('switch-accounts');
    const failure = document.getElementById('vault-browser-error');
    function error(message) { failure.textContent = message; failure.hidden = false; }
    if (!window.isSecureContext || !window.crypto?.subtle) {
        error('Open the trusted HTTPS management address to encrypt passwords.');
        return;
    }
    for (const form of page.querySelectorAll('form[data-seal]')) {
        const button = form.querySelector('button');
        button.disabled = false;
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (button.disabled) return;
            const password = form.querySelector('[data-password]');
            const repeat = form.querySelector('[data-repeat]');
            if (repeat && password.value !== repeat.value) { error('Master passphrases differ.'); return; }
            button.disabled = true;
            try {
                if (password.value) {
                    const envelope = await seal(page.dataset.spki, page.dataset.nonce, form.dataset.seal, password.value, repeat?.value);
                    const field = document.createElement('input');
                    field.type = 'hidden'; field.name = 'envelope'; field.value = JSON.stringify(envelope);
                    form.append(field);
                }
                password.value = '';
                if (repeat) repeat.value = '';
                form.submit();
            } catch {
                error('Could not encrypt this form. Reload the page and try again.');
                button.disabled = false;
            }
        });
    }
})();
