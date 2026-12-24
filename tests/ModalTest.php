<?php

use Ejonasson\SlackMock\SlackMock;
use Illuminate\Http\Request;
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
    $this->payloads = [];
    $this->handlers = new ArrayObject;

    config(['slack-notifications.html.interactivity_path' => '/slack/interactions', 'slack-notifications.html.signing_secret' => 'shared-secret']);

    // An app's Slack route. Each test says how it answers each type of payload.
    Route::post('/slack/interactions', function (Request $request) {
        $signature = 'v0='.hash_hmac('sha256', "v0:{$request->header('X-Slack-Request-Timestamp')}:{$request->getContent()}", 'shared-secret');
        abort_unless(hash_equals($signature, (string) $request->header('X-Slack-Signature')), 401);

        $payload = json_decode($request->input('payload'), true, flags: JSON_THROW_ON_ERROR);
        $this->payloads[] = $payload;
        $answer = isset($this->handlers[$payload['type']]) ? $this->handlers[$payload['type']]($payload) : null;

        return is_array($answer) ? response()->json($answer) : response((string) (is_string($answer) ? $answer : ''));
    });
});

afterEach(fn () => File::deleteDirectory($this->directory));

/**
 * @param  array<int, array<string, mixed>>  $blocks
 * @return array<string, mixed>
 */
function modalView(string $title, array $blocks = [], mixed ...$fields): array
{
    return ['type' => 'modal', 'title' => plain($title), 'submit' => plain('Send'), 'blocks' => $blocks, ...$fields];
}

/** @return array<string, mixed> */
function plain(string $text): array
{
    return ['type' => 'plain_text', 'text' => $text];
}

/**
 * @param  array<string, mixed>  $element
 * @return array<string, mixed>
 */
function field(string $id, array $element = [], mixed ...$block): array
{
    return ['type' => 'input', 'block_id' => "{$id}_block", 'label' => plain(ucfirst($id)), 'element' => ['type' => 'plain_text_input', 'action_id' => $id, ...$element], ...$block];
}

/** @return array<string, mixed> */
function button(string $id): array
{
    return ['type' => 'actions', 'block_id' => "{$id}_actions", 'elements' => [['type' => 'button', 'action_id' => $id, 'text' => plain(ucfirst($id))]]];
}

/** @param  array<string, mixed>  $view */
function openModal(SlackMock $slack, array $view, string $as = 'Dana Reyes'): void
{
    test()->handlers['block_actions'] ??= fn (array $payload) => Http::post('https://slack.com/api/views.open', ['trigger_id' => $payload['trigger_id'], 'view' => $view]);
    $slack->post(channel: 'orders', blocks: [button('start')]);
    $slack->click('start', as: $as);
    unset(test()->handlers['block_actions']);
}

it('opens a modal, shows the errors the app returns, and closes it when the app accepts', function () {
    $this->handlers['view_submission'] = function (array $payload) {
        $reason = $payload['view']['state']['values']['reason_block']['reason']['value'];

        if ($reason === 'no') {
            return ['response_action' => 'errors', 'errors' => ['reason_block' => 'Say a bit more.']];
        }

        Http::post('https://slack.com/api/chat.postMessage', ['channel' => $payload['view']['private_metadata'], 'text' => "Cancelled: {$reason}"]);
    };
    openModal($this->slack, modalView('Cancel order', [field('reason')], private_metadata: 'orders', callback_id: 'cancel'));

    expect($this->slack->modal())->toMatchArray(['callback_id' => 'cancel', 'user' => 'Dana Reyes'])
        ->and(slackTexts($this->slack, '.modal h2'))->toBe(['Cancel order'])
        ->and(slackTexts($this->slack, '.modal .label'))->toBe(['Reason']);

    $this->slack->submit(['reason' => 'no']);

    expect($this->slack->modal()['errors'])->toBe(['reason_block' => 'Say a bit more.'])
        ->and(slackTexts($this->slack, '.modal .field-error'))->toBe(['Say a bit more.'])
        ->and(slackElements($this->slack, '.modal input')[0]->getAttribute('value'))->toBe('no');

    $this->slack->submit(['Reason' => 'Wrong address']);

    expect(end($this->payloads))->toMatchArray(['type' => 'view_submission', 'response_urls' => []])
        ->and(end($this->payloads)['user']['name'])->toBe('Dana Reyes')
        ->and($this->slack->modal())->toBeNull()
        ->and(slackElements($this->slack, '.modal'))->toBe([])
        ->and($this->slack->messages()->last()['payload']['text'])->toBe('Cancelled: Wrong address');
});

it('does not tell the app about a submission Slack would stop', function (array $element, string|array $value, string $problem) {
    openModal($this->slack, modalView('Form', [field('answer', $element), field('note', optional: true)]));

    expect(fn () => $this->slack->submit(['answer' => $value]))->toThrow(InvalidArgumentException::class, $problem)
        ->and($this->slack->modal()['errors'])->toHaveKeys(['answer_block'])->toHaveCount(1)
        ->and($this->payloads)->toHaveCount(1);
})->with([
    'empty' => [[], '', 'Answer (answer): Please complete this required field.'],
    'nothing ticked' => [['type' => 'checkboxes', 'options' => [['value' => 'a', 'text' => ['type' => 'plain_text', 'text' => 'A']]]], [], 'required'],
    'too short' => [['min_length' => 3], 'ab', 'at least 3'],
    'too long' => [['max_length' => 3], 'abcd', 'at most 3'],
    'email' => [['type' => 'email_text_input'], 'dana@', 'email'],
    'url' => [['type' => 'url_text_input'], 'example', 'URL'],
    'decimal' => [['type' => 'number_input', 'is_decimal_allowed' => false], '1.5', 'whole number'],
    'below the minimum' => [['type' => 'number_input', 'is_decimal_allowed' => true, 'min_value' => '2'], '1.9', '2 or more'],
]);

it('reports every kind of field the way Slack does', function (array $element, string|array $input, array $state) {
    openModal($this->slack, modalView('Form', [field('answer', $element)]));

    $this->slack->submit(['answer' => $input]);

    expect(end($this->payloads)['view']['state']['values'])->toBe(['answer_block' => ['answer' => ['type' => $element['type'], ...$state]]]);
})->with(function () {
    $options = [['text' => plain('Low'), 'value' => 'low'], ['text' => plain('High'), 'value' => 'high']];

    return [
        'number' => [['type' => 'number_input', 'is_decimal_allowed' => false], '0', ['value' => '0']],
        'static_select' => [['type' => 'static_select', 'options' => $options], 'High', ['selected_option' => $options[1]]],
        'grouped options' => [['type' => 'static_select', 'option_groups' => [['label' => plain('One'), 'options' => [$options[0]]], ['label' => plain('Two'), 'options' => [$options[1]]]]], 'high', ['selected_option' => $options[1]]],
        'radio_buttons' => [['type' => 'radio_buttons', 'options' => $options], 'low', ['selected_option' => $options[0]]],
        'checkboxes' => [['type' => 'checkboxes', 'options' => $options, 'initial_options' => $options], ['high'], ['selected_options' => [$options[1]]]],
        'multi_static_select' => [['type' => 'multi_static_select', 'options' => $options], ['high', 'low'], ['selected_options' => [$options[1], $options[0]]]],
        'users_select' => [['type' => 'users_select'], 'U123', ['selected_user' => 'U123']],
        'multi_users_select' => [['type' => 'multi_users_select'], ['U1', 'U2'], ['selected_users' => ['U1', 'U2']]],
        'channels_select' => [['type' => 'channels_select'], '#orders', ['selected_channel' => 'orders']],
        'datepicker' => [['type' => 'datepicker'], '2026-12-31', ['selected_date' => '2026-12-31']],
        'timepicker' => [['type' => 'timepicker'], '17:05', ['selected_time' => '17:05']],
        'datetimepicker' => [['type' => 'datetimepicker'], '2026-12-31T17:05', ['selected_date_time' => 1798736700]],
    ];
});

it('stacks up to three views and returns to the one below', function () {
    openModal($this->slack, modalView('First', [field('name'), button('more')]));
    $this->slack->fill(['name' => 'Rex']);
    $this->handlers['block_actions'] = fn (array $payload) => $this->reply = Http::post('https://slack.com/api/views.push', ['trigger_id' => $payload['trigger_id'], 'view' => modalView('Second', [button('more')])])->json();
    $this->slack->click('more');
    $this->handlers['view_submission'] = fn () => ['response_action' => 'push', 'view' => modalView('Third', [button('more')])];
    $this->slack->submit();

    expect($this->slack->modal()['title']['text'])->toBe('Third')
        ->and($this->slack->modal()['root_view_id'])->toBe($this->reply['view']['root_view_id'])
        ->and($this->slack->modal()['previous_view_id'])->toBe($this->reply['view']['id']);

    $this->slack->click('more');
    expect($this->reply)->toBe(['ok' => false, 'error' => 'push_limit_reached']);

    $this->handlers['view_submission'] = fn () => null;
    $this->slack->submit();
    $this->slack->close();
    expect($this->slack->modal()['title']['text'])->toBe('First')
        ->and($this->slack->modal()['state']['values']['name_block']['name']['value'])->toBe('Rex');

    $this->slack->click('more');
    $this->handlers['view_submission'] = fn () => ['response_action' => 'clear'];
    $this->slack->submit();
    expect($this->slack->modal())->toBeNull();
});

it('keeps what was typed when the app updates the view, unless the IDs change', function (Closure $update) {
    openModal($this->slack, modalView('Form', [field('kept'), field('replaced'), button('more')], external_id: 'form'));
    $this->slack->fill(['kept' => 'typed', 'replaced' => 'typed']);
    $view = modalView('Updated', [field('kept', ['initial_value' => 'new']), field('replaced', ['initial_value' => 'new'], block_id: 'other')], external_id: 'form');
    $update($this, $view);

    expect($this->slack->modal()['title']['text'])->toBe('Updated')
        ->and($this->slack->modal()['state']['values']['kept_block']['kept']['value'])->toBe('typed')
        ->and($this->slack->modal()['state']['values']['other']['replaced']['value'])->toBe('new');
})->with([
    'by view_id and hash' => [function ($test, array $view) {
        $test->handlers['block_actions'] = fn (array $payload) => Http::asForm()->post('https://slack.com/api/views.update', ['view_id' => $payload['container']['view_id'], 'hash' => $payload['view']['hash'], 'view' => json_encode($view)]);
        $test->slack->click('more');
        expect(end($test->payloads)['view']['state']['values']['kept_block']['kept']['value'])->toBe('typed');
    }],
    'by external_id, outside a click' => [fn ($test, array $view) => Http::post('https://slack.com/api/views.update', ['external_id' => 'form', 'view' => $view])],
    'by answering the submission' => [function ($test, array $view) {
        $test->handlers['view_submission'] = fn () => ['response_action' => 'update', 'view' => $view];
        $test->slack->submit();
    }],
]);

it('refuses calls Slack would refuse', function (string $method, Closure $body, string $error) {
    $this->handlers['block_actions'] = function (array $payload) {
        $this->trigger = $payload['trigger_id'];
        $this->first = Http::post('https://slack.com/api/views.open', ['trigger_id' => $this->trigger, 'view' => modalView('First', external_id: 'first')])->json('view');
    };
    openModal($this->slack, []);

    expect(Http::post("https://slack.com/api/{$method}", $body($this))->json())->toBe(['ok' => false, 'error' => $error])
        ->and($this->slack->modal()['title']['text'])->toBe('First');
})->with([
    'a trigger used twice' => ['views.open', fn ($test) => ['trigger_id' => $test->trigger, 'view' => modalView('Second')], 'exchanged_trigger_id'],
    'a made-up trigger' => ['views.open', fn () => ['trigger_id' => '1.2.3', 'view' => modalView('Second')], 'invalid_trigger_id'],
    'an old hash' => ['views.update', fn ($test) => ['view_id' => $test->first['id'], 'hash' => 'old', 'view' => modalView('Second')], 'hash_conflict'],
    'a closed view' => ['views.update', fn () => ['view_id' => 'V0', 'view' => modalView('Second')], 'not_found'],
]);

it('refuses a trigger more than three seconds old', function (int $seconds, bool $ok) {
    $this->handlers['block_actions'] = function (array $payload) {
        $this->trigger = $payload['trigger_id'];
    };
    $this->freezeTime();
    openModal($this->slack, []);
    $this->travel($seconds)->seconds();

    $reply = Http::post('https://slack.com/api/views.open', ['trigger_id' => $this->trigger, 'view' => modalView('Late')])->json();

    expect($reply['ok'])->toBe($ok)->and($reply['error'] ?? null)->toBe($ok ? null : 'expired_trigger_id');
})->with([[3, true], [4, false]]);

it('explains what is wrong with a view', function (array $view, string $problem) {
    $this->handlers['block_actions'] = function (array $payload) use ($view) {
        $this->reply = Http::post('https://slack.com/api/views.open', ['trigger_id' => $payload['trigger_id'], 'view' => $view])->json();
    };
    openModal($this->slack, []);

    expect($this->reply)->toMatchArray(['ok' => false, 'error' => 'invalid_arguments'])
        ->and($this->reply['response_metadata']['messages'][0])->toContain($problem)
        ->and($this->slack->modal())->toBeNull();
})->with([
    'long title' => [fn () => modalView('This title has 25 letters'), '24 characters'],
    'fields without a submit button' => [fn () => [...modalView('Form', [field('name')]), 'submit' => null], '`submit` is required'],
    'repeated block_id' => [fn () => modalView('Form', [field('name'), field('name')]), 'used twice'],
]);

it('tells the app about a closed modal only when asked to', function (array $options, bool $all, ?bool $isCleared) {
    openModal($this->slack, modalView('Form', [field('name'), ['type' => 'actions', 'block_id' => 'pick', 'elements' => [['type' => 'datepicker', 'action_id' => 'day', 'initial_date' => '2026-12-31']]]], ...$options));
    $this->slack->fill(['name' => 'Rex']);

    $this->slack->close(all: $all);

    $closed = collect($this->payloads)->firstWhere('type', 'view_closed');
    expect($this->slack->modal())->toBeNull()
        ->and($closed['is_cleared'] ?? null)->toBe($isCleared)
        ->and(array_keys($closed['view']['state']['values'] ?? ['pick' => []]))->toBe(['pick']);
})->with([
    'not asked' => [[], false, null],
    'close button' => [['notify_on_close' => true], false, false],
    'corner button' => [['notify_on_close' => true], true, true],
    'close button that clears' => [['notify_on_close' => true, 'clear_on_close' => true], false, true],
]);

it('fails on an answer to a submission that Slack would not accept', function (string|array $answer, string $message) {
    openModal($this->slack, modalView('Form', [field('name')]));
    $this->handlers['view_submission'] = fn () => $answer;

    expect(fn () => $this->slack->submit(['name' => 'Rex']))->toThrow($message)
        ->and($this->slack->modal()['title']['text'])->toBe('Form');
})->with([
    'a body that is not an action' => ['ok', 'Return an empty body'],
    'errors keyed by action_id' => [['response_action' => 'errors', 'errors' => ['name' => 'Taken']], 'Key errors by block_id'],
    'an invalid view' => [['response_action' => 'update', 'view' => ['type' => 'modal', 'blocks' => []]], '`title` is required'],
]);

it('lets a person use only their open modal', function () {
    openModal($this->slack, modalView('Form', [field('name'), button('more')]));
    $ts = $this->slack->messages()->last()['ts'];

    expect(fn () => $this->slack->click('start', as: 'Dana Reyes', message: $ts))->toThrow(InvalidArgumentException::class, 'has the modal "Form" open')
        ->and(fn () => $this->slack->click('start', as: 'Dana Reyes'))->toThrow(InvalidArgumentException::class, 'Available: more.')
        ->and(fn () => $this->slack->click('name', as: 'Dana Reyes', value: 'Rex'))->toThrow(InvalidArgumentException::class, 'until the modal is submitted')
        ->and(fn () => $this->slack->submit(as: 'Sam Ortiz'))->toThrow(InvalidArgumentException::class, 'Sam Ortiz has no modal open');

    $this->slack->click('start', as: 'Sam Ortiz');
    expect(end($this->payloads)['user']['name'])->toBe('Sam Ortiz');
});

it('gives the app a response_url for the conversation chosen in the modal', function () {
    openModal($this->slack, modalView('Share', [field('where', ['type' => 'conversations_select', 'default_to_current_conversation' => true, 'response_url_enabled' => true])]));
    $this->handlers['view_submission'] = fn (array $payload) => (string) Http::post($payload['response_urls'][0]['response_url'], ['response_type' => 'in_channel', 'text' => 'Shared'])->throw()->body() === 'ok' ? null : 'failed';

    $this->slack->submit();

    expect($this->slack->messages()->last())->toMatchArray(['channel' => 'orders'])
        ->and($this->slack->messages()->last()['payload']['text'])->toBe('Shared');
});

it('fills in, submits and closes the modal from the page', function () {
    openModal($this->slack, modalView('Form', [field('name'), field('note', optional: true), button('more')]));
    $headers = ['X-Slack-Mock' => '1'];
    $fields = ['name_block' => ['name' => 'Rex'], 'note_block' => ['note' => '']];

    postJson('/slack-mock/submit', ['as' => 'Dana Reyes'])->assertForbidden();
    postJson('/slack-mock/click', ['action' => 'more', 'block' => 'more_actions', 'as' => 'Dana Reyes', 'fields' => $fields], $headers)->assertNoContent();
    expect(end($this->payloads)['view']['state']['values'])->toBe(['name_block' => ['name' => ['type' => 'plain_text_input', 'value' => 'Rex']], 'note_block' => ['note' => ['type' => 'plain_text_input', 'value' => null]]]);

    postJson('/slack-mock/submit', ['as' => 'Dana Reyes', 'fields' => ['name_block' => ['name' => '']]], $headers)->assertNoContent();
    get('/slack-mock')->assertSee('Please complete this required field.');

    postJson('/slack-mock/submit', ['as' => 'Dana Reyes', 'fields' => $fields], $headers)->assertNoContent();
    get('/slack-mock')->assertDontSee('<dialog class="modal"', false);
    postJson('/slack-mock/close', ['as' => 'Dana Reyes', 'all' => true], $headers)->assertUnprocessable()->assertJsonPath('message', 'Dana Reyes has no modal open.');
});

it('submits and closes from the command line', function () {
    $options = [['text' => plain('Low'), 'value' => 'low'], ['text' => plain('High'), 'value' => 'high']];
    openModal($this->slack, modalView('Form', [field('name'), field('tags', ['type' => 'checkboxes', 'options' => $options])]));

    artisan('slack-mock:submit', ['--field' => ['name=a=b']])->expectsOutputToContain('Please complete this required field.')->assertFailed();
    artisan('slack-mock:submit', ['--field' => ['tags=low', 'tags=high']])->assertSuccessful();

    $values = end($this->payloads)['view']['state']['values'];
    expect($values['name_block']['name']['value'])->toBe('a=b')
        ->and($values['tags_block']['tags']['selected_options'])->toBe($options);

    artisan('slack-mock:close')->assertFailed();
});
