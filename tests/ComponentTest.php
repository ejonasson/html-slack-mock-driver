<?php

use Ejonasson\SlackMock\SlackMock;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

use function Pest\Laravel\artisan;
use function Pest\Laravel\get;
use function Pest\Laravel\postJson;

beforeEach(function () {
    $this->directory = sys_get_temp_dir().'/slack-mock-'.Str::random(12);
    $this->slack = SlackMock::enable($this->directory);
    $this->received = new ArrayObject;
    $this->answer = fn () => null;

    config([
        'slack-notifications.html.interactivity_path' => '/slack/interactions',
        'slack-notifications.html.commands_path' => '/slack/commands',
        'slack-notifications.html.signing_secret' => 'shared-secret',
    ]);

    // An app's Slack routes. They check the signature, and answer with what the test sets.
    Route::post('/slack/{route}', function (Request $request, string $route) {
        $signature = 'v0='.hash_hmac('sha256', "v0:{$request->header('X-Slack-Request-Timestamp')}:{$request->getContent()}", 'shared-secret');
        abort_unless(hash_equals($signature, (string) $request->header('X-Slack-Signature')), 401);

        $payload = $request->has('payload') ? json_decode($request->input('payload'), true, flags: JSON_THROW_ON_ERROR) : $request->post();
        $this->received[] = ['route' => $route, ...$payload];

        return ($this->answer)($payload) ?? response('');
    });
});

afterEach(fn () => File::deleteDirectory($this->directory));

/** @return array<string, mixed> */
function label(string $text): array
{
    return ['type' => 'plain_text', 'text' => $text];
}

/** @return array<string, mixed> */
function choice(string $text, string $value): array
{
    return ['text' => label($text), 'value' => $value];
}

/** @return array<string, mixed> */
function richText(array ...$elements): array
{
    return ['type' => 'rich_text', 'elements' => [['type' => 'rich_text_section', 'elements' => $elements]]];
}

/**
 * Opens a modal with one input for each element.
 *
 * @param  array<string, array<string, mixed>>  $elements  By the ID to give the block and the element
 */
function openForm(array $elements): void
{
    $blocks = array_map(fn (string $id, array $element): array => [
        'type' => 'input', 'block_id' => $id, 'label' => label(ucfirst($id)), 'element' => ['action_id' => $id, ...$element],
    ], array_keys($elements), $elements);
    test()->answer = fn (array $payload) => $payload['type'] === 'block_actions'
        ? Http::post('https://slack.com/api/views.open', ['trigger_id' => $payload['trigger_id'], 'view' => ['type' => 'modal', 'title' => label('Form'), 'submit' => label('Send'), 'blocks' => $blocks]])->throw()->json('ok') ? null : null
        : null;
    test()->slack->post(blocks: [['type' => 'actions', 'elements' => [['type' => 'button', 'action_id' => 'open', 'text' => label('Open')]]]]);
    test()->slack->click('open', as: 'Dana Reyes');
    test()->answer = fn () => null;
}

it('sends a signed slash command and shows the answer', function (Closure $answer, array $shown) {
    $this->answer = $answer;

    $this->slack->command('/deploy api to  staging', as: 'Dana Reyes', channel: '#ops');

    $command = $this->received[0];
    expect($command)->toMatchArray(['route' => 'commands', 'command' => '/deploy', 'text' => 'api to  staging', 'channel_id' => 'ops', 'user_name' => 'Dana Reyes'])
        ->and($command['response_url'])->toStartWith('https://hooks.slack.com/commands/')
        ->and(slackTexts($this->slack, '.message-main > .text, .message-main > .muted'))->toBe($shown);
})->with([
    'nothing' => [fn () => null, []],
    'plain text, for the person only' => [fn () => response('On it'), ['👁 Only visible to @Dana Reyes', 'On it']],
    'JSON is private by default' => [fn () => response()->json(['text' => 'On it']), ['👁 Only visible to @Dana Reyes', 'On it']],
    'public, with the command' => [fn () => response()->json(['response_type' => 'in_channel', 'text' => 'On it']), ['/deploy api to staging', 'On it']],
    'only the command' => [fn () => response()->json(['response_type' => 'in_channel']), ['/deploy api to staging']],
    'later, replacing the first answer' => [function (array $payload) {
        defer(fn () => Http::post($payload['response_url'], ['replace_original' => true, 'text' => 'Done'])->throw());

        return response('On it');
    }, ['👁 Only visible to @Dana Reyes', 'Done']],
]);

it('opens a modal from a slash command', function () {
    $this->answer = fn (array $payload) => Http::post('https://slack.com/api/views.open', ['trigger_id' => $payload['trigger_id'], 'view' => ['type' => 'modal', 'title' => label('Deploy'), 'blocks' => []]])->json('ok') ? null : response('failed');

    artisan('slack-mock:command', ['input' => '/deploy', '--as' => 'Dana Reyes'])->expectsOutputToContain('modal: Deploy')->assertSuccessful();

    expect(fn () => $this->slack->command('/deploy', as: 'Dana Reyes'))->toThrow(InvalidArgumentException::class, 'has the modal "Deploy" open');
});

it('routes each command to its own path', function () {
    config(['slack-notifications.html.commands_path' => ['/deploy' => '/slack/deploy', '/roll-back' => '/slack/back']]);

    $this->slack->command('/roll-back');

    expect($this->received[0])->toMatchArray(['route' => 'back', 'text' => ''])
        ->and(fn () => $this->slack->command('/restart'))->toThrow(LogicException::class, 'Available: /deploy, /roll-back.');
});

it('refuses a command Slack would not run or show', function (string $command, Closure $answer, string $message) {
    $this->answer = $answer;

    expect(fn () => $this->slack->command($command))->toThrow($message);
})->with([
    'no slash' => ['deploy', fn () => null, 'Start a command with a slash'],
    'server error' => ['/deploy', fn () => response('', 500), 'The app answered 500 to the command /deploy'],
    'an answer with no message' => ['/deploy', fn () => response()->json(['ok' => true]), 'Slack would show nothing'],
]);

it('takes a message or a command from the message box', function () {
    $this->answer = fn () => response()->json(['response_type' => 'in_channel', 'text' => 'On it']);
    get('/slack-mock')->assertSee('data-composer="general"', false);

    foreach (['Hello', '/deploy api'] as $text) {
        postJson('/slack-mock/send', ['text' => $text, 'channel' => 'general', 'as' => 'Dana Reyes'], ['X-Slack-Mock' => '1'])->assertNoContent();
    }

    expect($this->received)->toHaveCount(1)
        ->and($this->slack->messages()->map(fn (array $message): array => [$message['user'], $message['payload']['text']])->all())
        ->toBe([['Dana Reyes', 'Hello'], ['Dana Reyes', '/deploy api'], [null, 'On it']]);
});

it('finds controls inside other blocks and names the block that holds them', function (string $action, string $blockId) {
    $button = fn (string $id): array => ['type' => 'button', 'action_id' => $id, 'text' => label($id)];
    $this->slack->post(blocks: [
        ['type' => 'container', 'title' => label('Box'), 'child_blocks' => [
            ['type' => 'layout', 'label' => 'Grid', 'rows' => [['items' => [['block' => ['type' => 'section', 'block_id' => 'cell', 'text' => label('Row'), 'accessory' => $button('in_layout')]]]]]],
        ]],
        ['type' => 'carousel', 'block_id' => 'outer', 'elements' => [['type' => 'card', 'block_id' => 'first', 'title' => label('A'), 'actions' => [$button('in_card')]]]],
        ['type' => 'data_table', 'block_id' => 'table', 'caption' => 'T', 'rows' => [[['type' => 'raw_text', 'text' => 'H']], [['type' => 'action_cell', 'element' => $button('in_table')]]]],
    ]);

    $this->slack->click($action);

    expect($this->received[0]['actions'][0])->toMatchArray(['action_id' => $action, 'block_id' => $blockId])
        ->and(slackElements($this->slack, "[data-action='{$action}'][data-block='{$blockId}']"))->toHaveCount(1);
})->with([['in_layout', 'cell'], ['in_card', 'first'], ['in_table', 'table']]);

it('reports the new controls the way Slack does', function (array $element, ?string $value, array $reported) {
    $this->slack->post(blocks: [['type' => in_array($element['type'], ['icon_button', 'feedback_buttons']) ? 'context_actions' : 'actions', 'elements' => [['action_id' => 'use', ...$element]]]]);

    $this->slack->click('use', value: $value);

    expect($this->received[0]['actions'][0])->toMatchArray(['type' => $element['type'], ...$reported])
        ->and($this->received[0]['state']['values'])->toBe([]);
})->with([
    'overflow' => [fn () => ['type' => 'overflow', 'options' => [choice('Edit', 'edit'), choice('Remove', 'remove')]], 'Remove', fn () => ['selected_option' => choice('Remove', 'remove')]],
    'feedback' => [fn () => ['type' => 'feedback_buttons', 'positive_button' => choice('Good', 'up'), 'negative_button' => choice('Bad', 'down')], 'down', ['value' => 'down']],
    'icon' => [fn () => ['type' => 'icon_button', 'icon' => 'trash', 'text' => label('Delete'), 'value' => '7'], null, ['value' => '7']],
    'workflow' => [fn () => ['type' => 'workflow_button', 'text' => label('Run'), 'workflow' => []], null, ['action_id' => 'use']],
]);

it('refuses a control the person cannot use', function (array $element, string $message) {
    $this->slack->post(blocks: [['type' => 'context_actions', 'elements' => [['type' => 'icon_button', 'icon' => 'trash', 'action_id' => 'delete', 'text' => label('Delete'), ...$element]]]]);

    expect(fn () => $this->slack->click('delete', as: 'U1'))->toThrow(InvalidArgumentException::class, $message)
        ->and($this->received)->toHaveCount(0);
})->with([
    'disabled' => [fn () => ['disabled' => true, 'disabled_reason' => label('Already gone.')], 'is disabled. Already gone.'],
    'for someone else' => [['visible_to_user_ids' => ['U2']], 'visible to U2'],
]);

it('asks the app for the options of an external menu', function () {
    $all = [choice('Oak Rescue', 'org_1'), choice('Oakland Shelter', 'org_2'), choice('Pine Rescue', 'org_3')];
    $this->answer = fn (array $payload) => $payload['type'] === 'block_suggestion'
        ? response()->json(['options' => array_values(array_filter($all, fn (array $option): bool => str_contains(strtolower($option['text']['text']), $payload['value'])))])
        : null;
    config(['slack-notifications.html.options_path' => '/slack/options']);
    $this->slack->post(blocks: [['type' => 'section', 'block_id' => 'org', 'text' => label('Pick'), 'accessory' => ['type' => 'external_select', 'action_id' => 'org']]]);

    // One result needs no second choice.
    $this->slack->click('org', value: 'pine');
    expect($this->received[0])->toMatchArray(['route' => 'options', 'type' => 'block_suggestion', 'action_id' => 'org', 'block_id' => 'org', 'value' => 'pine'])
        ->and($this->received[1])->toMatchArray(['route' => 'interactions', 'type' => 'block_actions'])
        ->and($this->received[1]['actions'][0]['selected_option'])->toBe($all[2])
        ->and($this->received[1]['state']['values']['org']['org'])->toBe(['type' => 'external_select', 'selected_option' => $all[2]])
        ->and(fn () => $this->slack->click('org', value: 'oak'))->toThrow(InvalidArgumentException::class, 'Available: org_1, org_2')
        ->and(fn () => $this->slack->click('org', value: 'oa'))->toThrow(InvalidArgumentException::class, 'after 3 characters');

    // The page searches first, then sends the value of a result, which is not a search that would find it.
    $target = ['action' => 'org', 'block' => 'org', 'message' => $this->slack->messages()->last()['ts'], 'as' => 'Dana Reyes'];
    postJson('/slack-mock/options', [...$target, 'search' => 'oak'], ['X-Slack-Mock' => '1'])->assertOk()->assertJsonPath('options.1.value', 'org_2');
    postJson('/slack-mock/click', [...$target, 'value' => ['org_2']], ['X-Slack-Mock' => '1'])->assertNoContent();
    expect($this->received[count($this->received) - 1]['actions'][0]['selected_option'])->toBe($all[1]);
});

it('keeps the options an external menu in a modal has offered', function () {
    openForm(['orgs' => ['type' => 'multi_external_select', 'min_query_length' => 0]]);
    $this->answer = fn (array $payload) => $payload['type'] === 'block_suggestion'
        ? response()->json(['option_groups' => [['label' => label('A'), 'options' => [choice('Oak', '1')]], ['label' => label('B'), 'options' => [choice('Pine', '2')]]]])
        : null;

    expect($this->slack->options('orgs')['option_groups'])->toHaveCount(2);
    $this->slack->submit(['orgs' => ['2', 'Oak']]);

    $types = array_column($this->received->getArrayCopy(), 'type');
    expect($types)->toBe(['block_actions', 'block_suggestion', 'view_submission'])
        ->and($this->received[2]['view']['state']['values']['orgs']['orgs']['selected_options'])->toBe([choice('Pine', '2'), choice('Oak', '1')]);
});

it('fails when the app answers a menu search with something Slack cannot show', function () {
    $this->slack->post(blocks: [['type' => 'actions', 'elements' => [['type' => 'external_select', 'action_id' => 'org']]]]);

    expect(fn () => $this->slack->click('org', value: 'oak'))->toThrow(RuntimeException::class, 'Answer a block_suggestion with a JSON object');
});

it('uploads a file the app can download with its token', function () {
    openForm(['receipt' => ['type' => 'file_input', 'filetypes' => ['pdf', 'txt'], 'max_files' => 1]]);
    File::put($path = "{$this->directory}/receipt.txt", 'Total: 12');
    File::put($wrong = "{$this->directory}/receipt.csv", 'x');

    expect(fn () => $this->slack->submit(['receipt' => $wrong]))->toThrow(InvalidArgumentException::class, 'files of type pdf, txt')
        ->and(fn () => $this->slack->submit(['receipt' => [$path, $path]]))->toThrow(InvalidArgumentException::class, 'at most 1')
        ->and(fn () => $this->slack->submit(['receipt' => '/no/such/file']))->toThrow(InvalidArgumentException::class, 'no file at');

    $this->slack->submit(['receipt' => $path]);

    $file = $this->received[1]['view']['state']['values']['receipt']['receipt']['files'][0];
    expect($file)->toMatchArray(['name' => 'receipt.txt', 'mimetype' => 'text/plain', 'size' => 9])
        ->and(Http::withToken('t')->get($file['url_private_download'])->body())->toBe('Total: 12')
        ->and(Http::get($file['url_private_download'])->status())->toBe(401)
        ->and(Http::get('https://slack.com/api/files.info', ['file' => $file['id']])->json('file.name'))->toBe('receipt.txt');
});

it('uploads a file from the page and shows it as a slack_file', function () {
    openForm(['photo' => ['type' => 'file_input']]);
    $image = UploadedFile::fake()->createWithContent('dog.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));

    $id = $this->post('/slack-mock/upload', ['as' => 'Dana Reyes', 'file' => $image], ['X-Slack-Mock' => '1'])->assertOk()->json('id');
    postJson('/slack-mock/submit', ['as' => 'Dana Reyes', 'fields' => ['photo' => ['photo' => [$id]]]], ['X-Slack-Mock' => '1'])->assertNoContent();
    expect($this->received[1]['view']['state']['values']['photo']['photo']['files'][0])->toMatchArray(['id' => $id, 'name' => 'dog.png', 'filetype' => 'png']);

    $this->slack->post(blocks: [
        ['type' => 'image', 'slack_file' => ['id' => $id], 'alt_text' => 'A dog'],
        ['type' => 'image', 'slack_file' => ['id' => 'F0000000000'], 'alt_text' => 'A cat'],
    ]);
    expect(slackElements($this->slack, '.block-image img')[0]->getAttribute('src'))->toStartWith('data:image/png;base64,iVBOR')
        ->and(slackTexts($this->slack, '.missing-image'))->toBe(['A cat (Slack file F0000000000)']);
});

it('sends typed text as rich text, and keeps the styles of text nobody changed', function () {
    $styled = richText(['type' => 'text', 'text' => 'Ship '], ['type' => 'text', 'text' => 'today', 'style' => ['bold' => true]]);
    openForm(['kept' => ['type' => 'rich_text_input', 'initial_value' => $styled], 'typed' => ['type' => 'rich_text_input', 'initial_value' => $styled]]);

    expect(slackTexts($this->slack, 'textarea'))->toBe(['Ship today', 'Ship today'])
        ->and(fn () => $this->slack->submit(['typed' => '']))->toThrow(InvalidArgumentException::class, 'required');
    $this->slack->submit(['kept' => 'Ship today', 'typed' => 'Ship later']);

    $values = $this->received[1]['view']['state']['values'];
    expect($values['kept']['kept'])->toBe(['type' => 'rich_text_input', 'rich_text_value' => $styled])
        ->and($values['typed']['typed']['rich_text_value'])->toBe(richText(['type' => 'text', 'text' => 'Ship later']));
});

it('offers to connect or disconnect an account', function (array $block, string $action, ?string $value, array $reported) {
    $this->answer = fn (array $payload) => Http::post('https://slack.com/api/views.open', ['trigger_id' => $payload['trigger_id'], 'view' => ['type' => 'modal', 'title' => label('Accounts'), 'blocks' => [['type' => 'auth_provider', 'value' => 'borant', 'name' => label('Borant'), ...$block]]]])->json('ok') ? null : response('failed');
    $this->slack->command('/accounts');
    $this->answer = fn () => null;

    $this->slack->click($action, value: $value);

    expect($this->received[1]['actions'][0])->toMatchArray(['action_id' => $action, ...$reported]);
})->with([
    'connect' => [['is_connected' => false], 'auth_provider_connect', null, ['value' => 'borant']],
    'disconnect' => [['is_connected' => true], 'auth_provider_disconnect', null, ['value' => 'borant']],
    'disconnect in the app\'s menu' => [fn () => ['is_connected' => true, 'accessory' => ['type' => 'overflow', 'action_id' => 'manage', 'options' => [choice('Switch', 'switch')]]], 'manage', 'Disconnect', fn () => ['selected_option' => choice('Disconnect', 'auth_provider_disconnect')]],
]);

it('refuses blocks Slack would refuse', function (array $block, string $problem) {
    expect(fn () => $this->slack->post(blocks: [$block]))->toThrow(InvalidArgumentException::class, $problem)
        ->and(Http::post('https://slack.com/api/chat.postMessage', ['channel' => 'general', 'blocks' => [$block]])->json())->toMatchArray(['ok' => false, 'error' => 'invalid_blocks'])
        ->and($this->slack->messages())->toHaveCount(0);
})->with([
    'a modal block, nested' => [fn () => ['type' => 'layout', 'label' => 'L', 'rows' => [['items' => [['block' => ['type' => 'alert', 'text' => label('Hi')]]]]]], '`alert` is not supported in messages'],
    'a missing field' => [['type' => 'video', 'alt_text' => 'V', 'video_url' => 'https://a.com', 'thumbnail_url' => 'https://a.com/a.png'], '`video` needs `title`'],
    'an empty card' => [['type' => 'card'], '`card` needs one of'],
    'a chart with a gap' => [['type' => 'data_visualization', 'title' => 'T', 'chart' => ['type' => 'line', 'axis_config' => ['categories' => ['Mon', 'Tue']], 'series' => [['name' => 'A', 'data' => [['label' => 'Mon', 'value' => 1]]]]]], 'one point for each'],
]);

it('draws rich text and Markdown without letting text become HTML', function () {
    $list = fn (string $style, array $more, string ...$items): array => ['type' => 'rich_text_list', 'style' => $style, ...$more, 'elements' => array_map(fn (string $item): array => ['type' => 'rich_text_section', 'elements' => [['type' => 'text', 'text' => $item]]], $items)];
    $this->slack->post(blocks: [
        ['type' => 'rich_text', 'elements' => [
            ['type' => 'rich_text_section', 'elements' => [
                ['type' => 'text', 'text' => '<b>x</b>', 'style' => ['italic' => true, 'bold' => true]],
                ['type' => 'link', 'url' => 'javascript:alert(1)', 'text' => 'bad'],
                ['type' => 'link', 'url' => 'https://a.com', 'text' => 'good'],
                ['type' => 'user', 'user_id' => 'U1'],
                ['type' => 'color', 'value' => 'red;x'],
            ]],
            $list('ordered', ['offset' => 2], 'three'),
            $list('bullet', ['indent' => 1], 'nested'),
        ]],
        ['type' => 'markdown', 'text' => "# Title\n\n**bold** <script>x</script> [bad](javascript:x) ![Logo](https://a.com/l.png)\n\n- [x] done"],
    ]);

    $html = fn (string $selector): string => (string) slackElements($this->slack, $selector)[0]->innerHTML;
    expect($html('.rich-text > .text'))->toBe('<em><strong>&lt;b&gt;x&lt;/b&gt;</strong></em>bad<a href="https://a.com" target="_blank" rel="noopener noreferrer">good</a><span class="mention">@U1</span><span class="swatch" style="background: none"></span>red;x')
        ->and(slackElements($this->slack, '.rich-text ol')[0]->getAttribute('start'))->toBe('3')
        ->and(slackElements($this->slack, '.rich-text ul')[0]->getAttribute('style'))->toContain('circle')
        ->and(slackTexts($this->slack, '.markdown h1, .markdown strong'))->toBe(['Title', 'bold'])
        ->and(slackElements($this->slack, '.markdown script, .markdown img, .markdown a[href^=javascript]'))->toBe([])
        ->and(slackElements($this->slack, '.markdown a[href="https://a.com/l.png"]')[0]->textContent)->toBe('Logo')
        ->and(slackElements($this->slack, '.markdown input[checked]'))->toHaveCount(1);
});

it('draws bars from zero, below it for negative values', function () {
    $this->slack->post(blocks: [['type' => 'data_visualization', 'title' => 'Net', 'chart' => ['type' => 'bar', 'axis_config' => ['categories' => ['Mon', 'Tue']], 'series' => [
        ['name' => 'Net', 'data' => [['label' => 'Tue', 'value' => -20], ['label' => 'Mon', 'value' => 40]]],
    ]]]]);

    [$monday, $tuesday] = slackElements($this->slack, '.chart rect');
    $number = fn ($bar, string $name): float => (float) $bar->getAttribute($name);
    expect($number($monday, 'height'))->toEqualWithDelta(2 * $number($tuesday, 'height'), 0.05)
        ->and($number($monday, 'y') + $number($monday, 'height'))->toEqualWithDelta($number($tuesday, 'y'), 0.05)
        ->and($number($monday, 'x'))->toBeLessThan($number($tuesday, 'x'));
});
