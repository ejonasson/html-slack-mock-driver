<?php

namespace Ejonasson\SlackMock;

use Closure;
use Illuminate\Bus\Dispatcher;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\InvokeDeferredCallbacks;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Request as RequestFacade;
use LogicException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends the app a request signed the way Slack signs it.
 *
 * @internal
 */
class AppRequest
{
    /** The route in the app that receives Slack interactions. */
    public static function interactivityPath(): string
    {
        return self::configured('interactivity_path') ?? throw new LogicException('Set SLACK_INTERACTIVITY_PATH to the route that receives Slack interactions.');
    }

    /** The route that supplies the options of external menus, which Slack can send elsewhere. */
    public static function optionsPath(): string
    {
        return self::configured('options_path') ?? self::interactivityPath();
    }

    public static function commandPath(string $command): string
    {
        $paths = config('slack-notifications.html.commands_path');

        if (is_array($paths)) {
            return $paths[$command] ?? throw new LogicException("The app has no command {$command}. Available: ".implode(', ', array_keys($paths)).'.');
        }

        return self::configured('commands_path') ?? throw new LogicException('Set SLACK_COMMANDS_PATH to the route that receives slash commands.');
    }

    /**
     * Runs the app's route in this process. A single-worker dev server could not answer a
     * second HTTP request while it is still handling the click.
     *
     * @param  array<string, string>  $fields
     * @param  string  $what  What the app is told about, for an error message
     * @param  (Closure(Response): void)|null  $answered  Receives a successful answer
     */
    public static function send(string $path, array $fields, string $what, ?Closure $answered = null): void
    {
        $body = http_build_query($fields);
        $timestamp = (string) now()->getTimestamp();

        $request = Request::create(url($path), 'POST', $fields, server: [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'HTTP_X_SLACK_REQUEST_TIMESTAMP' => $timestamp,
            'HTTP_X_SLACK_SIGNATURE' => 'v0='.hash_hmac('sha256', "v0:{$timestamp}:{$body}", (string) config('slack-notifications.html.signing_secret')),
        ], content: $body);

        $outerRequest = app('request');
        $bus = app(Dispatcher::class);

        // Laravel never clears after-response callbacks, so leaving them registered would
        // run the app's reply again when the surrounding command or request ends.
        $bus->withoutDispatchingAfterResponses();

        try {
            $response = app(Kernel::class)->handle($request);

            if ($answered !== null && $response->isSuccessful()) {
                $answered($response);
            }

            app(InvokeDeferredCallbacks::class)->terminate($request, $response);
        } finally {
            $bus->withDispatchingAfterResponses();
            app()->instance('request', $outerRequest);
            RequestFacade::clearResolvedInstance('request');
        }

        if (! $response->isSuccessful()) {
            $hint = $response->getStatusCode() === 419 ? ' Exempt the route from CSRF protection, as real Slack needs too.' : '';

            throw new RuntimeException("The app answered {$response->getStatusCode()} to the {$what} at {$path}.{$hint}", previous: $response->exception ?? null);
        }
    }

    private static function configured(string $key): ?string
    {
        $path = config("slack-notifications.html.{$key}");

        return filled($path) ? $path : null;
    }
}
