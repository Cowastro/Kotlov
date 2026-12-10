<?php

namespace App\Providers;

use App\Auth\HumanUserProvider;
use App\Models\CrmMailMessage;
use App\Observers\OfficeAssistantMessageObserver;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

final class OfficeAssistantServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Auth::provider('human_eloquent', fn ($app, array $config) => new HumanUserProvider($app['hash'], $config['model']));
    }

    public function boot(): void
    {
        RateLimiter::for('office-assistant-telegram', fn () => [
            Limit::perSecond(1)->by('second:'.config('office_assistant.telegram_chat_id')),
            Limit::perMinute(15)->by('minute:'.config('office_assistant.telegram_chat_id')),
        ]);
        CrmMailMessage::observe(OfficeAssistantMessageObserver::class);
        CrmMailMessage::observe(\App\Observers\DotReviewMessageObserver::class);
    }
}
