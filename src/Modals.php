<?php

namespace Ejonasson\SlackMock;

use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The modals people have open. A person has one modal, which stacks up to three views.
 *
 * @internal
 *
 * @phpstan-type OpenView array{id: string, user: string, channel: string|null, root_view_id: string, previous_view_id: string|null, hash: string, view: array<string, mixed>, state: array<string, array<string, array<string, mixed>>>, errors: array<string, string>}
 * @phpstan-type Trigger array{id: string, user: string, channel: string|null, view_id: string|null, issued_at: int, used: bool}
 * @phpstan-type ModalData array{views: array<int, OpenView>, triggers: array<int, Trigger>}
 */
class Modals
{
    private const int MAX_STACK = 3;

    private const int TRIGGER_LIFETIME = 3;

    public function __construct(private readonly SlackMock $slack)
    {
    }

    /**
     * The view on top of a person's modal, or of the newest modal when nobody is named.
     *
     * @return OpenView|null
     */
    public function current(?string $user = null): ?array
    {
        return collect($this->slack->modalData()['views'])
            ->when($user !== null, fn (Collection $views): Collection => $views->where('user', $user))
            ->last();
    }

    /** @return OpenView|null */
    public function find(string $id): ?array
    {
        return collect($this->slack->modalData()['views'])->firstWhere('id', $id);
    }

    public function issueTrigger(string $user, ?string $channel, ?string $viewId = null): string
    {
        $id = now()->getTimestamp().'.'.random_int(1000000, 9999999).'.'.bin2hex(random_bytes(8));

        $this->slack->changeModals(function (array $data) use ($id, $user, $channel, $viewId): array {
            $data['triggers'][] = ['id' => $id, 'user' => $user, 'channel' => $channel, 'view_id' => $viewId, 'issued_at' => now()->getTimestamp(), 'used' => false];
            $data['triggers'] = array_slice($data['triggers'], -50);

            return $data;
        });

        return $id;
    }

    /**
     * @return OpenView
     */
    public function open(string $triggerId, mixed $view): array
    {
        return $this->exchange($triggerId, $view, function (array $data, array $trigger): array {
            // A person sees one modal at a time.
            $data['views'] = array_values(array_filter($data['views'], fn (array $open): bool => $open['user'] !== $trigger['user']));

            return [$data, null];
        });
    }

    /**
     * @return OpenView
     */
    public function push(string $triggerId, mixed $view): array
    {
        return $this->exchange($triggerId, $view, fn (array $data, array $trigger): array => [
            $data,
            collect($data['views'])->contains('id', $trigger['view_id']) ? $trigger['view_id'] : throw new InvalidArgumentException('invalid_trigger_id'),
        ]);
    }

    /**
     * Pushes a view because the app answered a submission with one, which needs no trigger.
     */
    public function pushOnto(string $viewId, mixed $view): void
    {
        $view = $this->validated($view);

        $this->slack->changeModals(function (array $data) use ($viewId, $view): array {
            $below = collect($data['views'])->firstWhere('id', $viewId) ?? throw new InvalidArgumentException('not_found');

            return $this->stack($data, $view, $below['user'], $below['channel'], $viewId);
        });
    }

    /**
     * @return OpenView
     */
    public function update(?string $viewId, ?string $externalId, mixed $view, ?string $hash = null): array
    {
        $view = $this->validated($view);
        $open = collect($this->slack->modalData()['views'])->first(fn (array $open): bool => $viewId !== null
            ? $open['id'] === $viewId
            : $externalId !== null && ($open['view']['external_id'] ?? null) === $externalId)
            ?? throw new InvalidArgumentException('not_found');

        return $this->change($open['id'], function (array $open, array $data) use ($view, $hash): array {
            if ($hash !== null && $hash !== $open['hash']) {
                throw new InvalidArgumentException('hash_conflict');
            }

            $this->ensureUniqueExternalId($data, $view, $open['id']);

            $view = $this->withCurrentConversation($view, $open['channel']);
            $before = Control::all($open['view']['blocks'])->keyBy(fn (Control $control): string => serialize([$control->blockId, $control->actionId, $control->type]));
            $state = [];

            // Slack keeps what a person entered while the IDs stay the same, even over a new initial value.
            foreach (Control::all($view['blocks'])->filter->hasState() as $control) {
                $previous = $before->get(serialize([$control->blockId, $control->actionId, $control->type]));

                if ($previous !== null) {
                    $state[$control->blockId][$control->actionId] = Arr::except($previous->state($open['state']), 'type');
                }
            }

            return [...$open, 'view' => $view, 'state' => $state, 'errors' => [], 'hash' => $this->hash()];
        });
    }

    /**
     * @param  array<string, array<string, array<string, mixed>>>  $state
     * @return OpenView
     */
    public function fill(string $viewId, array $state): array
    {
        return $this->change($viewId, function (array $open) use ($state): array {
            foreach ($state as $block => $actions) {
                foreach ($actions as $action => $chosen) {
                    $open['state'][$block][$action] = [...$open['state'][$block][$action] ?? [], ...$chosen];
                }
            }

            return $open;
        });
    }

    /**
     * @param  array<string, string>  $errors
     */
    public function fail(string $viewId, array $errors): void
    {
        $this->change($viewId, fn (array $open): array => [...$open, 'errors' => $errors]);
    }

    /**
     * Closes one view, which shows the one below it.
     */
    public function close(string $viewId): void
    {
        $this->remove('id', $viewId);
    }

    public function clear(string $rootViewId): void
    {
        $this->remove('root_view_id', $rootViewId);
    }

    /**
     * The view as Slack describes it to the app.
     *
     * @param  OpenView  $open
     * @return array<string, mixed>
     */
    public function describe(array $open): array
    {
        return [
            'id' => $open['id'],
            'team_id' => Interaction::TEAM,
            'private_metadata' => '',
            'callback_id' => '',
            'external_id' => '',
            'submit' => null,
            'close' => null,
            'clear_on_close' => false,
            'notify_on_close' => false,
            ...$open['view'],
            'state' => ['values' => (object) $this->state($open)],
            'hash' => $open['hash'],
            'root_view_id' => $open['root_view_id'],
            'previous_view_id' => $open['previous_view_id'],
            'app_id' => Interaction::APP,
            'app_installed_team_id' => Interaction::TEAM,
            'bot_id' => Interaction::BOT,
        ];
    }

    /**
     * @param  OpenView  $open
     * @return array<string, array<string, array<string, mixed>>>
     */
    public function state(array $open): array
    {
        $values = [];

        foreach (Control::all($open['view']['blocks'])->filter->hasState() as $control) {
            $values[$control->blockId][$control->actionId] = $control->state($open['state']);
        }

        return $values;
    }

    /**
     * @param  Closure(ModalData, Trigger): array{ModalData, string|null}  $prepare  Returns the view to stack on, if any
     * @return OpenView
     */
    private function exchange(string $triggerId, mixed $view, Closure $prepare): array
    {
        $view = $this->validated($view);

        $data = $this->slack->changeModals(function (array $data) use ($triggerId, $view, $prepare): array {
            $index = collect($data['triggers'])->search(fn (array $trigger): bool => $trigger['id'] === $triggerId);

            if ($index === false) {
                throw new InvalidArgumentException('invalid_trigger_id');
            }

            $trigger = $data['triggers'][$index];

            if ($trigger['used']) {
                throw new InvalidArgumentException('exchanged_trigger_id');
            }

            if (now()->getTimestamp() - $trigger['issued_at'] > self::TRIGGER_LIFETIME) {
                throw new InvalidArgumentException('expired_trigger_id');
            }

            $data['triggers'][$index]['used'] = true;
            [$data, $below] = $prepare($data, $trigger);

            return $this->stack($data, $view, $trigger['user'], $trigger['channel'], $below);
        });

        return Arr::last($data['views']);
    }

    /**
     * @param  ModalData  $data
     * @param  array<string, mixed>  $view
     * @return ModalData
     */
    private function stack(array $data, array $view, string $user, ?string $channel, ?string $below): array
    {
        $this->ensureUniqueExternalId($data, $view);

        $id = 'V'.Str::upper(Str::random(10));
        $root = $below === null ? $id : collect($data['views'])->firstWhere('id', $below)['root_view_id'] ?? $id;

        if (collect($data['views'])->where('root_view_id', $root)->count() >= self::MAX_STACK) {
            throw new InvalidArgumentException('push_limit_reached');
        }

        $data['views'][] = [
            'id' => $id,
            'user' => $user,
            'channel' => $channel,
            'root_view_id' => $root,
            'previous_view_id' => $below,
            'hash' => $this->hash(),
            'view' => $this->withCurrentConversation($view, $channel),
            'state' => [],
            'errors' => [],
        ];

        return $data;
    }

    /**
     * @param  Closure(OpenView, ModalData): OpenView  $change
     * @return OpenView
     */
    private function change(string $viewId, Closure $change): array
    {
        $this->slack->changeModals(function (array $data) use ($viewId, $change): array {
            $index = collect($data['views'])->search(fn (array $open): bool => $open['id'] === $viewId);

            if ($index === false) {
                throw new InvalidArgumentException('not_found');
            }

            $data['views'][$index] = $change($data['views'][$index], $data);

            return $data;
        });

        return $this->find($viewId) ?? throw new InvalidArgumentException('not_found');
    }

    private function remove(string $key, string $value): void
    {
        $this->slack->changeModals(function (array $data) use ($key, $value): array {
            $data['views'] = array_values(array_filter($data['views'], fn (array $open): bool => $open[$key] !== $value));

            return $data;
        });
    }

    /**
     * Applies the rules an app is most likely to break, so a modal that shows here also shows in Slack.
     *
     * @return array<string, mixed>
     */
    private function validated(mixed $view): array
    {
        if (is_string($view)) {
            $view = json_decode($view, true);
        }

        if (! is_array($view)) {
            throw new InvalidContent(['`view` is missing or is not JSON']);
        }

        $blocks = $view['blocks'] ?? null;
        $problems = [];

        if (($view['type'] ?? null) !== 'modal') {
            $problems[] = '`type` must be "modal"';
        }

        foreach (['title', 'submit', 'close'] as $field) {
            if (! isset($view[$field])) {
                continue;
            }

            if (($view[$field]['type'] ?? null) !== 'plain_text' || blank($view[$field]['text'] ?? null)) {
                $problems[] = "`{$field}` must be a plain_text object";
            } elseif (Str::length($view[$field]['text']) > 24) {
                $problems[] = "`{$field}` must be 24 characters or fewer";
            }
        }

        if (! isset($view['title'])) {
            $problems[] = '`title` is required';
        }

        foreach (['private_metadata' => 3000, 'callback_id' => 255, 'external_id' => 255] as $field => $limit) {
            if (Str::length($view[$field] ?? '') > $limit) {
                $problems[] = "`{$field}` must be {$limit} characters or fewer";
            }
        }

        if (! is_array($blocks) || ! array_is_list($blocks)) {
            throw new InvalidContent([...$problems, '`blocks` must be a list']);
        }

        if (count($blocks) > 100) {
            $problems[] = '`blocks` must hold 100 blocks or fewer';
        }

        $allBlocks = Control::blocks($blocks);
        $problems = [...$problems, ...BlockRules::problems($blocks, inModal: true)];

        if (! isset($view['submit']) && collect($allBlocks)->contains('type', 'input')) {
            $problems[] = '`submit` is required when there is an input block';
        }

        foreach (collect($allBlocks)->pluck('block_id')->filter()->duplicates() as $duplicate) {
            $problems[] = "`block_id` \"{$duplicate}\" is used twice";
        }

        if ($problems !== []) {
            throw new InvalidContent($problems);
        }

        return [...$view, 'blocks' => array_map(Control::named(...), $blocks)];
    }

    /**
     * @param  ModalData  $data
     * @param  array<string, mixed>  $view
     */
    private function ensureUniqueExternalId(array $data, array $view, ?string $except = null): void
    {
        if (filled($view['external_id'] ?? null) && collect($data['views'])->contains(fn (array $open): bool => $open['id'] !== $except
            && ($open['view']['external_id'] ?? null) === $view['external_id'])) {
            throw new InvalidArgumentException('duplicate_external_id');
        }
    }

    /**
     * @param  array<string, mixed>  $view
     * @return array<string, mixed>
     */
    private function withCurrentConversation(array $view, ?string $channel): array
    {
        if ($channel === null) {
            return $view;
        }

        $fill = function (array $block) use (&$fill, $channel): array {
            return Control::changeElements(Control::changeChildren($block, $fill), fn (array $element): array => ($element['type'] ?? null) === 'conversations_select' && ($element['default_to_current_conversation'] ?? false)
                ? $element + ['initial_conversation' => $channel]
                : $element);
        };

        return [...$view, 'blocks' => array_map($fill, $view['blocks'])];
    }

    private function hash(): string
    {
        return now()->getTimestamp().'.'.bin2hex(random_bytes(4));
    }
}
