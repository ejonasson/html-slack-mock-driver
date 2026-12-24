<?php

namespace Ejonasson\SlackMock\Console;

use Ejonasson\SlackMock\SlackMock;
use Illuminate\Console\Command;
use LogicException;
use RuntimeException;

class RunCommand extends Command
{
    use ReportsResult;

    protected $signature = 'slack-mock:command
        {input : The slash command and its text, such as "/deploy api"}
        {--as= : Type it as this person}
        {--channel= : The channel to type it in}';

    protected $description = 'Run a slash command in the mock Slack conversation';

    public function handle(SlackMock $slack): int
    {
        try {
            $slack->command($this->argument('input'), as: $this->option('as'), channel: $this->option('channel'));
        } catch (LogicException|RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('The app handled the command.');
        $this->report($slack, $this->option('as'));

        return self::SUCCESS;
    }
}
