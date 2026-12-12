<?php

namespace App\Providers;

use App\Models\Plugin;
use App\Services\Plugin\PluginManager;
use Illuminate\Support\ServiceProvider;

class PluginServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(PluginManager::class, function ($app) {
            return new PluginManager();
        });
    }

    public function boot(): void
    {
        foreach (['plugins', 'plugins-core'] as $dir) {
            $path = base_path($dir);
            if (!file_exists($path)) {
                mkdir($path, 0755, true);
            }
        }
    }
}