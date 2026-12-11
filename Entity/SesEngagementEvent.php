<?php

declare(strict_types=1);

namespace MauticPlugin\AmazonSesBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\ClassMetadata as OrmClassMetadata;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;

/**
 * One handled SES open or click notification, keyed by the SNS MessageId.
 */
class SesEngagementEvent
{
    public const TABLE_NAME = 'amazon_ses_engagement_events';

    private ?int $id = null;

    private string $snsMessageId = '';

    private string $eventType = '';

    private ?string $sesMailMessageId = null;

    private ?int $emailId = null;

    private ?int $statId = null;

    private bool $recorded = false;

    private ?string $skipReason = null;

    private ?\DateTimeInterface $dateAdded = null;

    public static function loadMetadata(OrmClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);
        $builder->setTable(self::TABLE_NAME);
        $builder->addId();

        $builder->createField('snsMessageId', Types::STRING)
            ->columnName('sns_message_id')
            ->length(80)
            ->build();

        $builder->createField('eventType', Types::STRING)
            ->columnName('event_type')
            ->length(16)
            ->build();

        $builder->createField('sesMailMessageId', Types::STRING)
            ->columnName('ses_mail_message_id')
            ->length(255)
            ->nullable()
            ->build();

        $builder->createField('emailId', Types::INTEGER)
            ->columnName('email_id')
            ->nullable()
            ->build();

        $builder->createField('statId', Types::INTEGER)
            ->columnName('stat_id')
            ->nullable()
            ->build();

        $builder->createField('recorded', Types::BOOLEAN)
            ->columnName('recorded')
            ->build();

        $builder->createField('skipReason', Types::STRING)
            ->columnName('skip_reason')
            ->length(64)
            ->nullable()
            ->build();

        $builder->createField('dateAdded', Types::DATETIME_MUTABLE)
            ->columnName('date_added')
            ->build();

        $builder->addUniqueConstraint(['sns_message_id'], 'uniq_ses_engagement_sns');
    }

    public function getId(): ?int
    {
        return $this->id;
    }
}
