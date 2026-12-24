<?php

namespace Ejonasson\SlackMock\Console;

use Ejonasson\SlackMock\Control;
use Ejonasson\SlackMock\SlackMock;

/** @internal */
trait ReportsResult
{
    /**
     * Prints the modal that is open now, if any, and where the page is.
     */
    private function report(SlackMock $slack, ?string $as): void
    {
        $modal = $slack->modal($as);

        if ($modal !== null) {
            $this->line("modal: {$modal['title']['text']}");
            $this->line('fields: '.Control::all($modal['blocks'])->filter->hasState()->map(fn (Control $control): string => $control->actionId)->implode(', '));
        }

        $this->line("page: {$slack->htmlPath()}");
    }
}
