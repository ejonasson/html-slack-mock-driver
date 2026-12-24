<?php

use Dom\Element;
use Dom\HTMLDocument;
use Ejonasson\SlackMock\SlackMock;
use Ejonasson\SlackMock\Tests\TestCase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

uses(TestCase::class)->in(__DIR__);

/**
 * @return array<int, Element>
 */
function slackElements(SlackMock $slack, string $selector): array
{
    return iterator_to_array(HTMLDocument::createFromString(File::get($slack->htmlPath()))->querySelectorAll($selector));
}

/**
 * @return array<int, string>
 */
function slackTexts(SlackMock $slack, string $selector): array
{
    return array_map(fn (Element $element): string => Str::squish((string) $element->textContent), slackElements($slack, $selector));
}
