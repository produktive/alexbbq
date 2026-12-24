<?php

namespace App\Backup;

use App\Services\DatabaseTransfer;
use App\Services\TransferImages;
use Illuminate\Support\Facades\DB;
use PDO;

class Fingerprint
{
    public static function current(): string
    {
        return DB::transaction(fn () => self::calculate(DB::connection()->getPdo()));
    }

    public static function snapshot(string $file): string
    {
        return self::calculate(new PDO('sqlite:'.$file), true);
    }

    private static function calculate(PDO $db, bool $snapshot = false): string
    {
        $hash = hash_init('sha256');
        $images = new TransferImages;
        $photos = [];
        foreach (DatabaseTransfer::TABLES as $table) {
            hash_update($hash, $table);
            foreach ($db->query("SELECT * FROM $table ORDER BY id", PDO::FETCH_ASSOC) as $row) {
                if ($table === 'users') {
                    unset($row['remember_token']);
                }
                if ($table === 'passkeys') {
                    unset($row['last_used_at'], $row['updated_at']);
                }
                if ($table === 'cooks' && ! $snapshot) {
                    foreach ($images->paths($row['description']) as $path) {
                        $photos[$path] ??= hash('sha256', $images->read($path));
                    }
                }
                hash_update($hash, serialize($row));
            }
        }
        if ($snapshot) {
            $photos = $db->query('SELECT path, content FROM backup_image_refs')->fetchAll(PDO::FETCH_KEY_PAIR);
        }
        ksort($photos);
        hash_update($hash, serialize($photos));

        return hash_final($hash);
    }

    public static function fromPath(string $path): ?string
    {
        return preg_match('/-([a-f0-9]{64})\.zip$/D', $path, $match) ? $match[1] : null;
    }
}
