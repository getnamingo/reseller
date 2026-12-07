'use strict';

(() => {
    function decode(value) {
        const base64 = value.replace(/-/g, '+').replace(/_/g, '/');
        return Uint8Array.from(atob(base64), character => character.charCodeAt(0));
    }

    function encode(value) {
        if (value === null) return null;
        const bytes = new Uint8Array(value);
        const segments = [];
        for (let offset = 0; offset < bytes.length; offset += 4096) {
            segments.push(String.fromCharCode(...bytes.subarray(offset, offset + 4096)));
        }
        return btoa(segments.join('')).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    }

    async function post(path, input) {
        const response = await fetch(path, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(input)
        });
        const result = await response.json().catch(() => ({}));
        if (!response.ok || response.redirected) {
            throw new Error(result.error || 'Reload the page and try again.');
        }
        return result;
    }

    for (const form of document.querySelectorAll('[data-passkey]')) {
        form.addEventListener('submit', async event => {
            event.preventDefault();
            const button = form.querySelector('button');
            const error = form.querySelector('[data-passkey-error]');
            button.disabled = true;
            error.hidden = true;
            try {
                if (!window.isSecureContext || !window.PublicKeyCredential || !navigator.credentials) {
                    throw new Error('Passkeys are unavailable in this browser or at this panel address.');
                }
                const csrf = form.elements.csrf.value;
                const path = form.dataset.passkey;
                const { publicKey } = await post(path + '/options', { csrf });
                publicKey.challenge = decode(publicKey.challenge);
                const creating = form.hasAttribute('data-passkey-create');
                if (creating) publicKey.user.id = decode(publicKey.user.id);
                for (const allowed of publicKey.excludeCredentials || publicKey.allowCredentials || []) {
                    allowed.id = decode(allowed.id);
                }

                const credential = creating
                    ? await navigator.credentials.create({ publicKey })
                    : await navigator.credentials.get({ publicKey });
                if (!credential) throw new Error('No passkey was selected.');

                const payload = {
                    csrf,
                    rawId: encode(credential.rawId),
                    clientDataJSON: encode(credential.response.clientDataJSON)
                };
                if (creating) {
                    payload.label = form.elements.label.value;
                    payload.attestationObject = encode(credential.response.attestationObject);
                } else {
                    payload.authenticatorData = encode(credential.response.authenticatorData);
                    payload.signature = encode(credential.response.signature);
                    payload.userHandle = encode(credential.response.userHandle);
                }
                const verified = await post(path + '/verify', payload);
                window.location.assign(verified.location);
            } catch (failure) {
                error.textContent = failure.name === 'NotAllowedError'
                    ? 'The passkey prompt was cancelled or timed out.'
                    : failure.message;
                error.hidden = false;
            } finally {
                button.disabled = false;
            }
        });
    }
})();
