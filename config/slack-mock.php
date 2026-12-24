<?php

return [
    // "mock" keeps every message on this machine and renders it as a page. Production ignores it.
    'driver' => env('SLACK_DRIVER'),

    // Holds messages.jsonl and the rendered index.html.
    'path' => storage_path('app/slack-mock'),
];
