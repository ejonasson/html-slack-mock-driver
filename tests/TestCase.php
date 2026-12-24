<?php

namespace Shelterluv\SlackMock\Tests;

use Illuminate\Notifications\SlackChannelServiceProvider;
use Orchestra\Testbench\TestCase as BaseTestCase;
use Shelterluv\SlackMock\SlackMockServiceProvider;

abstract class TestCase extends BaseTestCase
{
    protected function getPackageProviders($app): array
    {
        return [SlackChannelServiceProvider::class, SlackMockServiceProvider::class];
    }
}
