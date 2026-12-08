<?php

namespace App\Http\Middleware;

use App\Services\InstallerPhoneAccess;
use Closure;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;

class EnsureInstallerAccountVerified extends EnsureEmailIsVerified
{
    public function handle($request, Closure $next, $redirectToRoute = null)
    {
        if (InstallerPhoneAccess::hasPhoneSession($request)) {
            return $next($request);
        }

        return parent::handle($request, $next, $redirectToRoute);
    }
}
