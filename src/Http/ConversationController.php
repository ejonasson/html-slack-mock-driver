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

            // Slack sends the app what is typed in a modal's other fields along with the click.
            if (filled($input['fields'] ?? null)) {
                $this->slack->fill($input['fields'], $input['as'] ?? null);
            }

            $this->slack->click(...Arr::except($input, 'fields'));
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
     * @param  Closure(): void  $act
     */
    private function act(Request $request, Closure $act): Response
    {
        // Another site cannot send this header without the app's CORS rules allowing it.
        abort_unless($request->hasHeader('X-Slack-Mock'), 403);

        try {
            $act();
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (LogicException|RuntimeException $exception) {
            return response(['message' => $exception->getMessage()], 422);
        }

        return response()->noContent();
    }
}
