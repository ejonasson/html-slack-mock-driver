<?php

namespace Ejonasson\SlackMock;

use Closure;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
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
 * @phpstan-type RecordedMessage array{ts: string, channel: string, user: string|null, payload: array<string, mixed>, visible_to?: string, state?: array<string, array<string, array<string, mixed>>>, deleted?: bool}
 */
class SlackMock
{
    /** @internal */
    public const array INTERACTIVE = ['button', 'static_select', 'users_select'];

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

    /**
     * Uses a button or menu, and waits for the app to handle it. Throws when the app does not answer with a 2xx status.
     *
     * @param  string  $action  The control's action_id, or the text on it
     * @param  string|null  $as  Who clicks
     * @param  string|null  $message  The ts of the message; by default the newest one with a matching control
     * @param  string|null  $value  For a menu, the option or person to choose
     * @param  string|null  $block  The block_id, when several controls in the message match
     */
    public function click(string $action, ?string $as = null, ?string $message = null, ?string $value = null, ?string $block = null): void
    {
        (new Interaction($this))->click($action, $as, $message, $value, $block);
    }

    /** @return Collection<int, RecordedMessage> */
    public function messages(): Collection
    {
        return $this->log()->reject(fn (array $message): bool => $message['deleted'] ?? false)->values();
    }

    /**
     * The thread the newest message belongs to, or the message itself when it has none.
     */
    public function latestThread(): ?string
    {
        $latest = $this->messages()->reject(fn (array $message): bool => isset($message['visible_to']))->last();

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

    /**
     * The page with controls that work, for the route that serves it.
     *
     * @internal
     */
    public function livePage(): string
    {
        return $this->render($this->log(), live: true);
    }

    /** @internal */
    public function webApi(): Factory
    {
        return (new Factory)->fake(fn (Request $request): PromiseInterface => $this->respond($request->toPsrRequest()));
    }

    /** @internal */
    public function webhooks(): GuzzleClient
    {
        return new GuzzleClient(['handler' => HandlerStack::create($this->respond(...))]);
    }

    /** @internal */
    public function respond(RequestInterface $request): PromiseInterface
    {
        return Create::promiseFor((new SlackServer($this))->respond($request));
    }

    /**
     * @internal
     *
     * @param  array<string, mixed>  $payload
     * @param  string|null  $visibleTo  The only person who sees the message, when it is ephemeral
     * @return RecordedMessage
     */
    public function record(array $payload, ?string $user = null, ?string $visibleTo = null): array
    {
        $payload = $this->validated($payload);

        return $this->write(function (Collection $messages) use ($payload, $user, $visibleTo): array {
            $channel = Str::ltrim((string) $payload['channel'], '#');
            $thread = $payload['thread_ts'] ?? null;

            // Stricter than Slack, so a feature that stores the wrong ts fails here.
            if ($thread !== null && ! $messages->contains(fn (array $message): bool => $message['ts'] === $thread
                && $message['channel'] === $channel
                && ! isset($message['payload']['thread_ts'])
                && ! isset($message['visible_to'])
                && ! ($message['deleted'] ?? false))) {
                throw new InvalidArgumentException('thread_not_found');
            }

            $message = [
                // The sequence keeps ts unique when tests freeze the clock.
                'ts' => sprintf('%d.%06d', now()->getTimestamp(), $messages->count() + 1),
                'channel' => $channel,
                'user' => $user,
                'payload' => $payload,
                ...$visibleTo === null ? [] : ['visible_to' => $visibleTo],
            ];

            return [$messages->push($message), $message];
        });
    }

    /**
     * @internal
     *
     * @param  Closure(RecordedMessage): RecordedMessage  $change
     * @return RecordedMessage
     */
    public function change(string $ts, Closure $change): array
    {
        return $this->write(function (Collection $messages) use ($ts, $change): array {
            $index = $messages->search(fn (array $message): bool => $message['ts'] === $ts && ! ($message['deleted'] ?? false));

            if ($index === false) {
                throw new InvalidArgumentException('message_not_found');
            }

            $message = $change($messages[$index]);
            $message['payload'] = $this->validated($message['payload']);

            return [$messages->put($index, $message), $message];
        });
    }

    /**
     * Queue workers and web requests can post at once, and each rewrites the log and the page.
     *
     * @param  Closure(Collection<int, RecordedMessage>): array{Collection<int, RecordedMessage>, RecordedMessage}  $change
     * @return RecordedMessage
     */
    private function write(Closure $change): array
    {
        File::ensureDirectoryExists($this->directory);

        $log = fopen($this->logPath(), 'c+') ?: throw new LogicException("Cannot open {$this->logPath()}.");
        flock($log, LOCK_EX);

        try {
            [$messages, $message] = $change($this->decode((string) stream_get_contents($log)));
            $page = $this->render($messages);

            rewind($log);
            ftruncate($log, 0);
            fwrite($log, $messages
                ->map(fn (array $message): string => json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n")
                ->implode(''));
            File::put($this->htmlPath(), $page);
        } finally {
            fclose($log);
        }

        return $message;
    }

    /**
     * Rejects an empty message, and names blocks and controls as Slack does when the app has not.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function validated(array $payload): array
    {
        if (blank($payload['text'] ?? null) && blank($payload['blocks'] ?? null) && blank($payload['attachments'] ?? null)) {
            throw new InvalidArgumentException('no_text');
        }

        if (isset($payload['blocks'])) {
            $payload['blocks'] = array_map($this->named(...), $payload['blocks']);
        }

        foreach ($payload['attachments'] ?? [] as $index => $attachment) {
            if (isset($attachment['blocks'])) {
                $payload['attachments'][$index]['blocks'] = array_map($this->named(...), $attachment['blocks']);
            }
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $block
     * @return array<string, mixed>
     */
    private function named(array $block): array
    {
        $block['block_id'] ??= Str::random(5);

        $name = fn (array $element): array => in_array($element['type'] ?? null, self::INTERACTIVE, true)
            ? [...$element, 'action_id' => $element['action_id'] ?? Str::random(5)]
            : $element;

        if (isset($block['elements'])) {
            $block['elements'] = array_map($name, $block['elements']);
        }

        if (isset($block['accessory'])) {
            $block['accessory'] = $name($block['accessory']);
        }

        return $block;
    }

    /**
     * @param  Collection<int, RecordedMessage>  $messages
     */
    private function render(Collection $messages, bool $live = false): string
    {
        return view('slack-mock::conversation', ['messages' => $messages, 'live' => $live])->render();
    }

    /**
     * Every message, including deleted ones.
     *
     * @return Collection<int, RecordedMessage>
     */
    private function log(): Collection
    {
        return File::exists($this->logPath()) ? $this->decode(File::sharedGet($this->logPath())) : collect();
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
