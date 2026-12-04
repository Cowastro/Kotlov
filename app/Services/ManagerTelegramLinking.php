<?php

namespace App\Services;

use App\Models\ManagerTelegramLink;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class ManagerTelegramLinking
{
    public function configured(): bool
    {
        return filled(config('services.telegram.bot_token')) && filled(config('services.telegram.webhook_secret'))
            && preg_match('/^[A-Za-z0-9_]{5,64}$/D', (string) config('services.telegram.bot_username'));
    }

    public function start(User $actor): string
    {
        $this->authorize($actor);
        if (! $this->configured()) {
            throw ValidationException::withMessages(['telegram' => 'Подключение Telegram временно недоступно. Обратитесь к администратору.']);
        }
        $key = 'manager-telegram-link:'.$actor->id;
        if (RateLimiter::tooManyAttempts($key, 3)) {
            throw ValidationException::withMessages(['telegram' => 'Слишком много попыток. Попробуйте через 10 минут.']);
        }
        RateLimiter::hit($key, 600);
        $token = bin2hex(random_bytes(24));
        ManagerTelegramLink::updateOrCreate(['user_id' => $actor->id], [
            'token_hash' => hash('sha256', $token), 'expires_at' => now()->addMinutes(10),
            'candidate_chat_id' => null, 'candidate_username' => null,
        ]);

        return 'https://t.me/'.config('services.telegram.bot_username').'?start=ml_'.$token;
    }

    /** Called only after the Telegram webhook secret has been checked. */
    public function receive(array $message): bool
    {
        $text = (string) ($message['text'] ?? '');
        if (! preg_match('/^\/start(?:@[A-Za-z0-9_]+)? ml_([a-f0-9]{48})$/D', $text, $match)
            || data_get($message, 'chat.type') !== 'private' || data_get($message, 'from.is_bot', false)) {
            return false;
        }
        $chat = (string) data_get($message, 'chat.id', '');
        if (! preg_match('/^[1-9][0-9]{0,19}$/D', $chat) || $chat !== (string) data_get($message, 'from.id', '')) {
            return false;
        }

        return DB::transaction(function () use ($match, $chat, $message): bool {
            $link = ManagerTelegramLink::where('token_hash', hash('sha256', $match[1]))->lockForUpdate()->first();
            if (! $link || $link->expires_at->isPast() || $link->candidate_chat_id !== null) {
                return false;
            }
            $user = User::find($link->user_id);
            if (! $user?->is_active || ! $user->isManager()) {
                return false;
            }
            $name = (string) data_get($message, 'from.username', '');
            $link->update(['candidate_chat_id' => $chat,
                'candidate_username' => preg_match('/^[A-Za-z0-9_]{5,64}$/D', $name) ? $name : null]);

            return true;
        });
    }

    public function confirm(User $actor): void
    {
        $this->authorize($actor);
        try {
            DB::transaction(function () use ($actor): void {
                $user = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
                $this->authorize($user);
                $link = ManagerTelegramLink::whereKey($user->id)->lockForUpdate()->first();
                if (! $link || $link->expires_at->isPast() || blank($link->candidate_chat_id)) {
                    throw ValidationException::withMessages(['telegram' => 'Сначала откройте бота по новой ссылке из профиля и нажмите «Начать».']);
                }
                if (User::where('telegram_private_chat_id', $link->candidate_chat_id)->whereKeyNot($user->id)->exists()) {
                    throw ValidationException::withMessages(['telegram' => 'Этот Telegram уже привязан к другому аккаунту сотрудника.']);
                }
                $user->forceFill(['telegram_private_chat_id' => $link->candidate_chat_id,
                    'telegram_private_username' => $link->candidate_username, 'telegram_private_linked_at' => now()])->save();
                $link->delete();
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['telegram' => 'Этот Telegram уже привязан к другому аккаунту сотрудника.']);
        }
    }

    public function disconnect(User $actor): void
    {
        $this->authorize($actor);
        DB::transaction(function () use ($actor): void {
            User::whereKey($actor->id)->lockForUpdate()->firstOrFail()->forceFill([
                'telegram_private_chat_id' => null, 'telegram_private_username' => null, 'telegram_private_linked_at' => null,
            ])->save();
            ManagerTelegramLink::whereKey($actor->id)->delete();
        });
    }

    public function state(User $actor): array
    {
        $this->authorize($actor);
        $user = $actor->fresh();
        $pending = ManagerTelegramLink::whereKey($actor->id)->where('expires_at', '>', now())->first();

        return ['configured' => $this->configured(), 'connected' => $user->hasPersonalTelegram(),
            'username' => $user->telegram_private_username, 'pending' => $pending !== null,
            'candidate' => filled($pending?->candidate_chat_id), 'candidate_username' => $pending?->candidate_username];
    }

    private function authorize(User $actor): void
    {
        abort_unless($actor->is_active && $actor->isManager(), 403);
    }
}
