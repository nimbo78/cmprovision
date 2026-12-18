// The server owns the topology and port selection. Only presentation state survives a poll here.
document.addEventListener('alpine:init', () => {
    Alpine.data('portsMap', () => ({
        filter: [],
        expanded: {},
        cleanup: null,
        toggle(s) {
            this.filter = this.filter.includes(s) ? this.filter.filter(x => x !== s) : this.filter.concat(s);
        },
        dim(states, never) {
            return this.filter.length > 0 && (never || !states.some(s => this.filter.includes(s)));
        },
        init() {
            const root = this.$el;
            const tip = root.querySelector('.ports-peer-tip');
            const events = new AbortController();
            const listen = (target, event, handler, capture = false) =>
                target.addEventListener(event, handler, { signal: events.signal, capture });
            let hovered;
            const hide = () => {
                hovered = null;
                tip.hidden = true;
            };
            const details = tile => [tile.dataset.interface, tile.dataset.rate].filter(Boolean).join(' · ');
            const reveal = event => {
                const tile = event.target.closest('[data-peer]');
                if (!tile || tile === hovered || (event.type === 'focusin' && !tile.matches(':focus-visible'))) return;
                hovered = tile;
                const second = document.createElement('strong');
                second.textContent = details(tile);
                tip.replaceChildren(document.createTextNode(tile.dataset.peer), second);
                tip.hidden = false;
                const rect = tile.getBoundingClientRect();
                tip.style.left = Math.max(6, Math.min(rect.left + (rect.width - tip.offsetWidth) / 2,
                    document.documentElement.clientWidth - tip.offsetWidth - 6)) + 'px';
                tip.style.top = (rect.top > tip.offsetHeight + 64 ? rect.top - tip.offsetHeight - 7 : rect.bottom + 7) + 'px';
            };
            listen(root, 'pointerover', e => { if (e.pointerType === 'mouse') reveal(e); });
            listen(root, 'focusin', reveal);
            listen(root, 'pointerout', e => { if (hovered && !hovered.contains(e.relatedTarget)) hide(); });
            listen(root, 'focusout', hide);
            listen(root, 'click', hide);
            listen(document, 'keydown', e => { if (e.key === 'Escape') hide(); });

            let frame;
            const update = () => {
                if (frame) return;
                frame = requestAnimationFrame(() => {
                    frame = null;
                    if (hovered && (!hovered.isConnected || hovered.dataset.peer !== tip.firstChild?.textContent ||
                        details(hovered) !== tip.lastChild?.textContent)) hide();
                    const row = root.querySelector('.ports-trace');
                    if (row) drawCable(row);
                });
            };
            listen(window, 'resize', () => { hide(); update(); });
            listen(window, 'scroll', e => {
                hide();
                if (e.target instanceof Element && root.contains(e.target)) update();
            }, true);
            const resize = new ResizeObserver(update);
            resize.observe(root);
            // Livewire morphs the selected pair and Alpine pages banks without reloading the document.
            const morph = new MutationObserver(update);
            morph.observe(root, { subtree: true, childList: true, attributes: true,
                attributeFilter: ['data-peer', 'data-interface', 'data-rate', 'aria-pressed', 'data-per', 'style'] });
            this.cleanup = () => {
                events.abort();
                resize.disconnect();
                morph.disconnect();
                cancelAnimationFrame(frame);
            };
        },
        destroy() { this.cleanup(); },
    }));

    Alpine.data('portsBanks', () => ({
        per: 4, page: 0, overflow: false, cleanup: null,
        visible(bank) {
            return bank === 4 ? this.per > 1 || this.page === 4 : bank >= this.page && bank < this.page + this.per;
        },
        center() {
            const panel = this.$el.querySelector('.ports-panel-scroll');
            if (!panel) return;
            const tile = panel.querySelector('.selected, .peer-target') || panel.querySelector('[data-peer]');
            const bank = Number(tile?.closest('[data-bank]')?.dataset.bank || 0);
            this.page = bank === 4 && this.per > 1 ? 0 : bank - bank % this.per;
            this.$nextTick(() => {
                if (tile && panel.scrollWidth > panel.clientWidth + 1) {
                    const rect = tile.getBoundingClientRect();
                    panel.scrollLeft += rect.left - panel.getBoundingClientRect().left + (rect.width - panel.clientWidth) / 2;
                }
            });
        },
        init() {
            const area = this.$el;
            const rack = area.classList.contains('ports-rack');
            const panel = area.querySelector('.ports-panel-scroll');
            // x-show finishes hiding the old banks after the outer panel has resized.
            const contents = new ResizeObserver(() => {
                this.overflow = panel.scrollWidth > panel.clientWidth + 1;
            });
            contents.observe(panel);
            contents.observe(panel.querySelector('.ports-panel'));
            // Equal-width panels must each get a first layout, independent of the page's Alpine scope.
            let lastWidth;
            const observer = new ResizeObserver(([entry]) => {
                const width = entry.contentRect.width;
                if (!area.isConnected || lastWidth === width) return;
                lastWidth = width;
                const touch = matchMedia('(pointer:coarse)').matches;
                this.per = !rack || width >= (touch ? 1340 : 910) ? 4 : width >= (touch ? 760 : 580) ? 2 : 1;
                this.center();
            });
            observer.observe(area);
            this.cleanup = () => {
                contents.disconnect();
                observer.disconnect();
            };
        },
        destroy() { this.cleanup(); },
    }));

    function drawCable(row) {
        const from = row.previousElementSibling?.querySelector('.ports-tile.selected,.peer-target');
        const to = row.nextElementSibling?.querySelector('.ports-tile.selected,.peer-target');
        const endpoints = [from, to];
        const offscreen = endpoints.some(el => {
            if (!el?.offsetWidth) return true;
            const box = el.closest('.ports-panel-scroll')?.getBoundingClientRect();
            const rect = el.getBoundingClientRect();
            return box && (rect.left < box.left || rect.right > box.right);
        });
        row.classList.toggle('ports-out-of-view', offscreen);
        if (offscreen) return;
        const rect = row.getBoundingClientRect();
        const [x, u] = endpoints.map(el => {
            const b = el.getBoundingClientRect();
            return b.left + b.width / 2 - rect.left;
        });
        const space = row.querySelector('.ports-endpoints').offsetWidth + 24;
        const right = Math.min(x, u) < space;
        // A projected cable through a different socket would be misleading. Keep the two highlighted
        // sockets and the labelled connection instead if the ports face away or space is tight.
        const facing = from.nextElementSibling?.classList.contains('ports-num') &&
            to.previousElementSibling?.classList.contains('ports-num');
        row.classList.toggle('ports-no-stem', !facing || (right && rect.width - Math.max(x, u) < space));
        row.classList.toggle('ports-caption-right', right);
        const svg = row.querySelector(':scope > svg');
        const h = rect.height;
        for (const path of svg.querySelectorAll('path'))
            path.setAttribute('d', 'M ' + x + ' -4 C ' + x + ' ' + h * .6 + ' ' + u + ' ' + h * .4 + ' ' + u + ' ' + (h + 4));
        svg.querySelectorAll('circle').forEach((circle, i) => {
            circle.setAttribute('cx', i ? u : x);
            circle.setAttribute('cy', i ? h + 4 : -4);
        });
    }
});
