<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(\App\Services\OpenLibraryService::class, function () {
            return new \App\Services\OpenLibraryService();
        });

        $this->app->singleton(\App\Services\RssNewsService::class, function () {
            return new \App\Services\RssNewsService();
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Queue::looping(function (): void {
            Cache::put(
                'books-import-worker-heartbeat',
                now()->timestamp,
                now()->addSeconds(120)
            );
        });
    }
}
