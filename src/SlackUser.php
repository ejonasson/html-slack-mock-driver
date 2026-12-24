<?php

namespace Ejonasson\SlackMock;

/**
 * The mock knows people by name, but Slack's payloads carry IDs. A made-up ID holds the
 * name in hex, so an app that echoes it back in a mention or a message can be read.
 *
 * @internal
 */
class SlackUser
{
    private const string PREFIX = 'UMOCK';

    public static function id(string $name): string
    {
        return preg_match('/^[UW](?=.*\d)[A-Z0-9]+$/', $name) === 1
            ? $name
            : self::PREFIX.strtoupper(bin2hex($name));
    }

    public static function name(string $id): string
    {
        return preg_match('/^'.self::PREFIX.'((?:[0-9A-F]{2})+)$/', $id, $match) === 1
            ? (string) hex2bin($match[1])
            : $id;
    }
}
