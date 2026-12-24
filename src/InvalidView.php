<?php

namespace Ejonasson\SlackMock;

use InvalidArgumentException;

/**
 * A modal Slack would refuse to show.
 *
 * @internal
 */
class InvalidView extends InvalidArgumentException
{
    /**
     * @param  array<int, string>  $problems
     */
    public function __construct(public readonly array $problems)
    {
        parent::__construct('The modal is not valid: '.implode('; ', $problems).'.');
    }
}
