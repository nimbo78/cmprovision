(() => {
    'use strict';

    const fileLimit = 1024 * 1024;
    const encoder = new TextEncoder();

    async function readConfiguration(file) {
        if (file.size > fileLimit) throw new Error('Choose a configuration of 1 MiB or less.');
        const bytes = await file.arrayBuffer();
        try {
            return new TextDecoder('utf-8', { fatal: true }).decode(bytes);
        } catch {
            throw new Error('Choose a UTF-8 text file.');
        }
    }

    function transferControls(job) {
        switch (job.stage) {
        case 'review': return ['start', 'clear'];
        case 'stopped':
        case 'done': return ['clear'];
        case 'question': {
            const answers = { yesno: ['yes', 'no'], enter: ['enter'], pager: ['space'], filename: ['filename'] };
            return [...(answers[job.answer_kind] || []), 'stop'];
        }
        case 'error': return ['correct', 'stop'];
        case 'between':
            if (job.hold || job.mode === 'step') return ['next', 'stop'];
            return ['pause', 'stop'];
        case 'awaiting':
            return job.mode !== 'step' && !job.hold ? ['pause', 'stop'] : ['stop'];
        default: return ['stop'];
        }
    }

    function progressAfterDisconnect(progress, reportedByBrowser = false) {
        if (!progress) return '';
        const parts = [reportedByBrowser ? 'Last update received by this browser.' : 'Transfer stopped.'];
        if (progress.last_done_line) parts.push('Last confirmed file line: ' + progress.last_done_line + '.');
        if (progress.uncertain_line) parts.push('Verify file line ' + progress.uncertain_line + ' on the device before resuming.');
        return parts.join(' ');
    }

    function transferInterruption(transfer, pending = false) {
        const parts = [];
        if (transfer && !['done', 'stopped'].includes(transfer.stage)) {
            if (transfer.stage === 'review') {
                parts.push('File preview: ' + transfer.file + '.');
            } else {
                parts.push(transfer.file + ' · ' + transfer.done + ' / ' + transfer.total + ' returned to prompt.');
                parts.push(progressAfterDisconnect({
                    last_done_line: transfer.last_done_line,
                    uncertain_line: ['awaiting', 'question', 'uncertain'].includes(transfer.stage) ? transfer.line : null,
                }, true));
                if (!transfer.last_done_line) parts.push('No file line has been confirmed yet.');
            }
        }
        if (pending) parts.push('A file operation is still in progress. Check the device before resuming.');
        return parts.join(' ');
    }

    class TransferLeaveGuard {
        constructor(warning) {
            this.warning = warning;
            this.pending = null;
        }

        request(proceed) {
            const warning = this.warning();
            this.pending = warning ? proceed : null;
            if (!warning) proceed('');
            return warning;
        }

        cancel() { this.pending = null; }

        confirm() {
            const proceed = this.pending;
            this.cancel();
            if (proceed) proceed(this.warning());
        }

        handleEvent(event) {
            if (!this.warning()) return;
            event.preventDefault();
            event.returnValue = true;
        }
    }

    function deviceLoginOffer(live) {
        return live?.state === 'connected' && !live.saved_busy && !live.read_inventory_ready &&
            ['password', 'login', 'username'].includes(live.saved_offer?.kind) ? live.saved_offer : null;
    }

    function inventoryRequest(intent, live, profile, family) {
        if (!intent || live?.state !== 'connected' || live.saved_busy || live.transfer) return null;
        if (intent.kind === 'inventory') return live.read_inventory_ready ? {op: 'inventory_start', body: {family}} : null;
        const offer = deviceLoginOffer(live);
        if (!offer || !profile || !intent.challenge || intent.challenge !== offer.challenge || intent.kind !== offer.kind) return null;
        return {op: 'saved_inventory', body: {challenge: intent.challenge, profile, family}};
    }

    function stamp(value) {
        if (!value) return '';
        const date = new Date(typeof value === 'number' ? value * 1000 : value);
        return Number.isNaN(date.getTime()) ? '' : date.toLocaleString();
    }
    const external = p => p?.id?.startsWith('telnet/');
    const usbPath = p => external(p) ? p.id.slice(7) : p.usb ? 'USB ' + p.usb : p.id;
    const usb = p => [usbPath(p), p.driver].filter(Boolean).join(' · ');
    function cableOption(p, name, status) {
        return [usbPath(p), name === usbPath(p) ? '' : name, p.driver, status].filter(Boolean).join(' · ');
    }
    function lastSeen(p) {
        const when = stamp(p.seen_at);
        const showHostname = p.hostname && (!when || (p.label && p.label !== p.hostname));
        return [when && 'Last seen ' + when, showHostname && 'Observed hostname: ' + p.hostname,
            p.device_serial && 'S/N ' + p.device_serial].filter(Boolean).join(' · ');
    }

    // The lease, cursor, pending writes and RX callbacks belong to exactly one opening.
    // Closing detaches its queue immediately, even if the network reply arrives later.
    class SerialSession {
        constructor(request, receive = () => {}) {
            this.request = request;
            this.receive = receive;
            this.lease = null;
        }

        get active() { return Boolean(this.lease); }

        async open(settings) {
            if (this.active) return;
            const lease = { token: null, seq: 0, cursor: 0, queue: Promise.resolve(), pendingBytes: 0 };
            this.lease = lease;
            try {
                const reply = await this.request('session/open', settings);
                if (!reply.session) throw new Error('The station did not open a session.');
                if (this.lease !== lease) {
                    await this.release(reply.session);
                    return;
                }
                lease.token = reply.session;
            } catch (error) {
                if (this.lease !== lease) return;
                this.lease = null;
                throw error;
            }
        }

        async release(token) {
            if (token) {
                // The broker independently expires the lease if the browser has lost its connection.
                try { await this.request('session/close', { session: token }, true); } catch {}
            }
        }

        close() {
            const token = this.lease?.token;
            this.lease = null;
            return this.release(token);
        }

        enqueue(op, payload, mutation) {
            const lease = this.lease;
            if (!lease?.token) return Promise.resolve();
            const result = lease.queue.then(async () => {
                if (lease !== this.lease) return;
                const body = { ...payload, session: lease.token };
                if (mutation) body.seq = ++lease.seq;
                if (op === 'poll') body.cursor = lease.cursor;
                try {
                    const reply = await this.request('session/' + op, body);
                    if (lease !== this.lease) return;
                    if (op === 'poll') {
                        const bytes = Uint8Array.from(atob(reply.data || ''), char => char.charCodeAt(0));
                        if (reply.next_cursor !== lease.cursor + bytes.length) throw new Error('The station lost terminal output.');
                        lease.cursor = reply.next_cursor;
                        if (bytes.length) this.receive(bytes);
                    }
                    return reply;
                } catch (error) {
                    if (lease !== this.lease) return;
                    if (mutation && error.code === 'invalid' && error.seqConsumed === false) lease.seq--;
                    if (error.code !== 'invalid') await this.close();
                    throw error;
                }
            });
            lease.queue = result.catch(() => {});
            return result;
        }

        read(op, payload = {}) { return this.enqueue(op, payload, false); }
        mutate(op, payload) { return this.enqueue(op, payload, true); }
        poll() { return this.read('poll'); }

        async write(text) {
            const lease = this.lease;
            if (!lease?.token) return;
            const bytes = encoder.encode(text);
            if (lease.pendingBytes + bytes.length > 65536) {
                await this.close();
                throw new Error('Input exceeded the terminal buffer. Reconnect and review the device state.');
            }
            lease.pendingBytes += bytes.length;
            try {
                const chunks = [];
                for (let offset = 0; offset < bytes.length; offset += 4096) {
                    const data = btoa(String.fromCharCode(...bytes.subarray(offset, offset + 4096)));
                    chunks.push(this.mutate('write', { data }));
                }
                await Promise.all(chunks);
            } finally {
                lease.pendingBytes -= bytes.length;
            }
        }
    }

    function consoleRequest(base, csrf, send = fetch) {
        return async (op, payload, keepalive = false) => {
            const writing = payload !== undefined;
            const headers = { Accept: 'application/json' };
            if (writing) {
                headers['Content-Type'] = 'application/json';
                headers['X-CSRF-TOKEN'] = csrf;
            }
            const response = await send(base + '/' + op, {
                method: writing ? 'POST' : 'GET', headers, credentials: 'same-origin',
                cache: 'no-store', redirect: 'error', keepalive,
                signal: AbortSignal.timeout(8000), body: writing ? JSON.stringify(payload) : undefined,
            });
            let reply;
            try { reply = await response.json(); } catch {}
            if (!reply || !response.ok || reply.ok === false) {
                const error = new Error(reply?.message || 'The station could not complete the request.');
                error.code = reply?.error;
                error.seqConsumed = reply?.seq_consumed;
                error.status = response.status;
                throw error;
            }
            return reply;
        };
    }

    if (typeof module !== 'undefined') module.exports = {
        SerialSession, transferControls, readConfiguration, consoleRequest, progressAfterDisconnect,
        transferInterruption, TransferLeaveGuard, inventoryRequest, cableOption, lastSeen,
    };
    if (typeof document === 'undefined') return;
    const root = document.getElementById('serial-console');
    if (!root) return;

    const el = name => document.getElementById('sc-' + name);
    if (el('saved-template')) el('details').after(el('saved-template').content);
    const sheets = [el('details'), el('saved'), el('exit')].filter(Boolean);
    const show = (name, visible) => { el(name).hidden = !visible; };
    const put = (name, value) => {
        const text = String(value ?? '');
        if (el(name).textContent !== text) el(name).textContent = text;
    };
    const request = consoleRequest(root.dataset.base, document.querySelector('meta[name=csrf-token]').content);
    const session = new SerialSession(request, bytes => terminal().write(bytes));
    const stateLabels = { connected: 'Connected', login: 'Sign-in required', detecting: 'Detecting', listening: 'Listening',
        waiting: 'Waiting for data', busy: 'In use', available: 'Available' };
    const versionCommands = ['show version', 'display version'];
    const serialCommands = ['show version', 'display device elabel brief', 'display esn'];
    const settings = new Map();
    let ports = [], selected = null, snapshot = null, portListKey;
    let screen, pollTimer, inventoryTimer, inventoryRun = 0, revision = 0, suspended = false, authExpired = false;
    let openedAs, picker = false, working = false, fileEpoch = 0, jobKey, controlsKey, page = 0, pageCount = 0;
    let nativePicker = null, returnedFile = null;
    let inventoryIntent = null, resetting = false, resetComplete = false, savingSettings = false;
    const sheetTriggers = new WeakMap();
    const leaveGuard = new TransferLeaveGuard(transferWarning);
    let inputEvent = null;
    // xterm also emits onData for terminal queries. Forward only a user's
    // active input dispatch; a completed DOM event has eventPhase NONE.
    for (const type of ['keydown', 'keypress', 'input', 'compositionend', 'paste']) {
        el('screen').addEventListener(type, event => {
            inputEvent = event;
            setTimeout(() => { if (inputEvent === event) inputEvent = null; }, 0);
        }, true);
    }

    const port = () => ports.find(item => item.id === selected);
    const job = () => snapshot?.transfer;
    const connected = () => session.active && snapshot?.state === 'connected';
    const manualAllowed = () => connected() && !snapshot?.saved_busy && (!job() || ['review', 'done', 'stopped'].includes(job().stage));
    const portName = p => (p.id === selected && snapshot?.hostname) || p.label ||
        (p.id === selected && session.active ? '' : p.hostname) || usbPath(p);
    const lineSettings = () => settings.get(selected) || { baud: 'auto', frame: '8n1' };
    const state = p => {
        if (p.id !== selected || !session.active) return p.busy ? 'busy' : 'available';
        return deviceLoginOffer(snapshot) ? 'login' : snapshot?.state || 'detecting';
    };
    const button = (caption, action, primary = false) => {
        const b = document.createElement('button');
        b.type = 'button';
        b.className = primary ? 'cmp-btn' : 'cmp-btn cmp-btn-secondary';
        b.textContent = caption;
        b.dataset.action = action;
        return b;
    };

    function theme() {
        const style = getComputedStyle(root);
        return { background: style.getPropertyValue('--log').trim(), foreground: style.getPropertyValue('--log-text').trim(),
            cursor: style.getPropertyValue('--log-text').trim() };
    }

    function fit() {
        if (!screen || !el('screen').clientWidth || !el('screen').clientHeight) return;
        const cell = el('screen').querySelector('.xterm-screen');
        if (!cell?.clientWidth || !cell.clientHeight) return;
        const style = getComputedStyle(el('screen'));
        const width = el('screen').clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
        const height = el('screen').clientHeight - parseFloat(style.paddingTop) - parseFloat(style.paddingBottom);
        const viewport = el('screen').querySelector('.xterm-viewport');
        const scrollbar = viewport ? viewport.offsetWidth - viewport.clientWidth : 0;
        const columns = Math.max(2, Math.floor((width - scrollbar) / (cell.clientWidth / screen.cols)));
        const rows = Math.max(1, Math.floor(height / (cell.clientHeight / screen.rows)));
        if (columns !== screen.cols || rows !== screen.rows) screen.resize(columns, rows);
    }

    function terminal() {
        if (screen) return screen;
        screen = new window.Terminal({ cursorBlink: true, scrollback: 1500, fontSize: 13, logLevel: 'off',
            theme: theme(), fontFamily: 'ui-monospace, Consolas, monospace', linkHandler: { activate() {} } });
        screen.open(el('screen'));
        screen.onData(text => {
            if (inputEvent?.isTrusted && inputEvent.eventPhase !== Event.NONE && manualAllowed() && !working) {
                handle(() => session.write(text));
            }
        });
        return screen;
    }

    new ResizeObserver(fit).observe(el('screen'));
    new MutationObserver(() => { if (screen) screen.options.theme = theme(); })
        .observe(document.documentElement, { attributes: true, attributeFilter: ['data-mode', 'data-style', 'class'] });

    function clearFile() {
        fileEpoch++;
        picker = working = false;
        jobKey = controlsKey = undefined;
        page = pageCount = 0;
        el('file').value = el('response').value = '';
        el('mode').value = 'bulk';
        el('default').checked = false;
        put('filename', ''); put('notice', ''); put('progress-text', '');
        el('rows').replaceChildren();
        el('file-actions').replaceChildren();
    }

    function reset() {
        revision++;
        clearTimeout(pollTimer);
        for (const sheet of sheets) { if (sheet.open) sheet.close(); }
        leaveGuard.cancel();
        inventoryIntent = null;
        el('more').open = false;
        const closing = session.close();
        inputEvent = null;
        snapshot = openedAs = null;
        screen?.dispose();
        screen = null;
        el('screen').replaceChildren();
        clearFile();
        render();
        return closing;
    }

    function report(error) {
        if (suspended) return;
        const activeJob = job();
        const disconnected = error instanceof TypeError || error.name === 'TimeoutError' || !session.active;
        const last = activeJob && !['review', 'stopped', 'done'].includes(activeJob.stage) && disconnected
            ? progressAfterDisconnect({last_done_line: activeJob.last_done_line,
                uncertain_line: ['awaiting', 'question', 'uncertain'].includes(activeJob.stage) ? activeJob.line : null}, true) : '';
        const denied = [401, 403, 419, 423].includes(error.status);
        if (denied) {
            authExpired = true;
            clearTimeout(inventoryTimer);
            reset();
            show('auth', true);
        } else if (!session.active && snapshot) reset();
        const message = error.status === 423 ? 'Confirm your password to reopen the console.' :
            error.status === 403 ? 'Console access denied. Check your permissions.' :
            denied ? 'Your session expired. Sign in again.' :
            disconnected && (error instanceof TypeError || error.name === 'TimeoutError') ? 'Station connection lost. Check the device before reconnecting.' : error.message;
        put('message', [message, last].filter(Boolean).join(' '));
        if (el('details').open) put('details-error', message);
        render();
    }

    async function handle(fn) {
        const view = revision;
        try { await fn(); } catch (error) { if (view === revision) report(error); }
    }

    function listPorts() {
        const key = JSON.stringify(ports.map(p => [p.id, p.generation, usb(p), state(p), p.id === selected, portName(p)]));
        if (portListKey === key) return;
        portListKey = key;
        const focusId = document.activeElement?.dataset.port;
        el('list').replaceChildren();
        el('port').replaceChildren();
        for (const p of ports) {
            const item = document.createElement('li');
            const b = document.createElement('button');
            b.type = 'button'; b.className = 'sc-port-button'; b.dataset.port = p.id;
            b.setAttribute('aria-pressed', String(p.id === selected));
            const name = document.createElement('strong');
            name.textContent = portName(p);
            const meta = document.createElement('small');
            meta.textContent = name.textContent === usbPath(p) ? p.driver || '' : usb(p);
            const status = document.createElement('span');
            status.className = 'sc-status'; status.dataset.state = state(p); status.textContent = stateLabels[state(p)] || 'Unavailable';
            b.append(name);
            if (meta.textContent) b.append(meta);
            b.append(status);
            item.append(b); el('list').append(item);
            if (focusId === p.id) b.focus({preventScroll: true});
            el('port').add(new Option(cableOption(p, name.textContent, status.textContent), p.id, false, p.id === selected));
        }
    }

    function render() {
        const warning = transferWarning();
        if (warning) window.addEventListener('beforeunload', leaveGuard);
        else window.removeEventListener('beforeunload', leaveGuard);
        if (el('exit').open) {
            if (warning) put('exit-progress', warning);
            else { leaveGuard.cancel(); el('exit').close(); }
        }
        const p = port();
        show('empty', !p); show('workspace', Boolean(p));
        put('count', ports.length);
        const heading = el('count').previousElementSibling;
        if (heading) heading.textContent = ports.some(external) ? 'Console lines' : 'USB cables';
        listPorts();
        if (!p) return;
        const status = state(p), available = status === 'available' && !authExpired && !resetting && Boolean(window.Terminal);
        show('reset-panel', root.dataset.resetUsb === '1' && !external(p) && p.resettable === true);
        // A tab switch changes the view revision even when the same cable returns.
        el('save').disabled = savingSettings || resetting || authExpired || suspended;
        el('reset-usb').disabled = el('save').disabled || session.active || p.busy;
        put('reset-label', resetting ? 'Resetting…' : 'Reset USB adapter');
        el('reset-help').toggleAttribute('data-success', resetComplete && status === 'available');
        put('reset-help', resetting ? 'Waiting for the USB adapter to return…' :
            status !== 'available' ? 'Disconnect all sessions on this cable to reset it.' :
            resetComplete ? 'Adapter reset. Ready to connect.' :
            'Restarts this adapter only. The switch stays powered on.');
        const waiting = status === 'waiting', listening = status === 'listening';
        const options = lineSettings(), baud = snapshot?.baud || options.baud;
        const line = baud === 'auto' ? 'Auto' : baud + ' · ' + String(snapshot?.frame || options.frame).toUpperCase();
        put('target', portName(p));
        put('meta', usb(p) + ' · ' + (external(p) ? 'Unencrypted server link' : line));
        put('badge', stateLabels[status] || status);
        el('badge').dataset.state = status;
        put('connect-label', session.active ? 'Disconnect' : 'Connect');
        el('connect-icon').setAttribute('href', session.active ? '#sc-icon-stop' : '#sc-icon-plug');
        el('connect').classList.toggle('cmp-btn-secondary', session.active);
        el('connect').disabled = !session.active && !available;
        show('screen', connected()); show('placeholder', !connected());
        const login = status === 'login';
        const free = connected() && !snapshot.saved_busy && !working && !picker && !job();
        show('login', Boolean(free && login));
        show('login-action', Boolean(login && el('saved-profile')));
        if (login) {
            put('login-title', snapshot.saved_offer.kind === 'password' ? 'Device requests a password' : 'Device requests a username');
            put('login-help', el('saved-profile') ? usb(p) : 'Enter the device credential in the terminal.');
        }
        const placeholder = status === 'busy' ? ['Port in use', 'The adapter will be available when the other session closes.'] :
            waiting ? ['Waiting for serial data', 'For a silent device, choose its baud rate and format to open a manual terminal.'] :
            listening ? ['Listening to the console', 'Waiting for a prompt on this cable.'] :
            status === 'detecting' ? [openedAs === 'identify' ? 'Listening for a hostname' : 'Detecting line settings', 'Listening for incoming serial data.'] :
            ['Terminal disconnected', lastSeen(p) || (external(p) ? 'Speed and format are managed on the Cisco terminal server.' : 'No device has been identified on this cable.')];
        put('placeholder-title', placeholder[0]); put('placeholder-help', placeholder[1]);
        show('identify', available && !external(p)); show('wait-actions', waiting || listening);
        show('paste-file', connected() && !login);
        el('paste-file').disabled = !free || !snapshot?.ready;
        el('paste-file').title = snapshot?.ready ? '' : 'Open an authenticated Cisco or Huawei prompt first';
        show('detail-redetect', !external(p) && (waiting || listening || connected()));
        el('detail-redetect').disabled = working || picker || Boolean(job()) || Boolean(snapshot?.saved_busy);
        const observed = snapshot?.hostname || p.hostname;
        const observedAt = stamp(snapshot?.hostname ? snapshot.seen_at : p.seen_at);
        put('connection', usb(p)); put('path', p.id);
        put('hostname', observed ? [observed, snapshot?.hostname ? 'prompt received' : '', observedAt].filter(Boolean).join(' · ') : 'Unknown');
        put('device-serial', (snapshot?.hostname ? snapshot.device_serial : p.device_serial) || 'Unknown');
        put('platform', snapshot?.platform || 'Unknown');
        const version = versionCommands.includes(snapshot?.version_command), serial = serialCommands.includes(snapshot?.serial_command);
        show('version', connected() && version); show('read-serial', connected() && serial);
        el('version').disabled = el('read-serial').disabled = !manualAllowed() || working;
        const station = Boolean(el('saved'));
        const canRead = connected() && !login && (station ? snapshot.read_inventory_ready : version || serial);
        for (const name of ['inventory', 'more-inventory']) {
            show(name, Boolean(canRead));
            el(name).disabled = !free;
            put(name, station ? 'Read inventory…' : 'Read device info…');
        }
        if (el('saved')?.open) {
            const valid = inventoryRequest(inventoryIntent, snapshot, el('saved-profile')?.value, el('saved-family').value);
            el('saved-start').disabled = !valid || !free;
            show('saved-changed', !valid);
        }
        show('transfer', connected() && (picker || Boolean(job())));
        show('picker', !job()); show('job', Boolean(job()));
        el('file-close').disabled = working;
        el('file').disabled = working;
        if (!job()) put('file-close', 'Close');
        if (job()) renderJob(job());
        show('details-progress', Boolean(job()));
        if (job()) put('details-progress', job().file + ' · ' + el('progress-text').textContent);
        if (connected()) {
            terminal().options.disableStdin = !manualAllowed() || working;
            fit();
        }
    }

    function renderJob(transfer) {
        const { stage, line, total, done, mode, hold, text, answer_kind: kind } = transfer;
        const labels = { review: 'Review before sending', awaiting: 'Waiting for device', question: 'Device needs an answer',
            error: 'Command rejected', uncertain: 'Check device response', done: 'End of file', stopped: 'Stopped',
            between: hold || mode === 'step' ? 'Paused before next line' : 'Sending' };
        put('filename', transfer.file);
        put('progress-text', [labels[stage], done + ' / ' + total + ' returned to prompt',
            line ? 'File line ' + line : '', transfer.auto_answers ? 'Auto-answered ' + transfer.auto_answers : '',
            transfer.pages ? 'Pages advanced ' + transfer.pages : ''].filter(Boolean).join(' · '));
        el('progress').max = total || 1; el('progress').value = done || 0;
        const needsVersion = stage === 'review' && el('mode').value !== 'step' && snapshot.smart_ready === false && snapshot.ready;
        put('notice', transfer.notice || (needsVersion ? 'Run display version on this device to send automatically, or select Step.' :
            stage === 'review' && !snapshot.ready ? 'Open an authenticated Cisco IOS or Huawei command prompt before sending.' : ''));
        show('review', stage === 'review');
        const allowDefault = stage === 'review' && transfer.default_line && el('mode').value === 'smart';
        show('default-choice', Boolean(allowDefault));
        if (allowDefault) put('default-label', 'Line ' + transfer.default_line + ' · Send Enter once for “Destination filename [startup-config]?”');
        const controls = transferControls(transfer);
        const key = JSON.stringify([stage, line, text, kind]);
        const edit = controls.includes('correct'), filename = controls.includes('filename');
        show('response-field', edit || filename);
        if (key !== jobKey) {
            jobKey = key;
            el('response').value = edit ? text || '' : '';
        }
        if (edit || filename) put('response-label', edit ? 'Edit line ' + line : 'File name (blank accepts device default)');
        const closing = controls.includes('clear') ? 'clear' : 'stop';
        put('file-close', closing === 'clear' ? 'Close' : 'Stop');
        el('file-close').disabled = working;
        const titles = { yes: 'Send yes', no: 'Send no', enter: 'Send Enter', space: 'Send Space',
            filename: 'Send file name', correct: 'Send corrected line', next: mode === 'step' ? 'Send next line' : 'Resume',
            pause: 'Pause after this command', start: 'Start sending' };
        const buttons = controls.filter(action => action !== closing);
        const buttonKey = JSON.stringify([buttons, mode]);
        if (controlsKey !== buttonKey) {
            controlsKey = buttonKey;
            el('file-actions').replaceChildren(...buttons.map(action => button(titles[action], action, ['start', 'next'].includes(action))));
        }
        for (const b of el('file-actions').children) b.disabled = working || (b.dataset.action === 'start' && (!snapshot.ready || needsVersion));
        el('response').disabled = working;
        el('prev').disabled = working || page <= 0;
        el('next-page').disabled = working || page + 1 >= pageCount;
    }

    function select(id) {
        nativePicker = returnedFile = null;
        reset();
        selected = id;
        loadSettings();
        put('message', '');
        render();
    }

    async function inventory() {
        clearTimeout(inventoryTimer);
        const run = ++inventoryRun;
        try {
            const result = await request('ports');
            if (run !== inventoryRun || suspended || authExpired) return;
            const old = port();
            ports = result.ports;
            const current = port();
            if (!current || !old || old.generation !== current.generation) {
                const warning = transferWarning();
                if (current && old?.generation !== current.generation) settings.delete(current.id);
                select(current?.id || ports[0]?.id || null);
                if (old) put('message', ['USB adapter changed. The previous session was released.', warning].filter(Boolean).join(' '));
            } else {
                if (el('wake').checked === Boolean(old.wake_on_connect)) el('wake').checked = Boolean(current.wake_on_connect);
                if (el('label').value === (old.label || '')) el('label').value = current.label || '';
                render();
            }
            put('empty-title', 'No USB serial adapters');
            put('empty-help', 'Connect an FTDI or PL2303 adapter to the station.');
            if (!window.Terminal) put('message', 'Terminal assets are unavailable. Reload the console after the station package is repaired.');
        } catch (error) {
            if (run !== inventoryRun || suspended) return;
            put('empty-title', 'USB inventory unavailable');
            put('empty-help', 'The station could not list its adapters.');
            report(error);
        } finally {
            if (run === inventoryRun && !suspended && !authExpired) inventoryTimer = setTimeout(inventory, 3000);
        }
    }

    async function poll(view) {
        const next = await session.poll();
        if (view !== revision || !next) return;
        if (['closed', 'identified', 'busy', 'error'].includes(next.state)) {
            if (next.hostname && port()) {
                port().hostname = next.hostname; port().seen_at = next.seen_at;
            }
            reset();
            const message = next.message || (next.state === 'identified' ? 'Identification finished. Port released.' : 'Session closed.');
            const read = next.inventory;
            const inventoryText = read && [read.hostname, read.model, read.version, read.device_serial].filter(Boolean).join(' · ');
            put('message', [message, inventoryText, progressAfterDisconnect(next.final_progress)].filter(Boolean).join(' '));
            inventory();
            return;
        }
        const first = !connected() && next.state === 'connected';
        if (job() && !next.transfer) clearFile();
        snapshot = next;
        if (next.hostname && port()) {
            const p = port();
            if (next.hostname !== p.hostname) p.device_serial = null;
            p.hostname = next.hostname;
            if (next.seen_at) p.seen_at = next.seen_at;
            if (next.device_serial) p.device_serial = next.device_serial;
        }
        render();
        if (first && !root.querySelector('dialog[open]') && [el('connect'), el('identify'), document.body].includes(document.activeElement)) terminal().focus();
        if (connected() && next.ready && returnedFile) {
            const file = returnedFile;
            returnedFile = null;
            picker = true;
            await handle(() => preview(() => readConfiguration(file), file.name));
        }
    }

    async function tick(view) {
        try { await poll(view); } catch (error) { if (view === revision) report(error); }
        if (view === revision && session.active && !suspended) pollTimer = setTimeout(() => tick(view), 350);
    }

    async function open(mode, forceAuto = false, explicitConnect = false) {
        const p = port(), view = revision;
        if (!p || p.busy || session.active || authExpired || suspended || resetting) return;
        const manual = !external(p) && !forceAuto && mode === 'connect' && lineSettings().baud !== 'auto';
        openedAs = mode;
        put('message', returnedFile ? 'Open an authenticated device prompt to review your selected file.' : '');
        const options = { port: p.id, generation: p.generation, mode,
            baud: manual ? Number(lineSettings().baud) : 'auto', frame: manual ? lineSettings().frame : 'auto' };
        if (explicitConnect && !external(p)) options.wake = Boolean(p.wake_on_connect);
        const opening = session.open(options);
        render();
        await opening;
        if (view === revision && session.active) await tick(view);
    }

    async function reconnect(forceAuto) {
        const generation = port()?.generation;
        const closing = reset(), view = revision;
        await closing;
        if (view !== revision) return;
        await inventory();
        if (view !== revision || port()?.generation !== generation) return;
        if (port().busy) {
            put('message', 'The port is still in use. Connect again once it is available.');
            return;
        }
        await handle(() => open('connect', forceAuto));
    }

    async function loadPage(number, view) {
        const epoch = fileEpoch;
        const result = await session.read('file_page', { page: number });
        if (!result || view !== revision || epoch !== fileEpoch || job()?.stage !== 'review') return;
        page = number; pageCount = result.pages;
        const rows = result.rows.map(row => {
            const li = document.createElement('li'), index = document.createElement('span'), code = document.createElement('code');
            index.textContent = row.num; code.textContent = row.line;
            li.append(index, code); return li;
        });
        el('rows').replaceChildren(...rows);
        show('pagination', pageCount > 1);
        put('page-number', (page + 1) + ' / ' + pageCount);
        render();
    }

    async function fileOperation(fn) {
        if (working || !connected()) return;
        const view = revision, epoch = fileEpoch;
        working = true;
        put('message', ''); render();
        try { await fn(view); } finally {
            if (view === revision && epoch === fileEpoch) { working = false; render(); }
        }
    }

    async function preview(getText, filename) {
        await fileOperation(async view => {
            const epoch = fileEpoch;
            const text = await getText();
            if (epoch !== fileEpoch || view !== revision) return;
            if (encoder.encode(text).length > fileLimit) throw new Error('Choose a configuration of 1 MiB or less.');
            await session.mutate('file_preview', { text, filename });
            await poll(view);
            if (view === revision && job()?.stage === 'review') await loadPage(0, view);
        });
    }

    async function action(name) {
        if (!job() || !transferControls(job()).includes(name)) return;
        const body = { action: name };
        if (name === 'start') {
            body.mode = el('mode').value;
            body.allow_default = body.mode === 'smart' && Boolean(job().default_line) && el('default').checked;
        }
        if (name === 'filename' || name === 'correct') body.value = el('response').value;
        await fileOperation(async view => {
            await session.mutate('file_action', body);
            await poll(view);
        });
    }

    function openSheet(sheet, trigger, initialFocus) {
        if (trigger?.closest('#sc-more')) {
            el('more').open = false;
            trigger = el('more').querySelector('summary');
        }
        trigger?.focus({preventScroll: true});
        sheetTriggers.set(sheet, trigger);
        sheet.showModal();
        initialFocus?.focus();
    }

    function loadSettings() {
        const config = lineSettings(), p = port();
        for (const id of ['wake', 'baud', 'frame']) el(id).closest('.sc-field').hidden = external(p);
        el('label').value = p?.label || '';
        el('wake').checked = Boolean(p?.wake_on_connect);
        el('baud').value = String(config.baud);
        el('frame').value = config.frame;
        el('frame').disabled = config.baud === 'auto';
        put('details-error', '');
    }

    function openDetails(trigger, field) {
        resetComplete = false;
        loadSettings();
        render();
        openSheet(el('details'), trigger, field);
    }

    function openInventory(trigger, login = false) {
        if (!connected() || working || picker || job() || snapshot.saved_busy) return;
        if (!el('saved')) {
            openDetails(trigger, !el('version').hidden ? el('version') : el('read-serial'));
            return;
        }
        const intent = login ? snapshot.saved_offer : {kind: 'inventory'};
        if (!inventoryRequest(intent, snapshot, el('saved-profile')?.value, el('saved-family').value)) return;
        inventoryIntent = intent;
        put('saved-context', usb(port()));
        put('saved-title', login ? 'Use saved account' : 'Read inventory');
        put('saved-start', login ? 'Sign in and read inventory' : 'Read inventory');
        show('saved-check', login);
        if (el('saved-choice')) show('saved-choice', login);
        el('saved-start').disabled = false;
        show('saved-changed', false);
        openSheet(el('saved'), trigger, login ? el('saved-profile') : el('saved-family'));
    }

    function transferWarning() {
        return transferInterruption(job(), working && (picker || Boolean(job())));
    }

    function guardExit(label, trigger, proceed) {
        const warning = leaveGuard.request(proceed);
        if (!warning) return;
        put('exit-title', job()?.stage === 'review' && !working ? 'Close this file preview?' : 'Stop this transfer?');
        put('exit-progress', warning);
        put('exit-confirm', label);
        openSheet(el('exit'), trigger);
    }

    for (const sheet of sheets) {
        sheet.addEventListener('close', () => {
            if (sheet.open) return;
            if (sheet === el('exit')) leaveGuard.cancel();
            if (sheet === el('saved')) inventoryIntent = null;
            const trigger = sheetTriggers.get(sheet);
            if (document.activeElement === document.body && !root.querySelector('dialog[open]')) {
                (trigger?.isConnected && trigger.getClientRects().length ? trigger : el('connect')).focus({preventScroll: true});
            }
        });
    }
    el('exit-confirm').onclick = () => {
        el('exit').close();
        leaveGuard.confirm();
    };
    el('workspace').addEventListener('click', event => {
        const close = event.target.closest('[data-sc-close]');
        if (close) { close.closest('dialog').close(); return; }
        const tool = event.target.closest('[data-sc-tool]');
        if (tool?.dataset.scTool === 'details') openDetails(tool);
        if (tool?.dataset.scTool === 'inventory') openInventory(tool);
    });
    document.addEventListener('click', event => {
        if (el('more').open && !el('more').contains(event.target)) el('more').open = false;
    });
    el('more').addEventListener('keydown', event => {
        if (event.key === 'Escape' && el('more').open) {
            event.preventDefault();
            el('more').open = false;
            el('more').querySelector('summary').focus();
        }
    });
    root.querySelector('.sc-section-nav')?.addEventListener('click', event => {
        const link = event.target.closest('a[href]');
        if (!link || link.target && link.target !== '_self' || link.hasAttribute('download') ||
            event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || !transferWarning()) return;
        event.preventDefault();
        guardExit('Stop and leave', link, () => {
            reset();
            window.location.assign(link.href);
        });
    });
    function switchCable(id, trigger) {
        if (id === selected) return;
        guardExit('Stop and switch cable', trigger, progress => {
            if (!ports.some(p => p.id === id)) return;
            select(id);
            if (progress) put('message', 'Previous port released. ' + progress);
        });
    }
    el('list').addEventListener('click', event => {
        const b = event.target.closest('[data-port]');
        if (b) switchCable(b.dataset.port, b);
    });
    el('port').addEventListener('change', () => {
        const requested = el('port').value;
        el('port').value = selected;
        switchCable(requested, el('port'));
    });
    el('login-action').onclick = () => openInventory(el('login-action'), true);
    if (el('saved-start')) el('saved-start').onclick = () => handle(async () => {
        const operation = inventoryRequest(inventoryIntent, snapshot, el('saved-profile')?.value, el('saved-family').value);
        if (!operation || !el('saved').open || working || picker) return;
        const view = revision;
        working = true;
        el('saved').close();
        render();
        try {
            await session.read(operation.op, operation.body);
            if (view === revision) {
                put('message', 'Reading switch inventory…');
                await poll(view);
            }
        } finally {
            if (view === revision) { working = false; render(); }
        }
    });
    el('manual').onclick = () => openDetails(el('manual'), el('baud'));
    el('connect').onclick = () => {
        if (!session.active) { handle(() => open('connect', false, true)); return; }
        guardExit('Stop and disconnect', el('connect'), progress => {
            returnedFile = nativePicker = null;
            reset().then(inventory);
            put('message', ['Session disconnected.', progress].filter(Boolean).join(' '));
        });
    };
    el('identify').onclick = () => handle(() => open('identify'));
    el('redetect').onclick = el('detail-redetect').onclick = () => {
        if (working || job() || picker || snapshot?.saved_busy) return;
        reconnect(true);
    };
    function readDevice(command, allowed) {
        if (!manualAllowed() || !el('details').open || working || !allowed.includes(command)) return;
        el('details').close(); terminal().focus();
        handle(() => session.write(command + '\r'));
    }
    el('version').onclick = () => readDevice(snapshot?.version_command, versionCommands);
    el('read-serial').onclick = () => readDevice(snapshot?.serial_command, serialCommands);
    el('reset-usb').onclick = () => handle(async () => {
        const p = port(), view = revision;
        if (!p || !el('details').open || el('reset-panel').hidden || el('reset-usb').disabled) return;
        // A reset can briefly remove the tty. Ignore stale inventory until it returns.
        clearTimeout(inventoryTimer);
        inventoryRun++;
        resetting = true;
        resetComplete = false;
        put('details-error', ''); put('message', ''); render();
        try {
            await request('ports/reset', { port: p.id, generation: p.generation });
            if (view === revision) {
                resetComplete = true;
                put('message', usb(p) + ' · USB adapter reset.');
            }
        } finally {
            resetting = false;
            render();
            if (!suspended && !authExpired) await inventory();
        }
    });
    el('baud').onchange = () => { el('frame').disabled = el('baud').value === 'auto'; };
    el('form').onsubmit = event => {
        event.preventDefault();
        const p = port(), view = revision;
        if (!p || el('save').disabled || authExpired) return;
        const label = el('label').value.trim(), config = { baud: el('baud').value, frame: el('frame').value };
        const changes = {};
        if (label !== (p.label || '')) changes.label = label;
        if (el('wake').checked !== Boolean(p.wake_on_connect)) changes.wake_on_connect = el('wake').checked;
        const resumeManual = session.active && ['waiting', 'listening'].includes(snapshot?.state) && config.baud !== 'auto';
        savingSettings = true;
        render();
        handle(async () => {
            try {
                if (Object.keys(changes).length) await request('ports/label', { port: p.id, generation: p.generation, ...changes });
                if (view !== revision) return;
                Object.assign(port(), changes);
                settings.set(p.id, config);
                el('details').close();
                if (resumeManual) await reconnect(false);
                else { put('message', 'Port settings saved.'); render(); }
            } finally {
                savingSettings = false;
                render();
            }
        });
    };
    el('paste-file').onclick = () => {
        if (!connected() || !snapshot.ready || snapshot.saved_busy || working || picker || job()) return;
        returnedFile = null;
        picker = true; render(); el('file').focus();
    };
    // Some mobile file pickers background the browser. Release the UART as usual.
    // A file returned by that picker can be reviewed after an explicit reconnection.
    el('file').onclick = () => { nativePicker = port()?.generation; };
    el('file').oncancel = () => { nativePicker = null; };
    el('file').onchange = () => {
        const file = el('file').files[0];
        const sameCable = nativePicker && nativePicker === port()?.generation;
        nativePicker = null;
        el('file').value = '';
        if (!file) return;
        if (connected() && picker) handle(() => preview(() => readConfiguration(file), file.name));
        else if (sameCable && file.size <= fileLimit) {
            returnedFile = file;
            put('message', 'File selected. Reconnect to this port and open an authenticated device prompt to review it.');
        } else if (sameCable) put('message', 'Choose a configuration of 1 MiB or less.');
    };
    // Capture paste before xterm can normalize or send it as manual input.
    el('screen').addEventListener('paste', event => {
        const text = event.clipboardData?.getData('text/plain');
        if (!text || !/[\r\n]/.test(text)) return;
        event.preventDefault(); event.stopImmediatePropagation();
        if (!connected() || working || snapshot.saved_busy || picker || job()) return;
        if (!snapshot.ready) {
            put('message', 'Open an authenticated Cisco or Huawei prompt before pasting multiple lines.');
            return;
        }
        picker = true; render();
        handle(() => preview(() => text, 'Clipboard'));
    }, true);
    el('mode').onchange = render;
    el('file-actions').onclick = event => {
        const b = event.target.closest('[data-action]');
        if (b && !b.disabled) handle(() => action(b.dataset.action));
    };
    el('file-close').onclick = () => {
        if (job()) handle(() => action(transferControls(job()).includes('clear') ? 'clear' : 'stop'));
        else { clearFile(); render(); }
    };
    el('prev').onclick = () => handle(() => fileOperation(view => loadPage(page - 1, view)));
    el('next-page').onclick = () => handle(() => fileOperation(view => loadPage(page + 1, view)));
    function suspend() {
        if (suspended) return;
        suspended = true; inventoryRun++; clearTimeout(inventoryTimer);
        returnedFile = null;
        const wasActive = session.active;
        const interrupted = transferWarning();
        reset();
        if (wasActive) put('message', ['Port released when you left the console.', interrupted].filter(Boolean).join(' '));
    }
    function resume() {
        if (!suspended || document.hidden) return;
        suspended = false;
        if (!authExpired) inventory();
    }
    window.addEventListener('pagehide', () => { nativePicker = returnedFile = null; suspend(); });
    window.addEventListener('pageshow', resume);
    document.addEventListener('visibilitychange', () => document.hidden ? suspend() : resume());
    if (document.hidden) suspend(); else inventory();
})();
