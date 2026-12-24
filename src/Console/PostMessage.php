<?php

namespace Shelterluv\SlackMock\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use Shelterluv\SlackMock\SlackMock;

class PostMessage extends Command
{
    protected $signature = 'slack-mock:post
        {text? : The message, in Slack mrkdwn}
        {--as= : Post as this person instead of as the app}
        {--thread= : Reply to the message with this ts, or to the "latest" thread}
        {--channel= : Channel for a new message (defaults to the bot\'s default channel)}
        {--blocks= : Path to a Block Kit Builder JSON file}';

    protected $description = 'Add a message or thread reply to the mock Slack conversation';

    public function handle(SlackMock $slack): int
    {
        $thread = $this->option('thread') === 'latest' ? $slack->latestThread() : $this->option('thread');

        if ($this->option('thread') === 'latest' && $thread === null) {
            $this->error('The mock conversation has no messages to reply to.');

            return self::FAILURE;
        }

        try {
            $message = $slack->post(
                text: (string) $this->argument('text'),
                as: $this->option('as'),
                thread: $thread,
                channel: $this->option('channel'),
                blocks: $this->option('blocks') ? File::json($this->option('blocks'), JSON_THROW_ON_ERROR)['blocks'] : [],
            );
        } catch (InvalidArgumentException $exception) {
            $this->error("The mock rejected the message: {$exception->getMessage()}");

            return self::FAILURE;
        }

        $this->line("ts: {$message['ts']}");
        $this->line("page: {$slack->htmlPath()}");

        return self::SUCCESS;
    }
}
