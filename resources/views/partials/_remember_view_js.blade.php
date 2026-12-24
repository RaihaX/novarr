{{-- Included INSIDE a page's own script: the Grid / Table choice remembered per browser, for the pages with a
     .lib-viewtoggle switch (the Books library, Series by author). ?view= is the source of truth, localStorage
     (the page's own key) the per-browser memory; the session remembers it server-side too. Runs at once, so the
     remembered view replaces the page before it is read. True when it is leaving for the other view: the page
     script stops there. --}}
    const rememberView = (page, key) => {
        const store = {
            get() { try { return localStorage.getItem(key); } catch (e) { return null; } },
            set(v) { try { localStorage.setItem(key, v); } catch (e) { /* private window */ } },
        };
        document.querySelectorAll('[data-view-choice]').forEach(a =>
            a.addEventListener('click', () => store.set(a.dataset.viewChoice)));

        const params = new URLSearchParams(location.search);
        const remembered = store.get();
        if (!params.has('view') && (remembered === 'grid' || remembered === 'table') && remembered !== page.dataset.view) {
            params.set('view', remembered);
            const url = `${location.pathname}?${params}${location.hash}`;
            window.Turbo ? Turbo.visit(url, { action: 'replace' }) : location.replace(url);
            return true;
        }
        if (params.has('view')) store.set(page.dataset.view);
        return false;
    };
