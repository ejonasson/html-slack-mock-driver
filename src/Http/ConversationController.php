<?php

namespace Ejonasson\SlackMock\Http;

use Closure;
use Ejonasson\SlackMock\SlackMock;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

/** @internal */
class ConversationController
{
    public function __construct(private readonly SlackMock $slack)
    {
        // Whoever opens this page can click as anyone, with a valid signature.
        abort_unless(app()->environment('local', 'testing') && config('slack-notifications.driver') === 'html', 404);
    }

    public function show(): Response
    {
        return response($this->slack->livePage())->header('Cache-Control', 'no-store');
    }

    public function click(Request $request): Response
    {
        return $this->act($request, function () use ($request): void {
            $input = $request->validate([
                'action' => ['required', 'string'],
                'as' => ['nullable', 'string'],
                'message' => ['nullable', 'string'],
                'value' => ['nullable'],
                'value.*' => ['string'],
                'block' => ['nullable', 'string'],
                'fields' => ['array'],
            ]);

            $this->fill($input);
            $this->slack->click(...Arr::except($input, 'fields'));
        });
    }

    /**
     * What the app offers for the text typed in an external menu.
     */
    public function options(Request $request): Response
    {
        return $this->act($request, function () use ($request): array {
            $input = $request->validate([
                'action' => ['required', 'string'],
                'search' => ['nullable', 'string'],
                'as' => ['nullable', 'string'],
                'message' => ['nullable', 'string'],
                'block' => ['nullable', 'string'],
                'fields' => ['array'],
            ]);

            $this->fill($input);

            return $this->slack->options(...[...Arr::except($input, 'fields'), 'search' => $input['search'] ?? '']);
        });
    }

    public function upload(Request $request): Response
    {
        return $this->act($request, function () use ($request): array {
            $input = $request->validate(['as' => ['required', 'string'], 'file' => ['required', 'file']]);

            return $this->slack->files()->add($input['file']->getPathname(), $input['as'], $input['file']->getClientOriginalName());
        });
    }

    /**
     * Sends what someone typed in the message box: a slash command, or a message.
     */
    public function send(Request $request): Response
    {
        return $this->act($request, function () use ($request): void {
            ['text' => $text, 'channel' => $channel, 'as' => $as] = $request->validate([
                'text' => ['required', 'string'],
                'channel' => ['required', 'string'],
                'as' => ['required', 'string'],
            ]);

            str_starts_with($text, '/')
                ? $this->slack->command($text, $as, $channel)
                : $this->slack->post($text, $as, channel: $channel);
        });
    }

    public function submit(Request $request): Response
    {
        return $this->act($request, function () use ($request): void {
            $input = $request->validate(['as' => ['required', 'string'], 'fields' => ['array']]);

            try {
                $this->slack->submit($input['fields'] ?? [], $input['as']);
            } catch (InvalidArgumentException $exception) {
                // The modal shows what is wrong beside each field.
                if (($this->slack->modal($input['as'])['errors'] ?? []) === []) {
                    throw $exception;
                }
            }
        });
    }

    public function close(Request $request): Response
    {
        return $this->act($request, function () use ($request): void {
            $input = $request->validate(['as' => ['required', 'string'], 'all' => ['boolean']]);

            $this->slack->close($input['as'], $input['all'] ?? false);
        });
    }

    /**
     * Slack sends the app what is typed in a modal's other fields along with a click or search.
     *
     * @param  array<string, mixed>  $input
     */
    private function fill(array $input): void
    {
        if (filled($input['fields'] ?? null)) {
            $this->slack->fill($input['fields'], $input['as'] ?? null);
        }
    }

    /**
     * @param  Closure(): mixed  $act
     */
    private function act(Request $request, Closure $act): Response
    {
        // Another site cannot send this header without the app's CORS rules allowing it.
        abort_unless($request->hasHeader('X-Slack-Mock'), 403);

        try {
            $result = $act();
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (LogicException|RuntimeException $exception) {
            return response(['message' => $exception->getMessage()], 422);
        }

        return $result === null ? response()->noContent() : response($result);
    }
}
