<?php

declare(strict_types=1);

namespace MauticPlugin\AmazonSesBundle\Helper;

/**
 * Reads the fields of an SES open or click event that the callback is allowed to use.
 */
final class SesEngagementClassifier
{
    public const HUMAN = 'Unlikely';

    /**
     * @param array<string, mixed> $event
     */
    public static function dedupKey(string $snsMessageId, string $eventType, array $event): string
    {
        $snsMessageId = trim($snsMessageId);
        if ('' !== $snsMessageId && strlen($snsMessageId) <= 80) {
            return $snsMessageId;
        }

        $mail   = is_array($event['mail'] ?? null) ? $event['mail'] : [];
        $detail = self::detail($event, $eventType);
        $material = implode('|', [
            $eventType,
            (string) ($mail['messageId'] ?? ''),
            (string) ($detail['timestamp'] ?? ''),
            (string) ($detail['link'] ?? ''),
            hash('sha256', strtolower((string) ($mail['destination'][0] ?? ''))),
        ]);

        return hash('sha256', $material);
    }

    /**
     * Identity of the SES event, independent of which SNS message delivered it.
     *
     * Two topics can publish one open or click with different MessageIds. The
     * key is the mail message ID, the event type, the event timestamp, and,
     * for a click, the link URL.
     *
     * @param array<string, mixed> $event
     */
    public static function eventKey(string $eventType, array $event): ?string
    {
        $mail      = is_array($event['mail'] ?? null) ? $event['mail'] : [];
        $messageId = $mail['messageId'] ?? null;
        if (!is_string($messageId) || '' === trim($messageId)) {
            return null;
        }

        $detail    = self::detail($event, $eventType);
        $timestamp = $detail['timestamp'] ?? null;
        if (!is_string($timestamp) || '' === trim($timestamp)) {
            return null;
        }

        $link = '';
        if ('Click' === $eventType) {
            $rawLink = $detail['link'] ?? null;
            $link    = is_string($rawLink) ? trim($rawLink) : '';
        }

        return hash('sha256', implode("\0", [
            $eventType,
            trim($messageId),
            trim($timestamp),
            $link,
        ]));
    }

    /**
     * @param array<string, mixed> $event
     *
     * @return array<string, mixed>
     */
    public static function detail(array $event, string $eventType): array
    {
        $key    = 'Click' === $eventType ? 'click' : 'open';
        $detail = $event[$key] ?? null;

        return is_array($detail) ? $detail : [];
    }

    /**
     * @param array<string, mixed> $detail
     */
    public static function isHuman(array $detail): bool
    {
        return self::HUMAN === ($detail['isBotEvent'] ?? null);
    }

    /**
     * Content clicks are the only ones that belong in Mautic's click table.
     * Unsubscribe and view-in-browser hits are handled by those Mautic endpoints themselves.
     */
    public static function linkKind(string $url): string
    {
        if (str_starts_with(strtolower(trim($url)), 'mailto:')) {
            return 'unsubscribe';
        }

        $path = parse_url($url, PHP_URL_PATH);
        $path = is_string($path) ? $path : $url;

        if (preg_match('#/email/unsubscribe(?:/|$)#i', $path)) {
            return 'unsubscribe';
        }

        if (preg_match('#/email/view(?:/|$)#i', $path)) {
            return 'webview';
        }

        if (TrackingPixelStripper::isTrackingPixel($url)) {
            return 'pixel';
        }

        return 'content';
    }

    /**
     * @param array<string, mixed> $mail
     */
    public static function trackingHash(array $mail): ?string
    {
        foreach ($mail['headers'] ?? [] as $header) {
            if (!is_array($header) || 0 !== strcasecmp((string) ($header['name'] ?? ''), 'List-Unsubscribe')) {
                continue;
            }

            $value = (string) ($header['value'] ?? '');
            if (preg_match('#/email/unsubscribe/([A-Za-z0-9_-]{6,64})#', $value, $matches)) {
                return $matches[1];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $mail
     */
    public static function recipient(array $mail): ?string
    {
        $destination = $mail['destination'][0] ?? null;
        if (!is_string($destination)) {
            return null;
        }

        $destination = trim($destination);
        if (preg_match('/<([^>]+)>/', $destination, $matches)) {
            $destination = trim($matches[1]);
        }

        $destination = strtolower($destination);

        return false === filter_var($destination, FILTER_VALIDATE_EMAIL) ? null : $destination;
    }

    /**
     * @param array<string, mixed> $detail
     */
    public static function occurredAt(array $detail): ?\DateTimeImmutable
    {
        $timestamp = $detail['timestamp'] ?? null;
        if (!is_string($timestamp) || '' === $timestamp) {
            return null;
        }

        try {
            return new \DateTimeImmutable($timestamp);
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $detail
     */
    public static function ip(array $detail): ?string
    {
        $ip = $detail['ipAddress'] ?? null;

        return is_string($ip) && false !== filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null;
    }

    /**
     * @param array<string, mixed> $detail
     */
    public static function userAgent(array $detail): ?string
    {
        $userAgent = $detail['userAgent'] ?? null;
        if (!is_string($userAgent) || '' === $userAgent) {
            return null;
        }

        return substr($userAgent, 0, 2000);
    }

    /**
     * @param array<string, mixed> $detail
     */
    public static function link(array $detail): ?string
    {
        $link = $detail['link'] ?? null;
        if (!is_string($link)) {
            return null;
        }

        $link = trim($link);
        if ('' === $link || strlen($link) > 8000) {
            return null;
        }

        return $link;
    }

    /**
     * @param array<string, mixed> $event
     */
    public static function sesMessageId(array $event): ?string
    {
        $mail = $event['mail'] ?? null;
        if (!is_array($mail)) {
            return null;
        }

        $messageId = $mail['messageId'] ?? null;

        return is_string($messageId) && '' !== $messageId ? substr($messageId, 0, 255) : null;
    }
}
