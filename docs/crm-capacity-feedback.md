# CRM admission-control failures

On 2026-12-11 a read-only access-log audit found 20 Livewire POST 503s and 24 admin GET 503s. The screenshot matches HttpCapacity::busyResponse. This is a pre-Laravel admission rejection, not proof of excessive visitors or an application exception. No production load test or business-data changes were performed.

The existing pools allow 4 simultaneous admin requests and 4 interactive requests (including Livewire from kotlov.by, B2B, checkout and account). Total admission remains 23; MySQL account limit was documented as 30. Do not remove the limiter or increase slots without measuring long requests, PHP workers and background DB connections. The logs do not establish which request held each slot or its duration.

This change marks only pre-application capacity rejection with X-Kotlov-Capacity: busy and returns JSON for X-Livewire requests, whose default Accept is */*. The admin panel intercepts that exact 503 and keeps the current form visible, with one dismissible warning. Other 503s, session expiry and exceptions retain normal handling. There is no replay, reload, success notification or suppression of failed actions. Managers retry the action explicitly after waiting. This fixes the disruptive full-page overlay, not the underlying saturation. Initial admin GET refusals still receive the short busy page.

Validation:
- PHP standalone HttpCapacity tests: separate pool ceilings, lock release/cross-process behavior and Livewire JSON.
- node --test tests/JavaScript/admin-capacity-feedback.test.mjs: exact marker/status, other failures unaffected, once-only initialization, no retry/reload API provided.

Next operational investigation: correlate bursts with slow request timings and PHP/DB occupancy before changing admission policy. Never automatically repeat a save/send/payment action.

Browser acceptance on an independent SQLite demo through the normal dashboard reminder form: held all four interactive locks in a separate local CLI process, typed title/note and clicked Save. Real front-controller 503 displayed one alert, no livewire-error dialog, inputs retained their values and Save became enabled. A read-only DB query confirmed zero reminders after the rejection and elapsed lock period. After an explicit manual retry, the same text saved as one reminder. No production saturation was induced.

The reminder form also had a redundant wire:loading.attr="disabled" on its submit button. Livewire already disables submitted forms; after an error the second loading handler restored the stale disabled attribute. Removing only this duplicate leaves the normal submit lock and makes manual retry possible. No blanket unlocking of controls is introduced.
