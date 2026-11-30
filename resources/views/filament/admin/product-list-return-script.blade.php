<script>
    (() => {
        const mobile = window.matchMedia('(width < 640px)');
        const list = new URL(@js(\App\Filament\Resources\Products\ProductResource::getUrl('index')));
        const scrollKey = 'products-list-scroll';

        if (location.pathname === list.pathname) {
            document.addEventListener('click', (event) => {
                if (!mobile.matches || event.defaultPrevented || event.button !== 0 ||
                    event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                    return;
                }

                const link = event.target.closest('.products-workspace .fi-ta-row a[href]');
                if (!link || link.target && link.target !== '_self') return;

                const product = new URL(link.href);
                const productPath = product.pathname.slice(list.pathname.length + 1);
                if (product.origin !== list.origin || !product.pathname.startsWith(list.pathname + '/') ||
                    !/^\d+(\/edit)?$/.test(productPath)) return;

                const scroll = Math.round(window.scrollY);
                history.replaceState({ ...history.state, productsListScroll: scroll }, '');
                product.hash = new URLSearchParams([[scrollKey, scroll], ['products-list-query', location.search]]);
                event.preventDefault();
                location.assign(product);
            });

            window.addEventListener('pageshow', (event) => {
                if (!mobile.matches) return;

                const returnScroll = new URLSearchParams(location.hash.slice(1)).get(scrollKey);
                const backNavigation = event.persisted ||
                    performance.getEntriesByType('navigation')[0]?.type === 'back_forward';
                const scroll = returnScroll === null ? history.state?.productsListScroll : Number(returnScroll);
                if ((returnScroll === null && !backNavigation) || !Number.isSafeInteger(scroll) || scroll < 0) return;

                if (returnScroll !== null) {
                    history.replaceState({ ...history.state, productsListScroll: scroll }, '', location.pathname + location.search);
                }
                requestAnimationFrame(() => window.scrollTo({ top: scroll, behavior: 'instant' }));
            });

            return;
        }

        const fragment = new URLSearchParams(location.hash.slice(1));
        const scroll = fragment.get(scrollKey);
        if (scroll === null) return;
        const query = fragment.get('products-list-query') || '';
        if (query && !query.startsWith('?')) return;

        list.search = query;
        list.hash = new URLSearchParams([[scrollKey, scroll]]);
        const returnLink = document.querySelector('.product-list-return-link');
        if (returnLink) returnLink.href = list.href;
    })();
</script>
