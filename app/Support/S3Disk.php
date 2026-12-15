<?php

namespace App\Support;

use Aws\Exception\AwsException;
use Illuminate\Filesystem\AwsS3V3Adapter;

/**
 * Low-level S3 helpers for operations Flysystem does not expose in one call,
 * such as batched deletes and single-request metadata checks.
 */
final class S3Disk
{
    public static function bucket(AwsS3V3Adapter $disk): string
    {
        return (string) ($disk->getConfig()['bucket'] ?? '');
    }

    /**
     * Resolve a Flysystem path to the physical S3 object key, including the
     * disk root and optional scoped prefix.
     */
    public static function key(AwsS3V3Adapter $disk, string $path): string
    {
        $config = $disk->getConfig();
        $root = trim((string) ($config['root'] ?? ''), '/');
        $prefix = trim((string) ($config['prefix'] ?? ''), '/');

        $base = trim($root.($prefix !== '' ? '/'.$prefix : ''), '/');
        $path = ltrim($path, '/');

        return $base === '' ? $path : $base.'/'.$path;
    }

    /**
     * Read the object size with a single HEAD request, or null when missing.
     */
    public static function headSize(AwsS3V3Adapter $disk, string $path): ?int
    {
        try {
            $result = $disk->getClient()->headObject([
                'Bucket' => self::bucket($disk),
                'Key' => self::key($disk, $path),
            ]);

            return (int) ($result['ContentLength'] ?? 0);
        } catch (AwsException $exception) {
            if ($exception->getStatusCode() === 404) {
                return null;
            }

            throw $exception;
        }
    }
}
