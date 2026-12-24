<?php

namespace Ejonasson\SlackMock;

use Closure;
use Illuminate\Bus\Dispatcher;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\InvokeDeferredCallbacks;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Request as RequestFacade;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

/**
 * Uses a control in a message or modal, or submits or closes a modal, and sends the app the
 * signed request Slack would.
 *
 * @internal
 *
 * @phpstan-import-type RecordedMessage from SlackMock
 * @phpstan-import-type OpenView from Modals
 */
class Interaction
{
    public const string TEAM = 'T0MOCK';

    public const string APP = 'A0MOCK';

    public const string BOT = 'B0MOCK';

    private const string DEFAULT_USER = 'Slack User';

    private readonly Modals $modals;

    public function __construct(private readonly SlackMock $slack)
    {
        $this->modals = new Modals($slack);
    }

    /**
     * @param  string|array<int, string>|null  $value
     */
    public function click(string $action, ?string $as, ?string $message, string|array|null $value, ?string $block): void
    {
        $this->path();

        $modal = $as === null && $message !== null ? null : $this->modals->current($as);

        if ($modal !== null) {
            if ($message !== null) {
                throw new InvalidArgumentException("{$modal['user']} has the modal \"{$modal['view']['title']['text']}\" open. Submit or close it first.");
            }

            $this->clickInModal($modal, $action, $value, $block);

            return;
        }

        [$source, $control] = $this->findInMessages($action, $message, $block);
        $visibleTo = $source['visible_to'] ?? null;
        $user = $as ?? $visibleTo ?? self::DEFAULT_USER;

        if ($visibleTo !== null && $visibleTo !== $user) {
            throw new InvalidArgumentException("Only {$visibleTo} can see that message, so {$user} cannot use it.");
        }

        $chosen = $this->choice($control, $value);

        if ($chosen !== []) {
            $source = $this->slack->change($source['ts'], function (array $message) use ($control, $chosen): array {
                $message['state'][$control->blockId][$control->actionId] = $chosen;

                return $message;
            });
        }

        $this->deliver($this->messagePayload($source, $user, $this->action($control, $chosen)));
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    public function fill(array $fields, ?string $as): void
    {
        $this->fillModal($this->openModal($as), $fields);
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    public function submit(array $fields, ?string $as): void
    {
        $this->path();

        $modal = $this->openModal($as);
        $title = $modal['view']['title']['text'];

        if (! isset($modal['view']['submit'])) {
            throw new InvalidArgumentException("The modal \"{$title}\" has no submit button.");
        }

        $modal = $this->fillModal($modal, $fields);
        $inputs = Control::all($modal['view']['blocks'])->filter->isInput();
        $problems = $inputs
            ->mapWithKeys(fn (Control $control): array => [$control->blockId => $control->problem($control->value($modal['state']))])
            ->filter();

        $this->modals->fail($modal['id'], $problems->all());

        if ($problems->isNotEmpty()) {
            throw new InvalidArgumentException("Slack would not submit \"{$title}\". ".$inputs
                ->filter(fn (Control $control): bool => $problems->has($control->blockId))
                ->map(fn (Control $control): string => "{$control->label()} ({$control->actionId}): {$problems[$control->blockId]}")
                ->implode(' '));
        }

        $responseUrls = $inputs
            ->filter(fn (Control $control): bool => ($control->element['response_url_enabled'] ?? false) && filled($control->value($modal['state'])))
            ->map(fn (Control $control): array => [
                'block_id' => $control->blockId,
                'action_id' => $control->actionId,
                'channel_id' => $control->value($modal['state']),
                'response_url' => SlackServer::responseUrl($control->value($modal['state']), '0', SlackUser::id($modal['user'])),
            ])
            ->values()
            ->all();

        $this->deliver([
            ...$this->envelope('view_submission', $modal['user']),
            'trigger_id' => $this->modals->issueTrigger($modal['user'], $modal['channel'], $modal['id']),
            'view' => $this->modals->describe($modal),
            'response_urls' => $responseUrls,
        ], fn (string $body) => $this->applySubmission($modal, $body));
    }

    /**
     * @param  bool  $all  The × in the corner, which closes every view. Otherwise the button that closes only the top one.
     */
    public function close(?string $as, bool $all): void
    {
        $modal = $this->openModal($as);

        if ($all || ($modal['view']['clear_on_close'] ?? false)) {
            $all = true;
            $modal = $this->modals->find($modal['root_view_id']) ?? $modal;
            $this->modals->clear($modal['root_view_id']);
        } else {
            $this->modals->close($modal['id']);
        }

        if (! ($modal['view']['notify_on_close'] ?? false)) {
            return;
        }

        // Slack leaves what was typed out of a closed view.
        $inputs = Control::all($modal['view']['blocks'])->filter->isInput()->map(fn (Control $control): string => $control->blockId)->all();

        $this->deliver([
            ...$this->envelope('view_closed', $modal['user']),
            'view' => [...$this->modals->describe($modal), 'state' => ['values' => (object) Arr::except($this->modals->state($modal), $inputs)]],
            'is_cleared' => $all,
        ]);
    }

    /**
     * @param  OpenView  $modal
     * @param  string|array<int, string>|null  $value
     */
    private function clickInModal(array $modal, string $action, string|array|null $value, ?string $block): void
    {
        $controls = Control::all($modal['view']['blocks']);
        $title = $modal['view']['title']['text'];
        $control = $this->match($controls, $action, $block)
            ?? throw new InvalidArgumentException("No button or menu matches \"{$action}\" in the open modal \"{$title}\". ".$this->available($controls->filter->dispatches()));

        if (! $control->dispatches()) {
            throw new InvalidArgumentException("\"{$action}\" is a field, which tells the app nothing until the modal is submitted. Submit the modal with its value instead.");
        }

        $chosen = $this->choice($control, $value);

        if ($chosen !== []) {
            $modal = $this->modals->fill($modal['id'], [$control->blockId => [$control->actionId => $chosen]]);
        }

        $this->deliver([
            ...$this->envelope('block_actions', $modal['user']),
            'trigger_id' => $this->modals->issueTrigger($modal['user'], $modal['channel'], $modal['id']),
            'container' => ['type' => 'view', 'view_id' => $modal['id']],
            'view' => $this->modals->describe($modal),
            'actions' => [$this->action($control, $chosen)],
        ]);
    }

    /**
     * Does what the app's answer to a submission says. An empty answer closes the view.
     *
     * @param  OpenView  $modal
     */
    private function applySubmission(array $modal, string $body): void
    {
        if (trim($body) === '') {
            $this->modals->close($modal['id']);

            return;
        }

        $answer = json_decode($body, true);

        match ($answer['response_action'] ?? null) {
            'clear' => $this->modals->clear($modal['root_view_id']),
            'update' => $this->modals->update($modal['id'], null, $answer['view'] ?? null),
            'push' => $this->modals->pushOnto($modal['id'], $answer['view'] ?? null),
            'errors' => $this->modals->fail($modal['id'], $this->submissionErrors($modal, $answer['errors'] ?? null)),
            default => throw new RuntimeException('Slack would not accept the answer to the submission. Return an empty body to close the modal, or a response_action of errors, update, push or clear.'),
        };
    }

    /**
     * @param  OpenView  $modal
     * @return array<string, string>
     */
    private function submissionErrors(array $modal, mixed $errors): array
    {
        if (! is_array($errors) || $errors === []) {
            throw new RuntimeException('A response_action of errors needs an errors object, keyed by block_id.');
        }

        $inputs = Control::all($modal['view']['blocks'])->filter->isInput()->map(fn (Control $control): string => $control->blockId);
        $unknown = array_diff(array_keys($errors), $inputs->all());

        if ($unknown !== []) {
            throw new RuntimeException('The app returned errors for '.implode(', ', $unknown).", but the modal's input blocks are {$inputs->implode(', ')}. Key errors by block_id.");
        }

        return $errors;
    }

    /** @return OpenView */
    private function openModal(?string $as): array
    {
        return $this->modals->current($as) ?? throw new InvalidArgumentException(($as ?? 'Nobody').($as === null ? ' has a modal open.' : ' has no modal open.'));
    }

    /**
     * @param  OpenView  $modal
     * @param  array<string, mixed>  $fields  Values by action_id, block_id or label, or by block_id and then action_id
     * @return OpenView
     */
    private function fillModal(array $modal, array $fields): array
    {
        $controls = Control::all($modal['view']['blocks'])->filter->hasState();
        $state = [];

        foreach ($fields as $name => $value) {
            $isBlock = is_array($value) && ! array_is_list($value);

            foreach ($isBlock ? $value : [$name => $value] as $action => $input) {
                $control = $this->match($controls, (string) $action, $isBlock ? (string) $name : null)
                    ?? throw new InvalidArgumentException("The modal \"{$modal['view']['title']['text']}\" has no field \"{$action}\". ".$this->available($controls));

                $state[$control->blockId][$control->actionId] = $control->choose(is_array($input) || $input === null ? $input : (string) $input);
            }
        }

        return $state === [] ? $modal : $this->modals->fill($modal['id'], $state);
    }

    /**
     * The newest message with a matching control, unless a message is named.
     *
     * @return array{RecordedMessage, Control}
     */
    private function findInMessages(string $action, ?string $ts, ?string $block): array
    {
        $messages = $this->slack->messages()
            ->when($ts !== null, fn (Collection $messages): Collection => $messages->where('ts', $ts))
            ->reverse();

        foreach ($messages as $message) {
            $control = $this->match($this->controls($message), $action, $block);

            if ($control !== null) {
                return [$message, $control];
            }
        }

        throw new InvalidArgumentException("No button or menu matches \"{$action}\". ".$this->available($messages->flatMap($this->controls(...))));
    }

    /**
     * @param  Collection<int, Control>  $controls
     */
    private function match(Collection $controls, string $name, ?string $block): ?Control
    {
        $matches = $controls->filter(fn (Control $control): bool => ($block === null || $control->blockId === $block)
            && (in_array($name, [$control->actionId, $control->label()], true) || ($control->isInput() && $control->blockId === $name)));

        if ($matches->count() > 1) {
            throw new InvalidArgumentException("\"{$name}\" matches {$matches->count()} controls in one place. Name the block too: {$matches->map(fn (Control $control): string => $control->blockId)->implode(', ')}.");
        }

        return $matches->first();
    }

    /**
     * @param  Collection<int, Control>  $controls
     */
    private function available(Collection $controls): string
    {
        $names = $controls->map(fn (Control $control): string => $control->actionId)->unique()->implode(', ');

        return $names === '' ? 'There are none to use.' : "Available: {$names}.";
    }

    /**
     * @param  RecordedMessage  $message
     * @return Collection<int, Control>
     */
    private function controls(array $message): Collection
    {
        return collect([$message['payload'], ...$message['payload']['attachments'] ?? []])
            ->flatMap(fn (array $part): Collection => Control::all($part['blocks'] ?? []));
    }

    /**
     * What a menu or field reports as chosen. Empty for a button.
     *
     * @param  string|array<int, string>|null  $value
     * @return array<string, mixed>
     */
    private function choice(Control $control, string|array|null $value): array
    {
        if (! $control->hasState()) {
            return $value === null ? [] : throw new InvalidArgumentException('Only a menu takes a value.');
        }

        if (blank($value) && ! $control->isText() && ! $control->isMultiple()) {
            throw new InvalidArgumentException("Choose a value for the menu \"{$control->actionId}\".");
        }

        return $control->choose($value);
    }

    /**
     * @param  array<string, mixed>  $chosen
     * @return array<string, mixed>
     */
    private function action(Control $control, array $chosen): array
    {
        return [
            ...Arr::only($control->element, ['type', 'action_id', 'text', 'value', 'style', 'placeholder']),
            ...Arr::where($control->element, fn (mixed $value, string $key): bool => str_starts_with($key, 'initial_')),
            'block_id' => $control->blockId,
            ...$chosen,
            'action_ts' => sprintf('%d.%06d', now()->getTimestamp(), random_int(1, 999999)),
        ];
    }

    /** @return array<string, mixed> */
    private function envelope(string $type, string $user): array
    {
        return [
            'type' => $type,
            'user' => ['id' => SlackUser::id($user), 'username' => $user, 'name' => $user, 'team_id' => self::TEAM],
            'api_app_id' => self::APP,
            'token' => 'mock-token',
            'team' => ['id' => self::TEAM, 'domain' => 'mock'],
            'enterprise' => null,
            'is_enterprise_install' => false,
        ];
    }

    /**
     * @param  RecordedMessage  $message
     * @param  array<string, mixed>  $action
     * @return array<string, mixed>
     */
    private function messagePayload(array $message, string $user, array $action): array
    {
        $isEphemeral = isset($message['visible_to']);
        $thread = Arr::only($message['payload'], ['thread_ts']);
        $state = [];

        foreach ($this->controls($message)->filter->hasState() as $control) {
            $state[$control->blockId][$control->actionId] = $control->state($message['state'] ?? []);
        }

        return [
            ...$this->envelope('block_actions', $user),
            'container' => [
                'type' => 'message',
                'message_ts' => $message['ts'],
                'channel_id' => $message['channel'],
                'is_ephemeral' => $isEphemeral,
                ...$thread,
            ],
            'trigger_id' => $this->modals->issueTrigger($user, $message['channel']),
            'channel' => ['id' => $message['channel'], 'name' => $message['channel']],
            // Slack does not send the contents of an ephemeral message back.
            ...$isEphemeral ? [] : ['message' => [
                'type' => 'message',
                'bot_id' => self::BOT,
                'ts' => $message['ts'],
                ...Arr::only($message['payload'], ['text', 'blocks', 'attachments', 'metadata']),
                ...$thread,
            ]],
            'state' => ['values' => (object) $state],
            'response_url' => SlackServer::responseUrl($message['channel'], $message['ts'], SlackUser::id($user)),
            'actions' => [$action],
        ];
    }

    private function path(): string
    {
        $path = config('slack-notifications.html.interactivity_path');

        return filled($path) ? $path : throw new LogicException('Set SLACK_INTERACTIVITY_PATH to the route that receives Slack interactions.');
    }

    /**
     * Runs the app's route in this process. A single-worker dev server could not answer a
     * second HTTP request while it is still handling the click.
     *
     * @param  array<string, mixed>  $payload
     * @param  (Closure(string): void)|null  $answered  Receives the body of a successful answer
     */
    private function deliver(array $payload, ?Closure $answered = null): void
    {
        $path = $this->path();
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        $body = http_build_query(['payload' => $json]);
        $timestamp = (string) now()->getTimestamp();

        $request = Request::create(url($path), 'POST', ['payload' => $json], server: [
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
                $answered((string) $response->getContent());
            }

            app(InvokeDeferredCallbacks::class)->terminate($request, $response);
        } finally {
            $bus->withDispatchingAfterResponses();
            app()->instance('request', $outerRequest);
            RequestFacade::clearResolvedInstance('request');
        }

        if (! $response->isSuccessful()) {
            $what = ['view_submission' => 'submission', 'view_closed' => 'closed modal'][$payload['type']] ?? 'click';
            $hint = $response->getStatusCode() === 419 ? ' Exempt the route from CSRF protection, as real Slack needs too.' : '';

            throw new RuntimeException("The app answered {$response->getStatusCode()} to the {$what} at {$path}.{$hint}", previous: $response->exception ?? null);
        }
    }
}
