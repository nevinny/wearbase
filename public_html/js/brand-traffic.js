(() => {
    const script = document.currentScript;
    const send = (ids) => {
        if (!ids.length) return;
        fetch(script.dataset.endpoint, {
            method: 'POST', credentials: 'omit', keepalive: true,
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify(ids)
        }).catch(() => {});
    };
    const seen = new Set();
    let observer;
    function observe() {
        if (document.visibilityState !== 'visible') {
            observer?.disconnect();
            return;
        }
        if (script.dataset.brand) {
            if (!seen.size) send([Number(script.dataset.brand)]);
            seen.add(script.dataset.brand);
            return;
        }
        if (!window.IntersectionObserver) return;
        observer ??= new IntersectionObserver(entries => {
            if (document.visibilityState !== 'visible') return;
            const ids = [];
            for (const entry of entries) {
                if (!entry.isIntersecting || entry.intersectionRatio < 0.5) continue;
                const id = Number(entry.target.dataset.catalogBrand);
                observer.unobserve(entry.target);
                if (!seen.has(id)) ids.push(id);
                seen.add(id);
            }
            send(ids);
        }, {threshold: 0.5});
        document.querySelectorAll('[data-catalog-brand]').forEach(card => observer.observe(card));
    }
    document.addEventListener('visibilitychange', observe);
    observe();
})();
