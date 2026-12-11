<?php

declare(strict_types=1);

namespace MauticPlugin\AmazonSesBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Mautic\IntegrationsBundle\Migration\AbstractMigration;

/**
 * Adds the SES event identity used to collapse two SNS deliveries of one open or click.
 *
 * Fresh installs create the column from SesEngagementEvent metadata. This migration
 * updates a table created by Version20261211120000.
 */
final class Version20261211130000 extends AbstractMigration
{
    protected function isApplicable(Schema $schema): bool
    {
        $tableName = $this->concatPrefix('amazon_ses_engagement_events');
        if (!$schema->hasTable($tableName)) {
            return false;
        }

        return !$schema->getTable($tableName)->hasColumn('event_key');
    }

    protected function up(): void
    {
        $table = $this->concatPrefix('amazon_ses_engagement_events');

        $this->addSql("ALTER TABLE {$table} ADD event_key VARCHAR(64) DEFAULT NULL AFTER sns_message_id");
        $this->addSql("CREATE UNIQUE INDEX uniq_ses_engagement_event ON {$table} (event_key)");
    }
}
