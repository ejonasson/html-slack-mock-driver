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
 * @phpstan-type RecordedMessage array{ts: string, channel: string, user: string|null, payload: array<string, mixed>, visible_to?: string, command?: string, state?: array<string, array<string, array<string, mixed>>>, reactions?: list<string>, deleted?: bool}
 *
 * @phpstan-import-type ModalData from Modals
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
            'channel' => $this->channel($channel),
            'text' => $text,
            'blocks' => $blocks,
            'thread_ts' => $thread,
        ], fn (mixed $value): bool => $value !== null && $value !== []), $as);
    }

    /**
     * Uses a button or menu, and waits for the app to handle it. Throws when the app does not answer with a 2xx status.
     * While the person has a modal open, only the controls in the modal can be used.
     *
     * @param  string  $action  The control's action_id, or the text on it
     * @param  string|null  $as  Who clicks
     * @param  string|null  $message  The ts of the message; by default the newest one with a matching control
     * @param  string|array<int, string>|null  $value  For a menu, the option or person to choose
     * @param  string|null  $block  The block_id, when several controls in the message match
     */
    public function click(string $action, ?string $as = null, ?string $message = null, string|array|null $value = null, ?string $block = null): void
    {
        (new Interaction($this))->click($action, $as, $message, $value, $block);
    }

    /**
     * Runs a slash command, and shows what the app answers. Throws when the app does not answer with a 2xx status.
     *
     * @param  string  $command  The command and the text after it, such as "/deploy api"
     * @param  string|null  $as  Who types it
     */
    public function command(string $command, ?string $as = null, ?string $channel = null): void
    {
        (new Interaction($this))->command($command, $as, $channel);
    }

    /**
     * What the app offers when someone types into an external menu. click() and submit() search on their own.
     *
     * @return array<string, array<int, array<string, mixed>>> The app's options or option_groups
     */
    public function options(string $action, string $search = '', ?string $as = null, ?string $message = null, ?string $block = null): array
    {
        return (new Interaction($this))->options($action, $search, $as, $message, $block);
    }

    /**
     * The view on top of the open modal, as Slack describes it to the app, with its user and the errors it shows by block_id.
     *
     * @param  string|null  $as  Whose modal; by default the newest one
     * @return array<string, mixed>|null
     */
    public function modal(?string $as = null): ?array
    {
        $modals = new Modals($this);
        $open = $modals->current($as);

        return $open === null ? null : [
            ...$modals->describe($open),
            'state' => ['values' => $modals->state($open)],
            'user' => $open['user'],
            'errors' => $open['errors'],
        ];
    }

    /**
     * Types or chooses values in the open modal without submitting it.
     *
     * @param  array<string, mixed>  $fields  Values by action_id, block_id or label. A list for a control that takes several, and a path for a file.
     */
    public function fill(array $fields, ?string $as = null): void
    {
        (new Interaction($this))->fill($fields, $as);
    }

    /**
     * Submits the open modal, and applies the app's answer to it. Throws when Slack would not submit it, or when the
     * app fails. Errors the app returns for a field do not throw: they are in modal()['errors'].
     *
     * @param  array<string, mixed>  $fields  Values to fill in first
     */
    public function submit(array $fields = [], ?string $as = null): void
    {
        (new Interaction($this))->submit($fields, $as);
    }

    /**
     * Closes the top view of the open modal, or with $all the whole modal.
     */
    public function close(?string $as = null, bool $all = false): void
    {
        (new Interaction($this))->close($as, $all);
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
        File::delete([$this->logPath(), $this->modalPath(), $this->htmlPath()]);
        File::deleteDirectory($this->directory.'/files');
    }

    public function htmlPath(): string
    {
        return $this->directory.'/index.html';
    }

    /** @internal */
    public function files(): SlackFiles
    {
        return new SlackFiles($this->directory.'/files');
    }

    /** @internal */
    public function channel(?string $name = null): string
    {
        return Str::ltrim($name ?? config('services.slack.notifications.channel') ?? 'general', '#');
    }

    private function logPath(): string
    {
        return $this->directory.'/messages.jsonl';
    }

    private function modalPath(): string
    {
        return $this->directory.'/modals.json';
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
     * @param  string|null  $command  The use of a slash command that the message answers
     * @return RecordedMessage
     */
    public function record(array $payload, ?string $user = null, ?string $visibleTo = null, ?string $command = null): array
    {
        $payload = $this->validated($payload);

        return $this->write(function (Collection $messages) use ($payload, $user, $visibleTo, $command): array {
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
                ...$command === null ? [] : ['command' => $command],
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
     * @internal
     *
     * @return ModalData
     */
    public function modalData(): array
    {
        return File::exists($this->modalPath())
            ? json_decode(File::get($this->modalPath()), true, flags: JSON_THROW_ON_ERROR)
            : ['views' => [], 'triggers' => []];
    }

    /**
     * @internal
     *
     * @param  Closure(ModalData): ModalData  $change
     * @return ModalData
     */
    public function changeModals(Closure $change): array
    {
        return $this->locked(function ($log) use ($change): array {
            $data = $change($this->modalData());

            // Replacing the file keeps readers, which take no lock, from seeing half of it.
            File::replace($this->modalPath(), json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            File::put($this->htmlPath(), $this->render($this->decode((string) stream_get_contents($log))));

            return $data;
        });
    }

    /**
     * @param  Closure(Collection<int, RecordedMessage>): array{Collection<int, RecordedMessage>, RecordedMessage}  $change
     * @return RecordedMessage
     */
    private function write(Closure $change): array
    {
        return $this->locked(function ($log) use ($change): array {
            [$messages, $message] = $change($this->decode((string) stream_get_contents($log)));
            $page = $this->render($messages);

            rewind($log);
            ftruncate($log, 0);
            fwrite($log, $messages
                ->map(fn (array $message): string => json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n")
                ->implode(''));
            File::put($this->htmlPath(), $page);

            return $message;
        });
    }

    /**
     * Queue workers and web requests can post at once, and each rewrites the stored conversation and the page.
     *
     * @template T
     *
     * @param  Closure(resource): T  $write  Receives the open message log
     * @return T
     */
    private function locked(Closure $write): mixed
    {
        File::ensureDirectoryExists($this->directory);

        $log = fopen($this->logPath(), 'c+') ?: throw new LogicException("Cannot open {$this->logPath()}.");
        flock($log, LOCK_EX);

        try {
            return $write($log);
        } finally {
            fclose($log);
        }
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

        $problems = BlockRules::problems(array_merge($payload['blocks'] ?? [], ...array_column($payload['attachments'] ?? [], 'blocks')), inModal: false);

        if ($problems !== []) {
            throw new InvalidContent($problems, 'invalid_blocks');
        }

        if (isset($payload['blocks'])) {
            $payload['blocks'] = array_map(Control::named(...), $payload['blocks']);
        }

        foreach ($payload['attachments'] ?? [] as $index => $attachment) {
            if (isset($attachment['blocks'])) {
                $payload['attachments'][$index]['blocks'] = array_map(Control::named(...), $attachment['blocks']);
            }
        }

        return $payload;
    }

    /**
     * @param  Collection<int, RecordedMessage>  $messages
     */
    private function render(Collection $messages, bool $live = false): string
    {
        return view('slack-mock::conversation', ['messages' => $messages, 'live' => $live, 'modal' => (new Modals($this))->current(), 'files' => $this->files(), 'home' => $this->channel()])->render();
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
