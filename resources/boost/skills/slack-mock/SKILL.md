---
name: slack-mock
description: "Send Slack notifications to a local mock and render the conversation, including threads, as a Slack-style HTML page. Use when building, testing, or showing a Slack notification or a back-and-forth Slack conversation without a Slack connection, or when a verification document needs to show Slack messages."
---

# Slack mock

`SLACK_DRIVER=html` replaces the HTTP transport under Laravel's Slack channels, for both the bot API and webhooks. Missing tokens and webhook URLs are filled in, nothing reaches Slack, and production ignores it. The setting is `driver` in `config/slack-notifications.php`. Every send rewrites `storage/app/slack-mock/index.html`, one self-contained page.

## Hold a conversation

```bash
php artisan slack-mock:reset
SLACK_DRIVER=html php artisan tinker --execute 'Notification::route("slack", "dev-hotleads")->notify(new App\Notifications\SomeNotification(...));'
php artisan slack-mock:post "Can you resend that?" --as="Dana Reyes" --thread=latest
```

- To send from the running app, set `SLACK_DRIVER=html` in `.env` and use the feature. Restart queue workers.
- `slack-mock:post` prints the `ts`. Without `--as` it posts as the app. `--blocks=file.json` takes Block Kit Builder JSON, for a message no notification sends yet.
- A notification replies in a thread with `->threadTimestamp($ts)`. Feature code reads the `ts` of a sent message from `NotificationSent::$response->json('ts')`. Webhooks return no `ts`, as in Slack.
- An unknown `thread_ts`, or a reply's own `ts`, fails with `thread_not_found`.
- Code that calls the Web API itself with the `Http` client renders too: `chat.postMessage`, `chat.postEphemeral`, `chat.update`, `chat.delete`, `reactions.add`, `reactions.remove`, `views.open`, `views.push` and `views.update`. The mock answers before any `Http::fake()` stub. Other `chat.*`, `files.*`, `reactions.*` and `views.*` methods return `unknown_method`; the rest, such as `oauth.v2.access`, go on to the fakes or to Slack.

## Click buttons and menus

Set `SLACK_INTERACTIVITY_PATH` to the app's Slack interactions route and `SLACK_SIGNING_SECRET` to the secret that route checks. The route must be exempt from CSRF.

```bash
php artisan slack-mock:click Approve --as="Dana Reyes"
php artisan slack-mock:click assign_team --value=support
```

- The argument is an `action_id` or the visible text. `--message=<ts>` and `--block=<block_id>` narrow it. A response other than 2xx fails the command.
- The app's posts through `Http` to the `response_url` change the conversation, as its Web API calls do.
- Requests from a Slack SDK or raw Guzzle are not caught and can reach Slack. Check how the app calls Slack before clicking.
- A person can click at `/slack-mock` in the running app, in the `local` and `testing` environments only.

- For a menu with external options, `--value` is a search. The app gets `block_suggestion` at `SLACK_OPTIONS_PATH`, or at the interactivity path. In a test, `$slack->options('account', 'oak')` returns what the app offers.

## Run a slash command

Set `SLACK_COMMANDS_PATH` to the route that receives commands, or `commands_path` in the config to an array of command => route.

```bash
php artisan slack-mock:command "/assign 1042" --as="Dana Reyes" --channel=orders
```

- In a test: `$slack->command('/assign 1042', as: 'Dana Reyes')`. On the page, type it in the message box.
- The answer is visible only to that person unless its JSON has `response_type: in_channel`. A `trigger_id` opens a modal.

## Use a modal

A click whose handler calls `views.open` opens a modal for that person. `slack-mock:click` then prints the modal's title and fields.

```bash
php artisan slack-mock:submit --field=reason=fraud --field="message=On its way"
php artisan slack-mock:close
```

- `--field` takes an `action_id`, `block_id` or label. Repeat it for several fields, or for several values of one field. A file field takes a path.
- The command fails, and prints why, when a required field is empty or the app returns `response_action: errors`. The modal stays open.
- A `trigger_id` works once, within 3 seconds.
- `index.html` shows the modal only while it is open. Copy or capture it before submitting.
- In a test: `$slack->submit(['reason' => 'fraud'])`, `$slack->close()`, and `$slack->modal()`, which returns the open view with `state` and `errors`, or null.

## In a Pest test

```php
$slack = SlackMock::enable($directory);

$user->notify(new SomeNotification);
$slack->post('Yes, go ahead', as: 'Dana Reyes', thread: $slack->latestThread());
$slack->click('approve', as: 'Dana Reyes');

expect($slack->messages()->last()['payload'])->...
```

To answer a person's message, post it first with `$slack->post($text, as: 'Dana Reyes', channel: 'C0HELP')` and hand its `ts` to the code that handles the Slack event. Pass a temporary directory, because parallel tests share the default one. `Notification::fake()` stops notifications before they reach the mock; undo it first if the suite fakes notifications globally.

## Share it

The page opens on the newest message's channel and thread. Add `#<ts>` or `#<channel>` to the URL to open another. Capture it with `agent-browser open file://…/index.html` and `screenshot --full`, or publish the file as a page.

The page does not draw link previews (`unfurl_*`), custom workspace emoji, metadata, or `link_names`; read those under Payload. It draws every Block Kit block. A block with a missing field, or in a place Slack does not take it, fails with `invalid_blocks`. Buttons in the saved file do nothing; click first, then share it.
