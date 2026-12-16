<?php

use Illuminate\Support\Facades\Route;

/**
 * Re-register the web routes as if the app had booted in another environment.
 *
 * Tests always boot in "testing". Routes that exist only in some environments
 * (such as the local-only /styleguide) are decided when routes/web.php runs, so
 * the test switches the environment and runs the routes file again.
 */
function registerWebRoutesIn(string $environment): void
{
    app()->detectEnvironment(fn (): string => $environment);

    Route::middleware('web')->group(base_path('routes/web.php'));

    app('router')->getRoutes()->refreshNameLookups();
}
