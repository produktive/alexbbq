<?php

namespace App\Console\Commands;

use App\Backup\Backblaze;
use App\Backup\DistinctSnapshots;
use App\Backup\Fingerprint;
use App\Services\BackupSnapshots;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;
use Illuminate\Support\Facades\Storage;
use Spatie\Backup\BackupDestination\BackupDestination;
use Throwable;

#[Signature('bbq:backup {--force : Replace the current recovery point even if unchanged}')]
#[Description('Back up changed cook data and retain ten distinct snapshots per disk')]
class BackupChanges extends Command implements Isolatable
{
    public function handle(BackupSnapshots $snapshots, DistinctSnapshots $cleanup): int
    {
        $fingerprint = Fingerprint::current();
        $directory = config('backup.backup.name');
        $result = self::SUCCESS;
        foreach (config('backup.backup.destination.disks') as $disk) {
            try {
                if ($disk === 'backblaze') {
                    Backblaze::validate();
                }
                $files = Storage::disk($disk)->files($directory);
                $latest = collect($files)->filter(fn ($path) => Fingerprint::fromPath($path) !== null)->max();
                if (! $this->option('force') && $latest && Fingerprint::fromPath($latest) === $fingerprint) {
                    $this->line("$disk unchanged, skipping backup.");
                    if (count($files) <= DistinctSnapshots::LIMIT) {
                        continue;
                    }
                } else {
                    $snapshots->save($disk);
                    $this->info("Saved snapshot to $disk.");
                }

                $target = BackupDestination::create($disk, $directory);
                $cleanup->deleteOldBackups($target->backups());
            } catch (Throwable $error) {
                $reason = $disk === 'backblaze' ? Backblaze::message($error) : $error->getMessage();
                $this->error("$disk backup failed: ".$reason);
                $result = self::FAILURE;
            }
        }

        return $result;
    }
}
