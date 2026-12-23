<?php

namespace App\Services;

use App\Models\Cook;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use SQLite3;

class DatabaseTransfer
{
    private const TABLES = ['users', 'smokers', 'cooks', 'readings', 'user_settings', 'passkeys', 'push_subscriptions'];

    public function snapshot(): string
    {
        $directory = config('database.backup_directory');
        File::ensureDirectoryExists($directory, 0700);
        $path = $directory.'/alexbbq-'.date('Ymd-His').'-'.bin2hex(random_bytes(6)).'.sqlite';
        touch($path);
        chmod($path, 0600);
        try {
            $pdo = DB::connection()->getPdo();
            $pdo->exec('VACUUM INTO '.$pdo->quote($path));
            (new TransferImages)->embed($path);
        } catch (\Throwable $e) {
            unlink($path);
            throw $e;
        }

        return $path;
    }

    public function restore(string $path): string
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new DomainException('Select a readable SQLite snapshot.');
        }
        $source = new SQLite3($path, SQLITE3_OPEN_READONLY);
        $source->enableExceptions(true);
        $source->exec('PRAGMA trusted_schema=OFF; PRAGMA query_only=ON; BEGIN');
        foreach (self::TABLES as $table) {
            $columns = Schema::getColumnListing($table);
            $type = $source->querySingle("SELECT type FROM pragma_table_list WHERE schema='main' AND name='$table'");
            $names = $source->querySingle("SELECT group_concat(name) FROM pragma_table_info('$table')");
            if ($type !== 'table' || implode(',', $columns) !== $names) {
                throw new DomainException("Incompatible backup table: $table.");
            }
        }
        if ($source->querySingle('PRAGMA integrity_check') !== 'ok' || $source->querySingle('PRAGMA foreign_key_check') !== null) {
            throw new DomainException('Backup failed integrity checks.');
        }
        if (! $source->querySingle('SELECT 1 FROM users WHERE id='.(int) config('database.admin_user_id'))) {
            throw new DomainException('Backup is missing the configured administrator.');
        }
        if ($source->querySingle('SELECT 1 FROM cooks WHERE ended_at IS NULL')) {
            throw new DomainException('Take a new backup after the active cook finishes.');
        }

        if (DB::table('cooks')->whereNull('ended_at')->exists()) {
            throw new DomainException('Finish the local cook before restoring.');
        }

        $backup = $this->snapshot();
        $images = new TransferImages;
        $bundled = $source->querySingle("SELECT 1 FROM pragma_table_list WHERE schema='main' AND type='table' AND name='backup_images'");
        $lookup = $bundled ? $source->prepare('SELECT content FROM backup_images WHERE path = ? AND length(content) <= ?') : null;
        $fetch = function (string $path) use ($lookup) {
            if (! $lookup) {
                return Storage::disk('public')->get($path);
            }

            $lookup->bindValue(1, $path, SQLITE3_TEXT);
            $lookup->bindValue(2, Cook::DESCRIPTION_ATTACHMENT_MAX_BYTES, SQLITE3_INTEGER);
            $row = $lookup->execute()->fetchArray(SQLITE3_NUM);

            return $row[0] ?? null;
        };
        try {
            DB::transaction(function () use ($source, $images, $fetch) {
                if (DB::table('cooks')->whereNull('ended_at')->exists()) {
                    throw new DomainException('Finish the local cook before restoring.');
                }
                foreach (['sessions', 'password_reset_tokens', 'cache', 'cache_locks', ...array_reverse(self::TABLES)] as $table) {
                    DB::table($table)->delete();
                }
                foreach (self::TABLES as $table) {
                    $rows = $source->query("SELECT * FROM $table");
                    $batch = [];
                    while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
                        if ($table === 'cooks') {
                            $row['description'] = $images->restore($row['description'], $fetch);
                        }
                        $batch[] = $row;
                        if (count($batch) === 100) {
                            DB::table($table)->insert($batch);
                            $batch = [];
                        }
                    }
                    DB::table($table)->insert($batch);
                }
                DB::table('users')->update(['remember_token' => null]);
                if (DB::select('PRAGMA foreign_key_check')) {
                    throw new DomainException('Invalid record relationships.');
                }
            });
        } catch (\Throwable $error) {
            $images->rollback();
            throw $error;
        }
        Cook::flushRequestCache();

        return $backup;
    }
}
