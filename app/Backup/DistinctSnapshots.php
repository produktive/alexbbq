<?php

namespace App\Backup;

use Spatie\Backup\BackupDestination\Backup;
use Spatie\Backup\BackupDestination\BackupCollection;
use Spatie\Backup\Tasks\Cleanup\CleanupStrategy;

class DistinctSnapshots extends CleanupStrategy
{
    public const LIMIT = 10;

    public static function newestFirst(BackupCollection $backups): BackupCollection
    {
        return $backups->sortByDesc(fn (Backup $backup) => Fingerprint::fromPath($backup->path())
            ? basename($backup->path())
            : $backup->date()->copy()->utc()->format('Y-m-d-H-i-s-u'));
    }

    public function deleteOldBackups(BackupCollection $backups): void
    {
        $seen = [];
        foreach (self::newestFirst($backups) as $backup) {
            // Legacy archives have no fingerprint. Count each as a separate recovery point.
            $key = Fingerprint::fromPath($backup->path()) ?? $backup->path();
            if (isset($seen[$key]) || count($seen) >= self::LIMIT) {
                $backup->delete();
            } else {
                $seen[$key] = true;
            }
        }
    }
}
