/*
 * Follow settings links saved before sections had their own URLs.
 * Plain script (no build step): the browser runs it, node tests require() it.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) {
        module.exports = factory();
    } else {
        var api = factory();
        root.SettingsAnchors = api;
        if (root.location && /\/settings\/?$/.test(root.location.pathname)) {
            var follow = function () {
                var to = api.redirect(root.location.pathname, root.location.search, root.location.hash);
                if (to) root.location.replace(to);
            };
            follow();
            root.addEventListener('hashchange', follow);
        }
    }
}(typeof self !== 'undefined' ? self : this, function () {
    'use strict';

    /* the section (its id) => the tab that holds it; the same table as Settings::GROUPS and the views */
    var TAB_OF = {
        'updates': 'updates',
        'services': 'status',
        'backup': 'backup',
        'station-power': 'storage',
        'station-setup': 'system',
        'station-access': 'system',
        'remote-console': 'system',
        'time': 'time',
        'storage': 'storage',
        'wifi': 'network',
        'rescue-wifi': 'network',
        'network-profiles': 'ethernet',
        'network-role-form': 'ethernet',
        'reprovision-primary': 'ethernet',
        'vlan': 'ethernet',
        'switches': 'switches',
        'dhcp': 'dhcp',
        'utility-os': 'provisioning',
        'usb-prep': 'usb-prep',
        'netbox': 'netbox',
        'reprovision': 'reprovision',
        'reprovision-key': 'reprovision',
        'reprovision-accounts': 'reprovision',
        'hdmi-display': 'displays',
        'fpms-display': 'displays',
        'notifications': 'notifications'
    };

    function currentTab(search) {
        var m = /(?:^|[?&])tab=([^&]*)/.exec(search || '');
        if (!m) return 'status';
        try {
            return decodeURIComponent(m[1]);
        } catch (e) {
            return m[1];   // not readable: not the name of a tab, so the section's own tab is not the open one
        }
    }

    /* the address to go to, or null when the section is on the open tab (or is none of ours) */
    function redirect(pathname, search, hash) {
        var id = (hash || '').replace(/^#/, '');
        if (!Object.prototype.hasOwnProperty.call(TAB_OF, id)) return null;
        if (TAB_OF[id] === currentTab(search)) return null;
        return pathname + '?tab=' + TAB_OF[id] + '#' + id;
    }

    return { redirect: redirect, TAB_OF: TAB_OF };
}));
