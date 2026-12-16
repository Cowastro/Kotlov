<?php

namespace App\Services\Integrations\OneCBridge;

use App\Models\OneCAgentTask;
use App\Models\OneCAgentToken;
use Closure;
use DomainException;
use Illuminate\Support\Facades\Cache;

/** A short, authenticated drain for upgrading the existing agent; no tasks are executed or cancelled. */
final class AgentUpgrade
{
    public const KEY = 'onec-agent-upgrade-drain-v1';

    public static function locked(Closure $callback): mixed
    {
        return Cache::store('file')->lock('onec-agent-dispatch-v1', 10)->block(5, $callback);
    }

    public static function draining(): bool
    {
        return Cache::store('file')->has(self::KEY);
    }

    public function state(OneCAgentToken $token, string $nonce, string $action): array
    {
        return self::locked(function () use ($token, $nonce, $action): array {
            if (OneCAgentToken::whereNull('revoked_at')->count() !== 1) {
                throw new DomainException('Upgrade requires exactly one existing agent.');
            }
            $current = Cache::store('file')->get(self::KEY);
            if ($current && ($current['token'] !== $token->id || ! hash_equals($current['nonce'], $nonce))) {
                throw new DomainException('Another upgrade owns the drain.');
            }
            if ($action === 'resume') {
                if (! $current) {
                    throw new DomainException('No owned drain to release.');
                }
                Cache::store('file')->forget(self::KEY);
            } else {
                if ($action === 'status' && ! $current) {
                    throw new DomainException('Drain expired; stop without replacing the agent.');
                }
                Cache::store('file')->put(self::KEY, ['token' => $token->id, 'nonce' => $nonce], 180);
            }

            return ['state' => $action === 'resume' ? 'resumed' : 'draining', 'nonce' => $nonce,
                'sending' => OneCAgentTask::where('status', OneCAgentTask::SENDING)->count(), 'ttl' => 180];
        });
    }
}
