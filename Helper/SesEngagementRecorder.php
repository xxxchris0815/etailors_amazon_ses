<?php

declare(strict_types=1);

namespace MauticPlugin\AmazonSesBundle\Helper;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Entity\IpAddress;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\EmailBundle\EmailEvents;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\EmailRepository;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Entity\StatDevice;
use Mautic\EmailBundle\Event\EmailOpenEvent;
use Mautic\EmailBundle\Model\EmailStatModel;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadDevice;
use Mautic\LeadBundle\Entity\LeadRepository;
use Mautic\LeadBundle\Tracker\DeviceTracker;
use Mautic\PageBundle\Entity\Hit;
use Mautic\PageBundle\Entity\HitRepository;
use Mautic\PageBundle\Entity\RedirectRepository;
use Mautic\PageBundle\Entity\TrackableRepository;
use Mautic\PageBundle\Model\TrackableModel;
use MauticPlugin\AmazonSesBundle\Entity\SesEngagementEvent;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Writes SES opens and clicks through Mautic's email and page models.
 *
 * hitEmail() and hitPage() read the IP and user agent from the current HTTP
 * request. On an SNS callback that request belongs to Amazon, so those methods
 * would drop or mis-attribute the event. This recorder stores the recipient
 * values from the SES payload and uses the same repositories those methods use.
 */
final class SesEngagementRecorder implements SesEngagementProcessor
{
    public function __construct(
        private CoreParametersHelper $coreParametersHelper,
        private EntityManagerInterface $entityManager,
        private EmailStatModel $emailStatModel,
        private TrackableModel $trackableModel,
        private DeviceTracker $deviceTracker,
        private EventDispatcherInterface $dispatcher,
        private LoggerInterface $logger,
    ) {
    }

    public function process(array $event, string $eventType, string $snsMessageId): void
    {
        if (!in_array($eventType, ['Open', 'Click'], true)) {
            return;
        }

        if (!$this->isEnabled()) {
            $this->logger->info('SES engagement event ignored because storage is switched off.', [
                'event_type' => $eventType,
            ]);

            return;
        }

        $detail       = SesEngagementClassifier::detail($event, $eventType);
        $when         = SesEngagementClassifier::occurredAt($detail);
        $key          = SesEngagementClassifier::dedupKey($snsMessageId, $eventType, $event);
        $eventKey     = SesEngagementClassifier::eventKey($eventType, $event);
        $sesMessageId = SesEngagementClassifier::sesMessageId($event);
        $pendingOpen  = null;

        $stored = $this->store($key, $eventType, $sesMessageId, $eventKey, $event, function () use ($event, $eventType, $detail, $when, &$pendingOpen): array {
            if (!$when instanceof \DateTimeImmutable) {
                return $this->skipped(null, null, 'incomplete');
            }

            $emailId = MauticEmailId::fromSesNotification($event);
            if (!SesEngagementClassifier::isHuman($detail)) {
                return $this->skipped($emailId, null, 'bot');
            }

            $mail      = is_array($event['mail'] ?? null) ? $event['mail'] : [];
            $recipient = SesEngagementClassifier::recipient($mail);
            $found     = $this->findStat($mail, $emailId, $recipient, $when);
            if (!$found instanceof Stat) {
                return $this->skipped($emailId, null, $found);
            }

            $statId = null !== $found->getId() ? (int) $found->getId() : null;
            $foundEmailId = $found->getEmail()?->getId();
            $resolvedEmailId = null !== $foundEmailId ? (int) $foundEmailId : $emailId;

            if ('Click' === $eventType) {
                return $this->storeClick($found, $detail, $when, $resolvedEmailId, $statId);
            }

            $firstTime = $this->recordOpen(
                $found,
                $when,
                SesEngagementClassifier::ip($detail),
                SesEngagementClassifier::userAgent($detail),
                false
            );
            $pendingOpen = [
                'stat'  => $found,
                'first' => $firstTime,
                'agent' => SesEngagementClassifier::userAgent($detail) ?? '',
            ];

            return $this->recorded($found);
        });

        if ($stored && is_array($pendingOpen)) {
            $this->dispatchOpened($pendingOpen['stat'], $pendingOpen['first'], $pendingOpen['agent']);
        }
    }

    /**
     * @param array<string, mixed> $detail
     *
     * @return array{email_id: ?int, stat_id: ?int, recorded: bool, skip_reason: ?string}
     */
    private function storeClick(Stat $stat, array $detail, \DateTimeImmutable $when, ?int $emailId, ?int $statId): array
    {
        $link = SesEngagementClassifier::link($detail);
        if (null === $link) {
            return $this->skipped($emailId, $statId, 'incomplete');
        }

        $kind = SesEngagementClassifier::linkKind($link);
        if ('content' !== $kind) {
            return $this->skipped($emailId, $statId, $kind);
        }

        $lead  = $stat->getLead();
        $email = $stat->getEmail();
        if (!$lead instanceof Lead || !$lead->getId() || !$email instanceof Email || !$email->getId()) {
            return $this->skipped($emailId, $statId, 'no_lead');
        }

        $this->recordClick(
            $stat,
            $link,
            $when,
            SesEngagementClassifier::ip($detail),
            SesEngagementClassifier::userAgent($detail)
        );

        return $this->recorded($stat);
    }

    /**
     * @param array<string, mixed> $event
     * @param callable(): array{email_id: ?int, stat_id: ?int, recorded: bool, skip_reason: ?string} $work
     */
    private function store(string $key, string $eventType, ?string $sesMessageId, ?string $eventKey, array $event, callable $work): bool
    {
        if (null !== $eventKey && $this->claimExists('event_key', $eventKey)) {
            if ($this->claimExists('sns_message_id', $key)) {
                $this->logger->info('SES engagement event was already handled.', [
                    'event_type' => $eventType,
                ]);

                return false;
            }

            return $this->storeSkippedDuplicate($key, $eventType, $sesMessageId, $event);
        }

        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $connection->insert($this->tableName(), [
                'sns_message_id'      => $key,
                'event_key'           => $eventKey,
                'event_type'          => substr($eventType, 0, 16),
                'ses_mail_message_id' => $sesMessageId,
                'recorded'            => 0,
                'date_added'          => gmdate('Y-m-d H:i:s'),
            ]);

            $outcome = $work();
            $connection->update($this->tableName(), [
                'email_id'    => $outcome['email_id'],
                'stat_id'     => $outcome['stat_id'],
                'recorded'    => $outcome['recorded'] ? 1 : 0,
                'skip_reason' => $outcome['skip_reason'],
            ], [
                'sns_message_id' => $key,
            ]);
            $connection->commit();

            return true;
        } catch (UniqueConstraintViolationException) {
            $this->rollBack($connection);
            if ($this->claimExists('sns_message_id', $key)) {
                $this->logger->info('SES engagement event was already handled.', [
                    'event_type' => $eventType,
                ]);

                return false;
            }

            if (null !== $eventKey && $this->claimExists('event_key', $eventKey)) {
                return $this->storeSkippedDuplicate($key, $eventType, $sesMessageId, $event);
            }

            $this->logger->info('SES engagement event was already handled.', [
                'event_type' => $eventType,
            ]);

            return false;
        } catch (\Throwable $exception) {
            $this->rollBack($connection);

            throw $exception;
        }
    }

    /**
     * The canonical row already holds this SES event. Keep the second SNS
     * delivery, but do not apply it to Mautic statistics.
     *
     * event_key stays null so the unique index still belongs to the row that
     * was allowed to update open and click counts.
     *
     * @param array<string, mixed> $event
     */
    private function storeSkippedDuplicate(string $key, string $eventType, ?string $sesMessageId, array $event): bool
    {
        $emailId    = MauticEmailId::fromSesNotification($event);
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $connection->insert($this->tableName(), [
                'sns_message_id'      => $key,
                'event_key'           => null,
                'event_type'          => substr($eventType, 0, 16),
                'ses_mail_message_id' => $sesMessageId,
                'email_id'            => $emailId,
                'recorded'            => 0,
                'skip_reason'         => 'duplicate',
                'date_added'          => gmdate('Y-m-d H:i:s'),
            ]);
            $connection->commit();
            $this->logger->info('SES engagement event skipped.', [
                'reason'   => 'duplicate',
                'email_id' => $emailId,
                'stat_id'  => null,
            ]);

            return true;
        } catch (UniqueConstraintViolationException) {
            $this->rollBack($connection);
            $this->logger->info('SES engagement event was already handled.', [
                'event_type' => $eventType,
            ]);

            return false;
        } catch (\Throwable $exception) {
            $this->rollBack($connection);

            throw $exception;
        }
    }

    private function claimExists(string $column, string $value): bool
    {
        if (!in_array($column, ['sns_message_id', 'event_key'], true)) {
            throw new \InvalidArgumentException('Unexpected engagement claim column.');
        }

        $found = $this->entityManager->getConnection()->fetchOne(
            sprintf('SELECT 1 FROM %s WHERE %s = ? LIMIT 1', $this->tableName(), $column),
            [$value]
        );

        return false !== $found && null !== $found;
    }

    /**
     * @param array<string, mixed> $mail
     */
    private function findStat(array $mail, ?int $emailId, ?string $recipient, \DateTimeImmutable $when): Stat|string
    {
        $repository = $this->emailStatModel->getRepository();
        $hash       = SesEngagementClassifier::trackingHash($mail);

        if (null !== $hash) {
            $stat = $repository->getEmailStatus($hash);
            if (!$stat instanceof Stat) {
                return 'no_stat';
            }

            if (null !== $emailId) {
                $statEmailId = $stat->getEmail()?->getId();
                if (null === $statEmailId || (int) $statEmailId !== $emailId) {
                    return 'email_mismatch';
                }
            }

            if (null !== $recipient && strtolower((string) $stat->getEmailAddress()) !== $recipient) {
                return 'recipient_mismatch';
            }

            return $stat;
        }

        if (null === $emailId) {
            return 'no_email_id';
        }

        if (null === $recipient) {
            return 'no_recipient';
        }

        $cutoff = \DateTime::createFromInterface($when)->modify('+2 minutes');
        $stat   = $repository->createQueryBuilder('s')
            ->where('IDENTITY(s.email) = :emailId')
            ->andWhere('LOWER(s.emailAddress) = :address')
            ->andWhere('s.dateSent IS NOT NULL')
            ->andWhere('s.dateSent <= :cutoff')
            ->setParameter('emailId', $emailId)
            ->setParameter('address', $recipient)
            ->setParameter('cutoff', $cutoff)
            ->orderBy('s.dateSent', 'DESC')
            ->addOrderBy('s.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $stat instanceof Stat ? $stat : 'no_stat';
    }

    private function recordOpen(Stat $stat, \DateTimeImmutable $when, ?string $ip, ?string $userAgent, bool $viaBrowser): bool
    {
        $openedAt  = $this->mutable($when);
        $email     = $stat->getEmail();
        $lead      = $stat->getLead();
        $firstTime = !$stat->getIsRead();

        // incrementRead checks the database row. It has to run before any ORM
        // flush, because flushing is_read = 1 first makes the counter stay put.
        if ($firstTime && $email instanceof Email && $email->getId() && $lead instanceof Lead && $stat->getId()) {
            $emailRepository = $this->entityManager->getRepository(Email::class);
            if ($emailRepository instanceof EmailRepository) {
                $emailRepository->incrementRead((int) $email->getId(), (string) $stat->getId(), $email->isVariant());
            }
        }

        if ($firstTime) {
            $stat->setIsRead(true);
            $stat->setDateRead($openedAt);
        }

        $stat->setLastOpened($openedAt);
        if ($viaBrowser) {
            $stat->setViewedInBrowser(true);
        }

        $stat->addOpenDetails([
            'datetime'  => $this->utcString($openedAt),
            'useragent' => null !== $userAgent ? substr($userAgent, 0, 512) : '',
            'inBrowser' => $viaBrowser,
        ]);

        $ipAddress = $this->resolveIp($ip);
        if ($ipAddress instanceof IpAddress) {
            $stat->setIpAddress($ipAddress);
        }

        $this->emailStatModel->saveEntity($stat);

        if ($lead instanceof Lead && $lead->getId()) {
            $this->recordDevice($stat, $lead, $userAgent ?? '', $ipAddress, $openedAt);
            $this->touchLead($lead, $openedAt);
        }

        return $firstTime;
    }

    private function recordClick(Stat $stat, string $url, \DateTimeImmutable $when, ?string $ip, ?string $userAgent): void
    {
        $email = $stat->getEmail();
        $lead  = $stat->getLead();
        if (!$email instanceof Email || !$email->getId() || !$lead instanceof Lead || !$lead->getId()) {
            return;
        }

        $trackable = $this->trackableModel->getTrackableByUrl($url, 'email', (int) $email->getId());
        $redirect  = $trackable?->getRedirect();
        if (null === $trackable || null === $redirect || !$redirect->getId()) {
            throw new \RuntimeException('SES click could not be attached to a Mautic trackable.');
        }

        $trackingId = bin2hex(random_bytes(16));
        $device     = null;
        if (null !== $userAgent && '' !== $userAgent) {
            $device = $this->deviceTracker->createDeviceFromUserAgent($lead, $userAgent);
            $deviceTrackingId = $device->getTrackingId();
            if (is_string($deviceTrackingId) && '' !== $deviceTrackingId) {
                $trackingId = substr($deviceTrackingId, 0, 255);
            }
        }

        $hitRepository = $this->entityManager->getRepository(Hit::class);
        $isUnique      = $hitRepository instanceof HitRepository
            ? $hitRepository->isUniquePageHit($redirect, $trackingId, $lead)
            : true;

        $hit = new Hit();
        $hit->setDateHit($this->mutable($when));
        $hit->setCode(200);
        $hit->setUrl($url);
        $hit->setQuery(['page_url' => $url]);
        $hit->setLead($lead);
        $hit->setRedirect($redirect);
        $hit->setEmail($email);
        $hit->setSource('email');
        $hit->setSourceId((int) $email->getId());
        $hit->setTrackingId($trackingId);
        if (null !== $userAgent && '' !== $userAgent) {
            $hit->setUserAgent($userAgent);
        }
        if ($device instanceof LeadDevice) {
            $hit->setDeviceStat($device);
        }

        $ipAddress = $this->resolveIp($ip);
        if ($ipAddress instanceof IpAddress) {
            $hit->setIpAddress($ipAddress);
        }

        $this->entityManager->persist($hit);

        $redirectRepository = $this->entityManager->getRepository($redirect::class);
        if ($redirectRepository instanceof RedirectRepository) {
            $redirectRepository->upHitCount($redirect->getId(), 1, $isUnique);
        }

        $trackableRepository = $this->entityManager->getRepository($trackable::class);
        if ($trackableRepository instanceof TrackableRepository) {
            $trackableRepository->upHitCount($redirect->getId(), 'email', (int) $email->getId(), 1, $isUnique);
        }

        $this->entityManager->flush();
        $this->touchLead($lead, $this->mutable($when));
    }

    private function recordDevice(Stat $stat, Lead $lead, string $userAgent, ?IpAddress $ipAddress, \DateTime $when): void
    {
        $trackedDevice = $this->deviceTracker->createDeviceFromUserAgent($lead, $userAgent);
        if ($trackedDevice->getId()) {
            $reloaded = $this->entityManager->find(LeadDevice::class, $trackedDevice->getId());
            if ($reloaded instanceof LeadDevice) {
                $trackedDevice = $reloaded;
            }
        }

        $deviceStat = new StatDevice();
        $deviceStat->setDevice($trackedDevice);
        $deviceStat->setDateOpened($this->utcString($when));
        $deviceStat->setStat($stat);
        if ($ipAddress instanceof IpAddress) {
            $deviceStat->setIpAddress($ipAddress);
        }

        $this->entityManager->persist($deviceStat);
        $this->entityManager->flush();
    }

    private function resolveIp(?string $ip): ?IpAddress
    {
        if (null === $ip) {
            return null;
        }

        $existing = $this->entityManager->getRepository(IpAddress::class)->findOneBy(['ipAddress' => $ip]);
        if ($existing instanceof IpAddress) {
            return $existing;
        }

        $created = new IpAddress($ip);
        $this->entityManager->persist($created);
        $this->entityManager->flush();

        return $created;
    }

    private function touchLead(Lead $lead, \DateTimeInterface $when): void
    {
        $leadId = $lead->getId();
        if (!$leadId) {
            return;
        }

        $lastActive = $lead->getLastActive();
        if ($lastActive instanceof \DateTimeInterface && $lastActive >= $when) {
            return;
        }

        $repository = $this->entityManager->getRepository(Lead::class);
        if ($repository instanceof LeadRepository) {
            $repository->updateLastActive($leadId, $when);
        }
    }

    private function dispatchOpened(Stat $stat, bool $firstTime, string $userAgent): void
    {
        try {
            if (!$this->dispatcher->hasListeners(EmailEvents::EMAIL_ON_OPEN)) {
                return;
            }

            $request = Request::create('/', 'GET', [], [], [], ['HTTP_USER_AGENT' => $userAgent]);
            $this->dispatcher->dispatch(new EmailOpenEvent($stat, $request, $firstTime), EmailEvents::EMAIL_ON_OPEN);
        } catch (\Throwable $exception) {
            $this->logger->error('SES open was stored, but an open listener failed.', [
                'exception' => $exception::class,
            ]);
        }
    }

    /**
     * @return array{email_id: ?int, stat_id: ?int, recorded: bool, skip_reason: ?string}
     */
    private function recorded(Stat $stat): array
    {
        $emailId = $stat->getEmail()?->getId();

        return [
            'email_id'    => null !== $emailId ? (int) $emailId : null,
            'stat_id'     => null !== $stat->getId() ? (int) $stat->getId() : null,
            'recorded'    => true,
            'skip_reason' => null,
        ];
    }

    /**
     * @return array{email_id: ?int, stat_id: ?int, recorded: bool, skip_reason: ?string}
     */
    private function skipped(?int $emailId, ?int $statId, string $reason): array
    {
        $this->logger->info('SES engagement event skipped.', [
            'reason'   => $reason,
            'email_id' => $emailId,
            'stat_id'  => $statId,
        ]);

        return [
            'email_id'    => $emailId,
            'stat_id'     => $statId,
            'recorded'    => false,
            'skip_reason' => substr($reason, 0, 64),
        ];
    }

    private function isEnabled(): bool
    {
        $value = $this->coreParametersHelper->get('amazon_ses_engagement_enabled', false);

        return true === $value || 1 === $value || '1' === $value || 'true' === $value;
    }

    private function tableName(): string
    {
        $prefix = defined('MAUTIC_TABLE_PREFIX') ? (string) MAUTIC_TABLE_PREFIX : '';

        return $prefix.SesEngagementEvent::TABLE_NAME;
    }

    private function mutable(\DateTimeInterface $when): \DateTime
    {
        return \DateTime::createFromInterface($when);
    }

    private function utcString(\DateTimeInterface $when): string
    {
        return \DateTimeImmutable::createFromInterface($when)
            ->setTimezone(new \DateTimeZone('UTC'))
            ->format('Y-m-d H:i:s');
    }

    private function rollBack(\Doctrine\DBAL\Connection $connection): void
    {
        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }
    }
}
