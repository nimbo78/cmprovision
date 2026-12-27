            <div id="sc-empty" class="cmp-card sc-placeholder">
                <h2 id="sc-empty-title">Checking USB adapters…</h2>
                <p id="sc-empty-help"></p>
                <a class="cmp-btn cmp-btn-secondary" data-station-ports href="/ports">Back to Ports</a>
            </div>
            <div id="sc-workspace" hidden>
                <svg class="sc-icon-defs" aria-hidden="true" focusable="false" xmlns="http://www.w3.org/2000/svg">
                    <symbol id="sc-icon-terminal" viewBox="0 0 24 24"><rect x="2.5" y="4" width="19" height="16" rx="3"/><path d="m6 9 3 3-3 3m6 0h5"/></symbol>
                    <symbol id="sc-icon-plug" viewBox="0 0 24 24"><path d="m13 7 4 4m-6-2 4 4-4 4a3 3 0 0 1-4-4l4-4Zm3-3 3-3m0 6 3-3M8 16l-5 5"/></symbol>
                    <symbol id="sc-icon-stop" viewBox="0 0 24 24"><rect x="5" y="5" width="14" height="14" rx="2"/></symbol>
                    <symbol id="sc-icon-reset" viewBox="0 0 24 24"><path d="M3 4v6h6M3.5 10a9 9 0 1 1 1.8 8"/></symbol>
                    <symbol id="sc-icon-scan" viewBox="0 0 24 24"><path d="M4 9V5h4m8 0h4v4M4 15v4h4m8 0h4v-4M7 12h3l2-4 2 8 2-4h2"/></symbol>
                    <symbol id="sc-icon-file" viewBox="0 0 24 24"><path d="M6 3h8l4 4v14H6zM14 3v5h4M9 12h6m-6 4h6"/></symbol>
                    <symbol id="sc-icon-details" viewBox="0 0 24 24"><path d="M3 7h3m5 0h10M3 17h10m5 0h3"/><circle cx="8.5" cy="7" r="2.5"/><circle cx="15.5" cy="17" r="2.5"/></symbol>
                </svg>
                <aside class="cmp-card sc-sidebar">
                    <div class="sc-heading"><h2>USB cables</h2><span id="sc-count"></span></div>
                    <ul id="sc-list"></ul>
                </aside>
                <label class="sc-mobile">Console line <select id="sc-port" class="cmp-field"></select></label>
                <section class="cmp-card sc-panel" aria-labelledby="sc-target">
                    <div class="sc-heading">
                        <div class="sc-target">
                            <svg aria-hidden="true" class="sc-icon"><use href="#sc-icon-terminal"/></svg>
                            <div><h2 id="sc-target"></h2><p id="sc-meta"></p></div>
                        </div>
                        <span class="sc-status" id="sc-badge"></span>
                    </div>
                    <div class="sc-toolbar" role="group" aria-label="Terminal actions">
                        <button type="button" id="sc-connect" class="cmp-btn sc-connect-slot"><svg aria-hidden="true" class="sc-icon"><use id="sc-connect-icon" href="#sc-icon-plug"/></svg><span id="sc-connect-label">Connect</span></button>
                        <button type="button" id="sc-identify" class="cmp-btn cmp-btn-secondary"><svg aria-hidden="true" class="sc-icon"><use href="#sc-icon-scan"/></svg>Identify</button>
                        <button type="button" id="sc-paste-file" class="cmp-btn cmp-btn-secondary" hidden><svg aria-hidden="true" class="sc-icon"><use href="#sc-icon-file"/></svg>Send file…</button>
                        <button type="button" id="sc-inventory" data-sc-tool="inventory" class="cmp-btn cmp-btn-secondary sc-desktop-tool" hidden>Read inventory…</button>
                        <button type="button" id="sc-port-details" data-sc-tool="details" aria-haspopup="dialog" aria-controls="sc-details" class="cmp-btn cmp-btn-secondary sc-desktop-tool"><svg aria-hidden="true" class="sc-icon"><use href="#sc-icon-details"/></svg>Port details</button>
                        <details id="sc-more" class="sc-more"><summary class="cmp-btn cmp-btn-secondary">More</summary>
                            <div class="sc-more-menu">
                                <button type="button" id="sc-more-inventory" data-sc-tool="inventory" hidden>Read inventory…</button>
                                <button type="button" data-sc-tool="details" aria-haspopup="dialog" aria-controls="sc-details">Port details</button>
                            </div>
                        </details>
                    </div>
                    <div id="sc-terminal-pane" class="sc-pane">
                        <div id="sc-placeholder" class="sc-placeholder">
                            <h3><svg aria-hidden="true" class="sc-icon"><use href="#sc-icon-terminal"/></svg><span id="sc-placeholder-title"></span></h3>
                            <p id="sc-placeholder-help"></p>
                            <div id="sc-wait-actions" class="sc-actions" hidden>
                                <button type="button" id="sc-manual" class="cmp-btn cmp-btn-secondary" aria-haspopup="dialog" aria-controls="sc-details">Set line settings</button>
                                <button type="button" id="sc-redetect" class="cmp-btn cmp-btn-secondary">Re-detect</button>
                            </div>
                        </div>
                        <div id="sc-screen" aria-label="Serial terminal" hidden></div>
                        <div id="sc-login" class="sc-inline-status" hidden>
                            <div><strong id="sc-login-title"></strong><p id="sc-login-help"></p></div>
                            <button type="button" id="sc-login-action" class="cmp-btn cmp-btn-secondary" aria-haspopup="dialog" hidden>Use saved account…</button>
                        </div>
                        <section id="sc-transfer" aria-labelledby="sc-file-heading" hidden>
                            <div class="sc-transfer-head"><h3 id="sc-file-heading">Send configuration file</h3>
                                <button type="button" id="sc-file-close" class="cmp-btn cmp-btn-secondary">Close</button>
                            </div>
                            <div id="sc-picker">
                                <label class="sc-field">Choose a UTF-8 configuration up to 1 MiB
                                    <input type="file" id="sc-file">
                                </label>
                            </div>
                            <div id="sc-job" hidden>
                                <strong id="sc-filename"></strong><p id="sc-progress-text"></p>
                                <progress id="sc-progress" aria-label="Commands returned to prompt"></progress>
                                <p id="sc-notice" role="status"></p>
                                <div id="sc-review" hidden>
                                    <label class="sc-field">Sending mode
                                        <select class="cmp-field" id="sc-mode">
                                            <option value="bulk">Automatic · answer Yes and accept defaults</option>
                                            <option value="smart">Smart · ask before confirming</option>
                                            <option value="step">Step through</option>
                                        </select>
                                    </label>
                                    <label id="sc-default-choice" hidden><input type="checkbox" id="sc-default"> <span id="sc-default-label"></span></label>
                                    <ol id="sc-rows" aria-label="Original file lines"></ol>
                                    <div class="sc-actions" id="sc-pagination" hidden>
                                        <button type="button" class="cmp-btn cmp-btn-secondary" id="sc-prev">Previous</button>
                                        <span id="sc-page-number"></span><button type="button" class="cmp-btn cmp-btn-secondary" id="sc-next-page">Next</button>
                                    </div>
                                </div>
                                <label class="sc-field" id="sc-response-field" hidden><span id="sc-response-label"></span>
                                    <input type="text" id="sc-response" class="cmp-field font-mono" autocomplete="off" spellcheck="false">
                                </label>
                                <div id="sc-file-actions" class="sc-actions"></div>
                            </div>
                        </section>
                    </div>
                    <dialog class="sc-sheet sc-details" id="sc-details" aria-labelledby="sc-details-title">
                        <div class="sc-sheet-heading"><div><p id="sc-connection"></p><h2 id="sc-details-title">Port details</h2></div>
                            <button type="button" class="cmp-btn cmp-btn-secondary" data-sc-close>Close</button>
                        </div>
                        <div class="sc-sheet-body">
                          <p id="sc-details-progress" class="sc-inline-status" hidden></p>
                          <dl>
                            <dt>Stable port</dt><dd><code id="sc-path"></code></dd>
                            <dt>Observed hostname</dt><dd id="sc-hostname"></dd>
                            <dt>Device serial</dt><dd><span id="sc-device-serial"></span> <button type="button" id="sc-read-serial" class="cmp-btn cmp-btn-secondary" hidden>Read serial number</button></dd>
                            <dt>Platform</dt><dd><span id="sc-platform"></span> <button type="button" id="sc-version" class="cmp-btn cmp-btn-secondary" hidden>Read version</button></dd>
                          </dl>
                          <form id="sc-form" class="sc-settings">
                            <label class="sc-field">Baud rate<select class="cmp-field" id="sc-baud"><option value="auto">Auto</option>
                                <option>9600</option><option>19200</option><option>38400</option><option>57600</option><option>115200</option>
                            </select></label>
                            <label class="sc-field">Manual format<select class="cmp-field" id="sc-frame" disabled>
                                <option value="8n1">8N1</option><option value="8n2">8N2</option><option value="7e1">7E1</option><option value="8e1">8E1</option><option value="7o1">7O1</option><option value="8o1">8O1</option>
                            </select></label>
                            <p class="sc-help sc-wide">Line settings apply at the next connection.</p>
                            <button type="button" id="sc-detail-redetect" class="cmp-btn cmp-btn-secondary sc-wide" hidden>Re-detect line</button>
                            <label class="sc-field sc-wide">Cable label<input class="cmp-field" id="sc-label" maxlength="64" placeholder="e.g. Rack 2 console" autocomplete="off"></label>
                            <div class="sc-field sc-wide">
                                <label><input type="checkbox" id="sc-wake" aria-describedby="sc-wake-help"> Send Enter on connect</label>
                                <span class="sc-help" id="sc-wake-help">After one quiet second or a login invitation. On a silent console, Enter can submit a pending command.</span>
                            </div>
                          </form>
                          <div id="sc-reset-panel" hidden>
                            <button type="button" class="cmp-btn cmp-btn-secondary" id="sc-reset-usb" aria-describedby="sc-reset-help" disabled>
                                <svg aria-hidden="true" class="sc-icon"><use href="#sc-icon-reset"/></svg>
                                <span id="sc-reset-label">Reset USB adapter</span>
                            </button>
                            <p id="sc-reset-help" role="status"></p>
                          </div>
                          <p id="sc-details-error" role="alert"></p>
                        </div>
                        <div class="sc-sheet-foot">
                            <button type="button" class="cmp-btn cmp-btn-secondary" data-sc-close>Cancel</button>
                            <button type="submit" form="sc-form" id="sc-save" class="cmp-btn">Save settings</button>
                        </div>
                    </dialog>
                    <dialog class="sc-sheet" id="sc-exit" aria-labelledby="sc-exit-title" aria-describedby="sc-exit-progress">
                        <div class="sc-sheet-heading"><h2 id="sc-exit-title">Stop this transfer?</h2></div>
                        <div class="sc-sheet-body"><p id="sc-exit-progress"></p></div>
                        <div class="sc-sheet-foot">
                            <button type="button" class="cmp-btn cmp-btn-secondary" data-sc-close autofocus>Keep session</button>
                            <button type="button" class="cmp-btn sc-sheet-danger" id="sc-exit-confirm"></button>
                        </div>
                    </dialog>
                </section>
            </div>
