(() => {
    const panel = document.querySelector('[data-pump-product-check][data-product-id]');
    const link = panel?.querySelector('.pump-check__action');
    if (!link || !window.PumpCheckMemory) return;
    const original = link.href;
    const box = panel.querySelector('[data-pump-last-result]');
    let evidence = {};
    let speeds = {};
    try { evidence = JSON.parse(panel.querySelector('[data-pump-evidence]')?.textContent || '{}'); } catch (_) { /* Keep history unconfirmed. */ }
    try { speeds = JSON.parse(panel.querySelector('[data-pump-speeds]')?.textContent || '{}'); } catch (_) { /* Do not guess the speed. */ }
    const restore = () => {
        link.href = window.PumpCheckMemory.restore(panel.dataset.productId, original) || original;
        if (box) {
            const summary = window.PumpCheckMemory.summary(panel.dataset.productId, original, evidence, speeds);
            box.hidden = !summary;
            if (summary) {
                panel.dataset.hasLastResult = 'true';
                box.querySelector('[data-pump-last-point]').textContent = [summary.point, summary.speed?.replace(/^Скорость /u, 'ск. ')].filter(Boolean).join(' · ');
                const status = box.querySelector('[data-pump-last-status]');
                status.textContent = summary.label;
                status.dataset.state = summary.state;
                box.title = `Последняя проверка: ${[summary.point, summary.speed].filter(Boolean).join(' · ')}. ${summary.label}. Проверка напора не подтверждает монтажную совместимость.`;
            } else {
                delete panel.dataset.hasLastResult;
            }
        }
        panel.dataset.pumpMemoryReady = 'true';
    };
    restore();
    link.addEventListener('click', restore);
    window.addEventListener('pageshow', restore);
    window.addEventListener('storage', restore);
})();
