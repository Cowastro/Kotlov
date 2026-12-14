// Map picker for Europochta branches (Yandex Maps JS API 2.1). Loaded with the branch picker;
// does nothing until a picker with data-map-key opens it.
window.evropochtaBranchMap = (() => {
    const DAYS = ['Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'];
    let scriptPromise = null;
    let pointsPromise = null;
    let dialog = null;
    let map = null;
    let manager = null;
    let onChoose = null;
    let shownIds = null;

    const escape = value => String(value ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    function loadScript(key) {
        if (window.ymaps) return Promise.resolve(window.ymaps);
        scriptPromise ||= new Promise((resolve, reject) => {
            const script = document.createElement('script');
            script.src = 'https://api-maps.yandex.ru/2.1/?lang=ru_RU&apikey=' + encodeURIComponent(key);
            script.async = true;
            script.onload = () => window.ymaps.ready(() => resolve(window.ymaps));
            script.onerror = () => { scriptPromise = null; reject(new Error('Карта не загрузилась.')); };
            document.head.append(script);
        });
        return scriptPromise;
    }

    function loadPoints(url) {
        pointsPromise ||= fetch(url, { headers: { Accept: 'application/json' } })
            .then(response => response.ok ? response.json() : Promise.reject(new Error('Список отделений временно недоступен.')))
            .then(data => data.points || [])
            .catch(error => { pointsPromise = null; throw error; });
        return pointsPromise;
    }

    function balloon(point) {
        const today = (new Date().getDay() || 7);
        const day = point.schedule?.[today];
        const todayText = day ? (day.work ? 'Сегодня ' + day.work + (day.lunch ? ', обед ' + day.lunch : '') : 'Сегодня выходной') : (point.hours || '');
        const week = Object.keys(point.schedule || {}).length
            ? '<ul>' + DAYS.map((name, index) => {
                const item = point.schedule[index + 1];
                const text = item ? (item.work ? item.work + (item.lunch ? ' · обед ' + item.lunch : '') : 'выходной') : '—';
                return '<li' + (index + 1 === today ? ' class="is-today"' : '') + '>' + name + ': ' + escape(text) + '</li>';
            }).join('') + '</ul>'
            : '';
        return '<div class="evropochta-balloon"><b>' + escape(point.label) + '</b>'
            + (todayText ? '<p class="is-today">' + escape(todayText) + '</p>' : '')
            + week
            + (point.heavy ? '<p>Принимает посылки свыше 30 кг</p>' : '')
            + '<button type="button" data-evropochta-choose="' + escape(point.id) + '">Выбрать это отделение</button></div>';
    }

    function ensureDialog() {
        if (dialog) return dialog;
        dialog = document.createElement('dialog');
        dialog.className = 'evropochta-map-dialog';
        dialog.setAttribute('aria-label', 'Выбор отделения Европочты на карте');
        dialog.innerHTML = '<div class="evropochta-map-dialog__bar"><strong>Отделения Европочты</strong>'
            + '<input type="search" placeholder="Город или улица" aria-label="Найти на карте" data-map-search>'
            + '<button type="button" class="evropochta-map-dialog__close" aria-label="Закрыть" data-map-close>✕</button></div>'
            + '<div class="evropochta-map-dialog__map" data-map-canvas></div>'
            + '<p class="evropochta-map-dialog__status" role="status" data-map-status></p>';
        document.body.append(dialog);
        dialog.querySelector('[data-map-close]').addEventListener('click', () => dialog.close());
        dialog.addEventListener('click', event => {
            if (event.target === dialog) { dialog.close(); return; }
            const choose = event.target.closest('[data-evropochta-choose]');
            if (choose && onChoose) {
                onChoose(choose.dataset.evropochtaChoose);
                dialog.close();
            }
        });
        dialog.querySelector('[data-map-search]').addEventListener('input', event => filter(event.target.value));
        return dialog;
    }

    function normalize(value) {
        return String(value).toLowerCase().replace(/ё/g, 'е').replace(/[^\p{L}\p{N}]+/gu, ' ').trim();
    }

    function filter(query) {
        if (!manager) return;
        const terms = normalize(query).split(' ').filter(Boolean);
        manager.setFilter(object => shownIds.has(object.properties.id)
            && terms.every(term => object.properties.search.includes(term)));
        const visible = manager.objects.getAll().filter(object => manager.getObjectState(object.id).isFilteredOut === false);
        if (terms.length && visible.length) {
            map.setBounds(ymaps.util.bounds.fromPoints(visible.map(object => object.geometry.coordinates)), { checkZoomRange: true, zoomMargin: 40 }).then(() => {
                if (map.getZoom() > 15) map.setZoom(15);
            });
        }
        dialog.querySelector('[data-map-status]').textContent = terms.length ? 'Найдено отделений: ' + visible.length : '';
    }

    async function open(root, choose) {
        onChoose = choose;
        const allowed = Object.keys(JSON.parse(root.dataset.branches || '{}'));
        ensureDialog();
        const status = dialog.querySelector('[data-map-status]');
        dialog.querySelector('[data-map-search]').value = '';
        status.textContent = 'Загружаем карту…';
        dialog.showModal();
        try {
            const [ymaps, points] = await Promise.all([loadScript(root.dataset.mapKey), loadPoints(root.dataset.mapPoints)]);
            shownIds = new Set(allowed.length ? allowed : points.map(point => point.id));
            if (!map) {
                map = new ymaps.Map(dialog.querySelector('[data-map-canvas]'), { center: [53.9, 27.56], zoom: 6, controls: ['zoomControl', 'geolocationControl'] }, { suppressMapOpenBlock: true });
                manager = new ymaps.ObjectManager({ clusterize: true, gridSize: 64 });
                manager.objects.options.set({ preset: 'islands#redDotIcon' });
                manager.clusters.options.set({ preset: 'islands#blackClusterIcons' });
                manager.add({
                    type: 'FeatureCollection',
                    features: points.map(point => ({
                        type: 'Feature', id: point.id,
                        geometry: { type: 'Point', coordinates: [point.lat, point.lng] },
                        properties: { id: point.id, search: normalize(point.label), balloonContent: balloon(point), hintContent: point.label },
                    })),
                });
                map.geoObjects.add(manager);
            }
            manager.setFilter(object => shownIds.has(object.properties.id));
            map.container.fitToViewport();
            // Whole country on any screen width: fit every shown branch.
            const coords = points.filter(point => shownIds.has(point.id)).map(point => [point.lat, point.lng]);
            if (coords.length) map.setBounds(ymaps.util.bounds.fromPoints(coords), { zoomMargin: 16 });
            status.textContent = 'Нажмите на отделение, чтобы увидеть часы работы и выбрать его.';
        } catch (error) {
            status.textContent = error.message || 'Карта временно недоступна. Выберите отделение через поиск.';
        }
    }

    return { open };
})();
