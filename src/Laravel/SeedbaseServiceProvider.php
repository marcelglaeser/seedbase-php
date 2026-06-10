<?php

declare(strict_types=1);

namespace Seedbase\Laravel;

use Illuminate\Support\ServiceProvider;
use Seedbase\SeedbaseClient;

/**
 * Registers the SeedbaseClient as a singleton in the Laravel container.
 *
 * Auto-discovered via composer "extra.laravel.providers". Configuration is read
 * from config/seedbase.php (publishable) with env() fallbacks:
 *   SEEDBASE_TOKEN, SEEDBASE_API_URL, SEEDBASE_PROJECT, SEEDBASE_SEED.
 */
class SeedbaseServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/config/seedbase.php', 'seedbase');

        $this->app->singleton(SeedbaseClient::class, function ($app) {
            $config = $app['config']['seedbase'] ?? [];

            return new SeedbaseClient([
                'token' => $config['token'] ?? null,
                'api_url' => $config['api_url'] ?? SeedbaseClient::API_URL,
                'request_timeout' => $config['request_timeout'] ?? SeedbaseClient::DEFAULT_REQUEST_TIMEOUT,
            ]);
        });

        $this->app->alias(SeedbaseClient::class, 'seedbase');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/config/seedbase.php' => $this->configPath('seedbase.php'),
            ], 'seedbase-config');
        }
    }

    private function configPath(string $file): string
    {
        if (function_exists('config_path')) {
            return config_path($file);
        }
        return $this->app->basePath('config' . DIRECTORY_SEPARATOR . $file);
    }

    /**
     * @return array<int, string>
     */
    public function provides(): array
    {
        return [SeedbaseClient::class, 'seedbase'];
    }
}
