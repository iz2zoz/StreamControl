'use strict';
(() => {
    const header = document.querySelector('.app-topbar');
    if (!header) return;
    const nav = header.querySelector('[data-primary-nav]');
    const toggle = header.querySelector('[data-nav-toggle]');
    const groups = Array.from(header.querySelectorAll('[data-nav-group]'));
    const account = header.querySelector('[data-nav-group="account"]');
    const mobile = window.matchMedia('(max-width: 1100px)');
    if (!nav || !toggle) return;

    function toggleLabel() {
        const label = header.classList.contains('nav-mobile-open') ? 'Chiudi menu' : 'Apri menu';
        const badge = toggle.querySelector('[data-alert-count]');
        const detail = badge && !badge.hidden ? badge.querySelector('[data-alert-description]').textContent : '';
        toggle.setAttribute('aria-label',detail ? label + ' — ' + detail : label);
    }
    const closeGroups = except => {
        for (const group of groups) if (group !== except) group.open = false;
    };
    const closeMobile = (focus = false) => {
        header.classList.remove('nav-mobile-open');
        toggle.setAttribute('aria-expanded', 'false');
        toggleLabel();
        for (const group of groups) if (nav.contains(group)) group.open = false;
        if (focus && mobile.matches) toggle.focus();
    };
    header.classList.add('nav-enhanced');
    toggleLabel();
    toggle.addEventListener('click', () => {
        if (header.classList.contains('nav-mobile-open')) {
            closeMobile();
            return;
        }
        closeGroups();
        header.classList.add('nav-mobile-open');
        toggle.setAttribute('aria-expanded', 'true');
        toggleLabel();
        const current = nav.querySelector('.nav-group.is-current');
        if (current) current.open = true;
    });
    for (const group of groups) {
        group.querySelector('summary').addEventListener('click', () => {
            if (group.open) return; // the native summary will close it
            closeGroups(group);
            if (group === account && mobile.matches) closeMobile();
        });
    }
    nav.addEventListener('click', event => {
        if (event.target.closest('a[href]')) {
            // Keep normal link behaviour, including Ctrl/Cmd-click. Do not
            // reload manually or lose the current page's query parameters.
            closeGroups();
            closeMobile();
        }
    });
    document.addEventListener('pointerdown', event => {
        if (!header.contains(event.target)) {
            closeGroups();
            closeMobile();
        } else if (!event.target.closest('[data-nav-group]') &&
                   !event.target.closest('[data-nav-toggle]')) {
            closeGroups();
        }
    });
    document.addEventListener('focusin', event => {
        if (!header.contains(event.target)) {
            closeGroups();
            closeMobile();
        }
    });
    header.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        const open = event.target.closest('[data-nav-group][open]') ||
                     groups.find(group => group.open);
        if (open) {
            open.open = false;
            open.querySelector('summary').focus();
            event.preventDefault();
        } else if (mobile.matches && header.classList.contains('nav-mobile-open')) {
            closeMobile(true);
            event.preventDefault();
        }
    });
    const adapt = () => {
        const focusWasInNav = nav.contains(document.activeElement);
        const focusWasToggle = document.activeElement === toggle;
        const open = groups.find(group => group.open && group.contains(document.activeElement));
        const summary = open?.querySelector('summary');
        closeGroups();
        closeMobile();
        if (mobile.matches && focusWasInNav) toggle.focus();
        else if (!mobile.matches && focusWasToggle) nav.querySelector('a')?.focus();
        else if (summary) summary.focus();
    };
    if (mobile.addEventListener) mobile.addEventListener('change', adapt);
    else mobile.addListener(adapt);

    // Poll only the incident count, not the alert scan or a whole page.
    // The endpoint authenticates without extending the idle session.
    const badges = Array.from(header.querySelectorAll('[data-alert-count]'));
    let busy = false, stopped = false;
    function setCount(count) {
        const known = Number.isSafeInteger(count) && count >= 0;
        const description = known ? count + ' allarmi attivi' : 'Numero di allarmi non disponibile';
        for (const badge of badges) {
            badge.hidden = known && count === 0;
            badge.classList.toggle('is-unavailable', !known);
            badge.title = description;
            badge.querySelector('[data-alert-number]').textContent = known ? (count > 99 ? '99+' : String(count)) : '?';
            badge.querySelector('[data-alert-description]').textContent = description;
        }
        toggleLabel();
    }
    async function refresh() {
        if (busy || stopped || document.hidden) return;
        busy = true;
        try {
            const response = await fetch('navigation_status.php', { credentials:'same-origin', cache:'no-store' });
            if (response.status === 401) stopped = true;
            if (!response.ok) throw new Error('status');
            const state = await response.json();
            setCount(state.open);
        } catch {
            setCount(null);
        } finally { busy = false; }
    }
    window.setInterval(refresh, 30000);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) refresh();
    });
})();
