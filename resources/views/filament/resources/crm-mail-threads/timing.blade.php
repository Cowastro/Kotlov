{{-- Opt-in local diagnostics. No URLs, messages, user data or network reporting. --}}
<script>
    (() => {
        const nav = performance.getEntriesByType('navigation')[0]
        if (!nav) return

        const php = {{ defined('LARAVEL_START') ? (int) round((microtime(true) - LARAVEL_START) * 1000) : 0 }}
        const table = document.querySelector('.fi-ta-table tbody tr, .fi-ta-empty-state')
        const report = tableFrame => {
            const ms = value => Math.round(value)
            const values = {
                php,
                prefetched: nav.deliveryType === 'navigational-prefetch',
                beforeRequest: ms(nav.requestStart),
                wait: ms(nav.responseStart - nav.requestStart),
                download: ms(nav.responseEnd - nav.responseStart),
                tableFrame,
                firstPaint: ms(performance.getEntriesByName('first-contentful-paint')[0]?.startTime ?? 0),
            }
            console.info('CRM mail timings (ms)', JSON.stringify(values))
        }
        requestAnimationFrame(() => requestAnimationFrame(() => {
            const frame = table?.getClientRects().length ? Math.round(performance.now()) : null
            if (document.readyState === 'complete') report(frame)
            else window.addEventListener('load', () => report(frame), { once: true })
        }))
    })()
</script>
