<?php

namespace Ejonasson\SlackMock\Console;

use Ejonasson\SlackMock\SlackMock;
use Illuminate\Console\Command;
use LogicException;
use RuntimeException;

class ClickAction extends Command
{
    use ReportsResult;

    protected $signature = 'slack-mock:click
        {action : The action_id of a button or menu, or the text on it}
        {--as= : Click as this person}
        {--value=* : The option or person to choose in a menu, or text to search an external menu for; repeat it for a control that takes several}
        {--message= : The ts of the message (defaults to the newest with a matching control)}
        {--block= : The block_id, when several controls in the message match}';

    protected $description = 'Use a button or menu in the mock Slack conversation';

    public function handle(SlackMock $slack): int
    {
        try {
            $slack->click(
                $this->argument('action'),
                as: $this->option('as'),
                message: $this->option('message'),
                value: $this->option('value') ?: null,
                block: $this->option('block'),
            );
        } catch (LogicException|RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('The app handled the click.');
        $this->report($slack, $this->option('as'));

        return self::SUCCESS;
    }
}
