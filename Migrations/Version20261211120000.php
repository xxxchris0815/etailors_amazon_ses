<?php

declare(strict_types=1);

namespace MauticPlugin\AmazonSesBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Mautic\IntegrationsBundle\Migration\AbstractMigration;

/**
 * Deduplication table for SES open and click notifications.
 *
 * Plugin updates run this migration. A fresh install creates the same table
 * from the SesEngagementEvent metadata.
 */
final class Version20261211120000 extends AbstractMigration
{
    protected function isApplicable(Schema $schema): bool
    {
        return !$schema->hasTable($this->concatPrefix('amazon_ses_engagement_events'));
    }

    protected function up(): void
    {
        $table = $this->concatPrefix('amazon_ses_engagement_events');

        $this->addSql("CREATE TABLE {$table} (
            id INT UNSIGNED AUTO_INCREMENT NOT NULL,
            sns_message_id VARCHAR(80) NOT NULL,
            event_type VARCHAR(16) NOT NULL,
            ses_mail_message_id VARCHAR(255) DEFAULT NULL,
            email_id INT DEFAULT NULL,
            stat_id INT DEFAULT NULL,
            recorded TINYINT(1) NOT NULL,
            skip_reason VARCHAR(64) DEFAULT NULL,
            date_added DATETIME NOT NULL,
            UNIQUE INDEX uniq_ses_engagement_sns (sns_message_id),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
    }
}
