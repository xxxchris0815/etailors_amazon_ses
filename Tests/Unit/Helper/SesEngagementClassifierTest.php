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

    public function testEventKeyIdentifiesTheSesEventRatherThanTheSnsDelivery(): void
    {
        $open = [
            'mail' => ['messageId' => 'ses-1'],
            'open' => ['timestamp' => '2026-12-11T00:00:00.000Z', 'link' => 'https://ignored.example/open'],
        ];
        $openKey = SesEngagementClassifier::eventKey('Open', $open);

        $this->assertIsString($openKey);
        $this->assertSame(64, strlen($openKey));
        $this->assertSame($openKey, SesEngagementClassifier::eventKey('Open', $open));

        $later = $open;
        $later['open']['timestamp'] = '2026-12-11T00:00:01.000Z';
        $this->assertNotSame($openKey, SesEngagementClassifier::eventKey('Open', $later));

        $otherMessage = $open;
        $otherMessage['mail']['messageId'] = 'ses-2';
        $this->assertNotSame($openKey, SesEngagementClassifier::eventKey('Open', $otherMessage));

        $click = [
            'mail'  => ['messageId' => 'ses-1'],
            'click' => [
                'timestamp' => '2026-12-11T00:00:00.000Z',
                'link'      => ' https://example.test/story ',
            ],
        ];
        $clickKey = SesEngagementClassifier::eventKey('Click', $click);
        $this->assertIsString($clickKey);
        $this->assertNotSame($openKey, $clickKey);
        $this->assertSame($clickKey, SesEngagementClassifier::eventKey('Click', [
            'mail'  => ['messageId' => 'ses-1'],
            'click' => [
                'timestamp' => '2026-12-11T00:00:00.000Z',
                'link'      => 'https://example.test/story',
            ],
        ]));

        $otherLink = $click;
        $otherLink['click']['link'] = 'https://example.test/other';
        $this->assertNotSame($clickKey, SesEngagementClassifier::eventKey('Click', $otherLink));

        $this->assertNull(SesEngagementClassifier::eventKey('Open', [
            'mail' => ['messageId' => 'ses-1'],
            'open' => [],
        ]));
        $this->assertNull(SesEngagementClassifier::eventKey('Click', [
            'click' => ['timestamp' => '2026-12-11T00:00:00.000Z', 'link' => 'https://example.test/story'],
        ]));
    }
}
