<?php

namespace Shelterluv\SlackMock\Console;

use Illuminate\Console\Command;
use Shelterluv\SlackMock\SlackMock;

class ResetConversation extends Command
{
    protected $signature = 'slack-mock:reset';

    protected $description = 'Delete the mock Slack conversation and its page';

    public function handle(SlackMock $slack): int
    {
        $slack->reset();

        $this->info('The mock Slack conversation is empty.');

        return self::SUCCESS;
    }
}
