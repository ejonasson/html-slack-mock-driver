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

Some apps call Slack with Laravel's `Http` client instead of sending a notification, for example to answer a Slack event with a workspace's own bot token. With the `html` driver these calls change the mock conversation:

| Call | Effect |
| --- | --- |
| `chat.postMessage` | Adds a message and returns its `ts`, as a notification does. |
| `chat.postEphemeral` | Adds a message only its `user` can see, and returns `message_ts`. It does not count as a reply, and it cannot start a thread or take a reaction. |
| `chat.update`, `chat.delete` | Changes a message the app posted. |
| `reactions.add`, `reactions.remove` | Adds or removes the app's reaction. They fail with `message_not_found`, `already_reacted` or `no_reaction`, as in Slack. |
| `views.open`, `views.push`, `views.update` | Shows or changes a [modal](#open-modals). |
| `files.info` | Describes a file someone uploaded in a modal. |
| Any other `chat.*`, `files.*`, `reactions.*` or `views.*` method | Fails with `unknown_method`, so it cannot reach a real channel. |

The mock answers before any `Http::fake()` stub, so these calls render even when a test fakes `slack.com/api/*`. Other methods, such as `oauth.v2.access`, go on to your fakes, **or to Slack when nothing fakes them**. Errors come back as HTTP 200 with `ok: false`, as in Slack.

**Requests made with a Slack SDK or with Guzzle directly are not caught and can reach Slack.**

![A thread whose reply is an ephemeral prompt, only visible to the person who asked](docs/ephemeral.png)

## Click buttons and menus

Tell the mock which route in your app receives Slack's interactions, and the secret that route checks:

```dotenv
SLACK_INTERACTIVITY_PATH=/slack/interactions
SLACK_SIGNING_SECRET=any-value-your-app-also-reads
```

If you published the config before this feature, add `interactivity_path`, `options_path`, `commands_path` and `signing_secret` to its `html` section, as in the [package's config](config/slack-notifications.php).

Then click in the browser at `/slack-mock`, or from the command line:

```bash
php artisan slack-mock:click Approve --as="Dana Reyes"
php artisan slack-mock:click assign_team --value=support
```

The first argument is a control's `action_id` or the text on it. The newest message with a match is used unless you pass `--message=<ts>`; add `--block=<block_id>` when several controls in it match.

For a menu with external options, the value is a search. Your app gets the `block_suggestion` request Slack would send, at `SLACK_OPTIONS_PATH` or at the interactivity path when that is not set. The mock picks the result whose text or value matches, or the only result. `min_query_length` applies, and is 3 by default as in Slack.

Your route receives the signed `block_actions` request Slack would send. As with real Slack, it must be exempt from CSRF protection. A response other than 2xx is reported as an error.

Your app can answer with [Web API calls](#call-the-web-api-yourself), or by posting to the click's `response_url` with the `Http` client. That replaces or deletes the message, or adds one. New messages are visible only to the person who clicked unless `response_type` is `in_channel`.

`/slack-mock` exists only when the app environment is `local` or `testing`, because anyone who opens it can click as anyone. `index.html` is a copy to share: it shows the result of clicks, but its own buttons do nothing.

The mock uses names where Slack uses IDs. A channel's ID is its name, and a person's ID is made from their name, so `<@id>` shows the name. To click as a specific Slack user, pass their ID to `--as`. The mock does not enforce Slack's 3-second limit on answering a click or its limit of 5 uses per `response_url`.

## Run slash commands

Tell the mock which route receives your commands. They are signed with the same secret:

```dotenv
SLACK_COMMANDS_PATH=/slack/commands
```

If each command has its own route, publish the config and set `commands_path` to an array, such as `['/deploy' => '/slack/deploy']`.

Then type the command in the message box at `/slack-mock`, or run:

```bash
php artisan slack-mock:command "/assign 1042" --as="Dana Reyes" --channel=orders
```

![A modal opened by a slash command, with a search in a menu the app fills](docs/command.png)

The answer does what it does in Slack: plain text or JSON is visible only to the person who typed the command, `"response_type": "in_channel"` shows it and the command to everyone, and an empty body shows nothing. The `trigger_id` opens a modal, and `replace_original` on the `response_url` replaces the last answer.

Text is sent as typed, as when "Escape channels, users, and links" is off in Slack. Commands cannot be used in threads, as in Slack.

## Open modals

When your route answers a click with `views.open`, the modal opens for the person who clicked:

![A modal for cancelling an order, with an error from the app below the refund date](docs/modal.png)

Fill it in and submit it at `/slack-mock`, or from the command line:

```bash
php artisan slack-mock:click "Cancel order" --as="Dana Reyes"
php artisan slack-mock:submit --field=reason=fraud --field=refund_on=2026-12-28
```

Name a field by its `action_id`, `block_id` or label, and repeat `--field` for a control that takes several values. `slack-mock:close` closes the top view, and `--all` closes the whole modal.

For a file field, the value is a path: `--field=receipt=/tmp/receipt.pdf`. Your app can download the file from its `url_private` with the `Http` client. The mock answers 401 when the request has no token, because Slack then sends a sign-in page that is easy to store by mistake.

Your route receives `view_submission`, and `view_closed` if the view sets `notify_on_close`. Its answer to a submission does what it does in Slack: an empty body closes the view, and a `response_action` of `errors`, `update`, `push` or `clear` does what it says. Any other body is reported as an error.

The mock is strict where Slack is:

- A `trigger_id` works once, within 3 seconds. Opening a modal from a slow queued job fails here too.
- A modal holds up to three views.
- Required fields, lengths, number ranges, email addresses and URLs are checked before your app is told.
- While a person has a modal open, they cannot use buttons in messages.

If a person already has a modal open, `views.open` replaces it. Unlike with Slack, jobs sent with `dispatch()->afterResponse()` run before the answer to a submission is applied, so they cannot update a view that answer adds; `defer()` runs after it.

The modal is part of `index.html` while it is open, so copy the page before submitting to share that step.

## Test

`SlackMock::enable()` switches to the `html` driver for the current test:

```php
use Ejonasson\SlackMock\SlackMock;

$slack = SlackMock::enable($directory);

$user->notify(new SomeNotification);
$slack->post('Yes, go ahead', as: 'Dana Reyes', thread: $slack->latestThread());

expect($slack->messages()->last()['payload']['text'])->toBe('Yes, go ahead');
```

`click()` runs your route, including work it defers until after the response, and throws if the route fails:

```php
$slack->click('approve', as: 'Dana Reyes');
$slack->click('assign_team', value: 'support');
```

```php
$slack->command('/assign 1042', as: 'Dana Reyes', channel: 'orders');
$slack->options('account', 'oak');  // What your app offers for this search
```

For a modal, `submit()` fills in and submits it, `fill()` only fills it in, and `close()` closes it. `modal()` returns the open view with its `state` and `errors`, or null:

```php
$slack->click('cancel_order', as: 'Dana Reyes');
$slack->submit(['reason' => 'fraud', 'refund_on' => '2020-01-01']);

expect($slack->modal()['errors'])->toHaveKey('refund_on');
```

`submit()` throws when Slack itself would refuse the submission, such as for an empty required field.

To answer a person's message, post it first and use its `ts` as the event your code handles:

```php
$question = $slack->post('<@U0BOT> how many dogs?', as: 'Dana Reyes', channel: 'C0HELP');

// Your handler for Slack's app_mention event, which replies with chat.postMessage in the thread.
AnswerSlackMention::dispatch(['channel' => 'C0HELP', 'ts' => $question['ts'], 'text' => $question['payload']['text']]);
```

Give each test its own temporary directory, because parallel tests would share the default one. `Notification::fake()` stops notifications before they reach the mock, so do not combine them.

## What the page shows

It draws every block and element in Slack's Block Kit reference, legacy attachments, Slack markup, mentions, dates, and emoji. The page opens on the newest message's channel and thread; add `#<ts>` or `#<channel>` to the URL to open another.

Buttons with a confirmation open their dialog:

![A dialog asking to confirm cancelling an order](docs/confirm.png)

Messages sent to a webhook, including legacy attachments, appear in their own channel:

![A webhook alert with a colored bar, fields and a footer](docs/webhook.png)

Cards, carousels, containers, layouts, tables, charts, plans and task cards are drawn too, and the controls inside them work:

![Cards, a carousel and a container with buttons](docs/components.png)

A block with a missing field, or in a place Slack does not take it, such as an `alert` in a message, fails with `invalid_blocks` or `invalid_arguments`. Slack has more rules than the mock checks.

Some blocks are simpler than in Slack:

- Charts, icons and colors are close to Slack's, not identical. A data table sorts and pages, but does not filter.
- A rich text input takes plain text.
- A video shows its thumbnail, and a remote file shows its `external_id`.
- An image with a `slack_file` shows only if the file was uploaded in the mock.
- A workflow button sends the app a click, but runs no workflow.

The mock does not draw Home tabs, link previews, custom workspace emoji, metadata, or `link_names`. Open a message's Payload to read those. A block type the mock does not know shows a red "cannot draw" box.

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
