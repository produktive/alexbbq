<?php

namespace App\Backup;

use InvalidArgumentException;
use Throwable;

class Backblaze
{
    public static function validate(): void
    {
        if (! app()->environment('production')) {
            throw new InvalidArgumentException('Backblaze is only available in production.');
        }

        $settings = config('filesystems.disks.backblaze');
        $fields = ['bucket' => 'B2_BUCKET', 'region' => 'B2_REGION', 'key' => 'B2_KEY_ID',
            'secret' => 'B2_APPLICATION_KEY', 'root' => 'B2_PREFIX'];
        foreach ($fields as $field => $variable) {
            if (blank($settings[$field] ?? null)) {
                throw new InvalidArgumentException("Missing $variable. Set it in .env and run php artisan config:cache.");
            }
        }

        $bucket = $settings['bucket'];
        if (preg_match('/^[a-f0-9]{24}$/iD', $bucket)) {
            throw new InvalidArgumentException('B2_BUCKET looks like a bucket ID. Use the bucket name from Backblaze and run php artisan config:cache.');
        }
        if (! preg_match('/^[a-z0-9][a-z0-9.-]{4,61}[a-z0-9]$/iD', $bucket)
            || str_contains($bucket, '..') || filter_var($bucket, FILTER_VALIDATE_IP)) {
            throw new InvalidArgumentException('B2_BUCKET must be the bucket name only (6–63 letters, numbers, periods or hyphens).');
        }
        if (! preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)+-[0-9]+$/D', $settings['region'])) {
            throw new InvalidArgumentException('B2_REGION must be the region from the bucket endpoint, e.g. us-east-005.');
        }
        if (preg_match('~(^|/)(?:\.{1,2})?(/|$)~', $settings['root'])) {
            throw new InvalidArgumentException('B2_PREFIX must be a relative folder name without empty, . or .. segments.');
        }
    }

    public static function message(Throwable $error): string
    {
        if ($error instanceof InvalidArgumentException) {
            return $error->getMessage();
        }

        do {
            $message = $error->getMessage();
            if (str_contains($message, 'NoSuchBucket')) {
                return 'Bucket not found. Check the bucket name in B2_BUCKET and the endpoint region in B2_REGION.';
            }
            if (preg_match('/AccessDenied|InvalidAccessKeyId|SignatureDoesNotMatch|InvalidToken|403 Forbidden/i', $message)) {
                return 'B2 rejected access. Check the application key, bucket permissions and B2_PREFIX.';
            }
        } while ($error = $error->getPrevious());

        return 'Backblaze request failed. Check connectivity, B2_REGION, bucket name and application key permissions.';
    }
}
