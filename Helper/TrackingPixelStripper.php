<?php

declare(strict_types=1);

namespace MauticPlugin\AmazonSesBundle\Helper;

/**
 * Removes Mautic's open-tracking pixel from HTML that Amazon SES will deliver.
 */
final class TrackingPixelStripper
{
    public static function strip(string $html): string
    {
        $stripped = preg_replace_callback(
            '#<img\b[^>]*\bsrc\s*=\s*(["\'])([^"\']+)\1[^>]*>#i',
            static function (array $match): string {
                return self::isTrackingPixel($match[2]) ? '' : $match[0];
            },
            $html
        );

        return is_string($stripped) ? $stripped : $html;
    }

    public static function isTrackingPixel(string $src): bool
    {
        $decoded = html_entity_decode($src, ENT_QUOTES);
        $path    = parse_url($decoded, PHP_URL_PATH);
        if (!is_string($path) || '' === $path) {
            $path = $decoded;
        }

        return 1 === preg_match('#/email/[A-Za-z0-9_-]+\.gif$#i', $path);
    }
}
