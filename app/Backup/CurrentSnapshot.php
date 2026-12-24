<?php

namespace App\Backup;

use Spatie\Backup\BackupDestination\BackupDestination;
use Spatie\Backup\Tasks\Monitor\HealthCheck;

class CurrentSnapshot extends HealthCheck
{
    public function checkHealth(BackupDestination $backupDestination): void
    {
        $latest = DistinctSnapshots::newestFirst($backupDestination->backups())->first();
        $this->failIf(! $latest, 'No backup exists.');
        if ($latest->date()->lt(now()->subDay())) {
            $this->failUnless(Fingerprint::fromPath($latest->path()) === Fingerprint::current(),
                'Data has changed since the last backup and the archive is over a day old.');
        }
    }
}
