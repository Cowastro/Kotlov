<?php

use App\Http\Middleware\AdminNoIndex;
use App\Http\Middleware\CaptureLeadSource;
use App\Http\Middleware\CapturePartnerAttribution;
use App\Http\Middleware\CitySubdomain;
use App\Http\Middleware\HandleRedirects;
use App\Http\Middleware\PersistCustomerCart;
use App\Http\Middleware\ProtectCitySelection;
use App\Http\Middleware\ProtectPublicForm;
use App\Http\Middleware\ProtectStorefrontPagination;
use App\Http\Middleware\RejectMissingStaticAsset;
use App\Http\Middleware\RequireRecentB2bPassword;
use App\Http\Middleware\ResolveMergedCartProducts;
use App\Http\Middleware\ServeRobots;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            // Sitemap без session/cookie middleware
            Route::middleware([])->group(
                base_path('routes/sitemap.php')
            );
        },
    )
    ->withCommands([
        __DIR__.'/../app/Console/Commands',
    ])
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->prepend([
            ServeRobots::class,
            RejectMissingStaticAsset::class,
            ProtectStorefrontPagination::class,
            ProtectCitySelection::class,
        ]);
        $middleware->web(append: [CapturePartnerAttribution::class, CaptureLeadSource::class, ResolveMergedCartProducts::class, PersistCustomerCart::class]);
        // The preference contains only a validated public city slug. Keeping
        // it plain lets global middleware read it before the web stack runs.
        $middleware->encryptCookies(except: ['selected_city', 'selected_city_source']);

        // Исключаем Telegram webhook из CSRF-проверки
        $middleware->validateCsrfTokens(except: [
            'telegram/webhook',
            '1c/exchange',
            '1c/exchange/*',
            'integrations/a1/telephony/*',
            'webpay/notify',
        ]);

        // SSL на балансировщике — доверяем X-Forwarded-For для получения реального IP
        $middleware->trustProxies(at: '*');

        // 301 редиректы со старого сайта — обрабатывает 404 и ищет в таблице redirects
        $middleware->append(HandleRedirects::class);
        $middleware->append(CitySubdomain::class);
        $middleware->append(AdminNoIndex::class);

        $middleware->alias([
            'public.form.protect' => ProtectPublicForm::class,
            'b2b.password.recent' => RequireRecentB2bPassword::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->dontFlash(['refund_iban', 'refund_holder', 'phone_code']);
    })->create();
