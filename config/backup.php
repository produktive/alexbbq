<?php

use App\Backup\CurrentSnapshot;
use App\Backup\DistinctSnapshots;

// Use Spatie's ZIP settings with application-specific retention and monitoring.
$config = require base_path('vendor/spatie/laravel-backup/config/backup.php');

$config['log_channel'] = 'backup';

$disks = ['backups'];
if (env('APP_ENV') === 'production' && env('B2_BACKUPS_ENABLED', false)) {
    $disks[] = 'backblaze';
}

// The manifest listener creates a WAL-consistent SQLite snapshot with its image index.
$config['backup']['name'] = 'snapshots';
$config['backup']['source']['files']['include'] = [];
$config['backup']['source']['databases'] = [];
$config['backup']['destination']['disks'] = $disks;
$config['backup']['verify_backup'] = true;
$config['notifications']['notifications'] = array_map(fn () => [], $config['notifications']['notifications']);
$config['monitor_backups'][0]['name'] = 'snapshots';
$config['monitor_backups'][0]['disks'] = $disks;

$config['cleanup']['strategy'] = DistinctSnapshots::class;
$config['monitor_backups'][0]['health_checks'] = [CurrentSnapshot::class];

return $config;
