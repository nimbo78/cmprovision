"""Run with Python Playwright and Chromium. Uses the real terminal UI and a local fake cable."""
import os
from pathlib import Path

from playwright.sync_api import expect, sync_playwright


ROOT = Path(__file__).resolve().parents[2]
TERMINAL = (ROOT / "resources/views/partials/serial-terminal.blade.php").read_text(encoding="utf-8")


def check(page, resume):
    page.set_content(f"""
        <meta name="csrf-token" content="example">
        <div id="serial-console" data-reset-usb="1" data-base="/console">
            <p id="sc-message"></p><p id="sc-auth" hidden></p>{TERMINAL}
        </div>""")
    page.evaluate("""() => {
        const port = {id: 'by-id/sample', usb: '1-3', driver: 'ftdi_sio', generation: 'a'.repeat(64),
                      busy: false, wake_on_connect: false, resettable: true};
        window.Terminal = function () {};
        window.resets = 0;
        window.fetch = async url => {
            if (url === '/console/ports') return Response.json({ok: true, ports: [port]});
            if (url !== '/console/ports/reset') throw Error('Unexpected console operation');
            if (++window.resets === 1) await new Promise(resolve => window.finishReset = resolve);
            return Response.json({ok: true});
        };
        window.background = value => {
            Object.defineProperty(document, 'hidden', {value, configurable: true});
            document.dispatchEvent(new Event('visibilitychange'));
        };
    }""")
    page.add_script_tag(path=ROOT / "public/js/serial-console.js")
    details = page.locator("#sc-port-details")
    reset = page.locator("#sc-reset-usb")
    save = page.locator("#sc-save")
    details.click()
    reset.click()
    expect(reset).to_be_disabled()
    expect(save).to_be_disabled()
    page.evaluate("background(true)")
    if resume == "before":
        page.evaluate("background(false)")
    page.evaluate("finishReset()")
    page.wait_for_function("document.getElementById('sc-reset-label').textContent === 'Reset USB adapter'")
    if resume == "after":
        page.evaluate("background(false)")
    details.click()
    expect(save).to_be_enabled()
    expect(reset).to_be_enabled()
    reset.click()
    expect(page.locator("#sc-reset-help")).to_have_attribute("data-success", "")
    assert page.evaluate("window.resets") == 2


if __name__ == "__main__":
    with sync_playwright() as pw:
        browser = pw.chromium.launch(channel=os.getenv("PLAYWRIGHT_CHANNEL"))
        for timing in ("before", "after"):
            with browser.new_page() as tab:
                check(tab, timing)
                print(f"PASS: tab resumed {timing} reset finished")
        browser.close()
