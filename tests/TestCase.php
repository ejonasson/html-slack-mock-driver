<?php

namespace Ejonasson\SlackMock\Tests;

use Ejonasson\SlackMock\SlackMockServiceProvider;
use Illuminate\Notifications\SlackChannelServiceProvider;
use Orchestra\Testbench\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function getPackageProviders($app): array
    {
        return [SlackChannelServiceProvider::class, SlackMockServiceProvider::class];
    }
}
