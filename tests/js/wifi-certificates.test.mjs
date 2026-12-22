import { execFileSync } from 'node:child_process';
import { mkdtempSync, rmSync, rmdirSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { createRequire } from 'node:module';
import test from 'node:test';
import assert from 'node:assert/strict';
const wifiForm = createRequire(import.meta.url)('../../public/js/wifi-certificates.js');

function cert(cn, san = '', ca = false) {
    const directory = mkdtempSync(join(tmpdir(), 'cmp-wifi-test-'));
    const key = join(directory, 'fixture.key');
    try {
        return execFileSync('openssl', [
            'req', '-new', '-x509', '-newkey', 'ec', '-pkeyopt', 'ec_paramgen_curve:prime256v1',
            '-nodes', '-days', '1', '-keyout', key,
            '-subj', '/CN=' + cn, '-addext', 'basicConstraints=CA:' + (ca ? 'TRUE' : 'FALSE'),
            ...(san ? ['-addext', 'subjectAltName=' + san] : []),
        ], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] });
    } finally {
        rmSync(key, { force: true });
        rmdirSync(directory);
    }
}

function form() {
    return Object.assign(wifiForm(), { $wire: { identity: '', server: '' } });
}
function choose(f, name, text) {
    return f.readPem(name, { isConnected: true, files: [{ size: text.length, text: async () => text }] });
}

test('Identity prefers UPN, then SAN email, then subject CN. Client DNS never fills RADIUS', async () => {
    const f = form();
    const upn = 'otherName:1.3.6.1.4.1.311.20.2.3;UTF8:upn@example.test';
    await choose(f, 'client', cert('station', 'DNS:device.example.test,email:e@example.test,' + upn));
    assert.deepEqual(f.$wire, { identity: 'upn@example.test', server: '' });
    await choose(f, 'client', cert('station', 'email:e@example.test'));
    assert.equal(f.$wire.identity, 'e@example.test');
    await choose(f, 'client', cert('station'));
    assert.equal(f.$wire.identity, 'station');
    await choose(f, 'client', 'invalid');
    assert.equal(f.$wire.identity, '');
    await choose(f, 'client', cert('bad identity'));
    assert.equal(f.$wire.identity, '');
});

test('Server PEM is a local hint only. Use DNS SAN before CN and never trust a wildcard or a CA', async () => {
    const f = form();
    const root = cert('ca.example.test', '', true);
    await choose(f, 'ca', root);
    await choose(f, 'server', root);
    assert.equal(f.$wire.server, '');
    await choose(f, 'server', cert('auth.example.test', 'DNS:*.example.test'));
    assert.equal(f.$wire.server, '');
    await choose(f, 'server', cert('auth.example.test'));
    assert.equal(f.$wire.server, 'auth.example.test');
    await choose(f, 'server', cert('ignored.example.test', 'DNS:radius.example.test') + root);
    assert.equal(f.$wire.server, 'radius.example.test');
    await choose(f, 'server', cert('auth.example.test', 'DNS:one.example.test,DNS:two.example.test'));
    assert.equal(f.$wire.server, '');
    assert.deepEqual(f.names.server, ['one.example.test', 'two.example.test']);
    assert.deepEqual(f.pem, { ca: root });
});

test('preserve edited and saved values, ignore stale reads and never submit suggestions with credentials', async () => {
    const f = form();
    f.$wire.server = 'chosen.example.test';
    await choose(f, 'server', cert('other.example.test'));
    assert.equal(f.$wire.server, 'chosen.example.test');
    const old = cert('old');
    const input = { isConnected: true, files: [{ size: old.length, text: async () => old }] };
    const pending = f.readPem('client', input);
    input.files = [];
    await pending;
    assert.equal(f.$wire.identity, '');
    await choose(f, 'client', old);
    f.$wire.identity = 'manual';
    const replacement = cert('replacement');
    await choose(f, 'client', replacement);
    assert.equal(f.$wire.identity, 'manual');
    assert.deepEqual(f.pem, { client: replacement });
    await choose(f, 'server', 'not a certificate');
    assert.equal(f.blocked, false);
    assert.equal(f.$wire.server, 'chosen.example.test');
    await choose(f, 'key', 'k'.repeat(65537));
    assert.equal(f.blocked, true);
});

test('switching security drops auto-filled hints and PEMs, preserving manual values', async () => {
    const f = form();
    await choose(f, 'client', cert('station'));
    await choose(f, 'server', cert('auth.example.test'));
    f.$wire.identity = 'override';
    f.resetFiles();
    assert.deepEqual(f.$wire, { identity: 'override', server: '' });
    assert.deepEqual(f.pem, {});
    assert.deepEqual(f.names, {});
});
