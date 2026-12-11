<?php

declare(strict_types=1);

namespace MauticPlugin\AmazonSesBundle\Tests\Unit\Helper;

use MauticPlugin\AmazonSesBundle\Helper\TrackingPixelStripper;
use PHPUnit\Framework\TestCase;

class TrackingPixelStripperTest extends TestCase
{
    public function testRemovesOnlyTheMauticTrackingPixel(): void
    {
        $html = '<p>Hello</p>'
            .'<img height="1" width="1" src="https://mailings.example/email/abc123.gif" alt="" />'
            .'<img src="https://cdn.example/photos/cover.gif" alt="cover">'
            .'<img src="https://mailings.example/email/logo.png" alt="logo">';

        $stripped = TrackingPixelStripper::strip($html);

        $this->assertStringNotContainsString('abc123.gif', $stripped);
        $this->assertStringContainsString('cover.gif', $stripped);
        $this->assertStringContainsString('logo.png', $stripped);
        $this->assertStringContainsString('Hello', $stripped);
    }
}
