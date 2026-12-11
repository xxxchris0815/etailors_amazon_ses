<?php

declare(strict_types=1);

namespace MauticPlugin\AmazonSesBundle\Helper;

interface SesEngagementProcessor
{
    /**
     * Store one SES Open or Click event.
     *
     * Expected skips are recorded and then ignored. The same SES open or click
     * delivered again with a different SNS MessageId is one of those skips.
     * Unexpected failures are thrown so the callback can ask SNS to retry
     * without leaving a duplicate claim behind.
     *
     * @param array<string, mixed> $event
     */
    public function process(array $event, string $eventType, string $snsMessageId): void;
}
