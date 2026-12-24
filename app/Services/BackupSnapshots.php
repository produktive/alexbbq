<?php

namespace App\Services;

use App\Backup\Fingerprint;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Spatie\Backup\Config\Config;
use Spatie\Backup\Events\BackupManifestWasCreated;
use Spatie\Backup\Events\BackupWasSuccessful;
use Spatie\Backup\Tasks\Backup\BackupJob;
use Spatie\Backup\Tasks\Backup\BackupJobFactory;
use SQLite3;

class BackupSnapshots
{
    private ?BackupJob $job = null;

    private ?string $filename = null;

    private ?string $onlyDisk = null;

    private ?string $snapshot = null;

    public function save(string $disk): void
    {
        $this->onlyDisk = $disk;
        try {
            $this->job = BackupJobFactory::createFromConfig(app(Config::class))
                ->onlyBackupTo($disk)->disableSignals();
            // A partial local write must never look like a successful snapshot on the next run.
            if ($disk === 'backups') {
                $this->job->setDestinationPath('staging');
            }
            $this->job->run();
            if ($disk === 'backups') {
                Storage::disk($disk)->move('staging/'.$this->filename, config('backup.backup.name').'/'.$this->filename);
            }
        } finally {
            $this->job = null;
            $this->filename = null;
            $this->onlyDisk = null;
        }
    }

    public function starting(CommandStarting $event): void
    {
        if ($event->command === 'backup:run') {
            $this->onlyDisk = $event->input->getParameterOption('--only-to-disk', null);
        }
    }

    public function prepare(BackupManifestWasCreated $event): void
    {
        $this->snapshot = dirname($event->manifest->path()).'/database.sqlite';
        app(DatabaseTransfer::class)->writeSnapshot($this->snapshot, shared: true);
        if ($this->job) {
            // Fingerprint the actual snapshot, even if a reading arrived after the initial check.
            $this->filename = now('UTC')->format('Y-m-d-H-i-s-u').'-'.Fingerprint::snapshot($this->snapshot).'.zip';
            $this->job->setFilename($this->filename);
        }
        $event->manifest->addFiles($this->snapshot);

        if ($this->onlyDisk === 'backblaze') {
            $this->uploadImages();
        }
    }

    public function copied(BackupWasSuccessful $event): void
    {
        // Spatie writes destinations in order. Keep the local ZIP even if B2 fails,
        // and finish uploading the referenced photos before publishing the B2 ZIP.
        if ($event->diskName === 'backups' && $this->onlyDisk === null
            && in_array('backblaze', config('backup.backup.destination.disks'), true)) {
            $this->uploadImages();
        }
    }

    private function uploadImages(): void
    {
        if (! app()->environment('production')) {
            throw new RuntimeException('Backblaze is only available in production.');
        }
        foreach (['key', 'secret', 'bucket', 'region', 'root'] as $field) {
            if (blank(config("filesystems.disks.backblaze.$field"))) {
                throw new RuntimeException("Missing Backblaze configuration: $field.");
            }
        }

        $remote = Storage::disk('backblaze');
        $images = app(TransferImages::class);
        $db = new SQLite3($this->snapshot, SQLITE3_OPEN_READONLY);
        $db->enableExceptions(true);
        $rows = $db->query('SELECT DISTINCT content FROM backup_image_refs');
        while ($row = $rows->fetchArray(SQLITE3_NUM)) {
            $key = 'images/'.$row[0];
            if (! $remote->exists($key)) {
                $remote->put($key, $images->readShared($row[0]));
            }
        }
    }
}
