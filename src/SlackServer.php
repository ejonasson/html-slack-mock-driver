<?php

namespace Ejonasson\SlackMock;

use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;

/**
 * Answers the requests an app makes to Slack: Web API methods, incoming webhooks, uploaded
 * files, and the response_url of a click or command.
 *
 * @internal
 *
 * @phpstan-import-type RecordedMessage from SlackMock
 */
class SlackServer
{
    public const array CONTENT = ['text', 'blocks', 'attachments'];

    /** Starts the ID that stands in for a ts in the response_url of a slash command. */
    public const string COMMAND = 'command-';

    /** Methods that change a conversation. The mock refuses the ones it cannot perform, so they never reach a real channel. */
    private const array CONVERSATION_METHODS = ['chat.', 'files.', 'reactions.', 'views.'];

    private const int RESPONSE_URL_LIFETIME = 30 * 60;

    public function __construct(private readonly SlackMock $slack)
    {
    }

    /**
     * Whether the mock answers a request. Others, such as oauth.v2.access, go on to the app's fakes or to Slack.
     */
    public static function handles(UriInterface $uri): bool
    {
        return in_array($uri->getHost(), ['hooks.slack.com', 'files.slack.com'], true)
            || ($uri->getHost() === 'slack.com' && Str::startsWith(Str::after($uri->getPath(), '/api/'), self::CONVERSATION_METHODS));
    }

    /**
     * @param  string  $kind  "actions" or "commands"
     */
    public static function responseUrl(string $kind, string $channel, string $ts, string $userId): string
    {
        return "https://hooks.slack.com/{$kind}/mock/".implode('/', [now()->getTimestamp(), rawurlencode($channel), $ts, $userId]);
    }

    public function respond(RequestInterface $request): ResponseInterface
    {
        $uri = $request->getUri();

        if ($uri->getHost() === 'files.slack.com') {
            return $this->download($request);
        }

        $body = $this->parse($request);

        if ($uri->getHost() === 'slack.com') {
            try {
                $result = ['ok' => true, ...$this->call(Str::after($uri->getPath(), '/api/'), $body)];
            } catch (InvalidContent $exception) {
                $result = ['ok' => false, 'error' => $exception->error, 'response_metadata' => ['messages' => $exception->problems]];
            } catch (InvalidArgumentException $exception) {
                $result = ['ok' => false, 'error' => $exception->getMessage()];
            }

            return new Response(200, ['Content-Type' => 'application/json'], json_encode($result, JSON_THROW_ON_ERROR));
        }

        try {
            if (preg_match('~^/(?:actions|commands)/mock/~', $uri->getPath()) === 1) {
                $this->respondTo((string) $uri, $body);
            } else {
                $body['channel'] ??= collect(Config::array('services.slack', []))->firstWhere('url', (string) $uri)['channel'] ?? 'incoming-webhook';
                $this->slack->record($body);
            }
        } catch (InvalidArgumentException $exception) {
            return new Response(400, [], $exception->getMessage());
        }

        return new Response(200, [], 'ok');
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function call(string $method, array $body): array
    {
        if (in_array($method, ['chat.update', 'chat.delete'], true)) {
            $this->ensureAppPosted($body, $method === 'chat.update' ? 'cant_update_message' : 'cant_delete_message');
        }

        switch ($method) {
            case 'chat.postMessage':
                $message = $this->slack->record($body);

                return ['channel' => $message['channel'], 'ts' => $message['ts'], 'message' => $message['payload']];

            case 'chat.postEphemeral':
                if (blank($body['user'] ?? null)) {
                    throw new InvalidArgumentException('user_not_found');
                }

                $message = $this->slack->record($body, visibleTo: SlackUser::name((string) $body['user']));

                return ['message_ts' => $message['ts']];

            case 'chat.update':
                // Slack keeps the old blocks only when the update has no text.
                $message = $this->replaceContent($body['ts'], $body, array_key_exists('text', $body) ? ['text', 'blocks'] : []);

                return [
                    'channel' => $message['channel'],
                    'ts' => $message['ts'],
                    'text' => $message['payload']['text'] ?? '',
                    'message' => $message['payload'],
                ];

            case 'chat.delete':
                $message = $this->delete($body['ts']);

                return ['channel' => $message['channel'], 'ts' => $message['ts']];

            case 'reactions.add':
            case 'reactions.remove':
                $this->react($body, add: $method === 'reactions.add');

                return [];

            case 'files.info':
                return ['file' => $this->slack->files()->find((string) ($body['file'] ?? '')) ?? throw new InvalidArgumentException('file_not_found')];

            case 'views.open':
            case 'views.push':
            case 'views.update':
                $modals = new Modals($this->slack);

                return ['view' => $modals->describe(match ($method) {
                    'views.open' => $modals->open((string) ($body['trigger_id'] ?? ''), $body['view'] ?? null),
                    'views.push' => $modals->push((string) ($body['trigger_id'] ?? ''), $body['view'] ?? null),
                    'views.update' => $modals->update($body['view_id'] ?? null, $body['external_id'] ?? null, $body['view'] ?? null, $body['hash'] ?? null),
                })];

            default:
                throw new InvalidArgumentException('unknown_method');
        }
    }

    /**
     * Applies what an app sends to the response_url of a click or command.
     *
     * @param  array<string, mixed>  $body
     */
    public function respondTo(string $responseUrl, array $body): void
    {
        [$issuedAt, $channel, $ts, $userId] = [...explode('/', Str::after($responseUrl, '/mock/')), '', '', '', ''];
        $command = str_starts_with($ts, self::COMMAND) ? $ts : null;

        // What a command can replace is the last answer to it, if there is one yet.
        if ($command !== null) {
            $ts = $this->slack->messages()->last(fn (array $message): bool => ($message['command'] ?? null) === $command)['ts'] ?? null;
        }

        if (now()->getTimestamp() - (int) $issuedAt > self::RESPONSE_URL_LIFETIME) {
            throw new InvalidArgumentException('expired_url');
        }

        if ($ts !== null && $this->isTrue($body['replace_original'] ?? false)) {
            $this->replaceContent($ts, $body, self::CONTENT);

            return;
        }

        if ($this->isTrue($body['delete_original'] ?? false)) {
            $this->delete((string) $ts);

            if (Arr::only($body, self::CONTENT) === []) {
                return;
            }
        }

        $this->slack->record(
            ['channel' => rawurldecode($channel), ...Arr::only($body, [...self::CONTENT, 'thread_ts'])],
            visibleTo: ($body['response_type'] ?? null) === 'in_channel' ? null : SlackUser::name($userId),
            command: $command,
        );
    }

    /**
     * A file a person uploaded. Slack sends a sign-in page instead when the token is missing, which is easy to store by mistake.
     */
    private function download(RequestInterface $request): ResponseInterface
    {
        $file = $this->slack->files()->find($request->getUri()->getPath());

        return match (true) {
            $file === null => new Response(404, [], 'file_not_found'),
            ! $request->hasHeader('Authorization') => new Response(401, [], 'Send the bot token to download a file from Slack.'),
            default => new Response(200, ['Content-Type' => $file['mimetype']], $this->slack->files()->contents($file['id'])),
        };
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<int, string>  $dropped  Content the message loses unless the body sets it again
     * @return RecordedMessage
     */
    private function replaceContent(string $ts, array $body, array $dropped): array
    {
        return $this->slack->change($ts, fn (array $message): array => [
            ...$message,
            'payload' => [...Arr::except($message['payload'], $dropped), ...Arr::only($body, self::CONTENT)],
        ]);
    }

    /**
     * Adds or removes the app's reaction. Like Slack, a message takes one of each emoji from the app.
     *
     * @param  array<string, mixed>  $body
     */
    private function react(array $body, bool $add): void
    {
        $name = trim((string) ($body['name'] ?? ''), ':');

        if ($name === '') {
            throw new InvalidArgumentException('no_reaction');
        }

        $this->slack->change((string) ($body['timestamp'] ?? ''), function (array $message) use ($body, $name, $add): array {
            if (isset($message['visible_to']) || $message['channel'] !== Str::ltrim((string) ($body['channel'] ?? ''), '#')) {
                throw new InvalidArgumentException('message_not_found');
            }

            $reactions = $message['reactions'] ?? [];

            if ($add === in_array($name, $reactions, true)) {
                throw new InvalidArgumentException($add ? 'already_reacted' : 'no_reaction');
            }

            return [...$message, 'reactions' => $add ? [...$reactions, $name] : array_values(array_diff($reactions, [$name]))];
        });
    }

    /** @return RecordedMessage */
    private function delete(string $ts): array
    {
        return $this->slack->change($ts, fn (array $message): array => [...$message, 'deleted' => true]);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function ensureAppPosted(array $body, string $error): void
    {
        $message = $this->slack->messages()->firstWhere('ts', $body['ts'] ?? null);

        if ($message === null || isset($message['visible_to']) || $message['channel'] !== Str::ltrim((string) ($body['channel'] ?? ''), '#')) {
            throw new InvalidArgumentException('message_not_found');
        }

        if ($message['user'] !== null) {
            throw new InvalidArgumentException($error);
        }
    }

    /** @return array<string, mixed> */
    private function parse(RequestInterface $request): array
    {
        $content = (string) $request->getBody();

        if ($request->getMethod() === 'GET') {
            $content = $request->getUri()->getQuery();
        } elseif (! str_contains($request->getHeaderLine('Content-Type'), 'form-urlencoded')) {
            return $content === '' ? [] : json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        }

        parse_str($content, $body);

        foreach (['blocks', 'attachments'] as $field) {
            if (is_string($body[$field] ?? null)) {
                $body[$field] = json_decode($body[$field], true, flags: JSON_THROW_ON_ERROR);
            }
        }

        return $body;
    }

    private function isTrue(mixed $value): bool
    {
        // Slack's own examples send these flags as strings.
        return filter_var($value, FILTER_VALIDATE_BOOL);
    }
}
