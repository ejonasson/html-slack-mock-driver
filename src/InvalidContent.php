<?php

namespace Ejonasson\SlackMock;

use InvalidArgumentException;

/**
 * A modal or message Slack would refuse to show.
 *
 * @internal
 */
class InvalidContent extends InvalidArgumentException
{
    /**
     * @param  array<int, string>  $problems
     * @param  string  $error  The code Slack answers with
     */
    public function __construct(public readonly array $problems, public readonly string $error = 'invalid_arguments')
    {
        parent::__construct('Slack would refuse this: '.implode('; ', $problems).'.');
    }
}
