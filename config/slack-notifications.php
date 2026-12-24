<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Slack Driver
    |--------------------------------------------------------------------------
    |
    | How Slack notifications are delivered. "slack" sends them to Slack.
    | "html" sends nothing and renders the conversation as an HTML page.
    | Production always uses "slack", so alerts there are never lost.
    |
    | Supported: "slack", "html"
    |
    */

    'driver' => env('SLACK_DRIVER', 'slack'),

    /*
    |--------------------------------------------------------------------------
    | HTML Driver
    |--------------------------------------------------------------------------
    |
    | The directory that holds the rendered page, index.html, and the log of
    | messages it is built from.
    |
    */

    'html' => [
        'path' => env('SLACK_HTML_PATH', storage_path('app/slack-mock')),
    ],

];
