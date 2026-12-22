// Read display hints only. PEM files stay in the browser until a confirmed save.
// Trust, certificate validation and key matching remain with the station and supplicant.
function cmWifiForm() {
    // Walk only the DER containers needed for Subject and Subject Alternative Name.
    // No recursion into arbitrary payloads, private keys or certificate chains.
    function fields(bytes) {
        const parts = [];
        for (let i = 0; i < bytes.length;) {
            const tag = bytes[i++];
            let size = bytes[i++];
            if (size === 129) size = bytes[i++];
            else if (size === 130) size = bytes[i++] * 256 + bytes[i++];
            else if (size >= 128) throw Error();
            if (!Number.isInteger(size) || i + size > bytes.length) throw Error();
            parts.push({ tag, data: bytes.subarray(i, i + size) });
            i += size;
        }
        return parts;
    }

    function suggestions(pem, server) {
        const match = pem.trimStart().match(/^-----BEGIN CERTIFICATE-----\s+([A-Za-z0-9+/=\s]+)-----END CERTIFICATE-----/);
        if (!match) return [];
        const der = Uint8Array.from(atob(match[1]), c => c.charCodeAt(0));
        const [certificate] = fields(der);
        const [tbs, algorithm, signature] = fields(certificate.data);
        if (certificate.tag !== 48 || tbs.tag !== 48 || algorithm.tag !== 48 || signature.tag !== 3) return [];
        const body = fields(tbs.data);
        if (body[0].tag === 0xa0) body.shift(); // optional version
        const text = new TextDecoder('utf-8', { fatal: true });
        const cn = [], emails = [], upns = [], dns = [];
        for (const rdn of fields(body[4].data)) {
            for (const attribute of fields(rdn.data)) {
                const [oid, value] = fields(attribute.data);
                if (oid.data.join('.') === '85.4.3') cn.push(text.decode(value.data)); // 2.5.4.3
            }
        }
        const extensions = body.find(item => item.tag === 0xa3);
        for (const ext of extensions ? fields(fields(extensions.data)[0].data) : []) {
            const attrs = fields(ext.data);
            const oid = attrs[0].data.join('.');
            const value = attrs.at(-1).data;
            if (oid === '85.29.19') { // Basic Constraints
                const [ca] = fields(fields(value)[0].data);
                if (ca?.tag === 1 && ca.data[0]) return [];
            }
            if (oid !== '85.29.17') continue; // Subject Alternative Name
            for (const alt of fields(fields(value)[0].data)) {
                if (alt.tag === 0x82) dns.push(text.decode(alt.data).toLowerCase());
                if (alt.tag === 0x81) emails.push(text.decode(alt.data));
                if (alt.tag === 0xa0) {
                    const [type, name] = fields(alt.data);
                    // Microsoft user principal name (1.3.6.1.4.1.311.20.2.3).
                    if (type.data.join('.') === '43.6.1.4.1.130.55.20.2.3')
                        upns.push(text.decode(fields(name.data)[0].data));
                }
            }
        }
        // As with NetworkManager domain-match, never fall back to CN if a DNS SAN exists.
        const values = server ? (dns.length ? dns : cn) : (upns.length ? upns : emails.length ? emails : cn);
        return [...new Set(values)].filter(s => server
            ? s.length <= 253 && /^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]([a-z0-9-]{0,61}[a-z0-9])?$/i.test(s)
            : /^[A-Za-z0-9_][A-Za-z0-9@._+-]{0,127}$/.test(s));
    }

    return {
        secret: '', pem: {}, reading: 0, invalid: {}, names: {}, filled: {},
        resetFiles() {
            for (const field of Object.keys(this.filled)) {
                if (this.filled[field] === this.$wire[field]) this.$wire[field] = '';
            }
            this.secret = '';
            this.pem = {};
            this.invalid = {};
            this.names = {};
            this.filled = {};
        },
        async readPem(name, input) {
            const field = name === 'client' ? 'identity' : name === 'server' ? 'server' : null;
            delete this.pem[name];
            delete this.invalid[name];
            if (field) {
                if (this.filled[field] === this.$wire[field]) this.$wire[field] = '';
                delete this.filled[field];
                delete this.names[field];
            }
            const file = input.files[0];
            if (!file) return;
            this.reading++;
            try {
                if (!file.size || file.size > 65536) throw Error();
                const text = await file.text();
                if (!input.isConnected || input.files[0] !== file) return;
                if (name !== 'server') this.pem[name] = text;
                if (!field) return;
                const values = suggestions(text, name === 'server');
                this.names[field] = values;
                if (values.length === 1 && !this.$wire[field]) {
                    this.filled[field] = values[0];
                    this.$wire[field] = values[0];
                }
            } catch {
                if (!input.isConnected || input.files[0] !== file) return;
                if (field) this.names[field] = [];
                if (name !== 'server' && !this.pem[name]) this.invalid[name] = true;
            } finally { this.reading--; }
        },
        get blocked() { return this.reading > 0 || Object.keys(this.invalid).length > 0; },
    };
}

if (typeof module !== 'undefined') module.exports = cmWifiForm;
