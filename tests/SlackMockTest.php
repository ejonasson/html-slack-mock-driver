<?php

use Dom\Element;
use Ejonasson\SlackMock\SlackMarkup;
use Ejonasson\SlackMock\SlackMock;
use Illuminate\Http\Request;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\Messages\SlackAttachment;
use Illuminate\Notifications\Messages\SlackMessage as LegacySlackMessage;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Notifications\Slack\BlockKit\Blocks\ActionsBlock;
use Illuminate\Notifications\Slack\BlockKit\Blocks\ContextBlock;
use Illuminate\Notifications\Slack\BlockKit\Blocks\SectionBlock;
use Illuminate\Notifications\Slack\BlockKit\Elements\ImageElement;
use Illuminate\Notifications\Slack\SlackMessage;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

use function Pest\Laravel\artisan;
use function Pest\Laravel\get;
use function Pest\Laravel\postJson;

beforeEach(function () {
    config([
        'services.slack.notifications' => ['bot_user_oauth_token' => null, 'channel' => null],
        'services.slack.referrals' => ['url' => null, 'channel' => 'dev-referrals'],
    ]);

    $this->directory = sys_get_temp_dir().'/slack-mock-'.Str::random(12);
    $this->slack = SlackMock::enable($this->directory);
});

afterEach(fn () => File::deleteDirectory($this->directory));

function sendToSlack(SlackMessage|LegacySlackMessage $message, string $channel = '#dev-leads'): void
{
    Notification::route('slack', $channel)->notify(new class($message) extends BaseNotification
    {
        public function __construct(private readonly SlackMessage|LegacySlackMessage $message)
        {
        }

        /** @return array<int, string> */
        public function via(): array
        {
            return ['slack'];
        }

        public function toSlack(): SlackMessage|LegacySlackMessage
        {
            return $this->message;
        }
    });
}

it('threads a notification and a person\'s reply under the message Slack returned a ts for', function () {
    $timestamps = [];
    Event::listen(function (NotificationSent $event) use (&$timestamps) {
        $timestamps[] = $event->response->json('ts');
    });

    sendToSlack((new SlackMessage)->text('Import started'));
    sendToSlack((new SlackMessage)->text('Unrelated message'));
    $this->slack->post('Is it done?', as: 'Dana Reyes', thread: $timestamps[0]);
    sendToSlack((new SlackMessage)->text('Import finished')->threadTimestamp($timestamps[0]));

    expect($timestamps)->toHaveCount(3)->and(array_unique($timestamps))->toHaveCount(3)
        ->and(slackTexts($this->slack, "[data-thread-pane='{$timestamps[0]}'] .message-main > .text"))->toBe(['Import started', 'Is it done?', 'Import finished'])
        ->and(slackTexts($this->slack, '[data-channel-pane="dev-leads"] .message-main > .text'))->toBe(['Import started', 'Unrelated message'])
        ->and(slackTexts($this->slack, '[data-channel-pane="dev-leads"] .open-thread'))->toBe(['2 replies']);
});

it('shows a broadcast reply in the channel as well as in the thread', function () {
    $parent = $this->slack->post('Import started', channel: 'dev-leads');
    sendToSlack((new SlackMessage)->text('Import finished')->threadTimestamp($parent['ts'])->broadcastReply());

    expect(slackTexts($this->slack, '[data-channel-pane="dev-leads"] .message-main > .text'))->toBe(['Import started', 'Import finished'])
        ->and(slackTexts($this->slack, '[data-thread-pane] .message-main > .text'))->toBe(['Import started', 'Import finished'])
        ->and(slackTexts($this->slack, '[data-thread-pane] .muted'))->toBe(['Also sent to # dev-leads']);
});

it('rejects a reply to a ts that does not start a thread in that channel', function (Closure $thread, string $channel) {
    $parent = $this->slack->post('Import started', channel: 'dev-leads');
    $reply = $this->slack->post('On it', as: 'Dana Reyes', thread: $parent['ts']);

    expect(fn () => sendToSlack((new SlackMessage)->text('Lost')->threadTimestamp($thread($parent, $reply)), $channel))
        ->toThrow(RuntimeException::class, 'thread_not_found')
        ->and($this->slack->messages())->toHaveCount(2);
})->with([
    'unknown ts' => [fn () => '1.000001', 'dev-leads'],
    'ts of a reply' => [fn (array $parent, array $reply) => $reply['ts'], 'dev-leads'],
    'another channel' => [fn (array $parent) => $parent['ts'], 'dev-other'],
]);

it('renders every block and element the package can build', function () {
    sendToSlack((new SlackMessage)
        ->username('Lead Bot')
        ->emoji(':bee:')
        ->text('Preview only')
        ->headerBlock('New lead :tada:')
        ->sectionBlock(function (SectionBlock $block) {
            $block->text('*Bold* and _italic_')->markdown();
            $block->field("*Plan*\nPro")->markdown();
            $block->field('*Literal*');
            $block->accessory(new ImageElement('https://example.com/dog.png', 'A dog'));
        })
        ->dividerBlock()
        ->contextBlock(function (ContextBlock $block) {
            $block->image('https://example.com/icon.png', 'Icon');
            $block->text('Sent by the importer');
        })
        ->imageBlock('https://example.com/chart.png', 'A chart', fn ($image) => $image->title('Adoptions'))
        ->actionsBlock(function (ActionsBlock $block) {
            $block->button('Open')->url('https://example.com/lead')->primary()->accessibilityLabel('Open the lead');
            $block->button('Delete')->danger()->confirm('This cannot be undone.', fn ($dialog) => $dialog->confirm('Delete it'));
            $block->staticSelect('')->placeholder('Assign')->addOption('Low', 'low')->addOption('High', 'high')->initialOption('high');
            $block->usersSelect('')->placeholder('Pick someone')->initialUser('U123');
        })
        ->usingBlockKitTemplate('{"blocks":[{"type":"section","text":{"type":"plain_text","text":"From a template"}},{"type":"hologram"}]}'));

    $texts = fn (string $selector): array => slackTexts($this->slack, ".channel .message {$selector}");
    $attributes = fn (string $selector, string $attribute): array => array_map(
        fn (Element $element): ?string => $element->getAttribute($attribute),
        slackElements($this->slack, ".channel .message {$selector}"),
    );

    expect($texts('.message-header strong'))->toBe(['Lead Bot'])
        ->and($texts('.avatar'))->toBe(['🐝'])
        ->and($texts('.message-main > div.text'))->toBe([])
        ->and($texts('.block-header'))->toBe(['New lead 🎉'])
        ->and($texts('.block-section > div > .text'))->toBe(['Bold and italic', 'From a template'])
        ->and($texts('.block-section > div > .text > strong'))->toBe(['Bold'])
        ->and($texts('.fields > .text'))->toBe(['Plan Pro', '*Literal*'])
        ->and($attributes('.block-section > img', 'alt'))->toBe(['A dog'])
        ->and($texts('.block-divider'))->toHaveCount(1)
        ->and($texts('.block-context'))->toBe(['Sent by the importer'])
        ->and($attributes('.block-context img', 'src'))->toBe(['https://example.com/icon.png'])
        ->and($texts('.block-image'))->toBe(['Adoptions'])
        ->and($attributes('.block-image img', 'src'))->toBe(['https://example.com/chart.png'])
        ->and($attributes('a.button.primary', 'href'))->toBe(['https://example.com/lead'])
        ->and($attributes('a.button.primary', 'aria-label'))->toBe(['Open the lead'])
        ->and($texts('.block-actions > .button.danger'))->toBe(['Delete'])
        ->and($texts('dialog h3'))->toBe(['Are you sure?'])
        ->and($texts('dialog .text'))->toBe(['This cannot be undone.'])
        ->and($texts('dialog .button'))->toBe(['No', 'Delete it'])
        ->and($texts('select option'))->toBe(['Assign', 'Low', 'High', 'Pick someone', '@U123'])
        ->and($texts('select option[selected]'))->toBe(['High', '@U123'])
        ->and($texts('.unsupported')[0])->toContain('hologram');
});

it('renders a webhook notification with a legacy attachment', function () {
    sendToSlack((new LegacySlackMessage)
        ->from('Referrals', ':fire:')
        ->attachment(fn (SlackAttachment $attachment) => $attachment
            ->title('New Referral!')
            ->fields(['Referral Name' => 'Sam Ortiz', 'Referral Org' => 'Oak & Pine Rescue'])), config('services.slack.referrals.url'));

    $texts = fn (string $selector): array => slackTexts($this->slack, "[data-channel-pane='dev-referrals'] .message {$selector}");

    expect($texts('.avatar'))->toBe(['🔥'])
        ->and($texts('.attachment > div > .title'))->toBe(['New Referral!'])
        ->and($texts('.attachment .fields .title'))->toBe(['Referral Name', 'Referral Org'])
        ->and($texts('.attachment .fields .text'))->toBe(['Sam Ortiz', 'Oak & Pine Rescue']);
});

it('converts Slack markup without letting message text become HTML', function (string $text, string $html) {
    expect((string) SlackMarkup::render($text))->toBe($html);
})->with([
    'markup in text' => ['<img src=x onerror=alert(1)> & "q"', '&lt;img src=x onerror=alert(1)&gt; &amp; &quot;q&quot;'],
    'script link' => ['<javascript:alert(1)|click>', '&lt;javascript:alert(1)|click&gt;'],
    'quote in a link' => ['<https://a.com/"onclick="x|a>', '<a href="https://a.com/&quot;onclick=&quot;x" target="_blank" rel="noopener noreferrer">a</a>'],
    'text escaped for Slack' => ['Oak &amp; Pine &lt;b&gt;', 'Oak &amp; Pine &lt;b&gt;'],
    'labelled link' => ['<mailto:a@b.com|Email>', '<a href="mailto:a@b.com" target="_blank" rel="noopener noreferrer">Email</a>'],
    'bare domain' => ['See example.com.', 'See <a href="http://example.com" target="_blank" rel="noopener noreferrer">example.com</a>.'],
    'markers inside words' => ['snake_case_name 2*3*4', 'snake_case_name 2*3*4'],
    'nested styles' => ['*a _b_* ~c~', '<strong>a <em>b</em></strong> <s>c</s>'],
    'code is literal' => ['`*x* :bee: a.com`', '<code>*x* :bee: a.com</code>'],
    'code block' => ["```\na\n  b\n```", "<pre>a\n  b</pre>"],
    'quote' => ["a\n> b\n&gt; c\nd", "a\n<blockquote>b\nc</blockquote>d"],
    'mentions' => ['<!here> <@U123|dana> <#C1|general>', '<span class="mention">@here</span> <span class="mention">@dana</span> <span class="mention">#general</span>'],
    'date' => ['<!date^1392734382^{date_short} {time}|soon>', 'Feb 18, 2014 2:39 PM'],
    'unknown emoji' => [':not_an_emoji: :+1::skin-tone-3:', ':not_an_emoji: 👍'],
]);

it('leaves bare addresses unlinked when the text is verbatim', function () {
    expect((string) SlackMarkup::object(['type' => 'mrkdwn', 'text' => 'example.com <https://a.com|a>', 'verbatim' => true]))
        ->toBe('example.com <a href="https://a.com" target="_blank" rel="noopener noreferrer">a</a>');
});

it('replies to the latest thread and resets from the command line', function () {
    $this->slack->post('Import started', channel: 'dev-leads');

    artisan('slack-mock:post', ['text' => 'First', '--as' => 'Dana Reyes', '--thread' => 'latest'])->assertSuccessful();
    artisan('slack-mock:post', ['text' => 'Second', '--thread' => 'latest'])->assertSuccessful();

    expect(slackTexts($this->slack, '[data-thread-pane] .message-main > .text'))->toBe(['Import started', 'First', 'Second']);

    artisan('slack-mock:reset')->assertSuccessful();
    artisan('slack-mock:post', ['text' => 'Third', '--thread' => 'latest'])->assertFailed();

    expect($this->slack->messages())->toBeEmpty();
});

it('delivers through the driver the config names when each message is sent', function (string $environment, string $driver, bool $reachesSlack) {
    Http::fake(['slack.com/*' => Http::response(['ok' => true])]);
    app()->detectEnvironment(fn (): string => $environment);
    config(['slack-notifications.driver' => $driver]);

    sendToSlack((new SlackMessage)->text('Import started'));

    Http::assertSentCount($reachesSlack ? 1 : 0);
    expect($this->slack->messages())->toHaveCount($reachesSlack ? 0 : 1);
})->with([
    'html' => ['local', 'html', false],
    'slack' => ['local', 'slack', true],
    'html in production' => ['production', 'html', true],
]);

it('refuses to send when the driver name is unknown', function () {
    Http::fake();
    config(['slack-notifications.driver' => 'htlm']);

    expect(fn () => sendToSlack((new SlackMessage)->text('Import started')))
        ->toThrow(InvalidArgumentException::class, 'Slack driver [htlm] is not supported');
    Http::assertNothingSent();
});

/**
 * An app's Slack route: it checks the signature as Slack documents, then runs $handle with the payload.
 */
function receiveClicks(Closure $handle): void
{
    config(['slack-notifications.html.interactivity_path' => '/slack/interactions', 'slack-notifications.html.signing_secret' => 'shared-secret']);

    Route::post('/slack/interactions', function (Request $request) use ($handle) {
        $signature = 'v0='.hash_hmac('sha256', "v0:{$request->header('X-Slack-Request-Timestamp')}:{$request->getContent()}", 'shared-secret');
        abort_unless(hash_equals($signature, (string) $request->header('X-Slack-Signature')), 401);

        $handle(json_decode($request->input('payload'), true, flags: JSON_THROW_ON_ERROR));

        return response()->noContent(200);
    });
}

function sendOrder(): string
{
    sendToSlack((new SlackMessage)->text('Order 1042')->headerBlock('Order 1042')->actionsBlock(function (ActionsBlock $block) {
        $block->id('order');
        $block->button('Approve')->id('approve')->value('1042');
        $block->staticSelect('')->id('team')->placeholder('Assign')->addOption('Fraud team', 'fraud')->addOption('Support', 'support');
        $block->usersSelect('')->id('owner')->placeholder('Owner');
    }));

    return app(SlackMock::class)->messages()->last()['ts'];
}

it('sends a signed click and applies the reply the app posts to the response_url', function () {
    receiveClicks(function (array $payload) use (&$received) {
        $received = $payload;
        Http::post($payload['response_url'], ['replace_original' => 'true', 'text' => "Approved by <@{$payload['user']['id']}>"])->throw();
    });
    $ts = sendOrder();

    $this->slack->click('Approve', as: 'Dana Reyes');

    expect($received)->toMatchArray(['type' => 'block_actions', 'channel' => ['id' => 'dev-leads', 'name' => 'dev-leads']])
        ->and($received['container'])->toMatchArray(['message_ts' => $ts, 'channel_id' => 'dev-leads', 'is_ephemeral' => false])
        ->and($received['message'])->toMatchArray(['ts' => $ts, 'text' => 'Order 1042'])
        ->and($received['actions'][0])->toMatchArray(['type' => 'button', 'action_id' => 'approve', 'block_id' => 'order', 'value' => '1042'])
        ->and(slackTexts($this->slack, '.message-main > .text'))->toBe(['Approved by @Dana Reyes'])
        ->and(slackTexts($this->slack, '.block'))->toBe([]);
});

it('fails when the app rejects the click', function () {
    receiveClicks(fn () => null);
    sendOrder();
    config(['slack-notifications.html.signing_secret' => 'another-secret']);

    expect(fn () => $this->slack->click('approve'))->toThrow(RuntimeException::class, 'The app answered 401');
});

it('applies each way an app can answer a click', function (Closure $answer, array $channel, array $thread) {
    receiveClicks($answer);
    $ts = sendOrder();
    $this->slack->post('Looking', as: 'Sam Ortiz', thread: $ts);

    $this->slack->click('approve', as: 'Dana Reyes');
    // The surrounding command or request ends.
    app()->terminate();

    $contents = '.message-main > .text, .block-header, .message-main > .muted';
    expect(slackTexts($this->slack, "[data-channel-pane] :is({$contents})"))->toBe($channel)
        ->and(slackTexts($this->slack, "[data-thread-pane] :is({$contents})"))->toBe($thread);
})->with([
    'update with text drops the blocks' => [
        fn (array $payload) => Http::asForm()->post('https://slack.com/api/chat.update', ['channel' => 'dev-leads', 'ts' => $payload['message']['ts'], 'text' => 'Done']),
        ['Done'], ['Done', 'Looking'],
    ],
    'update without text keeps the text' => [
        fn (array $payload) => Http::asForm()->post('https://slack.com/api/chat.update', ['channel' => 'dev-leads', 'ts' => $payload['message']['ts'], 'blocks' => '[]']),
        ['Order 1042'], ['Order 1042', 'Looking'],
    ],
    'delete leaves a placeholder above replies' => [
        fn (array $payload) => Http::post($payload['response_url'], ['delete_original' => true]),
        ['This message was deleted.'], ['This message was deleted.', 'Looking'],
    ],
    'a new message is ephemeral by default' => [
        fn (array $payload) => Http::post($payload['response_url'], ['text' => 'Saved']),
        ['Order 1042', '👁 Only visible to @Dana Reyes', 'Saved'], ['Order 1042', 'Looking'],
    ],
    'a new message in the thread' => [
        fn (array $payload) => Http::post($payload['response_url'], ['text' => 'Saved', 'response_type' => 'in_channel', 'replace_original' => 'false', 'thread_ts' => $payload['message']['ts']]),
        ['Order 1042'], ['Order 1042', 'Looking', 'Saved'],
    ],
    'work after the response runs once' => [
        function () {
            dispatch(fn () => Http::post('https://slack.com/api/chat.postMessage', ['channel' => 'dev-leads', 'text' => 'Queued']))->afterResponse();
            defer(fn () => Http::post('https://slack.com/api/chat.postMessage', ['channel' => 'dev-leads', 'text' => 'Deferred']));
        },
        ['Order 1042', 'Queued', 'Deferred'], ['Order 1042', 'Looking'],
    ],
]);

it('answers Slack API calls it cannot perform with Slack\'s error', function (string $method, Closure $body, string $error) {
    $ts = $this->slack->post('Mine', as: 'Dana Reyes', channel: 'dev-leads')['ts'];

    expect(Http::post("https://slack.com/api/{$method}", $body($ts))->json())->toBe(['ok' => false, 'error' => $error])
        ->and($this->slack->messages())->toHaveCount(1);
})->with([
    'a person\'s message' => ['chat.update', fn (string $ts) => ['channel' => 'dev-leads', 'ts' => $ts, 'text' => 'Changed'], 'cant_update_message'],
    'another channel' => ['chat.delete', fn (string $ts) => ['channel' => 'general', 'ts' => $ts], 'message_not_found'],
    'unsupported method' => ['views.publish', fn () => [], 'unknown_method'],
]);

it('rejects a response_url after 30 minutes', function () {
    receiveClicks(function (array $payload) use (&$url) {
        $url = $payload['response_url'];
    });
    sendOrder();
    $this->slack->click('approve');

    $this->travel(31)->minutes();

    expect(Http::post($url, ['text' => 'Late'])->body())->toBe('expired_url');
});

it('remembers menu choices and reports them with the next click', function () {
    receiveClicks(function (array $payload) use (&$received) {
        $received[] = $payload;
    });
    sendOrder();

    $this->slack->click('team', value: 'Support');
    $this->slack->click('owner', value: 'Dana Reyes');
    $this->slack->click('approve');

    $owner = $received[1]['actions'][0]['selected_user'];
    expect($received[0]['actions'][0]['selected_option']['value'])->toBe('support')
        ->and($received[2]['state']['values']['order']['team']['selected_option']['value'])->toBe('support')
        ->and($received[2]['state']['values']['order']['owner']['selected_user'])->toBe($owner)
        ->and(slackTexts($this->slack, 'select option[selected]'))->toBe(['Support', '@Dana Reyes']);
});

it('refuses a click that nobody could make', function (Closure $click, string $message) {
    receiveClicks(fn (array $payload) => null);
    sendOrder();
    Http::post('https://slack.com/api/chat.postEphemeral', ['channel' => 'dev-leads', 'user' => 'U1', 'blocks' => [['type' => 'actions', 'elements' => [
        ['type' => 'button', 'action_id' => 'private', 'text' => ['type' => 'plain_text', 'text' => 'Private']],
    ]]]]);

    expect(fn () => $click($this->slack))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'unknown button' => [fn (SlackMock $slack) => $slack->click('reject'), 'Available: private, approve, team, owner.'],
    'unknown option' => [fn (SlackMock $slack) => $slack->click('team', value: 'sales'), 'Available: fraud, support.'],
    'someone else\'s message' => [fn (SlackMock $slack) => $slack->click('private', as: 'Dana Reyes'), 'Only U1 can see that message'],
]);

it('takes clicks from the page it serves', function () {
    receiveClicks(fn (array $payload) => Http::post($payload['response_url'], ['replace_original' => true, 'text' => "Approved by {$payload['user']['name']}"]));
    $click = ['action' => 'approve', 'block' => 'order', 'message' => sendOrder(), 'as' => 'Dana Reyes', 'value' => null];

    get('/slack-mock')->assertOk()->assertSee('data-live="connected"', false);
    postJson('/slack-mock/click', $click)->assertForbidden();
    postJson('/slack-mock/click', $click, ['X-Slack-Mock' => '1'])->assertNoContent();
    get('/slack-mock')->assertSee('Approved by Dana Reyes');
    postJson('/slack-mock/click', $click, ['X-Slack-Mock' => '1'])->assertUnprocessable()->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'No button or menu matches'));

    expect(File::get($this->slack->htmlPath()))->not->toContain('data-live="');
});

it('serves the page only to a developer using the html driver', function (string $environment, string $driver) {
    app()->detectEnvironment(fn (): string => $environment);
    config(['slack-notifications.driver' => $driver]);

    get('/slack-mock')->assertNotFound();
    postJson('/slack-mock/click', ['action' => 'approve'], ['X-Slack-Mock' => '1'])->assertNotFound();
})->with([['production', 'html'], ['staging', 'html'], ['local', 'slack']]);

it('clicks from the command line', function () {
    receiveClicks(fn (array $payload) => Http::post($payload['response_url'], ['text' => $payload['user']['name'], 'response_type' => 'in_channel']));
    sendOrder();

    artisan('slack-mock:click', ['action' => 'approve', '--as' => 'Dana Reyes'])->assertSuccessful();
    artisan('slack-mock:click', ['action' => 'reject'])->assertFailed();

    expect($this->slack->messages()->last()['payload']['text'])->toBe('Dana Reyes');
});

it('answers the app\'s own Web API calls ahead of its Http fakes, in JSON or form encoding', function () {
    Http::fake(['slack.com/api/*' => Http::response(['ok' => true, 'from' => 'fake'])]);
    $question = $this->slack->post('<@UBOT> how many dogs?', as: 'Dana Reyes', channel: 'C0HELP');
    $api = fn (string $method, array $data, bool $form = false) => ($form ? Http::asForm() : Http::acceptJson())
        ->withToken('xoxb-workspace-token')
        ->post("https://slack.com/api/{$method}", $data)
        ->json();

    $reply = $api('chat.postMessage', ['channel' => 'C0HELP', 'text' => '*12* dogs', 'thread_ts' => $question['ts']]);
    $ephemeral = $api('chat.postEphemeral', ['channel' => 'C0HELP', 'user' => 'U0DANA', 'text' => 'Connect first', 'thread_ts' => $question['ts']], form: true);
    $other = $api('oauth.v2.access', ['code' => 'abc']);

    expect($reply)->toMatchArray(['ok' => true, 'channel' => 'C0HELP', 'ts' => $this->slack->messages()[1]['ts']])
        ->and($ephemeral)->toBe(['ok' => true, 'message_ts' => $this->slack->messages()[2]['ts']])
        ->and($other)->toBe(['ok' => true, 'from' => 'fake'])
        ->and($this->slack->messages()->pluck('visible_to')->all())->toBe([null, null, 'U0DANA'])
        ->and(slackTexts($this->slack, '[data-thread-pane] .message-main > .text'))->toBe(['@UBOT how many dogs?', '12 dogs', 'Connect first'])
        ->and(slackTexts($this->slack, '[data-thread-pane] .ephemeral'))->toBe(['👁 Only visible to @U0DANA'])
        // Slack counts neither the parent nor an ephemeral message as a reply.
        ->and(slackTexts($this->slack, '[data-thread-pane] .separator'))->toBe(['1 reply'])
        ->and(slackTexts($this->slack, '.channel .open-thread'))->toBe(['1 reply']);
    Http::assertSentCount(1);
});

it('still links a thread that holds only an ephemeral message', function () {
    $question = $this->slack->post('How many cats?', as: 'Sam Ortiz', channel: 'C0HELP');
    Http::post('https://slack.com/api/chat.postEphemeral', ['channel' => 'C0HELP', 'user' => 'U0SAM', 'text' => 'Connect first', 'thread_ts' => $question['ts']]);

    expect(slackTexts($this->slack, '.channel .open-thread'))->toBe(['View thread'])
        ->and(slackTexts($this->slack, '[data-thread-pane] .separator'))->toBe(['']);
});

it('shows the app\'s reactions until it removes them, with Slack\'s errors', function () {
    $question = $this->slack->post('How many cats?', as: 'Dana Reyes', channel: 'C0HELP');
    $api = fn (string $method, array $data) => Http::post("https://slack.com/api/{$method}", $data)->json();
    $ephemeral = $api('chat.postEphemeral', ['channel' => 'C0HELP', 'user' => 'U0DANA', 'text' => 'Only you']);
    $react = fn (string $method, string $name = 'hourglass_flowing_sand', ?string $ts = null, string $channel = 'C0HELP') => $api($method, ['channel' => $channel, 'timestamp' => $ts ?? $question['ts'], 'name' => $name]);

    expect($react('reactions.add'))->toBe(['ok' => true])
        ->and($react('reactions.add', ':eyes:'))->toBe(['ok' => true])
        ->and($react('reactions.add'))->toBe(['ok' => false, 'error' => 'already_reacted'])
        ->and(slackTexts($this->slack, '.channel .reaction'))->toBe(['⏳ 1', '👀 1'])
        ->and($react('reactions.remove'))->toBe(['ok' => true])
        ->and($react('reactions.remove'))->toBe(['ok' => false, 'error' => 'no_reaction'])
        ->and($react('reactions.add', ts: '1.000009'))->toBe(['ok' => false, 'error' => 'message_not_found'])
        ->and($react('reactions.add', channel: 'C0OTHER'))->toBe(['ok' => false, 'error' => 'message_not_found'])
        ->and($react('reactions.add', ts: $ephemeral['message_ts']))->toBe(['ok' => false, 'error' => 'message_not_found'])
        ->and(slackTexts($this->slack, '.channel .reaction'))->toBe(['👀 1'])
        ->and($this->slack->messages()->first())->toMatchArray(['reactions' => ['eyes'], 'payload' => ['channel' => 'C0HELP', 'text' => 'How many cats?']])
        ->and($api('chat.postMessage', ['channel' => 'C0HELP', 'text' => 'Lost', 'thread_ts' => $ephemeral['message_ts']]))
        ->toBe(['ok' => false, 'error' => 'thread_not_found'])
        ->and($api('chat.postEphemeral', ['channel' => 'C0HELP', 'text' => 'Nobody']))
        ->toBe(['ok' => false, 'error' => 'user_not_found']);
});

it('lets the app\'s Web API calls reach Slack unless the html driver is on', function (string $environment, string $driver, bool $reachesSlack) {
    Http::fake(['slack.com/*' => Http::response(['ok' => true])]);
    app()->detectEnvironment(fn (): string => $environment);
    config(['slack-notifications.driver' => $driver]);

    Http::post('https://slack.com/api/chat.postMessage', ['channel' => 'C0HELP', 'text' => 'Hi']);
    Http::post('https://example.com/api/chat.postMessage', ['channel' => 'C0HELP', 'text' => 'Not Slack']);

    Http::assertSentCount($reachesSlack ? 2 : 1);
    expect($this->slack->messages())->toHaveCount($reachesSlack ? 0 : 1);
})->with([
    'html' => ['local', 'html', false],
    'slack' => ['local', 'slack', true],
    'html in production' => ['production', 'html', true],
]);
