# Laravel Slack Mock

Sends Laravel Slack notifications to a local mock and renders the conversation, with threads, as one Slack-style HTML page. Nothing reaches Slack, and no token or webhook URL is needed.

The mock replaces only the HTTP transport under [`laravel/slack-notification-channel`](https://github.com/laravel/slack-notification-channel). The channel still builds and sends each payload, so the page shows what Slack would receive. Bot API and webhook routes both work.

## Install

Requires PHP 8.4 and Laravel 13. Add the repository to the app's `composer.json`:

```json
"repositories": [
    { "type": "vcs", "url": "https://github.com/ejonasson/html-slack-mock-driver.git" }
]
```

```bash
composer require --dev shelterluv/laravel-slack-mock:dev-main
```

Then set `SLACK_DRIVER=mock` in `.env` and restart any queue workers. The package does nothing in production, even if the variable is set there.

## Hold a conversation

```bash
php artisan slack-mock:reset
php artisan tinker --execute 'Notification::route("slack", "dev-leads")->notify(new App\Notifications\SomeNotification);'
php artisan slack-mock:post "Can you resend that?" --as="Dana Reyes" --thread=latest
```

Each message rewrites `storage/app/slack-mock/index.html`. The page has no external assets except images your messages link to.

| `slack-mock:post` option | Effect |
| --- | --- |
| `--as="Dana Reyes"` | Posts as a person. Without it, the app posts. |
| `--thread=<ts>` or `--thread=latest` | Replies in a thread. |
| `--channel=dev-leads` | Sets the channel for a new message. |
| `--blocks=file.json` | Posts Block Kit Builder JSON. |

To reply from a notification, store the `ts` Slack returns and pass it to `threadTimestamp()`:

```php
Event::listen(function (NotificationSent $event) {
    $ts = $event->response->json('ts');
});

(new SlackMessage)->text('Import finished')->threadTimestamp($ts);
```

A `ts` that does not start a thread in that channel fails with `thread_not_found`. Slack is more lenient; the mock is strict so a feature that stores the wrong `ts` fails early. Webhooks return no `ts`, as in Slack.

## Test

```php
$slack = SlackMock::enable($directory);

$user->notify(new SomeNotification);
$slack->post('Yes, go ahead', as: 'Dana Reyes', thread: $slack->latestThread());

expect($slack->messages()->last()['payload']['text'])->toBe('Yes, go ahead');
```

Give each test its own temporary directory, because parallel tests would share the default one. `Notification::fake()` stops notifications before they reach the mock, so do not combine them.

## Configure

Publish the config with `php artisan vendor:publish --tag=slack-mock-config` to change where the page is written. The mock fills in a blank `services.slack.notifications.bot_user_oauth_token`, and a blank `url` in any other `services.slack.*` entry.

## What the page shows

It draws every block and element the Slack channel package can build, legacy attachments, Slack markup, mentions, dates, and emoji. It opens on the newest message's channel and thread; add `#<ts>` or `#<channel>` to the URL to open another.

It does not draw link previews, custom workspace emoji, metadata, or `link_names`. Open a message's Payload to read those. Block types the channel package cannot build show a red "cannot draw" box. Buttons and menus open but send nothing back to the app.

## Develop

```bash
composer install
composer test
composer analyse
composer format
```

`resources/data/emoji.json` is derived from [emoji-data](https://github.com/iamcal/emoji-data) v15.1.2, under the license in `resources/data/LICENSE-emoji-data`.

The package includes a [Laravel Boost](https://github.com/laravel/boost) skill in `resources/boost/skills` that teaches coding agents to use the mock.
