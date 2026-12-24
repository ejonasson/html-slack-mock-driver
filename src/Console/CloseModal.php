<?php

namespace Ejonasson\SlackMock\Console;

use Ejonasson\SlackMock\SlackMock;
use Illuminate\Console\Command;
use LogicException;
use RuntimeException;

class CloseModal extends Command
{
    protected $signature = 'slack-mock:close
        {--as= : Whose modal to close (defaults to the newest one)}
        {--all : Close every view, as the × in the corner does}';

    protected $description = 'Close the open modal in the mock Slack conversation without submitting it';

    public function handle(SlackMock $slack): int
    {
        try {
            $slack->close($this->option('as'), $this->option('all'));
        } catch (LogicException|RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Closed.');

        return self::SUCCESS;
    }
}
