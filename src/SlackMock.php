<?php

namespace Ejonasson\SlackMock;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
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
 * @phpstan-type RecordedMessage array{ts: string, channel: string, user: string|null, payload: array<string, mixed>, ephemeral?: bool, reactions?: list<string>}
 */
class SlackMock
{
    private readonly string $directory;

    public function __construct()
    {
        $this->directory = config('slack-notifications.html.path');
    }

    /**
     * Switches to the html driver, for a test or anywhere else the config does not already select it.
     */
    public static function enable(?string $directory = null): self
    {
        if (app()->isProduction()) {
            throw new LogicException('The html Slack driver cannot be used in production.');
        }

        config([
            'slack-notifications.driver' => 'html',
            'slack-notifications.html.path' => $directory ?? config('slack-notifications.html.path'),
        ]);

        // Notifications skip or fail on a missing credential before they reach the transport.
        if (blank(config('services.slack.notifications.bot_user_oauth_token'))) {
            config(['services.slack.notifications.bot_user_oauth_token' => 'mock-token']);
        }

        foreach (Config::array('services.slack', []) as $key => $service) {
            if (is_array($service) && array_key_exists('url', $service) && blank($service['url'])) {
                config(["services.slack.{$key}.url" => "https://hooks.slack.com/services/mock/{$key}"]);
            }
        }

        return new self;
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

    /** @internal */
    public function webApi(): Factory
    {
        return (new Factory)->fake(fn (Request $request) => Factory::response($this->callWebApi('chat.postMessage', $request->data())));
    }

    /**
     * Answers a Web API method the app calls itself, as Slack would: HTTP 200 with ok false on an error.
     *
     * @internal
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function callWebApi(string $method, array $data): array
    {
        try {
            return match ($method) {
                'chat.postMessage' => $this->posted($this->record($data)),
                'chat.postEphemeral' => ['ok' => true, 'message_ts' => $this->record($data, ephemeral: true)['ts']],
                'reactions.add', 'reactions.remove' => $this->react($data, add: $method === 'reactions.add'),
                default => throw new LogicException("The mock does not answer {$method}."),
            };
        } catch (InvalidArgumentException $exception) {
            return ['ok' => false, 'error' => $exception->getMessage()];
        }
    }

    /** @internal */
    public function webhooks(): GuzzleClient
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
     * @param  RecordedMessage  $message
     * @return array<string, mixed>
     */
    private function posted(array $message): array
    {
        return ['ok' => true, 'channel' => $message['channel'], 'ts' => $message['ts'], 'message' => $message['payload']];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return RecordedMessage
     */
    private function record(array $payload, ?string $user = null, bool $ephemeral = false): array
    {
        if (blank($payload['text'] ?? null) && blank($payload['blocks'] ?? null) && blank($payload['attachments'] ?? null)) {
            throw new InvalidArgumentException('no_text');
        }

        if ($ephemeral && blank($payload['user'] ?? null)) {
            throw new InvalidArgumentException('user_not_found');
        }

        return $this->changeLog(function (Collection $messages) use ($payload, $user, $ephemeral): array {
            $channel = Str::ltrim((string) $payload['channel'], '#');
            $thread = $payload['thread_ts'] ?? null;

            // Stricter than Slack, so a feature that stores the wrong ts fails here.
            if ($thread !== null && ! $messages->contains(fn (array $message): bool => $message['ts'] === $thread
                && $message['channel'] === $channel
                && ! isset($message['payload']['thread_ts'])
                && ! ($message['ephemeral'] ?? false))) {
                throw new InvalidArgumentException('thread_not_found');
            }

            $message = [
                // The sequence keeps ts unique when tests freeze the clock.
                'ts' => sprintf('%d.%06d', now()->getTimestamp(), $messages->count() + 1),
                'channel' => $channel,
                'user' => $user,
                'payload' => $payload,
            ];

            if ($ephemeral) {
                $message['ephemeral'] = true;
            }

            return [$messages->push($message), $message];
        });
    }

    /**
     * Adds or removes the app's reaction. Like Slack, a message takes one of each emoji from the app.
     *
     * @param  array<string, mixed>  $data
     * @return array{ok: true}
     */
    private function react(array $data, bool $add): array
    {
        $name = trim((string) ($data['name'] ?? ''), ':');

        if ($name === '') {
            throw new InvalidArgumentException('no_reaction');
        }

        return $this->changeLog(function (Collection $messages) use ($data, $name, $add): array {
            $index = $messages->search(fn (array $message): bool => $message['ts'] === ($data['timestamp'] ?? null)
                && $message['channel'] === Str::ltrim((string) ($data['channel'] ?? ''), '#')
                && ! ($message['ephemeral'] ?? false));

            if ($index === false) {
                throw new InvalidArgumentException('message_not_found');
            }

            $message = $messages[$index];
            $reactions = $message['reactions'] ?? [];

            if ($add === in_array($name, $reactions, true)) {
                throw new InvalidArgumentException($add ? 'already_reacted' : 'no_reaction');
            }

            $message['reactions'] = $add ? [...$reactions, $name] : array_values(array_diff($reactions, [$name]));

            if ($message['reactions'] === []) {
                unset($message['reactions']);
            }

            return [$messages->put($index, $message), ['ok' => true]];
        });
    }

    /**
     * Rewrites the log and the page with the messages the callback returns, holding a lock so queue workers and
     * web requests that post at once do not lose each other's changes.
     *
     * @template TResult
     *
     * @param  callable(Collection<int, RecordedMessage>): array{Collection<int, RecordedMessage>, TResult}  $change
     * @return TResult
     */
    private function changeLog(callable $change): mixed
    {
        File::ensureDirectoryExists($this->directory);

        $log = fopen($this->logPath(), 'c+') ?: throw new LogicException("Cannot open {$this->logPath()}.");
        flock($log, LOCK_EX);

        try {
            [$messages, $result] = $change($this->decode((string) stream_get_contents($log)));

            ftruncate($log, 0);
            rewind($log);
            fwrite($log, $messages->map(fn (array $message): string => json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n")->implode(''));
            File::put($this->htmlPath(), view('slack-mock::conversation', ['messages' => $messages])->render());
        } finally {
            fclose($log);
        }

        return $result;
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
