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
use MauticPlugin\AmazonSesBundle\Helper\SesEngagementRecorder;
use PHPUnit\Framework\TestCase;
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

    private function createRecorder(EntityManagerInterface $entityManager, bool $enabled): SesEngagementRecorder
    {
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
            $this->createMock(EmailStatModel::class),
            $this->createMock(TrackableModel::class),
            $this->createMock(DeviceTracker::class),
            $this->createMock(EventDispatcherInterface::class),
            new NullLogger()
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

    private function uniqueViolation(): UniqueConstraintViolationException
    {
        $reflection = new \ReflectionClass(UniqueConstraintViolationException::class);
        $exception  = $reflection->newInstanceWithoutConstructor();
        $previous   = new \ReflectionProperty(\Exception::class, 'message');
        $previous->setValue($exception, 'duplicate sns_message_id');

        return $exception;
    }
}
