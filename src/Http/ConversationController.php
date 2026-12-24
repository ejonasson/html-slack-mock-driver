<?php

namespace Ejonasson\SlackMock\Http;

use Ejonasson\SlackMock\SlackMock;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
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
        // Another site cannot send this header without the app's CORS rules allowing it.
        abort_unless($request->hasHeader('X-Slack-Mock'), 403);

        $input = $request->validate([
            'action' => ['required', 'string'],
            'as' => ['nullable', 'string'],
            'message' => ['nullable', 'string'],
            'value' => ['nullable', 'string'],
            'block' => ['nullable', 'string'],
        ]);

        try {
            $this->slack->click(...$input);
        } catch (LogicException|RuntimeException $exception) {
            return response(['message' => $exception->getMessage()], 422);
        }

        return response()->noContent();
    }
}
