<?php

declare(strict_types=1);

namespace MauticPlugin\AmazonSesBundle\Tests\Unit\Helper;

use MauticPlugin\AmazonSesBundle\Helper\SesEngagementClassifier;
use PHPUnit\Framework\TestCase;

class SesEngagementClassifierTest extends TestCase
{
    public function testOnlyUnlikelyEventsAreHuman(): void
    {
        $this->assertTrue(SesEngagementClassifier::isHuman(['isBotEvent' => 'Unlikely']));
        $this->assertFalse(SesEngagementClassifier::isHuman(['isBotEvent' => 'Likely']));
        $this->assertFalse(SesEngagementClassifier::isHuman([]));
    }

    public function testClassifiesUnsubscribeAndBrowserLinksAsNonContent(): void
    {
        $this->assertSame('unsubscribe', SesEngagementClassifier::linkKind('https://mailings.example/email/unsubscribe/abc123'));
        $this->assertSame('unsubscribe', SesEngagementClassifier::linkKind('mailto:unsubscribe@example.com'));
        $this->assertSame('webview', SesEngagementClassifier::linkKind('https://mailings.example/email/view/abc123'));
        $this->assertSame('pixel', SesEngagementClassifier::linkKind('https://mailings.example/email/abc123.gif'));
        $this->assertSame('content', SesEngagementClassifier::linkKind('https://example.test/story?id=1'));
    }

    public function testReadsTheTrackingHashFromListUnsubscribe(): void
    {
        $hash = SesEngagementClassifier::trackingHash([
            'headers' => [
                ['name' => 'List-Unsubscribe', 'value' => '<https://mailings.example/email/unsubscribe/trackhash1>'],
            ],
        ]);

        $this->assertSame('trackhash1', $hash);
    }

    public function testReadsTheFirstDestinationWithoutDisplayName(): void
    {
        $this->assertSame('person@example.com', SesEngagementClassifier::recipient([
            'destination' => ['Person <person@example.com>'],
        ]));
    }

    public function testKeepsAShortSnsMessageIdAndDerivesAKeyOtherwise(): void
    {
        $event = [
            'mail' => ['messageId' => 'ses-1', 'destination' => ['person@example.com']],
            'open' => ['timestamp' => '2026-12-11T00:00:00.000Z'],
        ];

        $this->assertSame('sns-message-1', SesEngagementClassifier::dedupKey('sns-message-1', 'Open', $event));

        $derived = SesEngagementClassifier::dedupKey('', 'Open', $event);
        $this->assertSame(64, strlen($derived));
        $this->assertSame($derived, SesEngagementClassifier::dedupKey('', 'Open', $event));
    }
}
