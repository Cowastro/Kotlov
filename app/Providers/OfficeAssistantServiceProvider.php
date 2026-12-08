<?php

namespace App\Providers;

use App\Auth\HumanUserProvider;
use App\Models\CrmMailMessage;
use App\Observers\OfficeAssistantMessageObserver;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\ServiceProvider;

final class OfficeAssistantServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Auth::provider('human_eloquent', fn ($app, array $config) => new HumanUserProvider($app['hash'], $config['model']));
    }

    public function boot(): void
    {
        CrmMailMessage::observe(OfficeAssistantMessageObserver::class);
    }
}
