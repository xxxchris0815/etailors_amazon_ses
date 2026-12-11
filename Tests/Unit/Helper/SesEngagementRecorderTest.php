<?php

declare(strict_types=1);

namespace MauticPlugin\AmazonSesBundle\Tests\Unit\Helper;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\EmailBundle\Model\EmailStatModel;
use Mautic\LeadBundle\Tracker\DeviceTracker;
use Mautic\PageBundle\Model\TrackableModel;
use MauticPlugin\AmazonSesBundle\Helper\SesEngagementClassifier;
use MauticPlugin\AmazonSesBundle\Helper\SesEngagementRecorder;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

class SesEngagementRecorderTest extends TestCase
{
    public function testDisabledSwitchDoesNotTouchTheDatabase(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->never())->method('getConnection');

        $recorder = $this->createRecorder($entityManager, false);
        $recorder->process($this->openEvent('Unlikely'), 'Open', 'sns-1');
    }

    public function testLikelyBotIsClaimedAndNotAppliedToStatistics(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('beginTransaction');
        $connection->expects($this->once())->method('insert');
        $connection->expects($this->once())->method('update')->with(
            $this->isType('string'),
            $this->callback(static function (array $data): bool {
                return 'bot' === $data['skip_reason'] && 0 === $data['recorded'];
            }),
            ['sns_message_id' => 'sns-bot']
        );
        $connection->expects($this->once())->method('commit');

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $entityManager->expects($this->never())->method('getRepository');

        $recorder = $this->createRecorder($entityManager, true);
        $recorder->process($this->openEvent('Likely'), 'Open', 'sns-bot');
    }

    public function testDuplicateSnsMessageIsNotAppliedTwice(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('beginTransaction');
        $connection->expects($this->once())->method('insert')->willThrowException($this->uniqueViolation());
        $connection->expects($this->once())->method('isTransactionActive')->willReturn(true);
        $connection->expects($this->once())->method('rollBack');
        $connection->expects($this->never())->method('commit');
        $connection->expects($this->never())->method('update');

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $entityManager->expects($this->never())->method('getRepository');

        $recorder = $this->createRecorder($entityManager, true);
        $recorder->process($this->openEvent('Unlikely'), 'Open', 'sns-duplicate');
    }

    public function testSameSesOpenFromAnotherSnsMessageIsStoredAsDuplicateAndNotCounted(): void
    {
        $event     = $this->openEvent('Unlikely');
        $eventKey  = SesEngagementClassifier::eventKey('Open', $event);
        $inserts   = [];
        $seenEvent = false;
        $stats     = $this->createMock(EmailStatModel::class);
        $stats->expects($this->once())->method('getRepository');

        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturnCallback(function (string $sql) use (&$seenEvent) {
            if (str_contains($sql, 'sns_message_id')) {
                return false;
            }

            if ($seenEvent) {
                return '1';
            }

            $seenEvent = true;

            return false;
        });
        $connection->expects($this->exactly(2))->method('beginTransaction');
        $connection->expects($this->exactly(2))->method('insert')->willReturnCallback(
            function (string $table, array $data) use (&$inserts): int {
                $inserts[] = $data;

                return 1;
            }
        );
        $connection->expects($this->once())->method('update')->with(
            $this->isType('string'),
            $this->callback(static function (array $data): bool {
                return 'no_email_id' === $data['skip_reason'] && 0 === $data['recorded'];
            })
        );
        $connection->expects($this->exactly(2))->method('commit');

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $entityManager->expects($this->never())->method('getRepository');

        $recorder = $this->createRecorder($entityManager, true, $stats);
        $recorder->process($event, 'Open', 'sns-open-1');
        $recorder->process($event, 'Open', 'sns-open-2');

        $this->assertSame($eventKey, $inserts[0]['event_key']);
        $this->assertSame('sns-open-1', $inserts[0]['sns_message_id']);
        $this->assertArrayNotHasKey('skip_reason', $inserts[0]);
        $this->assertNull($inserts[1]['event_key']);
        $this->assertSame('duplicate', $inserts[1]['skip_reason']);
        $this->assertSame(0, $inserts[1]['recorded']);
        $this->assertSame('sns-open-2', $inserts[1]['sns_message_id']);
        $this->assertSame('ses-1', $inserts[1]['ses_mail_message_id']);
    }

    public function testRepeatedSesClickDoesNotCreateAnotherPageHit(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturnCallback(static function (string $sql) {
            return str_contains($sql, 'event_key') ? '1' : false;
        });
        $connection->expects($this->once())->method('beginTransaction');
        $connection->expects($this->once())->method('insert')->with(
            $this->isType('string'),
            $this->callback(static function (array $data): bool {
                return 'duplicate' === $data['skip_reason']
                    && 0 === $data['recorded']
                    && null === $data['event_key']
                    && 'Click' === $data['event_type']
                    && 'sns-click-2' === $data['sns_message_id'];
            })
        );
        $connection->expects($this->once())->method('commit');
        $connection->expects($this->never())->method('update');

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $entityManager->expects($this->never())->method('getRepository');

        $stats = $this->createMock(EmailStatModel::class);
        $stats->expects($this->never())->method('getRepository');
        $trackable = $this->createMock(TrackableModel::class);
        $trackable->expects($this->never())->method('getTrackableByUrl');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info')->with(
            'SES engagement event skipped.',
            $this->callback(static fn (array $context): bool => 'duplicate' === ($context['reason'] ?? null))
        );

        $recorder = $this->createRecorder($entityManager, true, $stats, $trackable, $logger);
        $recorder->process($this->clickEvent(), 'Click', 'sns-click-2');
    }

    public function testConcurrentEventKeyCollisionIsStoredAsDuplicate(): void
    {
        $eventKeyChecks = 0;
        $inserts        = [];
        $connection     = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturnCallback(function (string $sql) use (&$eventKeyChecks) {
            if (str_contains($sql, 'sns_message_id')) {
                return false;
            }

            ++$eventKeyChecks;

            return $eventKeyChecks >= 2 ? '1' : false;
        });
        $connection->expects($this->exactly(2))->method('beginTransaction');
        $connection->expects($this->exactly(2))->method('insert')->willReturnCallback(
            function (string $table, array $data) use (&$inserts): int {
                $inserts[] = $data;
                if (1 === count($inserts)) {
                    throw $this->uniqueViolation();
                }

                return 1;
            }
        );
        $connection->expects($this->once())->method('isTransactionActive')->willReturn(true);
        $connection->expects($this->once())->method('rollBack');
        $connection->expects($this->never())->method('update');
        $connection->expects($this->once())->method('commit');

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $entityManager->expects($this->never())->method('getRepository');

        $stats = $this->createMock(EmailStatModel::class);
        $stats->expects($this->never())->method('getRepository');

        $recorder = $this->createRecorder($entityManager, true, $stats);
        $recorder->process($this->openEvent('Unlikely'), 'Open', 'sns-race');

        $this->assertNotSame('', (string) $inserts[0]['event_key']);
        $this->assertNull($inserts[1]['event_key']);
        $this->assertSame('duplicate', $inserts[1]['skip_reason']);
        $this->assertSame(0, $inserts[1]['recorded']);
    }

    private function createRecorder(
        EntityManagerInterface $entityManager,
        bool $enabled,
        ?EmailStatModel $emailStatModel = null,
        ?TrackableModel $trackableModel = null,
        ?LoggerInterface $logger = null,
    ): SesEngagementRecorder {
        return new SesEngagementRecorder(
            new class($enabled) extends CoreParametersHelper {
                public function __construct(private bool $enabled)
                {
                }

                public function get($name, $default = null)
                {
                    return 'amazon_ses_engagement_enabled' === $name ? $this->enabled : $default;
                }
            },
            $entityManager,
            $emailStatModel ?? $this->createMock(EmailStatModel::class),
            $trackableModel ?? $this->createMock(TrackableModel::class),
            $this->createMock(DeviceTracker::class),
            $this->createMock(EventDispatcherInterface::class),
            $logger ?? new NullLogger()
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function openEvent(string $bot): array
    {
        return [
            'eventType' => 'Open',
            'mail'      => ['messageId' => 'ses-1'],
            'open'      => [
                'timestamp'   => '2026-12-11T00:00:00.000Z',
                'isBotEvent'  => $bot,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function clickEvent(): array
    {
        return [
            'eventType' => 'Click',
            'mail'      => ['messageId' => 'ses-1'],
            'click'     => [
                'timestamp'  => '2026-12-11T00:00:05.000Z',
                'isBotEvent' => 'Unlikely',
                'link'       => 'https://example.test/story',
            ],
        ];
    }

    private function uniqueViolation(): UniqueConstraintViolationException
    {
        $reflection = new \ReflectionClass(UniqueConstraintViolationException::class);
        $exception  = $reflection->newInstanceWithoutConstructor();
        $previous   = new \ReflectionProperty(\Exception::class, 'message');
        $previous->setValue($exception, 'duplicate sns_message_id');

        return $exception;
    }
}
