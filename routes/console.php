<?php

use App\Services\DatabaseTransfer;
use App\Services\TransferImages;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Symfony\Component\Process\Process;

Schedule::command('app:prune-cook-description-images')
    ->weeklyOn(2)
    ->description('Delete unreferenced cook description images');

Artisan::command('bbq:restore {file} {--finish-active : Close an interrupted source cook at its last reading}', function (DatabaseTransfer $transfer) {
    if (! $this->confirm('Replace all application records and accounts with this trusted SQLite snapshot?')) {
        return 1;
    }

    $this->info('Previous database saved to '.$transfer->restore($this->argument('file'), $this->option('finish-active')));
})->purpose('Restore a trusted Alex.bbq SQLite snapshot after making a backup');

Artisan::command('bbq:bundle-images {file} {host}', function (TransferImages $images) {
    $host = $this->argument('host');
    $images->embed($this->argument('file'), function (string $path) use ($host) {
        $process = new Process([
            'ssh', '-T', '--', $host, 'cat /var/www/alexbbq/storage/app/public/'.$path,
        ]);

        return $process->mustRun()->getOutput();
    });
})->purpose('Embed production photos in a fresh SSH snapshot');
