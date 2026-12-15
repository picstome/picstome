<?php

namespace App\Support;

/**
 * Nightwatch filtering and redaction rules for this application.
 *
 * Kept in one place so the production configuration in AppServiceProvider and
 * its regression tests exercise the exact same rules.
 */
final class NightwatchPolicy
{
    /**
     * Tables whose queries are pure infrastructure noise. They were nearly
     * half of the monthly Nightwatch event quota because the database cache
     * and queue/session traffic issue a query for every read and write.
     */
    private const NOISY_TABLES = 'cache_locks|cache|sessions|jobs';

    /**
     * Mask bearer-style tokens that appear as path segments. The same value
     * may also appear in a Referer header, so use this on both.
     */
    public static function redactUrl(string $url): string
    {
        return (string) preg_replace(
            [
                '~(/i/)[^/?#]+~',
                '~(/auth/magic/)[^/?#]+~',
                '~(/reset-password/)[^/?#]+~',
            ],
            '$1[redacted]',
            $url,
        );
    }

    public static function shouldIgnoreQuery(string $sql): bool
    {
        return preg_match(
            '/\b(?:from|into|update|table)\s+[`"\[]?('.self::NOISY_TABLES.')[`"\]]?(?:\b|$)/i',
            $sql,
        ) === 1;
    }
}
