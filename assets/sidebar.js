(() => {
    const sidebar = document.querySelector('#workspace-sidebar');
    const nav = sidebar.querySelector('nav');
    const toggle = document.querySelector('.sidebar-toggle');
    const backdrop = document.querySelector('.sidebar-backdrop');
    const storageKey = 'jci-jdp.sidebar-scroll:' + sidebar.querySelector('.brand').pathname;

    function setOpen(open) {
        document.body.classList.toggle('sidebar-open', open);
        toggle.setAttribute('aria-expanded', String(open));
    }

    function restoreScroll() {
        try {
            const savedPosition = window.sessionStorage.getItem(storageKey);
            if (savedPosition !== null) {
                nav.scrollTop = Number(savedPosition);
            }
        } catch {
            // The active link can still be revealed when storage is blocked.
        }

        const active = nav.querySelector('a.active');
        if (!active) {
            return;
        }

        const activeBounds = active.getBoundingClientRect();
        const visibleTop = nav.getBoundingClientRect().top + nav.clientTop;
        const visibleBottom = visibleTop + nav.clientHeight;
        if (activeBounds.top < visibleTop) {
            nav.scrollTop += activeBounds.top - visibleTop;
        } else if (activeBounds.bottom > visibleBottom) {
            nav.scrollTop += activeBounds.bottom - visibleBottom;
        }
    }

    window.addEventListener('pagehide', () => {
        try {
            window.sessionStorage.setItem(storageKey, String(nav.scrollTop));
        } catch {
            // Sidebar navigation also works without storage.
        }
    });
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            restoreScroll();
        }
    });

    const compact = window.matchMedia('(max-width: 760px)');
    const account = document.querySelector('.workspace-account');

    function closeDrawer() {
        setOpen(false);
        toggle.focus();
    }

    toggle.addEventListener('click', () => {
        if (document.body.classList.contains('sidebar-open')) {
            closeDrawer();
            return;
        }
        setOpen(true);
        const viewport = nav.getBoundingClientRect();
        const visibleLink = (link) => {
            const bounds = link.getBoundingClientRect();
            return bounds.top >= viewport.top - 1 && bounds.bottom <= viewport.bottom + 1;
        };
        const active = nav.querySelector('a.active');
        const firstVisible = active && visibleLink(active) ? active : Array.from(nav.querySelectorAll('a')).find(visibleLink);
        firstVisible?.focus({ preventScroll: true });
    });
    backdrop.addEventListener('click', closeDrawer);
    compact.addEventListener('change', () => setOpen(false));
    document.addEventListener('click', (event) => {
        if (account.open && !account.contains(event.target)) {
            account.open = false;
        }
    });
    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape') {
            return;
        }
        if (document.body.classList.contains('sidebar-open')) {
            closeDrawer();
        } else if (account.open) {
            account.open = false;
            account.querySelector('summary').focus();
        }
    });
    nav.querySelectorAll('a').forEach((link) => {
        link.addEventListener('click', () => setOpen(false));
    });

    restoreScroll();
})();
