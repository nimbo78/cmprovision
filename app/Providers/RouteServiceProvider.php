<?php

namespace App\Providers;

use App\Http\Middleware\StandToken;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to the "home" route for your application.
     *
     * This is used by Laravel authentication to redirect users after login.
     *
     * @var string
     */
    public const HOME = '/dashboard';

    /**
     * The controller namespace for the application.
     *
     * When present, controller route declarations will automatically be prefixed with this namespace.
     *
     * @var string|null
     */
    // protected $namespace = 'App\\Http\\Controllers';

    /**
     * Define your route model bindings, pattern filters, etc.
     *
     * @return void
     */
    public function boot()
    {
        $this->configureRateLimiting();

        $this->routes(function () {
            // Sessionless: one authenticated read for each encrypted part, no web session cookies.
            Route::get('/project-sync/share/{publication}/{member}', \App\Http\Controllers\ProjectShareController::class)
                ->whereUuid('publication')->name('projects.share');

            Route::prefix('api')
                ->middleware(['api', 'auth:sanctum', StandToken::class.':legacy'])
                ->namespace($this->namespace)
                ->group(base_path('routes/api.php'));

            Route::prefix('api')
                ->middleware(['api', 'auth:sanctum', StandToken::class, 'throttle:api'])
                ->group(base_path('routes/automation.php'));

            Route::middleware('stand')
                ->namespace($this->namespace)
                ->group(base_path('routes/module.php'));

            Route::middleware('web')
                ->namespace($this->namespace)
                ->group(base_path('routes/web.php'));
        });
    }

    /**
     * Configure the rate limiters for the application.
     *
     * @return void
     */
    protected function configureRateLimiting()
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by(optional($request->user())->id ?: $request->ip());
        });
    }
}
