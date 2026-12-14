(() => {
    const panel = document.querySelector('[data-pump-product-check][data-product-id]');
    const link = panel?.querySelector('.pump-check__action');
    if (!link || !window.PumpCheckMemory) return;
    const original = link.href;
    const restore = () => {
        link.href = window.PumpCheckMemory.restore(panel.dataset.productId, original) || original;
        panel.dataset.pumpMemoryReady = 'true';
    };
    restore();
    link.addEventListener('click', restore);
    window.addEventListener('pageshow', restore);
})();
