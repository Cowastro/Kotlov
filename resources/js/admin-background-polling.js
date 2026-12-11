(() => {
    if (window.kotlovBackgroundPollingInstalled) return;
    window.kotlovBackgroundPollingInstalled = true;

    const register = () => window.Livewire.interceptAction(({ action }) => {
        // Livewire otherwise still admits 5% of hidden-tab polls. Chrome may batch
        // these wake-ups across many open CRM tabs, competing for four slots.
        // Cancel only a scheduled poll before it becomes an HTTP request.
        if (document.visibilityState === 'hidden' && action.metadata?.type === 'poll') {
            action.cancel();
        }
        // The existing timer resumes on its next tick when visible. Never replay
        // a cancelled action, reset a component/cursor or interfere with user actions.
    });

    if (window.Livewire) register();
    else document.addEventListener('livewire:init', register, { once: true });
})();
