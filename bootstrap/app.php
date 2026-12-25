<?php

use App\Http\Middleware\AdminOnly;
use App\Http\Middleware\Authenticate;
use App\Http\Middleware\ClientLocale;
use App\Http\Middleware\EncryptCookiesWithDebugBypass;
use App\Http\Middleware\ShareErrorsFromSessionWithDebugBypass;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;

require_once __DIR__.'/../vendor/autoload.php';

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(using: function () {
        Route::middleware(\App\Http\Middleware\DiaryApiKey::class)->prefix('api/v1')->group(function () {
            Route::get('options', [\App\Http\Controllers\DiaryApiController::class, 'options']);
            Route::post('diaries', [\App\Http\Controllers\DiaryApiController::class, 'store']);
        });
        Route::middleware('web')->namespace('App\Http\Controllers')->group(base_path('routes/web.php'));
    })
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->web(prepend: [\App\Http\Middleware\DeploymentCheck::class], append: [ClientLocale::class], replace: [
            Illuminate\Cookie\Middleware\EncryptCookies::class => EncryptCookiesWithDebugBypass::class,
            Illuminate\View\Middleware\ShareErrorsFromSession::class => ShareErrorsFromSessionWithDebugBypass::class,
        ]);
        $middleware->alias(['admin' => AdminOnly::class, 'auth' => Authenticate::class]);
        // The map tools already validate a session-derived token in ApiV0Controller.
        $middleware->preventRequestForgery(except: [
            'api/v0/util/gpsToLocator',
            'api/v0/util/locatorToGps',
        ]);
    })
    ->withSingletons([
        Illuminate\Contracts\Debug\ExceptionHandler::class => App\Exceptions\Handler::class,
    ])
    ->create();
