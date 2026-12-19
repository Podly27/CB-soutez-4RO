<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        // Keep the existing Markdown files, translations and file cache.
        $this->app->useLangPath(resource_path('lang'));
        config([
            'filesystems.disks.local.root' => storage_path('app'),
            'filesystems.disks.local.serve' => false,
            'cache.default' => env('CACHE_STORE', env('CACHE_DRIVER', 'file')),
        ]);
    }
}
