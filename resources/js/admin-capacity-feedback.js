(() => {
    if (window.kotlovCapacityFeedbackInstalled) return;
    window.kotlovCapacityFeedbackInstalled = true;

    const register = () => {
        window.Livewire.interceptRequest(({ onError }) => {
            onError(({ response, preventDefault }) => {
                // Only a rejection before Laravel ran is safe to describe as not executed.
                // Other 503s, expired sessions and application errors keep Livewire's handling.
                if (response.status !== 503 || response.headers.get('X-Kotlov-Capacity') !== 'busy') return;
                preventDefault();
                window.dispatchEvent(new CustomEvent('kotlov-capacity-busy'));
                // Never replay a POST or reload a form: a manager retries explicitly.
            });
        });
    };

    if (window.Livewire) register();
    else document.addEventListener('livewire:init', register, { once: true });
})();
