<?php

namespace Ejonasson\SlackMock;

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
 * Uses a button or menu in a recorded message, and sends the app the signed request Slack would.
 *
 * @internal
 *
 * @phpstan-import-type RecordedMessage from SlackMock
 */
class Interaction
{
    private const string DEFAULT_USER = 'Slack User';

    private const string TEAM = 'T0MOCK';

    public function __construct(private readonly SlackMock $slack)
    {
    }

    public function click(string $action, ?string $as, ?string $message, ?string $value, ?string $block): void
    {
        $path = config('slack-notifications.html.interactivity_path');

        if (blank($path)) {
            throw new LogicException('Set SLACK_INTERACTIVITY_PATH to the route that receives Slack interactions.');
        }

        [$source, $element] = $this->find($action, $message, $block);
        $visibleTo = $source['visible_to'] ?? null;
        $user = $as ?? $visibleTo ?? self::DEFAULT_USER;

        if ($visibleTo !== null && $visibleTo !== $user) {
            throw new InvalidArgumentException("Only {$visibleTo} can see that message, so {$user} cannot use it.");
        }

        $selection = $this->selection($element, $value);

        if ($selection !== []) {
            $source = $this->slack->change($source['ts'], function (array $message) use ($element, $selection): array {
                $message['state'][$element['block_id']][$element['action_id']] = $selection;

                return $message;
            });
        }

        $this->deliver($path, $this->payload($source, $user, [
            ...Arr::only($element, ['type', 'action_id', 'block_id', 'text', 'value', 'style', 'placeholder', 'initial_option', 'initial_user']),
            ...$selection,
            'action_ts' => sprintf('%d.%06d', now()->getTimestamp(), random_int(1, 999999)),
        ]));
    }

    /**
     * The newest message with a matching control, unless a message is named.
     *
     * @return array{RecordedMessage, array<string, mixed>}
     */
    private function find(string $action, ?string $ts, ?string $block): array
    {
        $messages = $this->slack->messages()
            ->when($ts !== null, fn (Collection $messages): Collection => $messages->where('ts', $ts))
            ->reverse();

        foreach ($messages as $message) {
            $matches = $this->elements($message)->filter(fn (array $element): bool => in_array($action, [$element['action_id'], $this->label($element)], true)
                && ($block === null || $element['block_id'] === $block));

            if ($matches->count() > 1) {
                throw new InvalidArgumentException("\"{$action}\" matches {$matches->count()} controls in one message. Name the block too: {$matches->pluck('block_id')->implode(', ')}.");
            }

            if ($matches->isNotEmpty()) {
                return [$message, $matches->firstOrFail()];
            }
        }

        $available = $messages->flatMap($this->elements(...))->pluck('action_id')->unique()->implode(', ');

        throw new InvalidArgumentException("No button or menu matches \"{$action}\". ".($available === '' ? 'There are none to use.' : "Available: {$available}."));
    }

    /**
     * @param  RecordedMessage  $message
     * @return Collection<int, array<string, mixed>>
     */
    private function elements(array $message): Collection
    {
        $elements = [];

        foreach ([$message['payload'], ...$message['payload']['attachments'] ?? []] as $part) {
            foreach ($part['blocks'] ?? [] as $block) {
                foreach ([...$block['elements'] ?? [], $block['accessory'] ?? []] as $element) {
                    if (in_array($element['type'] ?? null, SlackMock::INTERACTIVE, true) && isset($element['action_id'])) {
                        $elements[] = [...$element, 'block_id' => $block['block_id'] ?? ''];
                    }
                }
            }
        }

        /** @var array<int, array<string, mixed>> $elements */
        return collect($elements);
    }

    /**
     * @param  array<string, mixed>  $element
     */
    private function label(array $element): ?string
    {
        return $element['text']['text'] ?? $element['placeholder']['text'] ?? null;
    }

    /**
     * What a menu reports as chosen. Empty for a button.
     *
     * @param  array<string, mixed>  $element
     * @return array<string, mixed>
     */
    private function selection(array $element, ?string $value): array
    {
        if ($element['type'] === 'button') {
            return $value === null ? [] : throw new InvalidArgumentException('Only a menu takes a value.');
        }

        if (blank($value)) {
            throw new InvalidArgumentException("Choose a value for the menu \"{$element['action_id']}\".");
        }

        if ($element['type'] === 'users_select') {
            return ['selected_user' => SlackUser::id($value)];
        }

        /** @var array<int, array<string, mixed>> $options */
        $options = $element['options'] ?? [];
        $options = collect($options);

        return ['selected_option' => $options->first(fn (array $option): bool => in_array($value, [$option['value'], $option['text']['text']], true))
            ?? throw new InvalidArgumentException("The menu \"{$element['action_id']}\" has no option \"{$value}\". Available: {$options->pluck('value')->implode(', ')}.")];
    }

    /**
     * @param  RecordedMessage  $message
     * @param  array<string, mixed>  $action
     * @return array<string, mixed>
     */
    private function payload(array $message, string $user, array $action): array
    {
        $userId = SlackUser::id($user);
        $isEphemeral = isset($message['visible_to']);
        $thread = Arr::only($message['payload'], ['thread_ts']);

        return [
            'type' => 'block_actions',
            'user' => ['id' => $userId, 'username' => $user, 'name' => $user, 'team_id' => self::TEAM],
            'api_app_id' => 'A0MOCK',
            'token' => 'mock-token',
            'container' => [
                'type' => 'message',
                'message_ts' => $message['ts'],
                'channel_id' => $message['channel'],
                'is_ephemeral' => $isEphemeral,
                ...$thread,
            ],
            'trigger_id' => 'mock.'.bin2hex(random_bytes(8)),
            'team' => ['id' => self::TEAM, 'domain' => 'mock'],
            'enterprise' => null,
            'is_enterprise_install' => false,
            'channel' => ['id' => $message['channel'], 'name' => $message['channel']],
            // Slack does not send the contents of an ephemeral message back.
            ...$isEphemeral ? [] : ['message' => [
                'type' => 'message',
                'bot_id' => 'B0MOCK',
                'ts' => $message['ts'],
                ...Arr::only($message['payload'], ['text', 'blocks', 'attachments', 'metadata']),
                ...$thread,
            ]],
            'state' => ['values' => (object) $this->state($message)],
            'response_url' => SlackServer::responseUrl($message['channel'], $message['ts'], $userId),
            'actions' => [$action],
        ];
    }

    /**
     * @param  RecordedMessage  $message
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function state(array $message): array
    {
        $values = [];

        foreach ($this->elements($message)->where('type', '!=', 'button') as $element) {
            ['block_id' => $block, 'action_id' => $action, 'type' => $type] = $element;
            $kind = $type === 'users_select' ? 'user' : 'option';

            $values[$block][$action] = [
                'type' => $type,
                "selected_{$kind}" => $element["initial_{$kind}"] ?? null,
                ...$message['state'][$block][$action] ?? [],
            ];
        }

        return $values;
    }

    /**
     * Runs the app's route in this process. A single-worker dev server could not answer a
     * second HTTP request while it is still handling the click.
     *
     * @param  array<string, mixed>  $payload
     */
    private function deliver(string $path, array $payload): void
    {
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
            app(InvokeDeferredCallbacks::class)->terminate($request, $response);
        } finally {
            $bus->withDispatchingAfterResponses();
            app()->instance('request', $outerRequest);
            RequestFacade::clearResolvedInstance('request');
        }

        if (! $response->isSuccessful()) {
            $hint = $response->getStatusCode() === 419 ? ' Exempt the route from CSRF protection, as real Slack needs too.' : '';

            throw new RuntimeException("The app answered {$response->getStatusCode()} to the click at {$path}.{$hint}", previous: $response->exception ?? null);
        }
    }
}
