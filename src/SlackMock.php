<?php

namespace Shelterluv\SlackMock;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\Channels\SlackWebhookChannel;
use Illuminate\Notifications\Slack\SlackChannel;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Psr\Http\Message\RequestInterface;

/**
 * Stands in for Slack's servers. The package's own channels still build and send every
 * payload; only their HTTP transport is replaced, so what renders is what Slack would get.
 *
 * @phpstan-type RecordedMessage array{ts: string, channel: string, user: string|null, payload: array<string, mixed>}
 */
class SlackMock
{
    private readonly string $directory;

    public function __construct(?string $directory = null)
    {
        $this->directory = $directory ?? config('slack-mock.path');
    }

    public static function enable(?string $directory = null): self
    {
        if (app()->isProduction()) {
            throw new LogicException('The Slack mock cannot be enabled in production.');
        }

        $mock = new self($directory);

        app()->instance(self::class, $mock);
        app()->bind(SlackChannel::class, fn (): SlackChannel => new SlackChannel($mock->webApi()));
        app()->bind(SlackWebhookChannel::class, fn (): SlackWebhookChannel => new SlackWebhookChannel($mock->webhooks()));

        // Notifications skip or fail on a missing credential before they reach the transport.
        if (blank(config('services.slack.notifications.bot_user_oauth_token'))) {
            config(['services.slack.notifications.bot_user_oauth_token' => 'mock-token']);
        }

        foreach (Config::array('services.slack', []) as $key => $service) {
            if (is_array($service) && array_key_exists('url', $service) && blank($service['url'])) {
                config(["services.slack.{$key}.url" => "https://hooks.slack.com/services/mock/{$key}"]);
            }
        }

        return $mock;
    }

    /**
     * Posts to the conversation without a notification: a person's reply when $as is given,
     * otherwise a message from the app.
     *
     * @param  string|null  $thread  The ts of the message that starts the thread
     * @param  array<int, array<string, mixed>>  $blocks
     * @return RecordedMessage
     */
    public function post(string $text = '', ?string $as = null, ?string $thread = null, ?string $channel = null, array $blocks = []): array
    {
        if ($thread !== null) {
            $channel ??= $this->messages()->firstWhere('ts', $thread)['channel'] ?? null;
        }

        return $this->record(array_filter([
            'channel' => $channel ?? config('services.slack.notifications.channel') ?? 'general',
            'text' => $text,
            'blocks' => $blocks,
            'thread_ts' => $thread,
        ], fn (mixed $value): bool => $value !== null && $value !== []), $as);
    }

    /** @return Collection<int, RecordedMessage> */
    public function messages(): Collection
    {
        return File::exists($this->logPath()) ? $this->decode(File::get($this->logPath())) : collect();
    }

    /**
     * The thread the newest message belongs to, or the message itself when it has none.
     */
    public function latestThread(): ?string
    {
        $latest = $this->messages()->last();

        return $latest['payload']['thread_ts'] ?? $latest['ts'] ?? null;
    }

    public function reset(): void
    {
        File::delete([$this->logPath(), $this->htmlPath()]);
    }

    public function htmlPath(): string
    {
        return $this->directory.'/index.html';
    }

    private function logPath(): string
    {
        return $this->directory.'/messages.jsonl';
    }

    private function webApi(): Factory
    {
        return (new Factory)->fake(function (Request $request) {
            try {
                $message = $this->record($request->data());
            } catch (InvalidArgumentException $exception) {
                return Factory::response(['ok' => false, 'error' => $exception->getMessage()]);
            }

            return Factory::response([
                'ok' => true,
                'channel' => $message['channel'],
                'ts' => $message['ts'],
                'message' => $message['payload'],
            ]);
        });
    }

    private function webhooks(): GuzzleClient
    {
        return new GuzzleClient(['handler' => HandlerStack::create(function (RequestInterface $request): PromiseInterface {
            $payload = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $payload['channel'] ??= collect(Config::array('services.slack', []))->firstWhere('url', (string) $request->getUri())['channel'] ?? 'incoming-webhook';

            try {
                $this->record($payload);
            } catch (InvalidArgumentException $exception) {
                return Create::promiseFor(new PsrResponse(400, [], $exception->getMessage()));
            }

            return Create::promiseFor(new PsrResponse(200, [], 'ok'));
        })]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return RecordedMessage
     */
    private function record(array $payload, ?string $user = null): array
    {
        if (blank($payload['text'] ?? null) && blank($payload['blocks'] ?? null) && blank($payload['attachments'] ?? null)) {
            throw new InvalidArgumentException('no_text');
        }

        File::ensureDirectoryExists($this->directory);

        // Queue workers and web requests can post at once, and each rewrites the page.
        $log = fopen($this->logPath(), 'c+') ?: throw new LogicException("Cannot open {$this->logPath()}.");
        flock($log, LOCK_EX);

        try {
            $messages = $this->decode((string) stream_get_contents($log));
            $channel = Str::ltrim((string) $payload['channel'], '#');
            $thread = $payload['thread_ts'] ?? null;

            // Stricter than Slack, so a feature that stores the wrong ts fails here.
            if ($thread !== null && ! $messages->contains(fn (array $message): bool => $message['ts'] === $thread
                && $message['channel'] === $channel
                && ! isset($message['payload']['thread_ts']))) {
                throw new InvalidArgumentException('thread_not_found');
            }

            $message = [
                // The sequence keeps ts unique when tests freeze the clock.
                'ts' => sprintf('%d.%06d', now()->getTimestamp(), $messages->count() + 1),
                'channel' => $channel,
                'user' => $user,
                'payload' => $payload,
            ];

            fwrite($log, json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
            File::put($this->htmlPath(), view('slack-mock::conversation', ['messages' => $messages->push($message)])->render());
        } finally {
            fclose($log);
        }

        return $message;
    }

    /** @return Collection<int, RecordedMessage> */
    private function decode(string $log): Collection
    {
        return collect(explode("\n", $log))
            ->filter()
            ->map($this->decodeMessage(...))
            ->values();
    }

    /** @return RecordedMessage */
    private function decodeMessage(string $line): array
    {
        return json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    }
}
