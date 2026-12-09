<?php

namespace App\Services\OfficeAssistant;

use App\Models\CrmMailbox;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use ReflectionClass;
use RuntimeException;

/** Expiring operator consent for one existing pilot; never prepares, resets or resumes it. */
final class AssistantPilotAutostart
{
    public function status(): array
    {
        return $this->assess(DB::table('office_assistant_pilots')->where('id', 1)->first());
    }

    public function run(): array
    {
        if (! config('office_assistant.pilot_autostart.enabled', false)) {
            return ['state' => 'disabled', 'reason' => 'disabled', 'processed' => 0];
        }

        return DB::transaction(function () {
            // Same row as native process() and Claude's boundary operation: consent cannot drift mid-tick.
            $pilot = DB::table('office_assistant_pilots')->where('id', 1)->lockForUpdate()->first();
            $review = $this->assess($pilot);
            if ($review['state'] !== 'ready') {
                return $review + ['processed' => 0];
            }
            $before = (int) $pilot->used_count;
            $exit = Artisan::call('crm:assistant-pilot', ['--process' => true, '--actor' => $review['actor_id']]);
            if ($exit !== 0) {
                throw new RuntimeException('Штатный пилот отказал в обработке. Настройки и пауза не менялись.');
            }
            $after = DB::table('office_assistant_pilots')->where('id', 1)->first();
            $used = (int) $after->used_count;
            if ($used < $before || $used > FiveMessagePilot::LIMIT || $after->after_message_id !== $pilot->after_message_id || $after->started_at !== $pilot->started_at) {
                throw new RuntimeException('Состояние ограниченного пилота изменилось во время прохода.');
            }

            return ['state' => $used === FiveMessagePilot::LIMIT ? 'finished' : ($used > $before ? 'processed' : 'idle'),
                'processed' => $used - $before, 'used' => $used, 'remaining' => FiveMessagePilot::LIMIT - $used];
        }, 3);
    }

    private function assess(?object $pilot): array
    {
        $config = config('office_assistant.pilot_autostart', []);
        $result = ['enabled' => (bool) ($config['enabled'] ?? false), 'state' => 'blocked', 'reason' => 'pilot_not_prepared',
            'pilot_state' => $pilot?->state, 'used' => $pilot ? (int) $pilot->used_count : 0,
            'limit' => FiveMessagePilot::LIMIT, 'remaining' => $pilot ? max(0, FiveMessagePilot::LIMIT - (int) $pilot->used_count) : 0];
        $block = fn (string $reason) => array_replace($result, ['reason' => $reason]);
        if (! $pilot || $pilot->state !== 'prepared') {
            return $block($pilot?->state === 'finished' ? 'budget_exhausted' : 'pilot_not_prepared');
        }
        $used = (int) $pilot->used_count;
        if ($used >= FiveMessagePilot::LIMIT) {
            return $block('budget_exhausted');
        }
        if ($used < 0 || ! in_array(DB::table('office_assistant_controls')->where('id', 1)->value('paused'), [true, 1, '1'], true)) {
            return $block('global_pause_required');
        }
        if (! config('office_assistant.enabled') || ! config('office_assistant.start_at')) {
            return $block('assistant_not_configured');
        }
        $actorId = (int) ($config['actor_id'] ?? 0);
        $actor = $actorId > 0 ? User::find($actorId) : null;
        if (! $actor?->is_active || ! $actor->isManager() || $actorId !== (int) $pilot->actor_id) {
            return $block('actor_not_confirmed');
        }
        try {
            $scope = $this->ids($config['mailbox_ids'] ?? []);
            $recordScope = $this->ids(json_decode($pilot->mailbox_ids, true, flags: JSON_THROW_ON_ERROR));
        } catch (\Throwable) {
            return $block('mailbox_scope_invalid');
        }
        if (! $scope || $scope !== $recordScope || array_diff($scope, config('office_assistant.mailbox_ids', []))) {
            return $block('mailbox_scope_not_confirmed');
        }
        $visible = CrmMailbox::visibleTo($actor)->whereIn('id', $scope)->where('is_enabled', true)->whereDoesntHave('users')
            ->whereNotIn(DB::raw('LOWER(TRIM(email))'), array_keys(CrmMailbox::SERVICE_MAILBOXES))->count();
        if ($visible !== count($scope)) {
            return $block('mailbox_not_allowed');
        }
        $entries = DB::table('office_assistant_pilot_entries')->where('pilot_id', 1)->orderBy('slot')->get(['slot', 'state']);
        if ($entries->pluck('slot')->map(fn ($slot) => (int) $slot)->all() !== ($used ? range(1, $used) : [])
            || $entries->contains(fn ($row) => ! in_array($row->state, ['processed', 'skipped', 'error'], true))) {
            return $block('pilot_entries_require_review');
        }
        $boundary = filter_var($pilot->after_message_id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $until = $config['expires_at'] ?? null;
        if ($boundary === false || ! is_string($pilot->started_at) || ! is_string($until)
            || ! preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:Z|[+-]\d\d:\d\d)$/D', $until)) {
            return $block('boundary_or_expiry_missing');
        }
        try {
            $started = CarbonImmutable::parse($pilot->started_at, config('app.timezone', 'UTC'));
            $expires = CarbonImmutable::parse($until);
            if ($started->format('Y-m-d H:i:s') !== $pilot->started_at || $started->isFuture()
                || $expires->format('Y-m-d\TH:i:sP') !== str_replace('Z', '+00:00', $until)
                || $expires->isPast() || $expires->equalTo(now()) || $expires->gt($started->addDay())) {
                return $block('boundary_or_expiry_invalid');
            }
        } catch (\Throwable) {
            return $block('boundary_or_expiry_invalid');
        }
        $handlerHash = hash_file('sha256', (new ReflectionClass(FiveMessagePilot::class))->getFileName());
        if (! $handlerHash) {
            return $block('handler_revision_unavailable');
        }
        $candidate = hash('sha256', json_encode(['pilot-autostart-v1', $pilot->id, $actorId, $scope, $boundary, $pilot->started_at, $expires->utc()->toIso8601String(), $handlerHash], JSON_THROW_ON_ERROR));
        $result += ['actor_id' => $actorId, 'mailbox_ids' => $scope, 'after_message_id' => $boundary, 'started_at' => $pilot->started_at,
            'expires_at' => $expires->utc()->toIso8601String(), 'used' => $used, 'remaining' => FiveMessagePilot::LIMIT - $used,
            'handler_sha256' => $handlerHash, 'confirmation_candidate' => $candidate];
        if (! $result['enabled']) {
            return array_replace($result, ['state' => 'disabled', 'reason' => 'disabled']);
        }
        if (! hash_equals($candidate, (string) ($config['confirmation'] ?? ''))) {
            return array_replace($result, ['reason' => 'boundary_not_confirmed']);
        }

        return array_replace($result, ['state' => 'ready', 'reason' => null]);
    }

    private function ids(mixed $values): array
    {
        if (! is_array($values)) {
            throw new RuntimeException('Invalid scope');
        }
        $ids = [];
        foreach ($values as $value) {
            $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false || in_array($id, $ids, true)) {
                throw new RuntimeException('Invalid scope');
            }
            $ids[] = $id;
        }
        sort($ids);

        return $ids;
    }
}
