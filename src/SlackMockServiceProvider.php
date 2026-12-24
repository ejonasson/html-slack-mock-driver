<?php

namespace Ejonasson\SlackMock;

use Ejonasson\SlackMock\Console\PostMessage;
use Ejonasson\SlackMock\Console\ResetConversation;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\Channels\SlackWebhookChannel;
use Illuminate\Notifications\Slack\SlackChannel;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Override;
use Psr\Http\Message\RequestInterface;

class SlackMockServiceProvider extends ServiceProvider
{
    /** Web API methods apps call through the Http client, not a notification. Others go on to Slack or the app's fakes. */
    private const array WEB_API_METHODS = ['chat.postMessage', 'chat.postEphemeral', 'reactions.add', 'reactions.remove'];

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

        // Outermost, so it answers before Http::fake() stubs and the recorder see the request.
        Http::globalMiddleware(fn (callable $handler): callable => function (RequestInterface $request, array $options) use ($handler): PromiseInterface {
            $method = $request->getUri()->getHost() === 'slack.com' ? Str::after($request->getUri()->getPath(), '/api/') : null;

            if (! in_array($method, self::WEB_API_METHODS, true) || ! $this->usesHtmlDriver()) {
                return $handler($request, $options);
            }

            $body = $this->app->make(SlackMock::class)->callWebApi($method, (new Request($request))->data());

            return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR)));
        });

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
