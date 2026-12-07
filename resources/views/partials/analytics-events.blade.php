<script>
document.addEventListener('DOMContentLoaded', function () {
    window.dataLayer = window.dataLayer || [];

    function pushEvent(eventName, parameters) {
        if (!/^[a-z0-9_]+$/i.test(eventName)) return;

        var eventParameters = Object.assign({
            page_path: window.location.pathname
        }, parameters || {});

        window.dataLayer.push(Object.assign({event: eventName}, eventParameters));

        if (typeof window.gtag === 'function') {
            window.gtag('event', eventName, eventParameters);
        }

        var metrikaGoals = [
            'order_success',
            'install_request_success',
            'installer_application_success',
            'supplier_application_success',
            'heat_pump_lead_success',
            'fireplace_lead_success',
            'product_engineering_calculation_success',
            'pellet_burner_lead_success',
            'pellet_burner_evo_lead_success',
            'pellet_burner_hotta_lead_success'
        ];

        var catalogueGoals = ['sauna_volume_results', 'chimney_calculation_start', 'chimney_calculation_result', 'chimney_request_success'];
        if (typeof window.ym === 'function' && catalogueGoals.includes(eventName)) {
            window.ym(113419397, 'reachGoal', eventName);
        }

        if (typeof window.ym === 'function' && metrikaGoals.indexOf(eventName) !== -1) {
            window.ym(113419397, 'reachGoal', eventName);

            if (eventName !== 'order_success' &&
                eventName !== 'install_request_success' &&
                eventName !== 'installer_application_success' &&
                eventName !== 'supplier_application_success') {
                window.ym(113419397, 'reachGoal', 'install_request_success');
            }
        }
    }

    document.addEventListener('kotlov:chimney-analytics', function (event) {
        var stage = event.detail && event.detail.stage;
        var stages = {
            start: 'chimney_calculation_start',
            result: 'chimney_calculation_result',
            request: 'chimney_request_success'
        };
        if (!Object.hasOwn(stages, stage)) return;

        var parameters = {};
        if (stage !== 'request') {
            parameters.automatic = event.detail.automatic === true;
        }
        if (stage === 'result') {
            parameters.complete = event.detail.complete === true;
        }
        pushEvent(stages[stage], parameters);
    });

    var saunaResults = document.querySelector('[data-sauna-volume-results]');
    if (saunaResults) {
        pushEvent('sauna_volume_results', {
            result_count: Number(saunaResults.dataset.saunaVolumeResults)
        });
    }

    var onlineDiscountCampaign = document.querySelector('[data-online-discount-campaign]');
    if (onlineDiscountCampaign) {
        pushEvent('online_discount_view', {
            campaign_code: 'ONLINE3',
            deadline: onlineDiscountCampaign.dataset.onlineDiscountDeadline || ''
        });
    }

    document.addEventListener('click', function (event) {
        var trackedTarget = event.target.closest('[data-analytics-event]');
        var trackedEvent = trackedTarget && trackedTarget.dataset.analyticsEvent;

        if (trackedEvent) {
            pushEvent(trackedEvent, {
                link_url: trackedTarget.getAttribute('href') || '',
                link_text: (trackedTarget.textContent || '').trim().replace(/\s+/g, ' ').slice(0, 120),
                campaign_code: trackedEvent.indexOf('online_discount_') === 0 ? 'ONLINE3' : undefined
            });
        }

        var link = event.target.closest('a');
        if (!link) return;
        var href = link.getAttribute('href') || '';
        if (href.indexOf('tel:') === 0 || href.indexOf('mailto:') === 0) {
            pushEvent('contact_click', {
                contact_method: href.indexOf('tel:') === 0 ? 'phone' : 'email',
                contact_context: link.dataset.analyticsContext || 'site'
            });
        }
    });

    document.addEventListener('submit', function (event) {
        var form = event.target.closest('form[data-analytics-form]');
        if (!form || event.defaultPrevented) return;

        pushEvent('generate_lead', {
            lead_type: form.dataset.analyticsForm
        });
    });

    @if (session('analytics_event'))
        pushEvent(@json(session('analytics_event')), @json(session('analytics_parameters', [])));
    @endif
});
</script>
