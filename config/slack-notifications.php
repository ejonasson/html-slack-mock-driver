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
    | Clicks on buttons and menus go to the interactivity path: the route in
    | your app that Slack's "Request URL" points to. They are signed with the
    | signing secret, which must match the one your route checks.
    |
    */

    'html' => [
        'path' => env('SLACK_HTML_PATH', storage_path('app/slack-mock')),
        'interactivity_path' => env('SLACK_INTERACTIVITY_PATH'),
        'signing_secret' => env('SLACK_SIGNING_SECRET'),
    ],

];
