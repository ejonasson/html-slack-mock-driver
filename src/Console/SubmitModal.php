<?php

namespace Ejonasson\SlackMock\Console;

use Ejonasson\SlackMock\SlackMock;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;

class SubmitModal extends Command
{
    protected $signature = 'slack-mock:submit
        {--field=* : A field and its value, such as reason="Wrong address", or a path for a file; repeat it for more fields or choices}
        {--as= : Whose modal to submit (defaults to the newest one)}';

    protected $description = 'Fill in and submit the open modal in the mock Slack conversation';

    public function handle(SlackMock $slack): int
    {
        $fields = [];

        foreach ($this->option('field') as $field) {
            if (! str_contains($field, '=')) {
                $this->error("Write the field as name=value, not \"{$field}\".");

                return self::FAILURE;
            }

            $fields[Str::before($field, '=')][] = Str::after($field, '=');
        }

        $as = $this->option('as') ?? $slack->modal()['user'] ?? null;

        try {
            $slack->submit($fields, $as);
        } catch (LogicException|RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $modal = $slack->modal($as);

        foreach ($modal['errors'] ?? [] as $block => $error) {
            $this->error("{$block}: {$error}");
        }

        if (($modal['errors'] ?? []) !== []) {
            return self::FAILURE;
        }

        $this->info($modal === null ? 'The app accepted the submission and the modal is closed.' : "The app accepted the submission. Open now: {$modal['title']['text']}");
        $this->line("page: {$slack->htmlPath()}");

        return self::SUCCESS;
    }
}
