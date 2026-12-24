<?php

namespace Ejonasson\SlackMock;

use Ejonasson\SlackMock\Console\PostMessage;
use Ejonasson\SlackMock\Console\ResetConversation;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Notifications\Channels\SlackWebhookChannel;
use Illuminate\Notifications\Slack\SlackChannel;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Override;

class SlackMockServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/slack-notifications.php', 'slack-notifications');

        // Laravel resolves these for every message, so the driver can change at runtime.
        $this->app->bind(SlackChannel::class, fn (Application $app): SlackChannel => $this->usesHtmlDriver()
            ? new SlackChannel($app->make(SlackMock::class)->webApi())
            : $app->build(SlackChannel::class));

        $this->app->bind(SlackWebhookChannel::class, fn (Application $app): SlackWebhookChannel => $this->usesHtmlDriver()
            ? new SlackWebhookChannel($app->make(SlackMock::class)->webhooks())
            : $app->build(SlackWebhookChannel::class));
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'slack-mock');

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/slack-notifications.php' => config_path('slack-notifications.php')], 'slack-notifications-config');
        }

        if ($this->app->isProduction()) {
            return;
        }

        if (config('slack-notifications.driver') === 'html') {
            SlackMock::enable();
        }

        if ($this->app->runningInConsole()) {
            $this->commands([PostMessage::class, ResetConversation::class]);
        }
    }

    private function usesHtmlDriver(): bool
    {
        if ($this->app->isProduction()) {
            return false;
        }

        // Falling back to Slack on a typo would post test messages to real channels.
        return match ($driver = config('slack-notifications.driver')) {
            'html' => true,
            'slack' => false,
            default => throw new InvalidArgumentException("Slack driver [{$driver}] is not supported. Use \"slack\" or \"html\"."),
        };
    }
}
