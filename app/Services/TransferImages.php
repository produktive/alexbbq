<?php

namespace App\Services;

use App\Backup\Backblaze;
use App\Models\Cook;
use App\Support\CookDescriptionAttachments;
use DomainException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use SQLite3;

class TransferImages
{
    private array $created = [];

    public function paths(?string $html): array
    {
        $paths = app(CookDescriptionAttachments::class)->extractPaths($html);
        foreach ($paths as $path) {
            if (! preg_match('~^cooks/descriptions/[a-zA-Z0-9_-]+\.(?:webp|png|gif|jpe?g|avif)$~D', $path)) {
                throw new DomainException('Unsupported cook image path.');
            }
        }

        return $paths;
    }

    public function read(string $path, ?callable $fetch = null): string
    {
        $bytes = $fetch ? $fetch($path) : Storage::disk('public')->get($path);
        $this->validate($path, $bytes);

        return $bytes;
    }

    private function validate(string $path, ?string $bytes): void
    {
        $extension = pathinfo($path, PATHINFO_EXTENSION);
        $expected = 'image/'.($extension === 'jpg' ? 'jpeg' : $extension);
        if (! $bytes || strlen($bytes) > Cook::DESCRIPTION_ATTACHMENT_MAX_BYTES ||
            (@getimagesizefromstring($bytes)['mime'] ?? null) !== $expected) {
            throw new DomainException('A cook image is missing, invalid or larger than 2 MiB. Transfer cancelled.');
        }
    }

    public function embed(string $file, ?callable $fetch = null, bool $shared = false): void
    {
        $db = new SQLite3($file, SQLITE3_OPEN_READWRITE);
        $db->enableExceptions(true);
        $table = $shared ? 'backup_image_refs' : 'backup_images';
        $db->exec("BEGIN; CREATE TABLE $table (path TEXT PRIMARY KEY, content BLOB NOT NULL)");
        $insert = $db->prepare("INSERT INTO $table VALUES (?, ?)");
        $rows = $db->query('SELECT description FROM cooks WHERE description IS NOT NULL');
        $seen = [];
        while ($row = $rows->fetchArray(SQLITE3_NUM)) {
            foreach ($this->paths($row[0]) as $path) {
                if (isset($seen[$path])) {
                    continue;
                }
                $insert->bindValue(1, $path, SQLITE3_TEXT);
                $bytes = $this->read($path, $fetch);
                $insert->bindValue(2, $shared ? $this->storeShared($bytes) : $bytes, SQLITE3_BLOB);
                $insert->execute()->finalize();
                $seen[$path] = true;
            }
        }
        $db->exec('COMMIT');
        $db->close();
    }

    private function storeShared(string $bytes): string
    {
        $digest = hash('sha256', $bytes);
        $disk = Storage::disk('backups');
        $key = "images/$digest";
        if (! $disk->exists($key) || $disk->checksum($key, ['checksum_algo' => 'sha256']) !== $digest) {
            $temp = 'images/'.Str::uuid().'.tmp';
            try {
                $disk->put($temp, $bytes);
                if ($disk->checksum($temp, ['checksum_algo' => 'sha256']) !== $digest) {
                    throw new DomainException('Backup image verification failed.');
                }
                $disk->move($temp, $key);
            } finally {
                $disk->delete($temp);
            }
        }

        return $digest;
    }

    public function readShared(string $digest): string
    {
        if (! preg_match('/^[a-f0-9]{64}$/D', $digest)) {
            throw new DomainException('Invalid backup photo reference.');
        }
        $key = "images/$digest";
        foreach (config('backup.backup.destination.disks') as $name) {
            if ($name === 'backblaze') {
                Backblaze::validate();
            }
            $disk = Storage::disk($name);
            if ($disk->exists($key)) {
                $bytes = $disk->get($key);
                if (hash('sha256', $bytes) === $digest) {
                    return $bytes;
                }
            }
        }

        throw new DomainException('Missing or corrupt shared backup photo. Restore the matching images folder.');
    }

    public function restore(?string $html, callable $fetch): ?string
    {
        if (! $html) {
            return $html;
        }
        $html = preg_replace('~(?:https?:)?//[^/\s"\x27]+(?=/storage/cooks/descriptions/)~i', '', $html);
        $mapping = [];
        foreach ($this->paths($html) as $path) {
            $bytes = $this->read($path, $fetch);
            $new = Cook::DESCRIPTION_ATTACHMENTS_DIRECTORY.'/'.Str::uuid().'.'.pathinfo($path, PATHINFO_EXTENSION);
            $this->created[] = $new;
            if (! Storage::disk('public')->put($new, $bytes, 'public')) {
                throw new DomainException('Could not save cook image.');
            }
            $mapping[$path] = $new;
        }

        return strtr($html, $mapping);
    }

    public function rollback(): void
    {
        if ($this->created) {
            Storage::disk('public')->delete($this->created);
        }
    }
}
