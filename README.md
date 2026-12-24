> This is a work in progress and not yet fully tested. I don't recommend you use this if you are not me.


# HTML Slack Mock Driver for Laravel

An `html` driver for Laravel's Slack notifications. Like the `log` mail driver, it sends nothing: it renders the conversation, with threads, as one Slack-style HTML page. Your notifications need no changes, and neither a token nor a webhook URL is needed.

The driver replaces only the HTTP transport under [`laravel/slack-notification-channel`](https://github.com/laravel/slack-notification-channel). The channel still builds and sends each payload, so the page shows what Slack would receive. Bot API and webhook routes both work.

![A bot's order notification in a channel, with the thread of replies open beside it](docs/thread.png)

## Install

Requires PHP 8.4+ and Laravel 13. The package is not on Packagist, so add its repository first:

```bash
composer config repositories.slack-mock vcs https://github.com/ejonasson/html-slack-mock-driver.git
composer require --dev ejonasson/html-slack-mock-driver:dev-main
```

Laravel discovers the package, so there is nothing to register. Choose the driver in `.env`:

```dotenv
SLACK_DRIVER=html
```

| Driver | Effect |
| --- | --- |
| `slack` (default) | Sends to Slack, as without the package. |
| `html` | Sends nothing and renders the page. |

Any other name throws an exception when a notification is sent. Production always uses `slack`, so a stray setting cannot swallow real alerts. Restart queue workers after changing the driver.

## Configure

```bash
php artisan vendor:publish --tag=slack-notifications-config
```

This creates `config/slack-notifications.php`, which sets the driver and the directory the page is written to (`SLACK_HTML_PATH`, by default `storage/app/slack-mock`).

With the `html` driver, a blank `services.slack.notifications.bot_user_oauth_token`, and a blank `url` in any other `services.slack.*` entry, get placeholder values so notifications that check for them still send.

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

## Call the Web API yourself

Some apps call Slack's Web API with Laravel's Http client instead of sending a notification, for example to answer a Slack event with a workspace's own bot token. With the `html` driver these calls render too:

| Method | Mock |
| --- | --- |
| `chat.postMessage` | Posts the message and returns its `ts`, as a notification does. |
| `chat.postEphemeral` | Posts the message marked "Only visible to" its `user`, and returns `message_ts`. It does not count as a thread reply, and it cannot start a thread or take a reaction. |
| `reactions.add`, `reactions.remove` | Adds or removes the app's reaction under the message. They fail with `message_not_found`, `already_reacted` or `no_reaction`, as in Slack. |

The mock answers before any `Http::fake()` stub, so these calls render even when a test fakes `slack.com/api/*`. Every other method, such as `oauth.v2.access`, goes on to your fakes, or to Slack when nothing fakes it. Errors come back as HTTP 200 with `ok: false`, as in Slack.

![A thread whose reply is an ephemeral prompt, only visible to the person who asked](docs/ephemeral.png)

## Test

`SlackMock::enable()` switches to the `html` driver for the current test:

```php
use Ejonasson\SlackMock\SlackMock;

$slack = SlackMock::enable($directory);

$user->notify(new SomeNotification);
$slack->post('Yes, go ahead', as: 'Dana Reyes', thread: $slack->latestThread());

expect($slack->messages()->last()['payload']['text'])->toBe('Yes, go ahead');
```

To answer a person's message, post it first and use its `ts` as the event your code handles:

```php
$question = $slack->post('<@U0BOT> how many dogs?', as: 'Dana Reyes', channel: 'C0HELP');

// Your handler for Slack's app_mention event, which replies with chat.postMessage in the thread.
AnswerSlackMention::dispatch(['channel' => 'C0HELP', 'ts' => $question['ts'], 'text' => $question['payload']['text']]);
```

Give each test its own temporary directory, because parallel tests would share the default one. `Notification::fake()` stops notifications before they reach the mock, so do not combine them.

## What the page shows

It draws every block and element the Slack channel package can build, legacy attachments, Slack markup, mentions, dates, and emoji. It opens on the newest message's channel and thread; add `#<ts>` or `#<channel>` to the URL to open another.

Buttons with a confirmation open their dialog:

![A dialog asking to confirm cancelling an order](docs/confirm.png)

Messages sent to a webhook, including legacy attachments, appear in their own channel:

![A webhook alert with a colored bar, fields and a footer](docs/webhook.png)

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

## License

Released under the [MIT license](LICENSE).
