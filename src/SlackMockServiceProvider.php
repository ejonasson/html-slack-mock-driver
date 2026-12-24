<?php

namespace Shelterluv\SlackMock;

use Illuminate\Support\ServiceProvider;
use Override;
use Shelterluv\SlackMock\Console\PostMessage;
use Shelterluv\SlackMock\Console\ResetConversation;

class SlackMockServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/slack-mock.php', 'slack-mock');
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'slack-mock');

        if ($this->app->isProduction()) {
            return;
        }

        if (config('slack-mock.driver') === 'mock') {
            SlackMock::enable();
        }

        if ($this->app->runningInConsole()) {
            $this->commands([PostMessage::class, ResetConversation::class]);
            $this->publishes([__DIR__.'/../config/slack-mock.php' => config_path('slack-mock.php')], 'slack-mock-config');
        }
    }
}
