<?php

namespace Ejonasson\SlackMock;

use Closure;
use Ejonasson\SlackMock\Console\ClickAction;
use Ejonasson\SlackMock\Console\CloseModal;
use Ejonasson\SlackMock\Console\PostMessage;
use Ejonasson\SlackMock\Console\ResetConversation;
use Ejonasson\SlackMock\Console\RunCommand;
use Ejonasson\SlackMock\Console\SubmitModal;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Factory;
use Illuminate\Notifications\Channels\SlackWebhookChannel;
use Illuminate\Notifications\Slack\SlackChannel;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Override;
use Psr\Http\Message\RequestInterface;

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

        // An app also calls Slack itself, such as to answer a click or an event. Global middleware is
        // outermost, so the mock answers before the app's Http::fake() stubs and the recorder.
        $this->callAfterResolving(Factory::class, fn (Factory $http): Factory => $http->globalMiddleware(
            fn (Closure $next): Closure => fn (RequestInterface $request, array $options): PromiseInterface => SlackServer::handles($request->getUri()) && $this->usesHtmlDriver()
                ? $this->app->make(SlackMock::class)->respond($request)
                : $next($request, $options),
        ));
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

        $this->loadRoutesFrom(__DIR__.'/../routes/slack-mock.php');

        if (config('slack-notifications.driver') === 'html') {
            SlackMock::enable();
        }

        if ($this->app->runningInConsole()) {
            $this->commands([ClickAction::class, CloseModal::class, PostMessage::class, ResetConversation::class, RunCommand::class, SubmitModal::class]);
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
