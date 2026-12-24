<?php

namespace Ejonasson\SlackMock;

use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Uses a control in a message or modal, submits or closes a modal, or runs a slash command, and
 * sends the app the signed request Slack would.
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
        AppRequest::interactivityPath();

        [$control, $user, $source, $modal] = $this->locate($action, $as, $message, $block);

        if ($modal !== null && ! $control->dispatches()) {
            throw new InvalidArgumentException("\"{$action}\" is a field, which tells the app nothing until the modal is submitted. Submit the modal with its value instead.");
        }

        if (! $control->takesValue() && $value !== null) {
            throw new InvalidArgumentException('Only a menu takes a value.');
        }

        if ($control->takesValue() && blank($value) && ! $control->isText() && ! $control->isMultiple()) {
            throw new InvalidArgumentException("Choose a value for the menu \"{$control->actionId}\".");
        }

        $chosen = $control->takesValue() ? $this->choice($control, $value, $user, $source, $modal) : [];

        if ($control->hasState()) {
            [$source, $modal] = $this->remember($control, $chosen, $source, $modal);
        }

        $this->deliver([
            ...$this->context('block_actions', $user, $source, $modal),
            'trigger_id' => $this->modals->issueTrigger($user, ($modal ?? $source)['channel'] ?? null, $modal['id'] ?? null),
            ...$source === null ? [] : [
                'state' => ['values' => (object) $this->messageState($source)],
                'response_url' => SlackServer::responseUrl('actions', $source['channel'], $source['ts'], SlackUser::id($user)),
            ],
            'actions' => [$this->action($control, $chosen)],
        ]);
    }

    /**
     * Asks the app what an external menu offers for the typed text.
     *
     * @return array<string, array<int, array<string, mixed>>> The app's options or option_groups
     */
    public function options(string $action, string $search, ?string $as, ?string $message, ?string $block): array
    {
        [$control, $user, $source, $modal] = $this->locate($action, $as, $message, $block);

        if (! $control->isExternal()) {
            throw new InvalidArgumentException("The app does not supply the options of \"{$control->actionId}\".");
        }

        $answer = $this->search($control, $search, $user, $source, $modal);
        $this->remember($control, ['offered' => $this->offered($answer)], $source, $modal);

        return $answer;
    }

    public function command(string $input, ?string $as, ?string $channel): void
    {
        [$command, $text] = [...explode(' ', trim($input), 2), ''];

        if (preg_match('~^/[^\s/]+$~', $command) !== 1) {
            throw new InvalidArgumentException("Start a command with a slash, such as /help, not \"{$command}\".");
        }

        $path = AppRequest::commandPath($command);
        $user = $as ?? self::DEFAULT_USER;
        $channel = $this->slack->channel($channel);
        $modal = $this->modals->current($user);

        if ($modal !== null) {
            throw new InvalidArgumentException("{$user} has the modal \"{$modal['view']['title']['text']}\" open. Submit or close it first.");
        }

        $responseUrl = SlackServer::responseUrl('commands', $channel, SlackServer::COMMAND.Str::random(12), SlackUser::id($user));

        AppRequest::send($path, [
            'token' => 'mock-token',
            'team_id' => self::TEAM,
            'team_domain' => 'mock',
            'channel_id' => $channel,
            'channel_name' => $channel,
            'user_id' => SlackUser::id($user),
            'user_name' => $user,
            'command' => $command,
            'text' => trim($text),
            'api_app_id' => self::APP,
            'is_enterprise_install' => 'false',
            'response_url' => $responseUrl,
            'trigger_id' => $this->modals->issueTrigger($user, $channel),
        ], "command {$command}", fn (Response $response) => $this->applyCommandAnswer($response, trim($input), $user, $channel, $responseUrl));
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
        AppRequest::interactivityPath();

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
                'response_url' => SlackServer::responseUrl('actions', $control->value($modal['state']), '0', SlackUser::id($modal['user'])),
            ])
            ->values()
            ->all();

        $this->deliver([
            ...$this->envelope('view_submission', $modal['user']),
            'trigger_id' => $this->modals->issueTrigger($modal['user'], $modal['channel'], $modal['id']),
            'view' => $this->modals->describe($modal),
            'response_urls' => $responseUrls,
        ], fn (Response $response) => $this->applySubmission($modal, (string) $response->getContent()));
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
     * Shows what the app answers a command with: plain text, or a message as JSON.
     */
    private function applyCommandAnswer(Response $response, string $input, string $user, string $channel, string $responseUrl): void
    {
        $body = trim((string) $response->getContent());
        $isJson = str_contains((string) $response->headers->get('Content-Type'), 'json');
        $answer = $isJson ? json_decode($body, true) : array_filter(['text' => $body]);

        if ($body === '' || $answer === []) {
            return;
        }

        $isPublic = is_array($answer) && ($answer['response_type'] ?? null) === 'in_channel';
        $hasContent = is_array($answer) && Arr::hasAny($answer, SlackServer::CONTENT);

        if (! $isPublic && ! $hasContent) {
            throw new RuntimeException('Slack would show nothing for the answer to the command. Return an empty body, plain text, or JSON with text or blocks.');
        }

        // Others see what was typed only when the answer is public.
        if ($isPublic) {
            $this->slack->post($input, as: $user, channel: $channel);
        }

        if ($hasContent) {
            (new SlackServer($this->slack))->respondTo($responseUrl, $answer);
        }
    }

    /**
     * The control a person means: one in their open modal, or in the newest message with a match.
     *
     * @return array{Control, string, RecordedMessage|null, OpenView|null} With the person, and the message or modal that holds the control
     */
    private function locate(string $action, ?string $as, ?string $message, ?string $block): array
    {
        $modal = $as === null && $message !== null ? null : $this->modals->current($as);
        $source = null;

        if ($modal !== null) {
            $title = $modal['view']['title']['text'];

            if ($message !== null) {
                throw new InvalidArgumentException("{$modal['user']} has the modal \"{$title}\" open. Submit or close it first.");
            }

            $controls = Control::all($modal['view']['blocks']);
            $control = $this->match($controls, $action, $block)
                ?? throw new InvalidArgumentException("No button or menu matches \"{$action}\" in the open modal \"{$title}\". ".$this->available($controls->filter->dispatches()));
            $user = $modal['user'];
        } else {
            [$source, $control] = $this->findInMessages($action, $message, $block);
            $visibleTo = $source['visible_to'] ?? null;
            $user = $as ?? $visibleTo ?? self::DEFAULT_USER;

            if ($visibleTo !== null && $visibleTo !== $user) {
                throw new InvalidArgumentException("Only {$visibleTo} can see that message, so {$user} cannot use it.");
            }

            $people = $control->element['visible_to_user_ids'] ?? null;

            if ($people !== null && ! in_array(SlackUser::id($user), $people, true)) {
                throw new InvalidArgumentException("{$user} cannot see \"{$control->actionId}\". It is visible to ".implode(', ', array_map(SlackUser::name(...), $people)).'.');
            }
        }

        $this->ensureEnabled($control);

        return [$control, $user, $source, $modal];
    }

    private function ensureEnabled(Control $control): void
    {
        if ($control->isDisabled()) {
            throw new InvalidArgumentException(trim("\"{$control->actionId}\" is disabled. ".($control->element['disabled_reason']['text'] ?? '')));
        }
    }

    /**
     * @param  array<string, mixed>  $chosen
     * @param  RecordedMessage|null  $source
     * @param  OpenView|null  $modal
     * @return array{RecordedMessage|null, OpenView|null}
     */
    private function remember(Control $control, array $chosen, ?array $source, ?array $modal): array
    {
        if ($modal !== null) {
            return [null, $this->modals->fill($modal['id'], [$control->blockId => [$control->actionId => $chosen]])];
        }

        return [$source === null ? null : $this->slack->change($source['ts'], function (array $message) use ($control, $chosen): array {
            $message['state'][$control->blockId][$control->actionId] = [...$message['state'][$control->blockId][$control->actionId] ?? [], ...$chosen];

            return $message;
        }), null];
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

                $this->ensureEnabled($control);
                $state[$control->blockId][$control->actionId] = $this->choice($control, is_array($input) || $input === null ? $input : (string) $input, $modal['user'], null, $modal);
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
     * What a menu or field reports as chosen.
     *
     * @param  string|array<int, string>|null  $value
     * @param  RecordedMessage|null  $source
     * @param  OpenView|null  $modal
     * @return array<string, mixed>
     */
    private function choice(Control $control, string|array|null $value, string $user, ?array $source, ?array $modal): array
    {
        $saved = ($modal ?? $source)['state'] ?? [];
        $values = array_filter(Arr::wrap($value), filled(...));

        if ($control->type === 'file_input') {
            $files = $this->slack->files();

            return ['files' => array_values(array_map(fn (string $file): array => $files->find($file) ?? $files->add($file, $user), $values))];
        }

        if (! $control->isExternal()) {
            return $control->choose($value, $saved);
        }

        // A person types into the menu and picks a result, so a value the menu has not offered is a search.
        foreach ($values as $index => $one) {
            if ($control->option($one, $saved) !== null) {
                continue;
            }

            $options = $this->offered($this->search($control, $one, $user, $source, $modal));
            $offered = &$saved[$control->blockId][$control->actionId]['offered'];
            $offered = [...$options, ...$offered ?? []];
            unset($offered);

            if (count($options) === 1) {
                $values[$index] = $options[0]['value'];
            }
        }

        return $control->choose(array_values($values), $saved);
    }

    /**
     * @param  RecordedMessage|null  $source
     * @param  OpenView|null  $modal
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function search(Control $control, string $text, string $user, ?array $source, ?array $modal): array
    {
        $least = $control->element['min_query_length'] ?? 3;

        if (Str::length($text) < $least) {
            throw new InvalidArgumentException("Slack asks the app for the options of \"{$control->actionId}\" after {$least} characters, not for \"{$text}\".");
        }

        $answer = null;
        $payload = [...$this->context('block_suggestion', $user, $source, $modal), 'action_id' => $control->actionId, 'block_id' => $control->blockId, 'value' => $text];

        AppRequest::send(AppRequest::optionsPath(), ['payload' => json_encode($payload, JSON_THROW_ON_ERROR)], 'menu search', function (Response $response) use (&$answer): void {
            $answer = json_decode((string) $response->getContent(), true);
        });

        $found = is_array($answer) ? array_filter(Arr::only($answer, ['options', 'option_groups']), is_array(...)) : [];

        if (count($found) !== 1) {
            throw new RuntimeException('Slack would show no options. Answer a block_suggestion with a JSON object that holds either options or option_groups.');
        }

        if (count(Arr::first($found)) > 100) {
            throw new RuntimeException('Slack takes at most 100 options or option_groups in an answer to a block_suggestion.');
        }

        return $found;
    }

    /**
     * @param  array<string, array<int, array<string, mixed>>>  $answer
     * @return array<int, array<string, mixed>>
     */
    private function offered(array $answer): array
    {
        return $answer['options'] ?? array_merge(...array_column($answer['option_groups'] ?? [], 'options'));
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
     * Who used a control, and where.
     *
     * @param  RecordedMessage|null  $source
     * @param  OpenView|null  $modal
     * @return array<string, mixed>
     */
    private function context(string $type, string $user, ?array $source, ?array $modal): array
    {
        if ($modal !== null) {
            return [
                ...$this->envelope($type, $user),
                'container' => ['type' => 'view', 'view_id' => $modal['id']],
                'view' => $this->modals->describe($modal),
            ];
        }

        $message = $source ?? throw new LogicException('A control is in a message or a modal.');
        $isEphemeral = isset($message['visible_to']);
        $thread = Arr::only($message['payload'], ['thread_ts']);

        return [
            ...$this->envelope($type, $user),
            'container' => [
                'type' => 'message',
                'message_ts' => $message['ts'],
                'channel_id' => $message['channel'],
                'is_ephemeral' => $isEphemeral,
                ...$thread,
            ],
            'channel' => ['id' => $message['channel'], 'name' => $message['channel']],
            // Slack does not send the contents of an ephemeral message back.
            ...$isEphemeral ? [] : ['message' => [
                'type' => 'message',
                'bot_id' => self::BOT,
                'ts' => $message['ts'],
                ...Arr::only($message['payload'], ['text', 'blocks', 'attachments', 'metadata']),
                ...$thread,
            ]],
        ];
    }

    /**
     * @param  RecordedMessage  $message
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function messageState(array $message): array
    {
        $state = [];

        foreach ($this->controls($message)->filter->hasState() as $control) {
            $state[$control->blockId][$control->actionId] = $control->state($message['state'] ?? []);
        }

        return $state;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  (Closure(Response): void)|null  $answered
     */
    private function deliver(array $payload, ?Closure $answered = null): void
    {
        $what = ['view_submission' => 'submission', 'view_closed' => 'closed modal'][$payload['type']] ?? 'click';

        AppRequest::send(AppRequest::interactivityPath(), ['payload' => json_encode($payload, JSON_THROW_ON_ERROR)], $what, $answered);
    }
}
